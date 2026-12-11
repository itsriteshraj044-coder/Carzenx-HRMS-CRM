<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Audit;
use App\Core\Auth;
use App\Core\Config;
use App\Core\Crypto;
use App\Core\DB;
use App\Core\HttpException;
use App\Core\Mailer;
use App\Core\Numbering;
use App\Core\Request;
use App\Core\Response;
use App\Core\Settings;
use App\Core\ValidationException;
use App\Core\Validator;
use App\Core\View;

final class SettingsController extends Controller
{
    /** group => [key => [label, type, options/help]] */
    private function groups(): array
    {
        $months = array_combine(range(1, 12), array_map(fn($m) => date('F', mktime(0, 0, 0, $m, 1)), range(1, 12)));
        return [
            'company' => ['Company & branding', [
                'company.name' => ['Legal company name', 'text'], 'company.app_name' => ['Application name', 'text'], 'company.website' => ['Website', 'text'],
                'company.email' => ['Company email', 'email'], 'company.phone' => ['Company phone', 'text'], 'company.address' => ['Registered address (used on PDFs)', 'textarea'],
                'company.gstin' => ['GSTIN', 'text'], 'company.cin' => ['CIN', 'text'], 'company.currency' => ['Currency', 'select', ['INR' => 'INR (₹)']],
                'company.timezone' => ['Timezone', 'select', ['Asia/Kolkata' => 'Asia/Kolkata (IST)']], 'company.date_format' => ['Date format', 'select', ['d M Y' => '09 Dec 2026', 'd/m/Y' => '09/12/2026', 'd-m-Y' => '09-12-2026', 'Y-m-d' => '2026-12-09']],
                'company.fy_start_month' => ['Financial year starts in', 'select', $months],
            ]],
            'numbering' => ['ID formats', array_combine(array_map(fn($k) => 'numbering.' . $k, array_keys(Numbering::DEFAULTS)), array_map(fn($k) => [humanize($k) . ' number', 'text', 'Tokens: {SEQ:n} {YYYY} {YY} {MM} {DD} {FY}'], array_keys(Numbering::DEFAULTS)))],
            'security' => ['Security', [
                'security.max_failed_logins' => ['Failed sign-ins before lockout', 'number'], 'security.lockout_minutes' => ['Lockout duration (minutes)', 'number'],
                'security.password_min_length' => ['Minimum password length (≥ 8)', 'number'], 'security.require_email_otp' => ['Require email OTP for all users', 'select', ['0' => 'No (per-user choice)', '1' => 'Yes (needs SMTP)']],
            ]],
            'crm' => ['CRM', [
                'leads.auto_assign' => ['Automatic lead assignment', 'select', ['round_robin' => 'Round-robin within branch (sales executives & telecallers)', 'none' => 'Leave unassigned']],
                'leads.duplicate_window_days' => ['Duplicate check window (days, 0 = all time)', 'number'],
                'leads.overdue_followup_hours' => ['Alert managers when follow-ups are overdue by (hours, 0 = off)', 'number'],
            ]],
            'payroll' => ['Payroll', [
                'payroll.include_reimbursements' => ['Pay approved “via payroll” reimbursements in salary', 'select', ['1' => 'Yes', '0' => 'No']],
            ]],
            'email' => ['Email (SMTP)', [
                'mail.host' => ['SMTP host', 'text', 'Hostinger: smtp.hostinger.com'], 'mail.port' => ['SMTP port', 'number', '465 (SSL) or 587 (TLS)'],
                'mail.encryption' => ['Encryption', 'select', ['ssl' => 'SSL', 'tls' => 'STARTTLS', '' => 'None']], 'mail.username' => ['SMTP username', 'text'],
                'mail.password' => ['SMTP password', 'password', 'Stored encrypted. Leave blank to keep the current password.'],
                'mail.from_address' => ['From address', 'email'], 'mail.from_name' => ['From name', 'text'],
            ]],
            'retention' => ['Data retention', [
                'retention.customer_years' => ['Flag inactive customer records for review after (years, blank = never)', 'number', 'Records are flagged for review, never deleted automatically.'],
                'retention.audit_log_days' => ['Purge audit logs older than (days, blank = keep)', 'number'], 'retention.api_log_days' => ['Purge API logs older than (days)', 'number'],
            ]],
            'backup' => ['Backups', [
                'backup.auto_enabled' => ['Automatic database backups via cron', 'select', ['0' => 'Off', '1' => 'On']], 'backup.auto_frequency' => ['Frequency', 'select', ['daily' => 'Daily', 'weekly' => 'Weekly']],
                'backup.retention_count' => ['Keep last N backups', 'number'],
            ]],
        ];
    }

