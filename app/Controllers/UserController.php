<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Audit;
use App\Core\Auth;
use App\Core\Config;
use App\Core\DB;
use App\Core\HttpException;
use App\Core\Mailer;
use App\Core\Request;
use App\Core\Response;
use App\Core\ValidationException;
use App\Core\Validator;
use App\Core\View;

/** System users (staff and partners), their roles, branch access and account controls. */
final class UserController extends Controller
{
    public static function tempPassword(): string
    {
        $alpha = 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz';
        $p = $alpha[random_int(0, 23)] . $alpha[random_int(24, strlen($alpha) - 1)] . random_int(10, 99);
        for ($i = 0; $i < 8; $i++) $p .= ($alpha . '23456789')[random_int(0, strlen($alpha) + 7)];
        return str_shuffle($p);
    }

    public static function sendWelcome(string $email, string $name, string $temp): bool
    {
        if (!Mailer::configured()) return false;
        try {
            Mailer::sendNow($email, 'Your ' . app_name() . ' account', '<p>Hello ' . e($name) . ',</p><p>An account has been created for you.</p><p>Sign in at <a href="' . e(Config::get('app.url') . '/login') . '">' . e(Config::get('app.url')) . '</a> with:</p><p>Email: <strong>' . e($email) . '</strong><br>Temporary password: <strong>' . e($temp) . '</strong></p><p>You will be asked to choose a new password at first sign-in.</p>');
            return true;
        } catch (\Throwable $e) {
            \App\Core\ErrorHandler::log($e);
            return false;
        }
    }

    private function canManage(array $u): void
    {
        $slugs = DB::column('SELECT r.slug FROM user_roles ur JOIN roles r ON r.id = ur.role_id WHERE ur.user_id = ?', [$u['id']]);
        if (in_array('super_admin', $slugs, true) && !Auth::isSuper()) throw new HttpException(404);
        if (!Auth::isSuper()) {
            $held = array_map('intval', DB::column('SELECT role_id FROM user_roles WHERE user_id = ?', [$u['id']]));
            if (array_diff($held, Auth::grantableRoleIds())) throw new HttpException(403, 'This login has more access than yours. Ask a Super Admin to manage it.');
        }
        if (Auth::scope() !== 'company' && $u['branch_id'] && !in_array((int) $u['branch_id'], Auth::branchIds(), true)) throw new HttpException(404);
    }

    public function index(): void
    {
        $where = 'u.deleted_at IS NULL' . Auth::hideSuperSql('u.id');
        $p = [];
        if (($q = Request::str('q')) !== '') { $where .= ' AND (u.name LIKE ? OR u.email LIKE ? OR u.mobile LIKE ?)'; array_push($p, ...array_fill(0, 3, $this->like($q))); }
        if (Request::str('status') !== '') { $where .= ' AND u.status = ?'; $p[] = Request::str('status'); }
        if (Request::int('role_id')) { $where .= ' AND u.id IN (SELECT user_id FROM user_roles WHERE role_id = ?)'; $p[] = Request::int('role_id'); }
        if (Auth::scope() !== 'company') { $where .= ' AND u.branch_id IN (' . DB::in(Auth::branchIds() ?: [0]) . ')'; array_push($p, ...(Auth::branchIds() ?: [0])); }
        [$rows, $total, $page, $per] = $this->paginate("SELECT u.*, b.name AS branch, (SELECT GROUP_CONCAT(r.name SEPARATOR ', ') FROM user_roles ur JOIN roles r ON r.id = ur.role_id WHERE ur.user_id = u.id) AS roles", "FROM users u LEFT JOIN branches b ON b.id = u.branch_id WHERE {$where}", $p, 'u.name');
        $body = data_table($rows, [
            'n' => ['User', fn($u) => '<div class="flex items-center gap-3">' . avatar($u['name']) . '<div><div class="font-semibold">' . e($u['name']) . '</div><div class="text-xs text-ink-500">' . e($u['email']) . '</div></div></div>'],
            'r' => ['Roles', fn($u) => e($u['roles'] ?? '—')], 'b' => ['Branch', fn($u) => e($u['branch'] ?? '—')],
            'l' => ['Last sign-in', fn($u) => e($u['last_login_at'] ? time_ago($u['last_login_at']) : 'Never')],
            's' => ['Status', fn($u) => badge($u['status']) . ($u['locked_until'] && $u['locked_until'] > now() ? ' ' . badge('locked_out', 'Locked') : '') . ($u['must_change_password'] ? ' ' . badge('pending', 'Must reset') : '')],
        ], fn($u) => '/users/' . $u['id'], 'users', empty_state('No users', '', 'shield-check')) . ($rows ? pagination($total, $page, $per) : '');
        $this->list('Users & access', $body, ['filters' => $this->search('Name, email, mobile') . $this->select('status', ['active' => 'Active', 'suspended' => 'Suspended', 'pending' => 'Pending'], 'Any status') . $this->select('role_id', DB::pairs('SELECT id, name FROM roles' . (Auth::isSuper() ? '' : " WHERE slug <> 'super_admin'") . ' ORDER BY name'), 'All roles'),
            'actions' => btn_link('Roles', '/roles', 'key-round') . btn_link('Login history', '/audit/logins', 'history') . (can('users.create') ? btn_link('New user', '/users/create', 'user-plus', 'btn-primary') : ''), 'subtitle' => 'Employees normally get logins from their employee profile.', 'crumbs' => ['Users' => null]]);
    }

