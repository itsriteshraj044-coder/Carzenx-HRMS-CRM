<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Audit;
use App\Core\Auth;
use App\Core\Config;
use App\Core\DB;
use App\Core\Request;
use App\Core\Response;
use App\Core\Session;
use App\Core\ValidationException;
use App\Core\Validator;
use App\Core\View;

final class ApiKeyController extends Controller
{
    public function index(): void
    {
        $keys = DB::all('SELECT k.*, b.name AS branch, s.name AS source, u.name AS creator, (SELECT COUNT(*) FROM api_logs l WHERE l.api_key_id = k.id AND l.created_at > NOW() - INTERVAL 1 DAY) AS calls24 FROM api_keys k LEFT JOIN branches b ON b.id = k.default_branch_id LEFT JOIN lead_sources s ON s.id = k.default_source_id LEFT JOIN users u ON u.id = k.created_by ORDER BY k.id DESC');
        $new = Session::get('new_api_key');
        Session::forget('new_api_key');
        $before = '';
        if ($new) $before .= '<div class="card mb-5 border-emerald-300 p-5 dark:border-emerald-500/40"><h2 class="font-semibold text-emerald-800 dark:text-emerald-200">Copy your new API key now — it will not be shown again</h2><div class="mt-3 flex flex-col gap-2 sm:flex-row"><code class="flex-1 break-all rounded-lg bg-ink-950 p-3 text-xs text-emerald-300">' . e($new) . '</code><button type="button" class="btn-secondary" data-copy="' . e($new) . '">' . icon('copy') . 'Copy</button></div><p class="mt-2 text-xs text-ink-500">Store it in the website server\'s private configuration (e.g. its .env). Never place it in browser JavaScript.</p></div>';
        $before .= '<div class="card mb-5"><div class="card-header"><h2 class="card-title">Create API key</h2></div><div class="card-body"><form method="post" action="' . e(url('/api-keys')) . '" data-ajax class="grid gap-3 sm:grid-cols-6">' . csrf_field()
            . form_field('name', ['label' => 'Name', 'required' => true, 'placeholder' => 'carzenx.in website'])
            . form_field('default_branch_id', ['label' => 'Default branch', 'type' => 'select'], null, DB::pairs('SELECT id, name FROM branches WHERE deleted_at IS NULL AND is_active = 1 ORDER BY name'))
            . form_field('default_source_id', ['label' => 'Default lead source', 'type' => 'select'], DB::value("SELECT id FROM lead_sources WHERE code = 'website'"), DB::pairs('SELECT id, name FROM lead_sources WHERE is_active = 1 ORDER BY name'))
            . form_field('rate_limit_per_minute', ['label' => 'Requests / minute', 'type' => 'int', 'required' => true], 30)
            . form_field('allowed_ips', ['label' => 'Allowed server IPs (optional, comma-separated)'])
            . '<div class="flex items-end"><button class="btn-primary w-full" type="submit">Generate key</button></div></form></div></div>';
        $body = data_table($keys, [
            'n' => ['Key', fn($k) => '<span class="font-semibold">' . e($k['name']) . '</span><div class="font-mono text-xs text-ink-500">czx_live_' . e($k['key_prefix']) . '…</div>'],
            'd' => ['Defaults', fn($k) => e(($k['branch'] ?? 'Auto branch') . ' · ' . ($k['source'] ?? 'Website'))], 'r' => ['Limit', fn($k) => (int) $k['rate_limit_per_minute'] . '/min'],
            'u' => ['Last used', fn($k) => e($k['last_used_at'] ? time_ago($k['last_used_at']) : 'Never') . '<div class="text-xs text-ink-500">' . (int) $k['calls24'] . ' calls / 24h</div>'],
            's' => ['Status', fn($k) => $k['revoked_at'] ? badge('revoked', 'Revoked') : badge('active')],
            'x' => ['', fn($k) => $k['revoked_at'] ? '' : post_button('Revoke', '/api-keys/' . $k['id'] . '/revoke', 'btn-ghost btn-sm text-red-600', '', ['confirm' => 'Revoke this key? Integrations using it stop immediately.', 'danger' => true])],
        ], null, 'keys', empty_state('No API keys yet', 'Create a key to let carzenx.in send enquiries straight into the CRM.', 'plug'));
        $this->list('Website lead API', $body, ['before' => $before, 'actions' => btn_link('Documentation', '/api-keys/docs', 'book-open') . btn_link('Request logs', '/api-keys/logs', 'logs'), 'crumbs' => ['Settings' => '/settings', 'API keys' => null]]);
    }