    public function index(): void
    {
        $tab = Request::str('tab', 'company');
        $groups = $this->groups();
        if (!isset($groups[$tab]) && $tab !== 'cron') $tab = 'company';
        $tabs = '';
        foreach ($groups as $k => [$label]) $tabs .= '<a class="tab ' . ($k === $tab ? 'active' : '') . '" href="' . e(url('/settings?tab=' . $k)) . '">' . e($label) . '</a>';
        $tabs .= '<a class="tab ' . ($tab === 'cron' ? 'active' : '') . '" href="' . e(url('/settings?tab=cron')) . '">Cron & system</a>';
        if ($tab === 'cron') {
            $runs = DB::all('SELECT * FROM cron_runs ORDER BY id DESC LIMIT 15');
            $token = (string) \App\Core\Env::get('CRON_TOKEN', '');
            $body = '<div class="card-body space-y-4 text-sm"><p>Hostinger hPanel → <strong>Advanced → Cron Jobs</strong>. Add a job every 5 minutes running:</p>'
                . '<pre class="overflow-x-auto rounded-lg bg-ink-950 p-3 text-xs text-ink-100">/usr/bin/php ' . e(BASE_PATH) . '/cron/run.php</pre>'
                . '<p>If PHP CLI cron is unavailable, use a URL cron (wget) instead — keep this URL private:</p><pre class="overflow-x-auto rounded-lg bg-ink-950 p-3 text-xs text-ink-100">' . e(Config::get('app.url') . '/cron/run?token=' . ($token !== '' ? $token : 'SET_CRON_TOKEN_IN_ENV')) . '</pre>'
                . '<p class="text-ink-500">Jobs: email queue, follow-up & task reminders, overdue alerts, document expiry, leave accrual, scheduled announcements, log purge, automatic backups.</p></div>'
                . data_table($runs, ['j' => ['Job', fn($r) => e($r['job'])], 's' => ['Started', fn($r) => e(fmt_datetime($r['started_at']))], 'st' => ['Status', fn($r) => badge($r['status'] === 'ok' ? 'success' : ($r['status'] === 'failed' ? 'failed' : 'pending'), $r['status'])], 'o' => ['Output', fn($r) => e(str_limit($r['output'], 120))]], null, 'cron', empty_state('Cron has not run yet', 'Configure the cron job above.', 'timer'))
                . $this->migrationsPanel()
                . '<div class="border-t border-ink-100 p-4 text-xs text-ink-500 dark:border-ink-800">PHP ' . PHP_VERSION . ' · App ' . APP_VERSION . ' · MySQL ' . e(DB::value('SELECT VERSION()')) . ' · Upload limit ' . e(ini_get('upload_max_filesize')) . ' · zip ' . (class_exists(\ZipArchive::class) ? 'available' : 'missing (Excel uses CSV fallback)') . '</div>';
            $this->list('Settings', $body, ['tabs' => $tabs, 'crumbs' => ['Settings' => null]]);
        }
        [$label, $fields] = $groups[$tab];
        $edit = can('settings.edit');
        $h = '<form method="post" action="' . e(url('/settings/' . $tab)) . '" data-ajax class="card-body"><div class="form-grid">' . csrf_field();
        foreach ($fields as $key => $def) {
            [$lbl, $type] = $def;
            $val = Settings::get($key, $key === 'mail.password' ? '' : null);
            $f = ['label' => $lbl, 'type' => $type === 'number' ? 'int' : ($type === 'password' ? 'text' : $type), 'options' => $type === 'select' ? $def[2] : [], 'help' => $type !== 'select' ? ($def[2] ?? '') : '', 'col' => $type === 'textarea' ? 'full' : 'half', 'attrs' => $edit ? [] : ['disabled' => 'disabled']];
            if ($type === 'password') { $f['attrs']['autocomplete'] = 'new-password'; $f['placeholder'] = Settings::get('mail.password_enc') ? '•••••••• (stored)' : ''; $val = ''; }
            $h .= form_field(str_replace('.', '__', $key), $f, $val);
        }
        $h .= '</div>' . ($edit ? '<div class="mt-6 flex justify-end gap-2 border-t border-ink-100 pt-4 dark:border-ink-800">' . ($tab === 'email' ? '<button class="btn-secondary" type="submit" formaction="' . e(url('/settings-test-email')) . '">Send test email</button>' : '') . '<button class="btn-primary" type="submit">Save</button></div>' : '') . '</form>';
        $quick = '<div class="mb-5 grid grid-cols-2 gap-3 md:grid-cols-4">' . implode('', array_map(fn($x) => can($x[3]) ? '<a href="' . e(url($x[1])) . '" class="card flex items-center gap-3 p-3 text-sm font-medium hover:border-brand-300">' . icon($x[2], 'h-5 w-5 text-brand-600') . e($x[0]) . '</a>' : '', [
            ['Workflow stages', '/workflow', 'git-branch', 'products.manage'], ['Loan products', '/loan-products', 'package', 'products.view'], ['Lead sources', '/lead-sources', 'radio-tower', 'products.view'], ['Document types', '/document-types', 'file-badge', 'settings.view'],
            ['Message templates', '/communication-templates', 'message-square-text', 'settings.edit'], ['Letter templates', '/letter-templates', 'file-signature', 'recruitment.letters'], ['Commission rules', '/commission-rules', 'percent', 'commissions.configure'], ['RTO checklists', '/settings/rto-checklists', 'list-checks', 'settings.edit'],
        ])) . '</div>';
        $this->list('Settings', $h, ['tabs' => $tabs, 'before' => $quick, 'crumbs' => ['Settings' => null]]);
    }