    private function roleOptions(): array
    {
        $ids = Auth::grantableRoleIds() ?: [0];
        return DB::pairs('SELECT id, CONCAT(name, IF(portal <> "staff", CONCAT(" (", portal, " portal)"), "")) FROM roles WHERE id IN (' . DB::in($ids) . ') ORDER BY name', $ids);
    }

    private function form_(?array $u): void
    {
        $roles = $this->roleOptions();
        $sel = $u ? array_map('intval', DB::column('SELECT role_id FROM user_roles WHERE user_id = ?', [$u['id']])) : [];
        $extra = array_map('intval', $u ? DB::column('SELECT branch_id FROM user_branches WHERE user_id = ?', [$u['id']]) : []);
        $rh = '<span class="label">Roles *</span><div class="grid grid-cols-1 gap-1 rounded-lg border border-ink-200 p-2 sm:grid-cols-2 dark:border-ink-700">';
        foreach ($roles as $id => $n) $rh .= '<label class="flex items-center gap-2 text-sm"><input type="checkbox" class="checkbox" name="roles[]" value="' . (int) $id . '"' . checked(in_array((int) $id, $sel, true)) . '>' . e($n) . '</label>';
        $rh .= '</div>';
        $bh = '<span class="label">Additional branch access</span><div class="grid grid-cols-1 gap-1 rounded-lg border border-ink-200 p-2 sm:grid-cols-2 dark:border-ink-700">';
        foreach (\App\Core\Scope::allowedBranches() as $id => $n) $bh .= '<label class="flex items-center gap-2 text-sm"><input type="checkbox" class="checkbox" name="branches[]" value="' . (int) $id . '"' . checked(in_array((int) $id, $extra, true)) . '>' . e($n) . '</label>';
        $bh .= '</div>';
        $fields = ['name' => ['label' => 'Full name', 'required' => true], 'email' => ['label' => 'Email (login)', 'type' => 'email', 'required' => true], 'mobile' => ['label' => 'Mobile', 'type' => 'mobile'],
            'branch_id' => ['label' => 'Primary branch', 'type' => 'select'], 'roles_html' => ['type' => 'html', 'html' => $rh], 'branches_html' => ['type' => 'html', 'html' => $bh],
            'dsa_partner_id' => ['label' => 'Linked DSA partner (DSA portal role)', 'type' => 'select'], 'dealer_id' => ['label' => 'Linked dealer (dealer portal role)', 'type' => 'select']];
        if (!$u) $fields += [
            'password' => ['label' => 'Password', 'type' => 'password', 'attrs' => ['autocomplete' => 'new-password'], 'help' => 'Leave blank to auto-generate a temporary password. Min ' . max(8, (int) \App\Core\Settings::get('security.password_min_length', 10)) . ' characters with upper-case, lower-case and a number.'],
            'password_confirmation' => ['label' => 'Confirm password', 'type' => 'password', 'attrs' => ['autocomplete' => 'new-password']],
            'must_change_password' => ['label' => 'Ask the user to change this password at first sign-in', 'type' => 'bool', 'col' => 'full'],
        ];
        $this->form($u ? 'Edit user' : 'New user', $u ? '/users/' . $u['id'] : '/users', $fields, $u ?? ['must_change_password' => 1], ['optionsMap' => ['branch_id' => \App\Core\Scope::allowedBranches(),
            'dsa_partner_id' => DB::pairs("SELECT id, CONCAT(name, ' · ', dsa_code) FROM dsa_partners WHERE status = 'active' AND deleted_at IS NULL ORDER BY name"), 'dealer_id' => DB::pairs("SELECT id, CONCAT(showroom_name, ' · ', dealer_code) FROM dealers WHERE status = 'active' AND deleted_at IS NULL ORDER BY showroom_name")],
            'submit' => $u ? 'Save' : 'Create user', 'back' => '/users', 'intro' => $u ? '' : '<p class="mb-4 text-sm text-ink-500">Set a password below, or leave it blank and a temporary password is generated and emailed (or shown once).</p>']);
    }

