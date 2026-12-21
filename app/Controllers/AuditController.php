<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\DB;
use App\Core\Request;
use App\Services\Exporter;

/** Read-only audit trail and login history. There are deliberately no edit/delete routes. */
final class AuditController extends Controller
{
    public function index(): void
    {
        // Non-Super Admins never see Super Admin activity, or entries about Super Admin accounts.
        $w = '1=1' . Auth::hideSuperSql('a.user_id') . (Auth::isSuper() ? '' : " AND NOT (a.module = 'users' AND a.record_id IN (" . Auth::SUPER_IDS_SQL . '))');
        $p = [];
        foreach (['module', 'action'] as $c) if (Request::str($c) !== '') { $w .= " AND a.{$c} = ?"; $p[] = Request::str($c); }
        if (Request::int('user_id')) { $w .= ' AND a.user_id = ?'; $p[] = Request::int('user_id'); }
        if (Request::int('record_id')) { $w .= ' AND a.record_id = ?'; $p[] = Request::int('record_id'); }
        if (($f = Request::str('date_from')) !== '' && strtotime($f)) { $w .= ' AND a.created_at >= ?'; $p[] = $f; }
        if (($t = Request::str('date_to')) !== '' && strtotime($t)) { $w .= ' AND a.created_at < ?'; $p[] = date('Y-m-d', strtotime($t . ' +1 day')); }
        if (Request::str('format') !== '') {
            $rows = [];
            foreach (DB::query("SELECT a.*, u.name FROM audit_logs a LEFT JOIN users u ON u.id = a.user_id WHERE {$w} ORDER BY a.id DESC LIMIT 20000", $p) as $r) $rows[] = [$r['created_at'], $r['name'], $r['role'], $r['module'], $r['action'], $r['record_id'], $r['old_values'], $r['new_values'], $r['note'], $r['ip']];
            \App\Core\Audit::log('export', 'audit', null, null, ['rows' => count($rows)]);
            Exporter::send(Request::str('format'), 'Audit log', ['When', 'User', 'Role', 'Module', 'Action', 'Record', 'Old', 'New', 'Note', 'IP'], $rows);
        }
        [$rows, $total, $page, $per] = $this->paginate('SELECT a.*, u.name AS user_name', "FROM audit_logs a LEFT JOIN users u ON u.id = a.user_id WHERE {$w}", $p, 'a.id DESC', 50);
        $body = data_table($rows, [
            'w' => ['When', fn($r) => e(fmt_datetime($r['created_at']))], 'u' => ['User', fn($r) => e($r['user_name'] ?? 'System') . '<div class="text-xs text-ink-500">' . e($r['role'] ?? '') . '</div>'],
            'm' => ['Module / record', fn($r) => e($r['module']) . ($r['record_id'] ? ' #' . (int) $r['record_id'] : '')], 'a' => ['Action', fn($r) => badge(in_array($r['action'], ['delete', 'view_sensitive', 'document_view', 'document_download', 'bank_statement'], true) ? 'pending' : 'info', humanize($r['action']))],
            'c' => ['Changes', fn($r) => '<div class="max-w-md break-words text-xs">' . e(str_limit(trim(($r['new_values'] ? 'New: ' . $r['new_values'] : '') . ($r['note'] ? ' · ' . $r['note'] : '')), 220)) . '</div>'], 'i' => ['IP', fn($r) => e($r['ip'])],
        ], null, 'audit', empty_state('No audit entries', '', 'scroll-text')) . ($rows ? pagination($total, $page, $per) : '');
        $filters = $this->select('module', DB::pairs('SELECT DISTINCT module, module FROM audit_logs ORDER BY module'), 'All modules') . $this->select('action', DB::pairs('SELECT DISTINCT action, action FROM audit_logs ORDER BY action'), 'All actions')
            . $this->select('user_id', DB::pairs('SELECT id, name FROM users WHERE 1=1' . Auth::hideSuperSql('id') . ' ORDER BY name'), 'All users') . '<input class="input sm:w-32" name="record_id" placeholder="Record #" value="' . e(Request::str('record_id')) . '" aria-label="Record id">' . $this->dateRange('date', 'Date');
        $this->list('Audit log', $body, ['filters' => $filters, 'actions' => btn_link('Login history', '/audit/logins', 'history') . export_menu('/audit'), 'subtitle' => 'Immutable record of sensitive actions. Passwords, secrets and full identity numbers are never stored.', 'crumbs' => ['Audit' => null]]);
    }

    public function logins(): void
    {
        $w = '1=1' . Auth::hideSuperSql('l.user_id') . (Auth::isSuper() ? '' : ' AND l.email NOT IN (SELECT email FROM users WHERE id IN (' . Auth::SUPER_IDS_SQL . '))');
        $p = [];
        if (Request::str('status') !== '') { $w .= ' AND l.status = ?'; $p[] = Request::str('status'); }
        if (($q = Request::str('q')) !== '') { $w .= ' AND (l.email LIKE ? OR l.ip LIKE ?)'; array_push($p, $this->like($q), $this->like($q)); }
        [$rows, $total, $page, $per] = $this->paginate('SELECT l.*, u.name', "FROM login_logs l LEFT JOIN users u ON u.id = l.user_id WHERE {$w}", $p, 'l.id DESC', 50);
        $failed24 = (int) DB::value("SELECT COUNT(*) FROM login_logs WHERE status IN ('failed','locked','otp_failed') AND created_at > NOW() - INTERVAL 1 DAY");
        $body = data_table($rows, ['w' => ['When', fn($r) => e(fmt_datetime($r['created_at']))], 'u' => ['Account', fn($r) => e($r['name'] ?? '') . '<div class="text-xs text-ink-500">' . e($r['email']) . '</div>'],
            's' => ['Result', fn($r) => badge($r['status'] === 'success' ? 'success' : (in_array($r['status'], ['logout', 'otp_sent'], true) ? 'info' : 'failed'), humanize($r['status'])) . ($r['reason'] ? ' <span class="text-xs text-ink-500">' . e(humanize($r['reason'])) . '</span>' : '')],
            'i' => ['IP', fn($r) => e($r['ip'])], 'a' => ['Device', fn($r) => '<span class="block max-w-xs truncate text-xs">' . e($r['user_agent']) . '</span>']], null, 'logins') . ($rows ? pagination($total, $page, $per) : '');
        $this->list('Login history', $body, ['before' => '<div class="mb-5 grid grid-cols-2 gap-3 lg:grid-cols-4">' . kpi_card('Failed attempts (24h)', (string) $failed24, 'shield-alert', $failed24 > 20 ? 'red' : 'amber') . '</div>',
            'filters' => $this->search('Email or IP') . $this->select('status', ['success' => 'Success', 'failed' => 'Failed', 'locked' => 'Locked / rate-limited', 'logout' => 'Logout', 'otp_sent' => 'OTP sent', 'otp_failed' => 'OTP failed'], 'Any result'), 'crumbs' => ['Audit' => '/audit', 'Logins' => null]]);
    }
}