    public function store(): void
    {
        $d = Validator::validate(Request::all(), ['name' => 'required|len:100', 'default_branch_id' => 'nullable|int|exists:branches', 'default_source_id' => 'nullable|int|exists:lead_sources', 'rate_limit_per_minute' => 'required|int|min:1|max:600', 'allowed_ips' => 'nullable|len:500']);
        if ($d['allowed_ips']) foreach (array_map('trim', explode(',', $d['allowed_ips'])) as $ip) if (!filter_var($ip, FILTER_VALIDATE_IP)) throw ValidationException::one('allowed_ips', "Invalid IP: {$ip}");
        $alnum = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789';
        $raw = '';
        for ($i = 0; $i < 40; $i++) $raw .= $alnum[random_int(0, 61)];
        $key = 'czx_live_' . $raw;
        $id = DB::insert('api_keys', $d + ['key_prefix' => substr($raw, 0, 8), 'key_hash' => hash('sha256', $key), 'scopes' => 'leads:create', 'is_active' => 1, 'created_by' => Auth::id()]);
        Audit::log('create', 'api_keys', $id, null, ['name' => $d['name']]);
        Session::set('new_api_key', $key);
        Response::success('API key created.', '/api-keys');
    }

    public function revoke(int $id): void
    {
        DB::update('api_keys', ['is_active' => 0, 'revoked_at' => date('Y-m-d H:i:s')], 'id = ?', [$id]);
        Audit::log('revoke', 'api_keys', $id);
        Response::success('API key revoked.', '/api-keys');
    }

    public function logs(): void
    {
        $w = '1=1';
        $p = [];
        if (Request::str('status') === 'errors') $w .= ' AND l.status_code >= 400';
        [$rows, $total, $page, $per] = $this->paginate('SELECT l.*, k.name AS key_name', "FROM api_logs l LEFT JOIN api_keys k ON k.id = l.api_key_id WHERE {$w}", $p, 'l.id DESC', 50);
        $body = data_table($rows, ['w' => ['When', fn($r) => e(fmt_datetime($r['created_at']))], 'k' => ['Key', fn($r) => e($r['key_name'] ?? '—')], 'e' => ['Endpoint', fn($r) => e($r['method'] . ' ' . $r['endpoint'])],
            's' => ['Status', fn($r) => badge($r['status_code'] < 300 ? 'success' : 'failed', (string) $r['status_code'])], 'q' => ['Request', fn($r) => '<span class="text-xs">' . e($r['request_summary']) . '</span>'], 'r' => ['Response', fn($r) => '<span class="block max-w-sm truncate text-xs">' . e($r['response_summary']) . '</span>'], 'd' => ['ms', fn($r) => (int) $r['duration_ms']]], null, 'apil', empty_state('No API calls yet', '', 'plug')) . ($rows ? pagination($total, $page, $per) : '');
        $this->list('API request logs', $body, ['filters' => $this->select('status', ['errors' => 'Errors only'], 'All requests'), 'crumbs' => ['API keys' => '/api-keys', 'Logs' => null]]);
    }

    public function docs(): void
    {
        View::show('settings/api-docs', ['title' => 'Website lead API', 'base' => rtrim((string) Config::get('app.url'), '/'), 'sources' => DB::pairs('SELECT code, name FROM lead_sources WHERE is_active = 1'), 'products' => DB::pairs('SELECT code, name FROM loan_products WHERE deleted_at IS NULL'), 'crumbs' => ['API keys' => '/api-keys', 'Docs' => null]]);
    }
}