    public function create(): void { $this->form_(null); }

    private function validated(?array $u): array
    {
        $d = Validator::validate(Request::all(), ['name' => 'required|len:150', 'email' => 'required|email|len:190|unique:users,email,' . ($u['id'] ?? ''), 'mobile' => 'nullable|mobile', 'branch_id' => 'nullable|int', 'dsa_partner_id' => 'nullable|int|exists:dsa_partners', 'dealer_id' => 'nullable|int|exists:dealers']);
        $roles = array_values(array_intersect(array_map('intval', Request::arr('roles')), array_map('intval', array_keys($this->roleOptions()))));
        if ($u && (int) $u['id'] === Auth::id() && !Auth::isSuper()) {
            // Nobody changes their own roles or branch access; another administrator must do it.
            $current = array_map('intval', DB::column('SELECT role_id FROM user_roles WHERE user_id = ?', [$u['id']]));
            sort($current);
            $sorted = $roles;
            sort($sorted);
            if ($sorted !== $current) throw ValidationException::one('roles', 'You cannot change your own roles. Ask another administrator.');
            $ownBranches = array_map('intval', DB::column('SELECT branch_id FROM user_branches WHERE user_id = ?', [$u['id']]));
            $d['branch_id'] = $u['branch_id'];
            return [$d, $roles, $ownBranches];
        }
        if (!$roles) throw ValidationException::one('roles', 'Select at least one role.');
        $portals = DB::column('SELECT DISTINCT portal FROM roles WHERE id IN (' . DB::in($roles) . ')', $roles);
        if (count($portals) > 1) throw ValidationException::one('roles', 'Do not mix staff roles with partner portal roles on one login.');
        if ($portals === ['dsa'] && !$d['dsa_partner_id']) throw ValidationException::one('dsa_partner_id', 'Link the DSA partner for a DSA portal login.');
        if ($portals === ['dealer'] && !$d['dealer_id']) throw ValidationException::one('dealer_id', 'Link the dealer for a dealer portal login.');
        if ($portals === ['staff']) { $d['dsa_partner_id'] = null; $d['dealer_id'] = null; }
        if ($d['branch_id'] && !array_key_exists((int) $d['branch_id'], \App\Core\Scope::allowedBranches())) throw ValidationException::one('branch_id', 'Select one of your branches.');
        return [$d, $roles, array_values(array_intersect(array_map('intval', Request::arr('branches')), array_map('intval', array_keys(\App\Core\Scope::allowedBranches()))))];
    }

    private function syncRoles(int $uid, array $roles, array $branches): void
    {
        DB::query('DELETE FROM user_roles WHERE user_id = ?', [$uid]);
        foreach ($roles as $r) DB::insert('user_roles', ['user_id' => $uid, 'role_id' => $r]);
        DB::query('DELETE FROM user_branches WHERE user_id = ?', [$uid]);
        foreach ($branches as $b) DB::insert('user_branches', ['user_id' => $uid, 'branch_id' => $b]);
    }

