<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Audit;
use App\Core\DB;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Core\ValidationException;
use App\Core\Validator;
use App\Core\View;
use App\Services\PermissionCatalog;

final class RoleController extends Controller
{
    private const SCOPES = ['own' => 'Own records', 'team' => 'Own team (reporting line)', 'branch' => 'Assigned branches', 'company' => 'Whole company'];

    public function index(): void
    {
        $rows = DB::all('SELECT r.*, (SELECT COUNT(*) FROM user_roles ur WHERE ur.role_id = r.id) users, (SELECT COUNT(*) FROM role_permissions rp WHERE rp.role_id = r.id) perms FROM roles r' . (\App\Core\Auth::isSuper() ? '' : " WHERE r.slug <> 'super_admin'") . ' ORDER BY r.is_system DESC, r.name');
        $body = data_table($rows, [
            'n' => ['Role', fn($r) => '<span class="font-semibold">' . e($r['name']) . '</span><div class="text-xs text-ink-500">' . e($r['description'] ?? '') . '</div>'],
            's' => ['Data access', fn($r) => e(self::SCOPES[$r['data_scope']])], 'p' => ['Portal', fn($r) => e(ucfirst($r['portal']))],
            'c' => ['Permissions', fn($r) => $r['slug'] === 'super_admin' ? badge('active', 'All') : (int) $r['perms']], 'u' => ['Users', fn($r) => (int) $r['users']], 't' => ['', fn($r) => $r['is_system'] ? badge('gray', 'System') : badge('info', 'Custom')],
        ], fn($r) => '/roles/' . $r['id'], 'roles');
        $create = '<div class="card mb-5"><div class="card-header"><h2 class="card-title">Create custom role</h2></div><div class="card-body"><form method="post" action="' . e(url('/roles')) . '" data-ajax class="grid gap-3 sm:grid-cols-5">' . csrf_field()
            . form_field('name', ['label' => 'Role name', 'required' => true]) . form_field('data_scope', ['label' => 'Data access', 'type' => 'select', 'required' => true, 'options' => self::SCOPES], 'own')
            . form_field('copy_from', ['label' => 'Copy permissions from', 'type' => 'select'], null, DB::pairs("SELECT id, name FROM roles WHERE slug <> 'super_admin' AND portal = 'staff' ORDER BY name"))
            . form_field('description', ['label' => 'Description']) . '<div class="flex items-end"><button class="btn-primary w-full" type="submit">Create</button></div></form></div></div>';
        $this->list('Roles & permissions', $body, ['before' => $create, 'subtitle' => 'Permissions are enforced on the server for every request.', 'crumbs' => ['Users' => '/users', 'Roles' => null]]);
    }

    public function store(): void
    {
        $d = Validator::validate(Request::all(), ['name' => 'required|len:80', 'data_scope' => 'required|in:own,team,branch,company', 'description' => 'nullable|len:255', 'copy_from' => 'nullable|int']);
        $slug = trim(preg_replace('/[^a-z0-9]+/', '_', strtolower($d['name'])), '_');
        if ($slug === '' || DB::value('SELECT COUNT(*) FROM roles WHERE slug = ?', [$slug])) $slug .= '_' . substr(bin2hex(random_bytes(2)), 0, 4);
        $id = DB::transaction(function () use ($d, $slug) {
            $id = DB::insert('roles', ['name' => $d['name'], 'slug' => $slug, 'description' => $d['description'], 'data_scope' => $d['data_scope'], 'portal' => 'staff', 'is_system' => 0]);
            if ($d['copy_from']) DB::query("INSERT INTO role_permissions (role_id, permission_id) SELECT ?, permission_id FROM role_permissions WHERE role_id = ? AND role_id NOT IN (SELECT id FROM roles WHERE slug = 'super_admin')", [$id, $d['copy_from']]);
            Audit::log('create', 'roles', $id, null, $d);
            return $id;
        });
        Response::success('Role created. Now choose its permissions.', '/roles/' . $id);
    }

    public function edit(int $id): void
    {
        $role = DB::find('roles', $id) ?? throw new HttpException(404);
        if ($role['slug'] === 'super_admin' && !\App\Core\Auth::isSuper()) throw new HttpException(404);
        $has = array_flip(DB::column('SELECT p.`key` FROM role_permissions rp JOIN permissions p ON p.id = rp.permission_id WHERE rp.role_id = ?', [$id]));
        View::show('settings/role', ['title' => $role['name'], 'role' => $role, 'has' => $has, 'modules' => PermissionCatalog::grantable(), 'scopes' => self::SCOPES, 'crumbs' => ['Roles' => '/roles', $role['name'] => null]]);
    }

    public function update(int $id): void
    {
        $role = DB::find('roles', $id) ?? throw new HttpException(404);
        if ($role['slug'] === 'super_admin' && !\App\Core\Auth::isSuper()) throw new HttpException(404);
        if ($role['slug'] === 'super_admin') throw ValidationException::one('_', 'Super Admin always has every permission.');
        $d = Validator::validate(Request::all(), ['name' => 'required|len:80', 'data_scope' => 'required|in:own,team,branch,company', 'description' => 'nullable|len:255']);
        if ($role['portal'] !== 'staff') $d['data_scope'] = 'own';
        $keys = array_values(array_filter(array_intersect(Request::arr('perms'), array_keys(PermissionCatalog::allKeys())), fn($k) => !PermissionCatalog::superOnly($k)));
        DB::transaction(function () use ($role, $d, $keys, $id) {
            $old = DB::column('SELECT p.`key` FROM role_permissions rp JOIN permissions p ON p.id = rp.permission_id WHERE rp.role_id = ?', [$id]);
            DB::update('roles', $d, 'id = ?', [$id]);
            DB::query('DELETE FROM role_permissions WHERE role_id = ?', [$id]);
            if ($keys) DB::query('INSERT INTO role_permissions (role_id, permission_id) SELECT ?, id FROM permissions WHERE `key` IN (' . DB::in($keys) . ')', [$id, ...$keys]);
            Audit::log('permissions_update', 'roles', $id, ['permissions' => implode(',', $old), 'data_scope' => $role['data_scope']], ['permissions' => implode(',', $keys), 'data_scope' => $d['data_scope']]);
        });
        Response::success('Role saved. Changes apply on the users’ next request.', '/roles/' . $id);
    }

    public function destroy(int $id): void
    {
        $role = DB::find('roles', $id) ?? throw new HttpException(404);
        if ($role['is_system']) throw ValidationException::one('_', 'System roles cannot be deleted.');
        if (DB::value('SELECT COUNT(*) FROM user_roles WHERE role_id = ?', [$id])) throw ValidationException::one('_', 'Remove this role from all users first.');
        DB::query('DELETE FROM roles WHERE id = ?', [$id]);
        Audit::log('delete', 'roles', $id, $role, null);
        Response::success('Role deleted.', '/roles');
    }
}
