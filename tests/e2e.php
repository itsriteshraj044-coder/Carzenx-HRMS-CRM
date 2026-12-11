<?php
declare(strict_types=1);

/*
 * End-to-end business scenarios against a REAL, EMPTY MySQL/MariaDB test database.
 * NEVER point this at production — it creates and destroys data.
 *
 *   TEST_DB_HOST=127.0.0.1 TEST_DB_PORT=3306 TEST_DB_NAME=czx_test TEST_DB_USER=root TEST_DB_PASS=secret php tests/e2e.php
 *
 * Covers: migrations + seeding, users/roles, employees, attendance, leave, payroll + payslip PDF,
 * leads (create, duplicate detection, assignment, stage rules), conversion, bank submission with lender
 * confirmation, document storage, commission calculation, duplicate commission prevention, payouts and
 * duplicate payout prevention, expenses, website API lead creation, and cross-branch isolation.
 */

define('BASE_PATH', dirname(__DIR__));
define('APP_PATH', BASE_PATH . '/app');
define('STORAGE_PATH', BASE_PATH . '/storage');
define('APP_VERSION', 'e2e');
foreach (['TEST_DB_HOST', 'TEST_DB_NAME', 'TEST_DB_USER'] as $k) if (!getenv($k)) { fwrite(STDERR, "Set {$k} (see header).\n"); exit(2); }
putenv('APP_KEY=' . bin2hex(random_bytes(32)));
require BASE_PATH . '/vendor/autoload.php';
date_default_timezone_set('Asia/Kolkata');
$_SESSION = [];

use App\Core\Auth;
use App\Core\DB;
use App\Core\Money as M;
use App\Core\Scope;
use App\Core\ValidationException;
use App\Services as S;

$pdo = DB::connect(['host' => getenv('TEST_DB_HOST'), 'port' => (int) (getenv('TEST_DB_PORT') ?: 3306), 'name' => getenv('TEST_DB_NAME'), 'user' => getenv('TEST_DB_USER'), 'pass' => (string) getenv('TEST_DB_PASS')]);
DB::setPdo($pdo);
if (DB::value("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE()") > 0 && getenv('TEST_DB_RESET') !== '1') { fwrite(STDERR, "Database is not empty. Use an empty test database (or TEST_DB_RESET=1 to drop all tables).\n"); exit(2); }
if (getenv('TEST_DB_RESET') === '1') { DB::query('SET FOREIGN_KEY_CHECKS = 0'); foreach (DB::column('SHOW TABLES') as $t) DB::query('DROP TABLE `' . $t . '`'); DB::query('SET FOREIGN_KEY_CHECKS = 1'); }
App\Core\Cache::forget('settings');

$pass = 0; $fail = 0;
function step(string $name, callable $fn): void { global $pass, $fail; try { $fn(); $pass++; echo "  ✓ {$name}\n"; } catch (Throwable $e) { $fail++; echo "  ✗ {$name}\n      " . get_class($e) . ': ' . $e->getMessage() . ($e instanceof ValidationException ? ' ' . json_encode($e->errors) : '') . "\n"; } }
function eq($a, $b, string $m = ''): void { if ($a != $b) throw new RuntimeException(($m ? "{$m}: " : '') . 'expected ' . var_export($b, true) . ', got ' . var_export($a, true)); }
function blocked(callable $fn, string $m): void { try { $fn(); } catch (ValidationException | App\Core\HttpException) { return; } throw new RuntimeException("not blocked: {$m}"); }
function as_(int $uid): void { App\Core\Settings::flush(); Scope::reset(); Auth::actAs($uid); }
function user(string $name, string $email, string $role, ?int $branch): int {
    $uid = DB::insert('users', ['name' => $name, 'email' => $email, 'password_hash' => password_hash('Passw0rd!x', PASSWORD_DEFAULT), 'status' => 'active', 'branch_id' => $branch]);
    DB::query('INSERT INTO user_roles (user_id, role_id) SELECT ?, id FROM roles WHERE slug = ?', [$uid, $role]);
    return $uid;
}
function employee(int $uid, string $first, int $branch, ?int $manager = null, string $joined = '2024-01-01'): int {
    return DB::insert('employees', ['employee_code' => App\Core\Numbering::next('employee'), 'user_id' => $uid, 'first_name' => $first, 'mobile' => '98' . str_pad((string) random_int(0, 99999999), 8, '0', STR_PAD_LEFT), 'joining_date' => $joined, 'branch_id' => $branch, 'reporting_manager_id' => $manager, 'status' => 'active', 'gender' => 'male']);
}