    public function save(string $slug): void
    {
        $this->persist($slug);
        Response::success('Settings saved.', '/settings?tab=' . $slug);
    }

    /** Validates and stores one settings group (no response). */
    private function persist(string $slug): void
    {
        $groups = $this->groups();
        if (!isset($groups[$slug])) throw new HttpException(404);
        $errors = [];
        $changes = [];
        foreach ($groups[$slug][1] as $key => $def) {
            $in = Request::str(str_replace('.', '__', $key));
            $type = $def[1];
            if ($type === 'password') {
                if ($in !== '') { Settings::set('mail.password_enc', Crypto::encrypt($in), 'email'); $changes[$key] = '[changed]'; }
                continue;
            }
            if ($type === 'select' && !array_key_exists($in, $def[2])) { $errors[str_replace('.', '__', $key)] = 'Invalid value.'; continue; }
            if ($type === 'number' && $in !== '' && !ctype_digit($in)) { $errors[str_replace('.', '__', $key)] = 'Enter a whole number.'; continue; }
            if ($type === 'email' && $in !== '' && !filter_var($in, FILTER_VALIDATE_EMAIL)) { $errors[str_replace('.', '__', $key)] = 'Enter a valid email.'; continue; }
            if (str_starts_with($key, 'numbering.') && !preg_match('/\{SEQ(:\d+)?\}/', $in)) { $errors[str_replace('.', '__', $key)] = 'The format must contain {SEQ} or {SEQ:n}.'; continue; }
            if ($key === 'security.password_min_length' && (int) $in < 8) { $errors[str_replace('.', '__', $key)] = 'Must be at least 8.'; continue; }
            if (mb_strlen($in) > 1000) { $errors[str_replace('.', '__', $key)] = 'Too long.'; continue; }
            if ((string) Settings::get($key, '') !== $in) $changes[$key] = $in;
            Settings::set($key, $in, $slug);
        }
        if ($errors) throw new ValidationException($errors);
        Audit::log('settings_update', 'settings', null, null, $changes);
    }

    private function migrationsPanel(): string
    {
        $pending = array_map('basename', \App\Services\Migrator::pending());
        $h = '<div class="border-t border-ink-100 p-4 text-sm dark:border-ink-800"><div class="mb-2 font-semibold">Database migrations</div>';
        if (!$pending) return $h . '<p class="text-ink-500">Database schema is up to date.</p></div>';
        $h .= '<p class="mb-2 text-amber-700">Pending after an update: ' . e(implode(', ', $pending)) . '</p>';
        if (Auth::isSuper()) $h .= post_button('Back up & run pending migrations', '/settings-migrate', 'btn-primary btn-sm', 'database', ['confirm' => 'A database backup is created first, then the pending migrations run. Continue?']);
        return $h . '</div>';
    }

    public function migrate(): void
    {
        if (!Auth::isSuper()) throw new HttpException(403);
        $pending = \App\Services\Migrator::pending();
        if (!$pending) Response::success('Nothing to migrate.', '/settings?tab=cron');
        \App\Services\BackupService::database();
        $done = \App\Services\Migrator::run();
        require_once BASE_PATH . '/database/seeders/DefaultSeeder.php';
        \DefaultSeeder::rbac();
        \App\Core\Cache::clear();
        Audit::log('migrate', 'system', null, null, ['migrations' => $done]);
        Response::success('Applied: ' . implode(', ', $done) . '. A backup was taken first.', '/settings?tab=cron');
    }

