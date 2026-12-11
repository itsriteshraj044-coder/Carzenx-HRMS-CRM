<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\DB;
use App\Core\Mailer;
use App\Core\RateLimiter;
use App\Core\Request;
use App\Core\Response;
use App\Core\Session;
use App\Core\ValidationException;
use App\Core\View;

final class AuthController
{
    public function loginForm(): void
    {
        View::show('auth/login', ['title' => 'Sign in'], 'layouts/guest');
    }

    public function login(): void
    {
        $email = Request::str('email');
        $res = Auth::attempt($email, (string) ($_POST['password'] ?? ''));
        if (!$res['ok']) {
            Session::flash('old', ['email' => $email]);
            throw ValidationException::one('email', $res['error']);
        }
        if ($res['otp']) {
            $this->sendOtp($res['user']);
            Session::set('otp_uid', (int) $res['user']['id']);
            Session::set('otp_at', time());
            Response::redirect('/login/otp');
        }
        Auth::login($res['user']);
        $this->redirectHome();
    }

    private function redirectHome(): never
    {
        $to = (string) Session::get('intended', '');
        Session::forget('intended');
        if ($to === '' || !str_starts_with($to, '/') || str_starts_with($to, '//')) $to = Auth::homeUrl();
        Response::redirect($to);
    }

    private function sendOtp(array $u): void
    {
        $code = (string) random_int(100000, 999999);
        DB::query('UPDATE login_otps SET used_at = NOW() WHERE user_id = ? AND used_at IS NULL', [$u['id']]);
        DB::insert('login_otps', ['user_id' => $u['id'], 'code_hash' => hash('sha256', $code . $u['id']), 'expires_at' => date('Y-m-d H:i:s', time() + 600), 'created_at' => date('Y-m-d H:i:s')]);
        Mailer::sendNow($u['email'], 'Your sign-in code', '<p>Your one-time sign-in code is:</p><p style="font-size:24px;font-weight:bold;letter-spacing:4px">' . $code . '</p><p>It expires in 10 minutes. If you did not try to sign in, change your password immediately.</p>');
        Auth::logAttempt((int) $u['id'], $u['email'], 'otp_sent', null);
    }

    public function otpForm(): void
    {
        if (!Session::get('otp_uid')) Response::redirect('/login');
        View::show('auth/otp', ['title' => 'Verify sign-in'], 'layouts/guest');
    }

    public function otpVerify(): void
    {
        $uid = (int) Session::get('otp_uid', 0);
        if (!$uid || time() - (int) Session::get('otp_at', 0) > 900) { Session::forget('otp_uid'); Response::redirect('/login'); }
        $otp = DB::one('SELECT * FROM login_otps WHERE user_id = ? AND used_at IS NULL AND expires_at > NOW() ORDER BY id DESC LIMIT 1', [$uid]);
        $code = preg_replace('/\D/', '', Request::str('code'));
        $u = DB::one("SELECT * FROM users WHERE id = ? AND status = 'active' AND deleted_at IS NULL", [$uid]);
        if (!$otp || !$u || (int) $otp['attempts'] >= 5) {
            Session::forget('otp_uid');
            throw ValidationException::one('code', 'The code has expired. Please sign in again.');
        }
        if (!hash_equals($otp['code_hash'], hash('sha256', $code . $uid))) {
            DB::query('UPDATE login_otps SET attempts = attempts + 1 WHERE id = ?', [$otp['id']]);
            Auth::logAttempt($uid, $u['email'], 'otp_failed', null);
            throw ValidationException::one('code', 'Incorrect code.');
        }
        DB::query('UPDATE login_otps SET used_at = NOW() WHERE id = ?', [$otp['id']]);
        Auth::login($u);
        $this->redirectHome();
    }

    public function logout(): void
    {
        Auth::logout();
        Session::start();
        Session::flash('success', 'You have been signed out.');
        Response::redirect('/login');
    }

    public function forgotForm(): void
    {
        View::show('auth/forgot', ['title' => 'Reset password'], 'layouts/guest');
    }

    public function forgot(): void
    {
        $email = mb_strtolower(Request::str('email'));
        $msg = 'If an active account exists for that email, a reset link has been sent.';
        if (!RateLimiter::hit('forgot:' . Request::ip(), 5, 900)) throw ValidationException::one('email', 'Too many requests. Please try again later.');
        $u = filter_var($email, FILTER_VALIDATE_EMAIL) ? DB::one("SELECT id, email, name FROM users WHERE email = ? AND status = 'active' AND deleted_at IS NULL", [$email]) : null;
        if ($u) {
            if (!Mailer::configured()) {
                Session::flash('info', 'Email is not configured on this server. Ask your administrator to reset your password.');
                Response::redirect('/forgot-password');
            }
            $token = bin2hex(random_bytes(32));
            DB::query('UPDATE password_resets SET used_at = NOW() WHERE user_id = ? AND used_at IS NULL', [$u['id']]);
            DB::insert('password_resets', ['user_id' => $u['id'], 'token_hash' => hash('sha256', $token), 'expires_at' => date('Y-m-d H:i:s', time() + 3600), 'created_at' => date('Y-m-d H:i:s')]);
            $link = rtrim((string) \App\Core\Config::get('app.url'), '/') . '/reset-password/' . $token;
            try {
                Mailer::sendNow($u['email'], 'Reset your password', '<p>Hello ' . e($u['name']) . ',</p><p>Use the link below to set a new password. It expires in 60 minutes and can be used once.</p><p><a href="' . e($link) . '">Reset password</a></p><p>If you did not request this, you can ignore this email.</p>');
            } catch (\Throwable $e) {
                \App\Core\ErrorHandler::log($e);
            }
        }
        Session::flash('success', $msg);
        Response::redirect('/login');
    }

    public function resetForm(string $token): void
    {
        $row = DB::one('SELECT id FROM password_resets WHERE token_hash = ? AND used_at IS NULL AND expires_at > NOW()', [hash('sha256', $token)]);
        if (!$row) { Session::flash('error', 'This reset link is invalid or has expired.'); Response::redirect('/forgot-password'); }
        View::show('auth/reset', ['title' => 'Set new password', 'token' => $token], 'layouts/guest');
    }

    public function reset(string $token): void
    {
        $row = DB::one('SELECT * FROM password_resets WHERE token_hash = ? AND used_at IS NULL AND expires_at > NOW()', [hash('sha256', $token)]);
        if (!$row) throw ValidationException::one('password', 'This reset link is invalid or has expired.');
        $pw = (string) ($_POST['password'] ?? '');
        if ($err = Auth::validatePasswordStrength($pw)) throw ValidationException::one('password', $err);
        if ($pw !== (string) ($_POST['password_confirmation'] ?? '')) throw ValidationException::one('password_confirmation', 'Passwords do not match.');
        DB::transaction(function () use ($row, $pw) {
            DB::update('users', ['password_hash' => password_hash($pw, PASSWORD_DEFAULT), 'must_change_password' => 0, 'failed_attempts' => 0, 'locked_until' => null, 'password_changed_at' => date('Y-m-d H:i:s')], 'id = ?', [$row['user_id']]);
            DB::query('UPDATE password_resets SET used_at = NOW() WHERE id = ?', [$row['id']]);
            DB::query('UPDATE user_sessions SET revoked_at = NOW() WHERE user_id = ? AND revoked_at IS NULL', [$row['user_id']]);
        });
        \App\Core\Audit::log('password_reset', 'users', (int) $row['user_id']);
        Session::flash('success', 'Password updated. Please sign in.');
        Response::redirect('/login');
    }
}