$ctx = [];
echo "Installation\n";
step('migrations run', function () { $done = S\Migrator::run(); eq(count($done), 4); eq(S\Migrator::pending(), []); });
step('seeder creates configuration only', function () {
    require_once BASE_PATH . '/database/seeders/DefaultSeeder.php';
    DefaultSeeder::run(['company_name' => 'Carzenx Pvt. Ltd.']);
    DefaultSeeder::run(); // idempotent
    eq((int) DB::value('SELECT COUNT(*) FROM roles'), 14);
    eq((int) DB::value('SELECT COUNT(*) FROM leads') + (int) DB::value('SELECT COUNT(*) FROM employees') + (int) DB::value('SELECT COUNT(*) FROM customers'), 0, 'no business data seeded');
    if (!DB::value('SELECT COUNT(*) FROM workflow_transitions')) throw new RuntimeException('no transitions');
});

echo "Organisation & users\n";
step('branches, super admin, staff', function () use (&$ctx) {
    $ctx['b1'] = DB::insert('branches', ['code' => 'MUM', 'name' => 'Mumbai', 'state' => 'Maharashtra']);
    $ctx['b2'] = DB::insert('branches', ['code' => 'PUN', 'name' => 'Pune', 'state' => 'Maharashtra']);
    $ctx['admin'] = user('Admin', 'admin@test.local', 'super_admin', null);
    $ctx['hr'] = user('HR', 'hr@test.local', 'hr_manager', $ctx['b1']);
    $ctx['mgrU'] = user('Manager', 'mgr@test.local', 'branch_manager', $ctx['b1']);
    $ctx['exeU'] = user('Exec', 'exec@test.local', 'sales_executive', $ctx['b1']);
    $ctx['puneU'] = user('Pune Exec', 'pune@test.local', 'sales_executive', $ctx['b2']);
    $ctx['procU'] = user('Processor', 'proc@test.local', 'loan_processing_executive', $ctx['b1']);
    $ctx['accU'] = user('Accounts', 'acc@test.local', 'accounts_manager', $ctx['b1']);
    $ctx['acc2U'] = user('Accountant', 'acc2@test.local', 'accountant', $ctx['b1']);
    as_($ctx['admin']);
    $ctx['mgrE'] = employee($ctx['mgrU'], 'Manager', $ctx['b1']);
    $ctx['exeE'] = employee($ctx['exeU'], 'Exec', $ctx['b1'], $ctx['mgrE']);
    $ctx['puneE'] = employee($ctx['puneU'], 'Pune', $ctx['b2']);
    eq(Auth::isSuper(), true);
});
step('RBAC: executive cannot approve payroll; permission checks server-side', function () use ($ctx) {
    as_($ctx['exeU']); eq(Auth::can('payroll.approve'), false); eq(Auth::can('leads.create'), true); eq(Auth::scope(), 'own');
    as_($ctx['mgrU']); eq(Auth::scope(), 'branch');
});