    public function testEmail(): void
    {
        $this->persist('email');
        try {
            Mailer::sendNow((string) Auth::user()['email'], 'Test email from ' . app_name(), '<p>SMTP is configured correctly.</p>');
        } catch (\Throwable $e) {
            throw ValidationException::one('mail__host', 'Test failed: ' . mb_substr($e->getMessage(), 0, 200));
        }
        Response::success('Test email sent to ' . Auth::user()['email'] . '.', '/settings?tab=email');
    }

    public function organization(): void
    {
        $cards = [['Branches', '/branches', 'building', 'SELECT COUNT(*) FROM branches WHERE deleted_at IS NULL'], ['Departments', '/departments', 'layers', 'SELECT COUNT(*) FROM departments WHERE deleted_at IS NULL'],
            ['Designations', '/designations', 'badge', 'SELECT COUNT(*) FROM designations WHERE deleted_at IS NULL'], ['Holidays', '/holidays', 'calendar-heart', 'SELECT COUNT(*) FROM holidays WHERE date >= CURDATE()'],
            ['Shifts', '/shifts', 'clock', 'SELECT COUNT(*) FROM shifts WHERE is_active = 1'], ['Attendance policies', '/attendance-policies', 'shield-check', 'SELECT COUNT(*) FROM attendance_policies'],
            ['Leave types', '/leave-types', 'plane', 'SELECT COUNT(*) FROM leave_types WHERE is_active = 1'], ['Onboarding checklist', '/onboarding-items', 'list-checks', 'SELECT COUNT(*) FROM onboarding_items WHERE is_active = 1'],
            ['Org chart', '/employees/org-chart', 'network', 'SELECT COUNT(*) FROM employees WHERE deleted_at IS NULL'], ['Company policies', '/company-policies', 'book-open', 'SELECT COUNT(*) FROM company_policies WHERE deleted_at IS NULL']];
        $h = '<div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">';
        foreach ($cards as [$l, $u, $i, $sql]) $h .= '<a href="' . e(url($u)) . '" class="kpi block"><div class="kpi-icon bg-brand-50 text-brand-600 dark:bg-brand-500/10">' . icon($i, 'h-[1.1rem] w-[1.1rem]') . '</div><div class="kpi-label">' . e($l) . '</div><div class="kpi-value">' . (int) DB::value($sql) . '</div></a>';
        $h .= '</div>';
        View::show('generic/list', ['title' => 'Organization', 'subtitle' => setting('company.name', 'Carzenx Pvt. Ltd.'), 'body' => '', 'before' => $h, 'actions' => can('settings.view') ? btn_link('Company profile', '/settings?tab=company', 'building-2') : '', 'crumbs' => ['Organization' => null]]);
    }

    public function workflow(): void
    {
        $stages = DB::all('SELECT ws.*, (SELECT COUNT(*) FROM leads WHERE stage_id = ws.id) + (SELECT COUNT(*) FROM loan_applications WHERE stage_id = ws.id) AS in_use FROM workflow_stages ws ORDER BY ws.entity DESC, ws.sort_order');
        $trans = [];
        foreach (DB::all('SELECT * FROM workflow_transitions') as $t) $trans[$t['from_stage_id']][$t['to_stage_id']] = true;
        View::show('settings/workflow', ['title' => 'Workflow stages', 'stages' => $stages, 'trans' => $trans, 'crumbs' => ['Settings' => '/settings', 'Workflow' => null]]);
    }

    public function saveStage(int $id): void
    {
        $s = DB::find('workflow_stages', $id) ?? throw new HttpException(404);
        $d = Validator::validate(Request::all(), ['name' => 'required|len:80', 'sort_order' => 'required|int', 'color' => 'required|in:slate,gray,blue,indigo,violet,amber,orange,red,green,emerald,teal,cyan,sky,lime', 'requires_remarks' => 'bool', 'is_active' => 'bool']);
        if (!$d['is_active'] && ($s['is_initial'] || in_array($s['code'], ['converted', 'sanctioned', 'disbursed', 'rejected', 'cancelled', 'closed', 'commission_pending', 'commission_received', 'submitted_to_bank', 'under_bank_review', 'additional_docs_required', 'assigned', 'contacted'], true))) throw ValidationException::one('is_active', 'This stage is used by built-in automation and cannot be deactivated (rename it instead).');
        DB::update('workflow_stages', $d, 'id = ?', [$id]);
        Audit::log('update', 'workflow_stages', $id, $s, $d);
        Response::success('Stage saved.', '/workflow');
    }