    public function store(): void
    {
        [$d, $roles, $branches] = $this->validated(null);
        $pw = (string) ($_POST['password'] ?? '');
        $custom = $pw !== '';
        if ($custom) {
            if ($err = Auth::validatePasswordStrength($pw)) throw ValidationException::one('password', $err);
            if ($pw !== (string) ($_POST['password_confirmation'] ?? '')) throw ValidationException::one('password_confirmation', 'Passwords do not match.');
        }
        $temp = $custom ? $pw : self::tempPassword();
        $mustChange = $custom ? (Request::int('must_change_password') ? 1 : 0) : 1;
        $uid = DB::transaction(function () use ($d, $roles, $branches, $temp, $mustChange) {
            $uid = DB::insert('users', $d + ['password_hash' => password_hash($temp, PASSWORD_DEFAULT), 'status' => 'active', 'must_change_password' => $mustChange, 'password_changed_at' => date('Y-m-d H:i:s'), 'created_by' => Auth::id()]);
            $this->syncRoles($uid, $roles, $branches);
            Audit::log('create', 'users', $uid, null, $d + ['roles' => $roles, 'branches' => $branches]);
            return $uid;
        });
        if ($custom) Response::success('User created with the password you set' . ($mustChange ? '; they must change it at first sign-in.' : '.'), '/users/' . $uid);
        $mailed = self::sendWelcome($d['email'], $d['name'], $temp);
        Response::success($mailed ? 'User created; credentials emailed.' : "User created. Temporary password: {$temp} — share it securely.", '/users/' . $uid);
    }

    public function show(int $id): void
    {
        $u = DB::one('SELECT u.*, b.name AS branch FROM users u LEFT JOIN branches b ON b.id = u.branch_id WHERE u.id = ? AND u.deleted_at IS NULL', [$id]) ?? throw new HttpException(404);
        $this->canManage($u);
        $roles = DB::all('SELECT r.* FROM user_roles ur JOIN roles r ON r.id = ur.role_id WHERE ur.user_id = ?', [$id]);
        $emp = DB::one('SELECT id, employee_code FROM employees WHERE user_id = ?', [$id]);
        $logins = DB::all('SELECT * FROM login_logs WHERE user_id = ? ORDER BY id DESC LIMIT 20', [$id]);
        $sessions = (int) DB::value('SELECT COUNT(*) FROM user_sessions WHERE user_id = ? AND revoked_at IS NULL AND last_activity > NOW() - INTERVAL 1 DAY', [$id]);
        $act = '';
        if (can('users.edit')) $act .= btn_link('Edit', '/users/' . $id . '/edit', 'pencil');
        if (can('users.suspend') && $id !== Auth::id()) {
            $act .= $u['status'] === 'active' ? post_button('Suspend', '/users/' . $id . '/action', 'btn-secondary', 'ban', ['fields' => ['action' => 'suspend'], 'confirm' => 'Suspend this user and sign them out everywhere?', 'danger' => true])
                : post_button('Activate', '/users/' . $id . '/action', 'btn-success', 'check', ['fields' => ['action' => 'activate'], 'confirm' => 'Re-activate this user?']);
            $act .= post_button('Reset password', '/users/' . $id . '/action', 'btn-secondary', 'key-round', ['fields' => ['action' => 'reset'], 'confirm' => 'Generate a new temporary password? Current sessions are signed out.']);
            $act .= post_button('Force password change', '/users/' . $id . '/action', 'btn-ghost', 'refresh-cw', ['fields' => ['action' => 'force'], 'confirm' => 'Require a new password at next sign-in?']);
            if ($u['locked_until'] && $u['locked_until'] > now()) $act .= post_button('Unlock', '/users/' . $id . '/action', 'btn-ghost', 'unlock', ['fields' => ['action' => 'unlock']]);
            if ($sessions) $act .= post_button('Sign out everywhere', '/users/' . $id . '/action', 'btn-ghost', 'log-out', ['fields' => ['action' => 'revoke'], 'confirm' => 'Revoke all active sessions?']);
        }
        if (Auth::isSuper() && $id !== Auth::id()) $act .= post_button('Delete user', '/users/' . $id . '/delete', 'btn-danger', 'trash-2', ['confirm' => 'Delete this login? The user is signed out, can no longer sign in, and their email becomes free for a new account. Their records (leads, tasks, audit history) are kept.', 'danger' => true]);
        $html = '<div class="grid gap-5 lg:grid-cols-3"><div class="card"><div class="card-body space-y-2 text-sm">' . implode('', array_map(fn($kv) => '<div class="flex justify-between gap-3"><span class="text-muted">' . e($kv[0]) . '</span><span class="text-right">' . $kv[1] . '</span></div>', [
                ['Email', e($u['email'])], ['Mobile', e($u['mobile'] ?? '—')], ['Status', badge($u['status'])], ['Branch', e($u['branch'] ?? '—')], ['Roles', implode(' ', array_map(fn($r) => badge('info', $r['name']), $roles))],
                ['Employee', $emp ? '<a class="link" href="' . e(url('/employees/' . $emp['id'])) . '">' . e($emp['employee_code']) . '</a>' : '—'], ['Email OTP', $u['email_otp_enabled'] ? 'On' : 'Off'], ['Active sessions (24h)', (string) $sessions],
                ['Last sign-in', e(fmt_datetime($u['last_login_at']) . ($u['last_login_ip'] ? ' · ' . $u['last_login_ip'] : ''))], ['Password changed', e(fmt_date($u['password_changed_at']))]]))
            . '</div></div><div class="card lg:col-span-2"><div class="card-header"><h2 class="card-title">Login history</h2></div>' . data_table($logins, ['w' => ['When', fn($l) => e(fmt_datetime($l['created_at']))], 's' => ['Result', fn($l) => badge($l['status'] === 'success' ? 'success' : ($l['status'] === 'logout' ? 'info' : 'failed'), humanize($l['status'])) . ($l['reason'] ? ' <span class="text-xs text-ink-500">' . e(humanize($l['reason'])) . '</span>' : '')], 'i' => ['IP', fn($l) => e($l['ip'])]], null, 'll', empty_state('No sign-ins yet', '', 'history')) . '</div></div>';
        View::show('generic/list', ['title' => $u['name'], 'subtitle' => $u['email'], 'actions' => $act, 'body' => '', 'before' => $html, 'crumbs' => ['Users' => '/users', $u['name'] => null]]);
    }