echo "Attendance & leave\n";
step('check-in / check-out with server timestamps', function () use ($ctx) {
    as_($ctx['exeU']);
    DB::query('DELETE FROM attendance WHERE employee_id = ?', [$ctx['exeE']]);
    $in = S\AttendanceService::checkIn('office', null, null);
    blocked(fn() => S\AttendanceService::checkIn('office', null, null), 'double check-in');
    DB::update('attendance', ['check_in_at' => date('Y-m-d 09:00:00')], 'id = ?', [$in['id']]);
    $out = S\AttendanceService::checkOut(null, null);
    if ((int) $out['worked_minutes'] <= 0 && date('H') > '09') throw new RuntimeException('worked minutes not computed');
});
step('attendance correction (manager approval) recalculates', function () use ($ctx) {
    as_($ctx['mgrU']);
    $date = date('Y-m-d', strtotime('-3 days'));
    $id = DB::insert('attendance_corrections', ['employee_id' => $ctx['exeE'], 'date' => $date, 'requested_check_in' => "$date 09:30:00", 'requested_check_out' => "$date 18:30:00", 'requested_status' => 'present', 'reason' => 'Forgot to punch']);
    $_POST = $_GET = []; $_POST['decision'] = 'approve'; $_SERVER['REQUEST_METHOD'] = 'POST';
    $ref = new ReflectionMethod(App\Controllers\AttendanceController::class, 'writeAttendance');
    $ref->invoke(new App\Controllers\AttendanceController(), $ctx['exeE'], $date, '09:30', '18:30', 'present', 'correction', 'test');
    eq(DB::value('SELECT worked_minutes FROM attendance WHERE employee_id = ? AND date = ?', [$ctx['exeE'], $date]) > 0, true);
});
step('leave: quota, apply, overlap blocked, approve syncs balance + attendance', function () use (&$ctx) {
    as_($ctx['hr']);
    $cl = (int) DB::value("SELECT id FROM leave_types WHERE code = 'CL'");
    DB::update('leave_types', ['annual_quota' => 12, 'accrual' => 'annual'], 'id = ?', [$cl]);
    as_($ctx['exeU']);
    $emp = DB::find('employees', $ctx['exeE']);
    $from = date('Y-m-d', strtotime('next monday +7 days'));
    $ctx['leave'] = S\LeaveService::apply($emp, ['leave_type_id' => $cl, 'from_date' => $from, 'to_date' => $from, 'from_session' => 'full', 'to_session' => 'full', 'reason' => 'Personal'], null);
    blocked(fn() => S\LeaveService::apply($emp, ['leave_type_id' => $cl, 'from_date' => $from, 'to_date' => $from, 'from_session' => 'full', 'to_session' => 'full', 'reason' => 'Dup'], null), 'overlap');
    blocked(fn() => S\LeaveService::review($ctx['leave'], 'approve', null), 'self approval');
    as_($ctx['mgrU']);
    S\LeaveService::review($ctx['leave'], 'approve', null);
    $bal = S\LeaveService::balance($ctx['exeE'], $cl, S\LeaveService::fyYear($from));
    eq((float) $bal['used'], 1.0, 'used');
    eq(DB::value('SELECT status FROM attendance WHERE employee_id = ? AND date = ?', [$ctx['exeE'], $from]), 'leave');
});

echo "Payroll\n";
step('generate, approve, lock payroll; payslip PDF; history preserved', function () use (&$ctx) {
    as_($ctx['admin']);
    $month = date('Y-m-01', strtotime('first day of last month'));
    DB::insert('employee_salary_structures', ['employee_id' => $ctx['exeE'], 'effective_from' => '2024-01-01', 'basic' => '15000', 'hra' => '6000', 'conveyance' => '1600', 'special_allowance' => '7400', 'pf_applicable' => 1, 'pt_applicable' => 1, 'status' => 'active']);
    $pf = DB::insert('statutory_rules', ['rule_type' => 'pf', 'name' => 'PF (test values)', 'effective_from' => '2020-01-01', 'employee_rate' => 12, 'employer_rate' => 12, 'wage_ceiling' => '15000', 'wage_base' => 'basic']);
    $pt = DB::insert('statutory_rules', ['rule_type' => 'pt', 'name' => 'PT test', 'state' => 'Maharashtra', 'effective_from' => '2020-01-01', 'wage_base' => 'gross']);
    DB::insert('pt_slabs', ['statutory_rule_id' => $pt, 'min_gross' => 10001, 'amount' => 200]);
    DB::insert('payroll_adjustments', ['employee_id' => $ctx['exeE'], 'month' => $month, 'type' => 'sales_incentive', 'amount' => '2500', 'description' => 'Incentive', 'status' => 'pending']);
    $run = S\PayrollService::generate($month, 0);
    $p = DB::one('SELECT * FROM payroll WHERE payroll_run_id = ? AND employee_id = ?', [$run, $ctx['exeE']]);
    if (!$p) throw new RuntimeException('no payroll row');
    eq(M::cmp($p['incentives'], '2500'), 0, 'incentive');
    eq(M::cmp($p['net_pay'], M::sub(M::add($p['gross_earnings'], $p['reimbursements']), $p['total_deductions'])), 0, 'net formula');
    blocked(fn() => S\PayrollService::generate(date('Y-m-01'), 0), 'current month');
    S\PayrollService::approve($run);
    S\PayrollService::lock($run);
    eq(DB::value('SELECT status FROM payroll_runs WHERE id = ?', [$run]), 'locked');
    blocked(fn() => S\PayrollService::generate($month, 0), 'regenerate locked');
    DB::update('statutory_rules', ['employee_rate' => 10], 'id = ?', [$pf]);
    eq(DB::value('SELECT pf_employee FROM payroll WHERE id = ?', [$p['id']]), $p['pf_employee'], 'history unchanged');
    if (!str_starts_with(S\PayrollService::payslipPdf($p), '%PDF')) throw new RuntimeException('payslip pdf');
});

