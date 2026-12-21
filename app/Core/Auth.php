<?php
declare(strict_types=1);

namespace App\Core;

/**
 * Authentication + authorization context for the current request.
 * Permissions are always evaluated server-side; views only hide what the backend already blocks.
 */
final class Auth
{
    private static ?array $user = null;
    private static bool $loaded = false;

    private const SCOPE_RANK = ['own' => 1, 'team' => 2, 'branch' => 3, 'company' => 4];

    public static function check(): bool
    {
        return self::user() !== null;
    }

    public static function id(): ?int
    {
        return self::user()['id'] ?? null;
    }

    public static function user(): ?array
    {
        if (self::$loaded) return self::$user;
        self::$loaded = true;
        $uid = (int) Session::get('uid', 0);
        if ($uid <= 0) return null;
        self::$user = self::loadUser($uid);
        return self::$user;
    }

    /** Used by tests/cron to act as a given user without a session. */
    public static function actAs(?int $userId): void
    {
        self::$loaded = true;
        self::$user = $userId ? self::loadUser($userId) : null;
    }

    public static function loadUser(int $uid): ?array
    {
        $u = DB::one('SELECT u.*, e.id AS emp_id, e.first_name, e.last_name, e.department_id, e.designation_id, e.photo_file_id
            FROM users u LEFT JOIN employees e ON e.user_id = u.id AND e.deleted_at IS NULL
            WHERE u.id = ? AND u.deleted_at IS NULL', [$uid]);
        if (!$u || $u['status'] !== 'active') return null;
        $roles = DB::all('SELECT r.id, r.slug, r.name, r.data_scope, r.portal FROM user_roles ur JOIN roles r ON r.id = ur.role_id WHERE ur.user_id = ?', [$uid]);
        $u['roles'] = $roles;
        $u['role_slugs'] = array_column($roles, 'slug');
        $u['is_super'] = in_array('super_admin', $u['role_slugs'], true);
        $scope = 'own';
        foreach ($roles as $r) if (self::SCOPE_RANK[$r['data_scope']] > self::SCOPE_RANK[$scope]) $scope = $r['data_scope'];
        $u['data_scope'] = $u['is_super'] ? 'company' : $scope;
        $portals = array_unique(array_column($roles, 'portal'));
        $u['portal'] = in_array('staff', $portals, true) || !$portals ? 'staff' : $portals[0];
        $u['permissions'] = $u['is_super'] ? [] : array_flip(array_filter(DB::column(
            'SELECT DISTINCT p.`key` FROM role_permissions rp JOIN permissions p ON p.id = rp.permission_id
             JOIN user_roles ur ON ur.role_id = rp.role_id WHERE ur.user_id = ?', [$uid]), fn($k) => !\App\Services\PermissionCatalog::superOnly((string) $k)));
        $branches = DB::column('SELECT branch_id FROM user_branches WHERE user_id = ?', [$uid]);
        if ($u['branch_id']) $branches[] = (int) $u['branch_id'];
        $u['branch_ids'] = array_values(array_unique(array_map('intval', $branches)));
        $u['employee_id'] = $u['emp_id'] ? (int) $u['emp_id'] : null;
        unset($u['password_hash']);
        return $u;
    }

    public static function can(string $permission): bool
    {
        $u = self::user();
        if (!$u) return false;
        if ($u['is_super']) return true;
        return isset($u['permissions'][$permission]);
    }

    /**
     * Role ids the current user may hand out (or hold power over). A non-super user can grant a role only
     * when every permission of that role is one they hold themselves and its data scope is not wider than
     * theirs, so nobody can create or edit a login that is more powerful than their own.
     */
    public static function grantableRoleIds(): array
    {
        $u = self::user();
        if (!$u) return [];
        $roles = DB::all('SELECT id, slug, data_scope FROM roles');
        if ($u['is_super']) return array_map('intval', array_column($roles, 'id'));
        $perms = [];
        foreach (DB::all('SELECT rp.role_id, p.`key` FROM role_permissions rp JOIN permissions p ON p.id = rp.permission_id') as $r) $perms[(int) $r['role_id']][] = $r['key'];
        $myRank = self::SCOPE_RANK[$u['data_scope']] ?? 1;
        $out = [];
        foreach ($roles as $r) {
            if ($r['slug'] === 'super_admin' || (self::SCOPE_RANK[$r['data_scope']] ?? 4) > $myRank) continue;
            foreach ($perms[(int) $r['id']] ?? [] as $k) if (!\App\Services\PermissionCatalog::superOnly($k) && !isset($u['permissions'][$k])) continue 2;
            $out[] = (int) $r['id'];
        }
        return $out;
    }

    public static function authorize(string $permission): void
    {
        if (!self::can($permission)) throw new HttpException(403);
    }

    public static function scope(): string
    {
        return self::user()['data_scope'] ?? 'own';
    }

    public static function portal(): string
    {
        return self::user()['portal'] ?? 'staff';
    }

    public static function isSuper(): bool
    {
        return (bool) (self::user()['is_super'] ?? false);
    }

    /** SQL subquery of Super Admin user ids. */
    public const SUPER_IDS_SQL = "SELECT ur.user_id FROM user_roles ur JOIN roles r ON r.id = ur.role_id WHERE r.slug = 'super_admin'";

    /** " AND <col> NOT IN (super admin ids)" for anyone who is not a Super Admin, so their accounts stay invisible; '' for a Super Admin. */
    public static function hideSuperSql(string $col): string
    {
        return self::isSuper() ? '' : " AND ({$col} IS NULL OR {$col} NOT IN (" . self::SUPER_IDS_SQL . '))';
    }

    public static function branchIds(): array
    {
        return self::user()['branch_ids'] ?? [];
    }

    public static function employeeId(): ?int
    {
        return self::user()['employee_id'] ?? null;
    }

    public static function homeUrl(): string
    {
        return match (self::portal()) {
            'dsa' => '/partner/dsa',
            'dealer' => '/partner/dealer',
            default => '/dashboard',
        };
    }

    public static function requireLogin(): void
    {
        $u = self::user();
        if (!$u) {
            if (Request::wantsJson()) throw new HttpException(401, 'Please sign in again.');
            if (Request::method() === 'GET') Session::set('intended', Request::path() . (empty($_GET) ? '' : '?' . http_build_query($_GET)));
            Response::redirect('/login');
        }
        $now = time();
        $idle = Config::get('app.session.idle_minutes', 60) * 60;
        $abs = Config::get('app.session.absolute_hours', 12) * 3600;
        $last = (int) Session::get('last_activity', $now);
        $started = (int) Session::get('login_at', $now);
        $sid = (string) Session::get('sid', '');
        $revoked = $sid === '' || (int) DB::value('SELECT COUNT(*) FROM user_sessions WHERE id = ? AND user_id = ? AND revoked_at IS NULL', [$sid, $u['id']]) === 0;
        if ($now - $last > $idle || $now - $started > $abs || $revoked
            || Session::get('ua_hash') !== hash('sha256', Request::userAgent())) {
            self::logout('expired');
            Session::start();
            Session::flash('error', 'Your session expired. Please sign in again.');
            if (Request::wantsJson()) throw new HttpException(401, 'Your session expired. Please sign in again.');
            Response::redirect('/login');
        }
        Session::set('last_activity', $now);
        if ($now - (int) Session::get('touch_at', 0) > 120) {
            DB::query('UPDATE user_sessions SET last_activity = NOW(), ip = ? WHERE id = ?', [Request::ip(), $sid]);
            Session::set('touch_at', $now);
        }
        $path = Request::path();
        if ($u['must_change_password'] && !in_array($path, ['/account/password', '/logout'], true)) {
            if (Request::wantsJson()) throw new HttpException(403, 'You must change your password before continuing.');
            Response::redirect('/account/password');
        }
    }

    /** Validates credentials. Returns ['ok'=>bool, 'user'=>?, 'error'=>?, 'otp'=>bool]. */
    public static function attempt(string $email, string $password): array
    {
        $email = mb_strtolower(trim($email));
        $ip = Request::ip();
        if (!RateLimiter::hit('login:ip:' . $ip, 20, 900) || !RateLimiter::hit('login:email:' . $email, 8, 900)) {
            self::logAttempt(null, $email, 'locked', 'rate_limited');
            return ['ok' => false, 'error' => 'Too many sign-in attempts. Please wait 15 minutes and try again.'];
        }
        $u = DB::one('SELECT * FROM users WHERE email = ? AND deleted_at IS NULL', [$email]);
        $generic = 'Invalid email or password.';
        if (!$u) {
            password_hash($password, PASSWORD_DEFAULT); // equalise response time for unknown accounts
            self::logAttempt(null, $email, 'failed', 'unknown_user');
            return ['ok' => false, 'error' => $generic];
        }
        if ($u['locked_until'] && strtotime($u['locked_until']) > time()) {
            self::logAttempt((int) $u['id'], $email, 'locked', 'account_locked');
            return ['ok' => false, 'error' => 'This account is temporarily locked after repeated failed attempts. Try again later or reset your password.'];
        }
        if (!password_verify($password, $u['password_hash'])) {
            $fails = (int) $u['failed_attempts'] + 1;
            $max = (int) Settings::get('security.max_failed_logins', 5);
            $lock = $fails >= $max ? date('Y-m-d H:i:s', time() + (int) Settings::get('security.lockout_minutes', 30) * 60) : null;
            DB::update('users', ['failed_attempts' => $lock ? 0 : $fails, 'locked_until' => $lock], 'id = ?', [$u['id']]);
            self::logAttempt((int) $u['id'], $email, 'failed', $lock ? 'bad_password_locked' : 'bad_password');
            return ['ok' => false, 'error' => $generic];
        }
        if ($u['status'] !== 'active') {
            self::logAttempt((int) $u['id'], $email, 'failed', 'status_' . $u['status']);
            return ['ok' => false, 'error' => 'This account is ' . ($u['status'] === 'suspended' ? 'suspended' : 'not active') . '. Please contact your administrator.'];
        }
        if (password_needs_rehash($u['password_hash'], PASSWORD_DEFAULT)) {
            DB::update('users', ['password_hash' => password_hash($password, PASSWORD_DEFAULT)], 'id = ?', [$u['id']]);
        }
        $otp = (bool) $u['email_otp_enabled'] || Settings::get('security.require_email_otp', '0') === '1';
        return ['ok' => true, 'user' => $u, 'otp' => $otp && Mailer::configured()];
    }

    public static function login(array $u): void
    {
        Session::regenerate();
        $sid = bin2hex(random_bytes(20));
        Session::set('uid', (int) $u['id']);
        Session::set('sid', $sid);
        Session::set('login_at', time());
        Session::set('last_activity', time());
        Session::set('ua_hash', hash('sha256', Request::userAgent()));
        Session::forget('otp_uid');
        DB::insert('user_sessions', ['id' => $sid, 'user_id' => $u['id'], 'ip' => Request::ip(), 'user_agent' => Request::userAgent(), 'created_at' => date('Y-m-d H:i:s'), 'last_activity' => date('Y-m-d H:i:s')]);
        DB::update('users', ['failed_attempts' => 0, 'locked_until' => null, 'last_login_at' => date('Y-m-d H:i:s'), 'last_login_ip' => Request::ip()], 'id = ?', [$u['id']]);
        self::logAttempt((int) $u['id'], $u['email'], 'success', null);
        self::$loaded = false;
        self::$user = null;
        RateLimiter::clear('login:email:' . mb_strtolower($u['email']));
    }

    public static function logout(string $reason = 'logout'): void
    {
        $u = self::user();
        $sid = (string) Session::get('sid', '');
        if ($sid !== '') DB::query('UPDATE user_sessions SET revoked_at = NOW() WHERE id = ?', [$sid]);
        if ($u && $reason === 'logout') self::logAttempt((int) $u['id'], $u['email'], 'logout', null);
        Session::destroy();
        self::$user = null;
        self::$loaded = true;
    }

    public static function logAttempt(?int $uid, string $email, string $status, ?string $reason): void
    {
        DB::insert('login_logs', [
            'user_id' => $uid, 'email' => mb_substr($email, 0, 190), 'ip' => Request::ip(),
            'user_agent' => Request::userAgent(), 'status' => $status, 'reason' => $reason, 'created_at' => date('Y-m-d H:i:s'),
        ]);
    }

    public static function validatePasswordStrength(string $pw): ?string
    {
        $min = max(8, (int) Settings::get('security.password_min_length', 10));
        if (mb_strlen($pw) < $min) return "Password must be at least {$min} characters.";
        if (!preg_match('/[A-Z]/', $pw) || !preg_match('/[a-z]/', $pw) || !preg_match('/\d/', $pw)) {
            return 'Password must include upper-case, lower-case letters and a number.';
        }
        return null;
    }

    public static function name(): string
    {
        return (string) (self::user()['name'] ?? '');
    }

    public static function hasRole(string $slug): bool
    {
        return in_array($slug, self::user()['role_slugs'] ?? [], true);
    }
}