    public function edit(int $id): void
    {
        $u = DB::one('SELECT * FROM users WHERE id = ? AND deleted_at IS NULL', [$id]) ?? throw new HttpException(404);
        $this->canManage($u);
        $this->form_($u);
    }

    public function update(int $id): void
    {
        $u = DB::one('SELECT * FROM users WHERE id = ? AND deleted_at IS NULL', [$id]) ?? throw new HttpException(404);
        $this->canManage($u);
        [$d, $roles, $branches] = $this->validated($u);
        $superId = (int) DB::value("SELECT id FROM roles WHERE slug = 'super_admin'");
        $wasSuper = (bool) DB::value('SELECT COUNT(*) FROM user_roles WHERE user_id = ? AND role_id = ?', [$id, $superId]);
        if ($wasSuper && !in_array($superId, $roles, true) && (int) DB::value("SELECT COUNT(*) FROM user_roles ur JOIN users u ON u.id = ur.user_id WHERE ur.role_id = ? AND u.status = 'active' AND u.deleted_at IS NULL", [$superId]) <= 1) {
            throw ValidationException::one('roles', 'At least one active Super Admin must remain.');
        }
        DB::transaction(function () use ($u, $d, $roles, $branches, $id) {
            $oldRoles = DB::column('SELECT role_id FROM user_roles WHERE user_id = ?', [$id]);
            DB::update('users', $d, 'id = ?', [$id]);
            $this->syncRoles($id, $roles, $branches);
            Audit::log('update', 'users', $id, $u + ['roles' => implode(',', $oldRoles)], $d + ['roles' => implode(',', $roles)], 'Roles/permissions may have changed');
        });
        Response::success('User updated.', '/users/' . $id);
    }