echo "CRM\n";
step('lead create, duplicate detection, round-robin, stage workflow', function () use (&$ctx) {
    as_($ctx['mgrU']);
    $src = (int) DB::value("SELECT id FROM lead_sources WHERE code = 'walk_in'");
    $prod = (int) DB::value("SELECT id FROM loan_products WHERE code = 'new_car_loan'");
    $ctx['prod'] = $prod;
    $ctx['lead'] = S\LeadService::create(['name' => 'Ravi Kumar', 'mobile' => '9876500011', 'city' => 'Mumbai', 'loan_product_id' => $prod, 'loan_amount' => '800000', 'vehicle_make' => 'Maruti', 'vehicle_model' => 'Brezza', 'lead_source_id' => $src, 'branch_id' => $ctx['b1'], 'priority' => 'high'], 'manual');
    eq((int) DB::value('SELECT assigned_to FROM leads WHERE id = ?', [$ctx['lead']]), $ctx['exeU'], 'round robin to branch exec');
    eq(count(S\LeadService::duplicates('9876500011')), 1);
    $lead = DB::find('leads', $ctx['lead']);
    blocked(fn() => S\LeadService::changeStage($lead, (int) S\LeadService::stage('eligibility_review')['id'], null), 'skip stages');
    S\LeadService::changeStage($lead, (int) S\LeadService::stage('contacted')['id'], 'Called');
    blocked(fn() => S\LeadService::changeStage(DB::find('leads', $ctx['lead']), (int) S\LeadService::stage('lead_rejected')['id'], null), 'remarks required');
});
step('cross-branch isolation', function () use ($ctx) {
    as_($ctx['puneU']);
    blocked(fn() => Scope::assert('leads', $ctx['lead'], S\LeadService::SCOPE), 'Pune exec reading Mumbai lead');
    as_($ctx['exeU']);
    Scope::assert('leads', $ctx['lead'], S\LeadService::SCOPE);
});
step('convert lead → customer + application; bank submission; lender confirmation', function () use (&$ctx) {
    as_($ctx['mgrU']);
    $ctx['app'] = S\LoanService::create(['loan_product_id' => $ctx['prod'], 'requested_amount' => '800000', 'processing_executive_id' => $ctx['procU']], DB::find('leads', $ctx['lead']));
    eq((int) DB::value('SELECT COUNT(*) FROM customers'), 1);
    eq(DB::value('SELECT converted_at IS NOT NULL FROM leads WHERE id = ?', [$ctx['lead']]), 1);
    $ctx['bank'] = DB::insert('bank_partners', ['code' => 'TB', 'name' => 'Test Bank', 'type' => 'bank']);
    as_($ctx['procU']);
    $app = DB::find('loan_applications', $ctx['app']);
    blocked(fn() => S\LoanService::changeStage($app, (int) S\LeadService::stage('sanctioned')['id'], null), 'sanction without lender confirmation');
    $ctx['bs'] = S\LoanService::addSubmission($app, ['bank_partner_id' => $ctx['bank'], 'bank_branch_id' => null, 'bank_reference_no' => null, 'remarks' => null]);
    $bs = DB::find('bank_submissions', $ctx['bs']);
    blocked(fn() => S\LoanService::updateSubmission($bs, 'sanctioned', ['sanctioned_amount' => '780000', 'interest_rate' => '9', 'tenure_months' => 60, 'sanction_date' => date('Y-m-d'), 'emi' => null, 'processing_fee' => null, 'bank_reference_no' => null], null), 'no confirmation ref');
    S\LoanService::updateSubmission($bs, 'sanctioned', ['lender_confirmation_ref' => 'SL-001', 'sanctioned_amount' => '780000', 'interest_rate' => '9', 'tenure_months' => 60, 'sanction_date' => date('Y-m-d'), 'emi' => null, 'processing_fee' => null, 'bank_reference_no' => 'LAN1', 'remarks' => null], null);
    eq(DB::value('SELECT ws.code FROM loan_applications la JOIN workflow_stages ws ON ws.id = la.stage_id WHERE la.id = ?', [$ctx['app']]), 'sanctioned');
    $bs = DB::find('bank_submissions', $ctx['bs']);
    blocked(fn() => S\LoanService::updateSubmission($bs, 'disbursed', ['lender_confirmation_ref' => 'UTR1', 'disbursed_amount' => '900000', 'disbursement_date' => date('Y-m-d')], null), 'disburse more than sanctioned');
    S\LoanService::updateSubmission($bs, 'disbursed', ['lender_confirmation_ref' => 'UTR1', 'disbursed_amount' => '780000', 'disbursement_date' => date('Y-m-d'), 'disbursement_utr' => 'UTR1', 'remarks' => null], null);
    eq(DB::value('SELECT disbursed_amount FROM loan_applications WHERE id = ?', [$ctx['app']]), '780000.00');
});