    public function addStage(): void
    {
        $d = Validator::validate(Request::all(), ['entity' => 'required|in:lead,application', 'name' => 'required|len:80', 'sort_order' => 'required|int', 'color' => 'required|in:slate,gray,blue,indigo,violet,amber,orange,red,green,emerald,teal,cyan,sky,lime', 'requires_remarks' => 'bool']);
        $d['code'] = substr(preg_replace('/[^a-z0-9]+/', '_', strtolower($d['name'])), 0, 30) . '_' . substr(bin2hex(random_bytes(3)), 0, 5);
        $id = DB::insert('workflow_stages', $d + ['outcome' => 'open']);
        Audit::log('create', 'workflow_stages', $id, null, $d);
        Response::success('Stage added. Configure its allowed transitions below.', '/workflow');
    }

    public function saveTransitions(): void
    {
        $t = Request::arr('t');
        DB::transaction(function () use ($t) {
            DB::query('DELETE FROM workflow_transitions');
            $entity = DB::pairs('SELECT id, entity FROM workflow_stages');
            foreach ($t as $from => $tos) {
                if (!is_array($tos)) continue;
                foreach ($tos as $to) {
                    if (!isset($entity[(int) $from], $entity[(int) $to]) || $entity[(int) $from] !== $entity[(int) $to] || (int) $from === (int) $to) continue;
                    DB::query('INSERT IGNORE INTO workflow_transitions (from_stage_id, to_stage_id) VALUES (?, ?)', [(int) $from, (int) $to]);
                }
            }
        });
        Audit::log('update', 'workflow_transitions');
        Response::success('Transitions saved.', '/workflow');
    }

    public function productDocuments(int $id): void
    {
        $p = DB::one('SELECT * FROM loan_products WHERE id = ? AND deleted_at IS NULL', [$id]) ?? throw new HttpException(404);
        $cur = [];
        foreach (DB::all('SELECT * FROM loan_product_documents WHERE loan_product_id = ?', [$id]) as $r) $cur[$r['document_type_id']] = (int) $r['is_mandatory'];
        $h = '<form method="post" action="' . e(url('/loan-products/' . $id . '/documents')) . '" data-ajax>' . csrf_field() . '<table class="table"><thead><tr><th>Document</th><th class="text-center">Required</th><th class="text-center">Mandatory</th></tr></thead><tbody>';
        foreach (DB::all("SELECT * FROM document_types WHERE is_active = 1 AND applies_to IN ('customer','any') ORDER BY sort_order") as $t) {
            $h .= '<tr><td>' . e($t['name']) . '</td><td class="text-center"><input type="checkbox" class="checkbox" name="req[]" value="' . (int) $t['id'] . '"' . checked(isset($cur[$t['id']])) . ' aria-label="Required"></td><td class="text-center"><input type="checkbox" class="checkbox" name="mand[]" value="' . (int) $t['id'] . '"' . checked(($cur[$t['id']] ?? 0) === 1) . ' aria-label="Mandatory"></td></tr>';
        }
        $h .= '</tbody></table><div class="flex justify-end border-t border-ink-100 p-4 dark:border-ink-800"><button class="btn-primary" type="submit">Save</button></div></form>';
        $this->list('Required documents · ' . $p['name'], $h, ['crumbs' => ['Loan products' => '/loan-products', $p['name'] => '/loan-products/' . $id, 'Documents' => null]]);
    }

    public function saveProductDocuments(int $id): void
    {
        DB::find('loan_products', $id) ?? throw new HttpException(404);
        $req = array_map('intval', Request::arr('req'));
        $mand = array_map('intval', Request::arr('mand'));
        DB::transaction(function () use ($id, $req, $mand) {
            DB::query('DELETE FROM loan_product_documents WHERE loan_product_id = ?', [$id]);
            foreach (array_unique(array_merge($req, $mand)) as $t) DB::query('INSERT IGNORE INTO loan_product_documents (loan_product_id, document_type_id, is_mandatory) VALUES (?, ?, ?)', [$id, $t, in_array($t, $mand, true) ? 1 : 0]);
        });
        Audit::log('update', 'loan_product_documents', $id, null, ['required' => $req, 'mandatory' => $mand]);
        Response::success('Document requirements saved.', '/loan-products/' . $id);
    }
}
