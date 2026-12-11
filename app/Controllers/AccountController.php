<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Audit;
use App\Core\Auth;
use App\Core\DB;
use App\Core\Notifier;
use App\Core\Request;
use App\Core\Response;
use App\Core\Session;
use App\Core\ValidationException;
use App\Core\View;

final class AccountController
{
    public function index(): void
    {
        $uid = Auth::id();
        View::show('account/index', [
            'title' => 'Account & security',
            'sessions' => DB::all('SELECT * FROM user_sessions WHERE user_id = ? AND revoked_at IS NULL ORDER BY last_activity DESC LIMIT 20', [$uid]),
            'logins' => DB::all('SELECT * FROM login_logs WHERE user_id = ? ORDER BY id DESC LIMIT 15', [$uid]),
            'currentSid' => Session::get('sid'),
        ]);
    }

    public function passwordForm(): void
    {
        View::show('account/password', ['title' => 'Change password', 'forced' => (bool) Auth::user()['must_change_password']]);
    }

    public function password(): void
    {
        $u = DB::one('SELECT * FROM users WHERE id = ?', [Auth::id()]);
        if (!password_verify((string) ($_POST['current_password'] ?? ''), $u['password_hash'])) throw ValidationException::one('current_password', 'Current password is incorrect.');
        $pw = (string) ($_POST['password'] ?? '');
        if ($err = Auth::validatePasswordStrength($pw)) throw ValidationException::one('password', $err);
        if ($pw !== (string) ($_POST['password_confirmation'] ?? '')) throw ValidationException::one('password_confirmation', 'Passwords do not match.');
        if (password_verify($pw, $u['password_hash'])) throw ValidationException::one('password', 'Choose a password different from the current one.');
        DB::update('users', ['password_hash' => password_hash($pw, PASSWORD_DEFAULT), 'must_change_password' => 0, 'password_changed_at' => date('Y-m-d H:i:s')], 'id = ?', [$u['id']]);
        DB::query('UPDATE user_sessions SET revoked_at = NOW() WHERE user_id = ? AND id <> ? AND revoked_at IS NULL', [$u['id'], Session::get('sid')]);
        Audit::log('password_change', 'users', (int) $u['id']);
        Response::success('Password updated. Other sessions were signed out.', Auth::homeUrl());
    }

    public function otp(): void
    {
        $on = Request::int('enabled') === 1 ? 1 : 0;
        if ($on && !\App\Core\Mailer::configured()) throw ValidationException::one('enabled', 'Email (SMTP) must be configured by an administrator before enabling email OTP.');
        DB::update('users', ['email_otp_enabled' => $on], 'id = ?', [Auth::id()]);
        Audit::log($on ? 'otp_enabled' : 'otp_disabled', 'users', Auth::id());
        Response::success($on ? 'Email OTP enabled for sign-in.' : 'Email OTP disabled.', '/account');
    }

    public function revokeSessions(): void
    {
        DB::query('UPDATE user_sessions SET revoked_at = NOW() WHERE user_id = ? AND id <> ? AND revoked_at IS NULL', [Auth::id(), Session::get('sid')]);
        Audit::log('sessions_revoked', 'users', Auth::id());
        Response::success('All other sessions were signed out.', '/account');
    }

    public function theme(): void
    {
        $t = Request::str('theme');
        if (in_array($t, ['light', 'dark', 'system'], true)) DB::update('users', ['theme' => $t], 'id = ?', [Auth::id()]);
        Response::json(['ok' => true]);
    }

    public function branchFilter(): void
    {
        $b = Request::int('branch_id');
        $allowed = array_keys(\App\Core\Scope::allowedBranches());
        Session::set('branch_filter', in_array($b, $allowed, true) ? $b : 0);
        Response::back('/dashboard');
    }

    public function notificationsForm(): void
    {
        $prefs = [];
        foreach (DB::all('SELECT * FROM notification_preferences WHERE user_id = ?', [Auth::id()]) as $p) $prefs[$p['type']] = $p;
        View::show('account/notifications', ['title' => 'Notification preferences', 'prefs' => $prefs, 'mailOn' => \App\Core\Mailer::configured()]);
    }

    public function notifications(): void
    {
        $inApp = Request::arr('in_app');
        $email = Request::arr('email');
        foreach (array_keys(Notifier::TYPES) as $t) {
            DB::query('INSERT INTO notification_preferences (user_id, type, in_app, email) VALUES (?, ?, ?, ?) ON DUPLICATE KEY UPDATE in_app = VALUES(in_app), email = VALUES(email)',
                [Auth::id(), $t, isset($inApp[$t]) ? 1 : 0, isset($email[$t]) ? 1 : 0]);
        }
        Response::success('Preferences saved.', '/account/notifications');
    }
}