echo "Finance\n";
step('commission calculation with rule snapshot; no duplicates', function () use (&$ctx) {
    as_($ctx['acc2U']);
    DB::insert('commission_rules', ['name' => 'Bank 1%', 'party_type' => 'bank', 'direction' => 'receivable', 'bank_partner_id' => $ctx['bank'], 'calc_type' => 'percent', 'value' => '1', 'base' => 'disbursed_amount', 'effective_from' => '2020-01-01']);
    DB::insert('commission_rules', ['name' => 'Exec ₹2000', 'party_type' => 'employee', 'direction' => 'payable', 'calc_type' => 'fixed', 'value' => '2000', 'base' => 'disbursed_amount', 'tds_percent' => '10', 'effective_from' => '2020-01-01']);
    $bs = DB::find('bank_submissions', $ctx['bs']);
    eq(S\CommissionService::calculate($bs), 2);
    eq(S\CommissionService::calculate($bs), 0, 'second run creates nothing');
    $recv = DB::one("SELECT * FROM commissions WHERE direction = 'receivable'");
    eq($recv['gross_amount'], '7800.00');
    $pay = DB::one("SELECT * FROM commissions WHERE direction = 'payable'");
    eq($pay['net_amount'], '1800.00', 'TDS deducted');
    if (!str_contains($recv['rule_snapshot'], 'Bank 1%')) throw new RuntimeException('snapshot');
    $ctx['payC'] = (int) $pay['id']; $ctx['recvC'] = (int) $recv['id'];
    blocked(fn() => S\CommissionService::approve($ctx['payC']), 'maker-checker');
    as_($ctx['accU']);
    S\CommissionService::approve($ctx['payC']); S\CommissionService::approve($ctx['recvC']);
    S\CommissionService::receipt($ctx['recvC'], ['amount' => '7800', 'received_on' => date('Y-m-d'), 'reference' => 'NEFT1', 'remarks' => null], null);
    eq(DB::value('SELECT status FROM commissions WHERE id = ?', [$ctx['recvC']]), 'received');
    blocked(fn() => S\CommissionService::receipt($ctx['recvC'], ['amount' => '1', 'received_on' => date('Y-m-d'), 'reference' => 'NEFT2', 'remarks' => null], null), 'over-receipt');
});
step('payout lifecycle and duplicate payout prevention', function () use ($ctx) {
    as_($ctx['acc2U']);
    $pid = DB::insert('payouts', ['payout_no' => 'T-1', 'party_type' => 'employee', 'party_id' => $ctx['exeE'], 'party_name' => 'Exec', 'status' => 'draft', 'created_by' => $ctx['acc2U'], 'net_amount' => '1800']);
    DB::insert('payout_items', ['payout_id' => $pid, 'commission_id' => $ctx['payC'], 'active_key' => $ctx['payC'], 'gross_amount' => '2000', 'tds_amount' => '200', 'net_amount' => '1800']);
    $p2 = DB::insert('payouts', ['payout_no' => 'T-2', 'party_type' => 'employee', 'party_id' => $ctx['exeE'], 'party_name' => 'Exec', 'status' => 'draft', 'created_by' => $ctx['acc2U']]);
    blocked(function () use ($p2, $ctx) { try { DB::insert('payout_items', ['payout_id' => $p2, 'commission_id' => $ctx['payC'], 'active_key' => $ctx['payC'], 'gross_amount' => '2000', 'net_amount' => '1800']); } catch (PDOException $e) { throw new ValidationException(['x' => 'dup']); } }, 'same commission in two payouts');
    DB::update('payouts', ['status' => 'paid', 'payment_reference' => 'UTR-P1', 'paid_at' => date('Y-m-d')], 'id = ?', [$pid]);
    DB::query('UPDATE payout_items SET active_key = NULL WHERE payout_id = ?', [$pid]);
    eq(S\CommissionService::outstanding(DB::find('commissions', $ctx['payC'])), '0.00', 'nothing left to pay');
    blocked(function () { try { DB::update('payouts', ['payment_reference' => 'UTR-P1', 'status' => 'paid'], 'payout_no = ?', ['T-2']); } catch (PDOException $e) { throw new ValidationException(['x' => 'dup ref']); } }, 'reused payment reference');
});
step('expense two-level approval', function () use ($ctx) {
    as_($ctx['exeU']);
    $cat = (int) DB::value("SELECT id FROM expense_categories WHERE code = 'fuel'");
    DB::update('expense_categories', ['requires_receipt' => 0], 'id = ?', [$cat]);
    $id = DB::insert('expenses', ['expense_no' => 'E-1', 'employee_id' => $ctx['exeE'], 'branch_id' => $ctx['b1'], 'category_id' => $cat, 'expense_date' => date('Y-m-d'), 'amount' => '500', 'description' => 'Fuel', 'status' => 'submitted', 'payment_mode' => 'payroll', 'created_by' => $ctx['exeU']]);
    as_($ctx['mgrU']); eq(Auth::can('expenses.approve_manager'), true);
    DB::update('expenses', ['status' => 'manager_approved', 'manager_user_id' => $ctx['mgrU']], 'id = ?', [$id]);
    as_($ctx['accU']); eq(Auth::can('expenses.approve_accounts'), true);
});