    public function action(int $id): void
    {
        $u = DB::one('SELECT * FROM users WHERE id = ? AND deleted_at IS NULL', [$id]) ?? throw new HttpException(404);
        $this->canManage($u);
        if ($id === Auth::id()) throw ValidationException::one('action', 'Use Account & security for your own account.');
        $a = Request::str('action');
        $msg = match ($a) {
            'suspend' => (function () use ($id) {
                $superId = (int) DB::value("SELECT id FROM roles WHERE slug = 'super_admin'");
                if (DB::value('SELECT COUNT(*) FROM user_roles WHERE user_id = ? AND role_id = ?', [$id, $superId]) && (int) DB::value("SELECT COUNT(*) FROM user_roles ur JOIN users u ON u.id = ur.user_id WHERE ur.role_id = ? AND u.status = 'active'", [$superId]) <= 1) throw ValidationException::one('action', 'Cannot suspend the last Super Admin.');
                DB::update('users', ['status' => 'suspended'], 'id = ?', [$id]);
                DB::query('UPDATE user_sessions SET revoked_at = NOW() WHERE user_id = ? AND revoked_at IS NULL', [$id]);
                return 'User suspended and signed out.';
            })(),
            'activate' => (function () use ($id) { DB::update('users', ['status' => 'active', 'failed_attempts' => 0, 'locked_until' => null], 'id = ?', [$id]); return 'User activated.'; })(),
            'unlock' => (function () use ($id) { DB::update('users', ['failed_attempts' => 0, 'locked_until' => null], 'id = ?', [$id]); return 'Account unlocked.'; })(),
            'force' => (function () use ($id) { DB::update('users', ['must_change_password' => 1], 'id = ?', [$id]); return 'User must change password at next sign-in.'; })(),
            'revoke' => (function () use ($id) { DB::query('UPDATE user_sessions SET revoked_at = NOW() WHERE user_id = ? AND revoked_at IS NULL', [$id]); return 'All sessions revoked.'; })(),
            'reset' => (function () use ($id, $u) {
                $temp = self::tempPassword();
                DB::update('users', ['password_hash' => password_hash($temp, PASSWORD_DEFAULT), 'must_change_password' => 1, 'failed_attempts' => 0, 'locked_until' => null], 'id = ?', [$id]);
                DB::query('UPDATE user_sessions SET revoked_at = NOW() WHERE user_id = ? AND revoked_at IS NULL', [$id]);
                return self::sendWelcome($u['email'], $u['name'], $temp) ? 'New temporary password emailed.' : "Temporary password: {$temp} — share it securely.";
            })(),
            default => throw ValidationException::one('action', 'Unknown action.'),
        };
        Audit::log('user_' . $a, 'users', $id);
        Response::success($msg, '/users/' . $id);
    }

    /** Super Admin only: soft-delete a login. History stays attached; the email is released for reuse. */
    public function destroy(int $id): void
    {
        if (!Auth::isSuper()) throw new HttpException(403, 'Only a Super Admin can delete users.');
        $u = DB::one('SELECT * FROM users WHERE id = ? AND deleted_at IS NULL', [$id]) ?? throw new HttpException(404);
        if ($id === Auth::id()) throw ValidationException::one('action', 'You cannot delete your own account.');
        $superId = (int) DB::value("SELECT id FROM roles WHERE slug = 'super_admin'");
        if (DB::value('SELECT COUNT(*) FROM user_roles WHERE user_id = ? AND role_id = ?', [$id, $superId])
            && (int) DB::value("SELECT COUNT(*) FROM user_roles ur JOIN users u ON u.id = ur.user_id WHERE ur.role_id = ? AND u.status = 'active' AND u.deleted_at IS NULL AND u.id <> ?", [$superId, $id]) < 1) {
            throw ValidationException::one('action', 'Cannot delete the last active Super Admin.');
        }
        DB::transaction(function () use ($u, $id) {
            $roles = DB::column('SELECT role_id FROM user_roles WHERE user_id = ?', [$id]);
            DB::update('users', ['status' => 'suspended', 'deleted_at' => date('Y-m-d H:i:s'), 'email' => substr('deleted-' . $id . '-' . time() . '+' . $u['email'], 0, 190)], 'id = ?', [$id]);
            DB::query('UPDATE user_sessions SET revoked_at = NOW() WHERE user_id = ? AND revoked_at IS NULL', [$id]);
            DB::query('DELETE FROM user_roles WHERE user_id = ?', [$id]);
            DB::query('DELETE FROM user_branches WHERE user_id = ?', [$id]);
            DB::query('UPDATE employees SET user_id = NULL WHERE user_id = ?', [$id]);
            Audit::log('delete', 'users', $id, $u + ['roles' => implode(',', $roles)], null, 'User deleted by Super Admin');
        });
        Response::success('User deleted.', '/users');
    }
}
