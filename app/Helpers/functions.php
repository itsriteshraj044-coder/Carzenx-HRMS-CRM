<?php
declare(strict_types=1);

use App\Core\Auth;
use App\Core\Config;
use App\Core\Csrf;
use App\Core\Money;
use App\Core\Session;
use App\Core\Settings;

/** Escape for HTML output. */
function e(mixed $v): string
{
    return htmlspecialchars((string) ($v ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function base_path_prefix(): string
{
    if (PHP_SAPI === 'cli') return '';
    return detect_base_path((string) ($_SERVER['SCRIPT_NAME'] ?? '/'), (string) ($_SERVER['REQUEST_URI'] ?? '/'));
}

/**
 * URL prefix of the app. When the document root is the app folder (not public/), the root .htaccess
 * forwards requests to public/index.php, so SCRIPT_NAME contains "/public" although the visible URLs
 * do not - in that case the "/public" segment is dropped.
 */
function detect_base_path(string $scriptName, string $requestUri): string
{
    $base = rtrim(str_replace('\\', '/', dirname($scriptName)), '/');
    $uri = parse_url($requestUri, PHP_URL_PATH) ?: '/';
    if (str_ends_with($base, '/public') && $uri !== $base && !str_starts_with($uri, $base . '/')) $base = substr($base, 0, -7);
    return $base === '/' ? '' : $base;
}

function url(string $path = '/', array $query = []): string
{
    if (preg_match('#^https?://#', $path)) return $path;
    $u = base_path_prefix() . '/' . ltrim($path, '/');
    return $u . ($query ? '?' . http_build_query($query) : '');
}

function asset(string $path): string
{
    $file = BASE_PATH . '/public/assets/' . ltrim($path, '/');
    $v = is_file($file) ? substr((string) filemtime($file), -6) : APP_VERSION;
    return url('assets/' . ltrim($path, '/')) . '?v=' . $v;
}

function csrf_field(): string { return Csrf::field(); }
function csrf_token(): string { return Csrf::token(); }

function old(string $key, mixed $default = ''): mixed
{
    $old = Session::getFlash('old', []);
    return $old[$key] ?? $default;
}

function field_error(string $key): string
{
    $errs = Session::getFlash('errors', []);
    return isset($errs[$key]) ? '<p class="field-error" data-error-for="' . e($key) . '">' . e($errs[$key]) . '</p>' : '<p class="field-error hidden" data-error-for="' . e($key) . '"></p>';
}

function can(string $perm): bool { return Auth::can($perm); }
function auth(): ?array { return Auth::user(); }
function setting(string $key, mixed $default = null): mixed { return Settings::get($key, $default); }

function money(mixed $v, bool $symbol = true): string { return Money::format($v, $symbol); }
function money_short(mixed $v): string { return Money::short($v); }

function fmt_date(?string $d, ?string $fmt = null): string
{
    if (!$d || str_starts_with($d, '0000')) return '—';
    $ts = strtotime($d);
    return $ts ? date($fmt ?? (string) Settings::get('company.date_format', 'd M Y'), $ts) : '—';
}

function fmt_datetime(?string $d): string
{
    if (!$d) return '—';
    $ts = strtotime($d);
    return $ts ? date(Settings::get('company.date_format', 'd M Y') . ', h:i A', $ts) : '—';
}

function fmt_time(?string $d): string
{
    if (!$d) return '—';
    $ts = strtotime($d);
    return $ts ? date('h:i A', $ts) : '—';
}

function time_ago(?string $d): string
{
    if (!$d) return '';
    $diff = time() - strtotime($d);
    return match (true) {
        $diff < 60 => 'just now',
        $diff < 3600 => floor($diff / 60) . 'm ago',
        $diff < 86400 => floor($diff / 3600) . 'h ago',
        $diff < 604800 => floor($diff / 86400) . 'd ago',
        default => fmt_date($d),
    };
}

function minutes_to_hm(?int $m): string
{
    if (!$m) return '0h 00m';
    return intdiv($m, 60) . 'h ' . str_pad((string) ($m % 60), 2, '0', STR_PAD_LEFT) . 'm';
}

function humanize(?string $s): string
{
    return $s === null || $s === '' ? '—' : ucfirst(str_replace('_', ' ', $s));
}

function initials(?string $name): string
{
    $parts = preg_split('/\s+/', trim((string) $name)) ?: [];
    $i = mb_strtoupper(mb_substr($parts[0] ?? '?', 0, 1) . (count($parts) > 1 ? mb_substr(end($parts), 0, 1) : ''));
    return $i ?: '?';
}

function icon(string $name, string $class = 'h-4 w-4'): string
{
    return '<i data-lucide="' . e($name) . '" class="' . e($class) . '" aria-hidden="true"></i>';
}

/** Status badge with a consistent colour vocabulary across modules. */
function badge(?string $status, ?string $label = null): string
{
    $s = (string) $status;
    $tone = match (true) {
        in_array($s, ['active', 'approved', 'verified', 'present', 'paid', 'completed', 'done', 'disbursed', 'received', 'sanctioned', 'hired', 'selected', 'open', 'success', 'resolved', 'closed_won', 'converted', 'locked', 'confirmed', 'accounts_approved'], true) => 'green',
        in_array($s, ['pending', 'submitted', 'draft', 'new', 'scheduled', 'todo', 'probation', 'onboarding', 'calculated', 'processed', 'under_review', 'in_progress', 'review', 'pending_approval', 'payout_pending', 'in_payout', 'manager_approved', 'partially_received', 'documents_pending', 'shortlisted', 'interview', 'screening', 'applied', 'offered', 'half_day', 'notice', 'rescheduled', 'on_hold', 'additional_docs'], true) => 'amber',
        in_array($s, ['rejected', 'absent', 'failed', 'cancelled', 'terminated', 'suspended', 'overdue', 'reversed', 'lost', 'junk', 'missed', 'expired', 'withdrawn', 'not_interested', 'urgent', 'high', 'locked_out'], true) => 'red',
        in_array($s, ['leave', 'holiday', 'weekly_off', 'wfh', 'field', 'on_duty', 'info', 'medium'], true) => 'blue',
        default => 'gray',
    };
    return '<span class="badge badge-' . $tone . '">' . e($label ?? humanize($s)) . '</span>';
}

function priority_badge(?string $p): string
{
    $tone = match ($p) { 'urgent' => 'red', 'high' => 'orange', 'medium' => 'blue', default => 'gray' };
    return '<span class="badge badge-' . $tone . '">' . e(humanize($p)) . '</span>';
}

function selected(mixed $a, mixed $b): string { return (string) $a === (string) $b ? ' selected' : ''; }
function checked(mixed $v): string { return $v ? ' checked' : ''; }

/** Builds <option> tags from [value => label]. */
function options(array $opts, mixed $current = null, ?string $placeholder = null): string
{
    $html = $placeholder !== null ? '<option value="">' . e($placeholder) . '</option>' : '';
    foreach ($opts as $v => $l) $html .= '<option value="' . e($v) . '"' . selected($v, $current) . '>' . e($l) . '</option>';
    return $html;
}

function app_name(): string
{
    return (string) Settings::get('company.app_name', Config::get('app.name', 'Carzenx Business Suite'));
}

function whatsapp_link(?string $mobile, string $text = ''): string
{
    $m = preg_replace('/\D/', '', (string) $mobile);
    if (strlen($m) === 10) $m = '91' . $m;
    return 'https://wa.me/' . $m . ($text !== '' ? '?text=' . rawurlencode($text) : '');
}

function tel_link(?string $mobile): string
{
    $m = preg_replace('/[^\d+]/', '', (string) $mobile);
    return 'tel:' . (strlen($m) === 10 ? '+91' . $m : $m);
}

function mask_mobile(?string $m): string
{
    $m = (string) $m;
    return strlen($m) >= 10 ? substr($m, 0, 2) . '••••' . substr($m, -4) : $m;
}

function pct(float|int $part, float|int $whole, int $dec = 1): string
{
    return $whole > 0 ? number_format($part / $whole * 100, $dec) . '%' : '0%';
}

function today(): string { return date('Y-m-d'); }
function now(): string { return date('Y-m-d H:i:s'); }

function str_limit(?string $s, int $n = 60): string
{
    $s = (string) $s;
    return mb_strlen($s) > $n ? mb_substr($s, 0, $n - 1) . '…' : $s;
}

require __DIR__ . '/ui.php';