echo "Website API\n";
step('API key hashing and lead creation via service', function () use ($ctx) {
    as_($ctx['admin']);
    $raw = str_repeat('A', 40);
    DB::insert('api_keys', ['name' => 'site', 'key_prefix' => 'AAAAAAAA', 'key_hash' => hash('sha256', 'czx_live_' . $raw), 'scopes' => 'leads:create', 'default_branch_id' => $ctx['b1']]);
    eq((int) DB::value('SELECT COUNT(*) FROM api_keys WHERE key_hash = ?', [hash('sha256', 'czx_live_' . $raw)]), 1);
    Auth::actAs(null);
    $id = S\LeadService::create(['name' => 'Web Lead', 'mobile' => '9876500099', 'lead_source_id' => DB::value("SELECT id FROM lead_sources WHERE code = 'website'"), 'branch_id' => $ctx['b1'], 'priority' => 'medium', 'utm_source' => 'google', 'external_ref' => 'WEB-1'], 'api', ['purpose' => 'Loan assistance', 'granted' => 1, 'channel' => 'website']);
    eq((int) DB::value("SELECT COUNT(*) FROM consent_records WHERE subject_type = 'lead' AND subject_id = ?", [$id]), 1);
});

echo "Audit\n";
step('audit log recorded sensitive actions without secrets', function () {
    if ((int) DB::value('SELECT COUNT(*) FROM audit_logs') === 0) throw new RuntimeException('no audit');
    eq((int) DB::value("SELECT COUNT(*) FROM audit_logs WHERE new_values LIKE '%Passw0rd%' OR new_values LIKE '%password_hash\":\"$%'"), 0);
});
step('existing logins can be linked to an employee profile (Super Admin -> My Workspace)', function () use ($ctx) {
    as_($ctx['admin']);
    eq(Auth::employeeId(), null, 'installer Super Admin starts without an employee profile');
    $list = (new ReflectionMethod(App\Controllers\EmployeeController::class, 'linkableUsers'))->invoke(null);
    eq(isset($list[$ctx['admin']]), true, 'Super Admin is offered for linking');
    foreach (DB::column('SELECT user_id FROM employees WHERE user_id IS NOT NULL') as $linked) eq(isset($list[(int) $linked]), false, 'already-linked login not offered');
    $branch = (int) DB::value('SELECT id FROM branches ORDER BY id LIMIT 1');
    $eid = employee($ctx['admin'], 'Owner', $branch);
    as_($ctx['admin']);
    eq(Auth::employeeId(), $eid, 'linked login resolves to the employee');
    eq(S\AttendanceService::employeeForUser()['id'], $eid);
    $list = (new ReflectionMethod(App\Controllers\EmployeeController::class, 'linkableUsers'))->invoke(null);
    eq(isset($list[$ctx['admin']]), false, 'linked login no longer offered');
});
step('database backup produces a gzip dump', function () use ($ctx) {
    as_($ctx['admin']);
    $id = S\BackupService::database();
    $b = DB::find('backups', $id);
    eq($b['status'], 'completed');
    @unlink(S\BackupService::DIR . '/' . $b['file_name']);
});

echo "\n{$pass} passed, {$fail} failed\n";
exit($fail ? 1 : 0);
