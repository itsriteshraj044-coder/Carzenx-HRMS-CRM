<?php
declare(strict_types=1);

/*
 * OPTIONAL demonstration data for LOCAL DEVELOPMENT ONLY.
 *   php database/seeders/demo.php
 * Refuses to run unless APP_ENV=local in .env. Never run against production:
 * every record is clearly fictitious (names prefixed "Demo", example.com emails, 90000xxxxx mobiles).
 */
if (PHP_SAPI !== 'cli') exit(1);
require dirname(__DIR__, 2) . '/app/bootstrap.php';

use App\Core\Auth;
use App\Core\Config;
use App\Core\DB;
use App\Services\LeadService;

if (Config::get('app.env') !== 'local') { fwrite(STDERR, "Refusing: APP_ENV must be 'local'.\n"); exit(1); }
if (!Config::get('app.installed')) { fwrite(STDERR, "Install first.\n"); exit(1); }
if (DB::value("SELECT COUNT(*) FROM branches WHERE code LIKE 'DEMO%'")) { echo "Demo data already present.\n"; exit(0); }

$admin = (int) DB::value("SELECT u.id FROM users u JOIN user_roles ur ON ur.user_id = u.id JOIN roles r ON r.id = ur.role_id WHERE r.slug = 'super_admin' ORDER BY u.id LIMIT 1");
Auth::actAs($admin);
$_SESSION = [];
DB::transaction(function () {
    $b1 = DB::insert('branches', ['code' => 'DEMO1', 'name' => 'Demo Branch A', 'city' => 'Mumbai', 'state' => 'Maharashtra']);
    $b2 = DB::insert('branches', ['code' => 'DEMO2', 'name' => 'Demo Branch B', 'city' => 'Pune', 'state' => 'Maharashtra']);
    $dept = DB::insert('departments', ['name' => 'Demo Sales']);
    $des = DB::insert('designations', ['name' => 'Demo Sales Executive', 'department_id' => $dept, 'level' => 5]);
    $mk = function (string $n, string $role, int $branch, ?int $mgr) use ($dept, $des) {
        $slug = strtolower(str_replace(' ', '.', $n));
        $uid = DB::insert('users', ['name' => 'Demo ' . $n, 'email' => $slug . '@example.com', 'password_hash' => password_hash('DemoPass123', PASSWORD_DEFAULT), 'status' => 'active', 'branch_id' => $branch, 'must_change_password' => 0]);
        DB::query('INSERT INTO user_roles (user_id, role_id) SELECT ?, id FROM roles WHERE slug = ?', [$uid, $role]);
        return [$uid, DB::insert('employees', ['employee_code' => App\Core\Numbering::next('employee'), 'user_id' => $uid, 'first_name' => 'Demo', 'last_name' => $n, 'mobile' => '90000' . random_int(10000, 99999), 'joining_date' => '2024-04-01', 'department_id' => $dept, 'designation_id' => $des, 'branch_id' => $branch, 'reporting_manager_id' => $mgr, 'status' => 'active'])];
    };
    [, $mgr] = $mk('Manager', 'branch_manager', $b1, null);
    $mk('Executive One', 'sales_executive', $b1, $mgr);
    $mk('Executive Two', 'sales_executive', $b1, $mgr);
    $mk('Telecaller', 'telecaller', $b2, null);
    DB::insert('bank_partners', ['code' => 'DEMOBK', 'name' => 'Demo Bank (fictitious)', 'type' => 'bank']);
    $src = DB::pairs('SELECT code, id FROM lead_sources');
    $prod = (int) DB::value("SELECT id FROM loan_products WHERE code = 'new_car_loan'");
    foreach (['Asha', 'Rohan', 'Meera', 'Vikram', 'Neha', 'Arjun', 'Kavya', 'Sanjay'] as $i => $n) {
        LeadService::create(['name' => 'Demo ' . $n, 'mobile' => '90000' . str_pad((string) (20000 + $i), 5, '0', STR_PAD_LEFT), 'city' => $i % 2 ? 'Pune' : 'Mumbai', 'loan_product_id' => $prod, 'loan_amount' => (string) (500000 + $i * 75000),
            'lead_source_id' => array_values($src)[$i % count($src)], 'branch_id' => $i % 2 ? $b2 : $b1, 'priority' => ['low', 'medium', 'high', 'urgent'][$i % 4]], 'manual');
    }
});
echo "Demo data created. Demo logins use @example.com emails with password DemoPass123.\n";
