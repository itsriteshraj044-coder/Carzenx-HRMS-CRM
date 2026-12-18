<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Audit;
use App\Core\Auth;
use App\Core\Crypto;
use App\Core\DB;
use App\Core\HttpException;
use App\Core\Money as M;
use App\Core\Request;
use App\Core\Response;
use App\Core\Scope;
use App\Core\ValidationException;
use App\Core\Validator;
use App\Core\View;
use App\Services\Exporter;
use App\Services\PayrollService;

final class PayrollController extends Controller
{
    private const EMP_SCOPE = ['branch' => 'branch_id', 'employee' => 'id'];

    public function index(): void
    {
        $runs = DB::all('SELECT r.*, b.name AS branch, u.name AS generated_name FROM payroll_runs r LEFT JOIN branches b ON b.id = r.branch_key LEFT JOIN users u ON u.id = r.generated_by ORDER BY r.month DESC, r.id DESC LIMIT 60');
        if (Auth::scope() !== 'company') $runs = array_values(array_filter($runs, fn($r) => (int) $r['branch_key'] === 0 ? false : in_array((int) $r['branch_key'], Auth::branchIds(), true)));
        $gen = '';
        if (can('payroll.create')) {
            $months = [];
            for ($i = 1; $i <= 12; $i++) { $m = date('Y-m-01', strtotime(date('Y-m-01') . " -{$i} month")); $months[$m] = date('F Y', strtotime($m)); }
            $gen = '<div class="card mb-5"><div class="card-header"><h2 class="card-title">Generate payroll</h2><span class="text-xs text-ink-500">Uses attendance, approved leave, salary structures, adjustments, advances, approved reimbursements and statutory rules effective for the month.</span></div><div class="card-body">'
                . '<form method="post" action="' . e(url('/payroll/generate')) . '" data-ajax class="grid gap-3 sm:grid-cols-4">' . csrf_field()
                . form_field('month', ['label' => 'Month', 'type' => 'select', 'required' => true], array_key_first($months), $months)
                . form_field('branch_id', ['label' => 'Branch', 'type' => 'select', 'placeholder_option' => 'All branches (company run)'], null, Scope::allowedBranches())
                . '<div class="flex items-end sm:col-span-2"><button class="btn-primary" type="submit" data-confirm="Generate (or regenerate) the draft payroll for this month?">' . icon('calculator') . 'Generate draft</button></div></form></div></div>';
        }
        $body = data_table($runs, [
            'month' => ['Month', fn($r) => '<span class="font-semibold">' . e(date('F Y', strtotime($r['month']))) . '</span>'],
            'branch' => ['Scope', fn($r) => e($r['branch'] ?? 'All branches')],
            'emps' => ['Employees', fn($r) => (int) $r['employee_count']],
            'gross' => ['Gross', fn($r) => e(money($r['total_gross']))],
            'net' => ['Net payable', fn($r) => '<strong>' . e(money($r['total_net'])) . '</strong>'],
            'status' => ['Status', fn($r) => badge($r['status'])],
        ], fn($r) => '/payroll/runs/' . $r['id'], 'runs', empty_state('No payroll runs yet', 'Configure salary structures and statutory rules, then generate a draft.', 'indian-rupee'));
        $actions = (can('payroll.salary') ? btn_link('Advances & loans', '/salary-advances', 'hand-coins') : '') . (can('payroll.create') ? btn_link('Adjustments', '/payroll-adjustments', 'sliders-horizontal') : '') . (can('payroll.configure') ? btn_link('Statutory rules', '/statutory-rules', 'scale') : '');
        $this->list('Payroll', $body, ['actions' => $actions, 'before' => $gen, 'crumbs' => ['Payroll' => null]]);
    }

    public function run(int $id): void
    {
        $run = $this->findRun($id);
        [$w, $p] = Scope::where('e', self::EMP_SCOPE);
        $rows = DB::all("SELECT p.*, e.employee_code, e.first_name, e.last_name FROM payroll p JOIN employees e ON e.id = p.employee_id WHERE p.payroll_run_id = ? AND {$w} ORDER BY e.first_name", [$id, ...$p]);
        $kpis = '<div class="mb-5 grid grid-cols-2 gap-3 lg:grid-cols-4">' . kpi_card('Employees', (string) $run['employee_count'], 'users') . kpi_card('Gross', money_short($run['total_gross']), 'trending-up', 'violet')
            . kpi_card('Deductions', money_short($run['total_deductions']), 'circle-minus', 'amber') . kpi_card('Net payable', money_short($run['total_net']), 'wallet', 'green', 'Employer contributions ' . money($run['total_employer_contrib'])) . '</div>';
        if ($run['notes']) $kpis .= '<div class="mb-5 rounded-xl border border-amber-200 bg-amber-50 p-3 text-sm text-amber-800 dark:border-amber-500/30 dark:bg-amber-500/10 dark:text-amber-200">' . e($run['notes']) . '</div>';
        $pay = '';
        if (can('payroll.pay') && in_array($run['status'], ['approved', 'locked', 'paid'], true) && array_filter($rows, fn($r) => $r['payment_status'] !== 'paid')) {
            $pay = '<div class="border-t border-ink-100 p-4 dark:border-ink-800"><h2 class="mb-1 text-sm font-semibold">Record salary payment</h2><p class="mb-3 text-xs text-ink-500">Marks all unpaid rows (or only the ticked rows) as paid with the bank reference.</p>'
                . '<form method="post" action="' . e(url('/payroll/runs/' . $id . '/payments')) . '" data-ajax data-on-success="reload" class="grid gap-3 sm:grid-cols-4">' . csrf_field() . '<input type="hidden" name="ids" data-bulk-ids>'
                . form_field('payment_date', ['label' => 'Payment date', 'type' => 'date', 'required' => true], date('Y-m-d')) . form_field('payment_reference', ['label' => 'Bank batch / UTR reference', 'required' => true])
                . '<div class="flex items-end"><button class="btn-primary" type="submit" data-confirm="Record these salary payments?">Record payment</button></div></form></div>';
        }
        $body = '<div data-bulk-scope>' . data_table($rows, [
            'sel' => ['<input type="checkbox" class="checkbox" data-bulk-all aria-label="Select all">', fn($r) => $r['payment_status'] !== 'paid' ? '<input type="checkbox" class="checkbox" value="' . (int) $r['id'] . '" data-bulk-item aria-label="Select">' : ''],
            'emp' => ['Employee', fn($r) => '<span class="font-semibold">' . e(trim($r['first_name'] . ' ' . $r['last_name'])) . '</span><div class="text-xs text-ink-500">' . e($r['employee_code']) . '</div>'],
            'days' => ['Paid / LOP', fn($r) => e((float) $r['paid_days'] . ' / ' . (float) $r['lop_days'])],
            'gross' => ['Gross', fn($r) => e(money($r['gross_earnings']))],
            'ded' => ['Deductions', fn($r) => e(money($r['total_deductions']))],
            'net' => ['Net', fn($r) => '<strong>' . e(money($r['net_pay'])) . '</strong>'],
            'pay' => ['Payment', fn($r) => badge($r['payment_status'] === 'paid' ? 'paid' : 'pending', humanize($r['payment_status'])) . ($r['payment_reference'] ? '<div class="text-xs text-ink-500">' . e($r['payment_reference']) . '</div>' : '')],
        ], fn($r) => '/payroll/' . $r['id'], 'prun', empty_state('No employees in this run', 'Employees need an effective salary structure.', 'users')) . $pay . '</div>';
        $act = '';
        if ($run['status'] === 'draft') {
            if (can('payroll.create')) $act .= post_button('Regenerate', '/payroll/runs/' . $id . '/action', 'btn-secondary', 'refresh-cw', ['fields' => ['action' => 'regenerate'], 'confirm' => 'Recalculate this draft with the latest attendance, leave and adjustments?'])
                . post_button('Discard', '/payroll/runs/' . $id . '/action', 'btn-ghost text-red-600', 'trash-2', ['fields' => ['action' => 'discard'], 'confirm' => 'Discard this draft payroll?', 'danger' => true]);
            if (can('payroll.approve')) $act .= post_button('Approve', '/payroll/runs/' . $id . '/action', 'btn-success', 'check', ['fields' => ['action' => 'approve'], 'confirm' => 'Approve payroll? Adjustments and advance recoveries are applied and attendance for the month is frozen.']);
        } elseif ($run['status'] === 'approved' && can('payroll.lock')) {
            $act .= post_button('Lock & issue payslips', '/payroll/runs/' . $id . '/action', 'btn-primary', 'lock', ['fields' => ['action' => 'lock'], 'confirm' => 'Lock this payroll? Payslips are issued and the run can no longer change.']);
        }
        if (can('payroll.export')) $act .= export_menu('/payroll/runs/' . $id . '/export') . (in_array($run['status'], ['approved', 'locked', 'paid'], true) && (can('payroll.pay') || can('employees.sensitive')) ? btn_link('Bank statement', '/payroll/runs/' . $id . '/bank-statement', 'landmark') : '');
        $this->list('Payroll · ' . date('F Y', strtotime($run['month'])), $body, ['subtitle' => ($run['branch'] ?? 'All branches') . ' · ' . humanize($run['status']), 'actions' => $act, 'before' => $kpis, 'crumbs' => ['Payroll' => '/payroll', date('F Y', strtotime($run['month'])) => null]]);
    }

    public function generate(): void
    {
        $month = Request::str('month');
        if (!strtotime($month)) throw ValidationException::one('month', 'Select a month.');
        $branch = Request::int('branch_id');
        if ($branch && !array_key_exists($branch, Scope::allowedBranches())) throw new HttpException(403);
        if (!$branch && Auth::scope() !== 'company') throw ValidationException::one('branch_id', 'Select your branch.');
        $id = PayrollService::generate($month, $branch);
        Response::success('Draft payroll generated.', '/payroll/runs/' . $id);
    }

    private function findRun(int $id, bool $lock = false): array
    {
        $r = DB::one('SELECT r.*, b.name AS branch FROM payroll_runs r LEFT JOIN branches b ON b.id = r.branch_key WHERE r.id = ?' . ($lock ? ' FOR UPDATE' : ''), [$id]) ?? throw new HttpException(404);
        if (Auth::scope() !== 'company' && !in_array((int) $r['branch_key'], Auth::branchIds(), true)) throw new HttpException(404);
        return $r;
    }

    public function runAction(int $id): void
    {
        $a = Request::str('action');
        $perm = ['approve' => 'payroll.approve', 'lock' => 'payroll.lock', 'discard' => 'payroll.create', 'regenerate' => 'payroll.create'][$a] ?? throw ValidationException::one('action', 'Unknown action.');
        Auth::authorize($perm);
        $run = $this->findRun($id);
        if ($a === 'approve') PayrollService::approve($id);
        elseif ($a === 'lock') PayrollService::lock($id);
        elseif ($a === 'discard') PayrollService::cancelDraft($id);
        else PayrollService::generate($run['month'], (int) $run['branch_key']);
        Response::success(match ($a) { 'approve' => 'Payroll approved.', 'lock' => 'Payroll locked and payslips issued.', 'discard' => 'Draft discarded.', default => 'Draft regenerated.' }, $a === 'discard' ? '/payroll' : '/payroll/runs/' . $id);
    }

    public function show(int $id): void
    {
        $p = $this->payroll($id);
        $emp = DB::one('SELECT * FROM employees WHERE id = ?', [$p['employee_id']]);
        $items = DB::all('SELECT * FROM payroll_items WHERE payroll_id = ?', [$id]);
        $lines = fn($list) => implode('', array_map(fn($x) => M::isZero($x[1]) ? '' : '<div class="flex justify-between py-1"><span class="text-muted">' . e($x[0]) . '</span><span class="tabular-nums">' . e(money($x[1])) . '</span></div>', $list));
        $html = '<div class="grid gap-5 lg:grid-cols-3"><div class="card"><div class="card-header"><h2 class="card-title">Attendance basis</h2></div><div class="card-body text-sm">'
            . $lines([['Days in month', (string) $p['days_in_month']], ['Paid days', $p['paid_days']], ['LOP days', $p['lop_days']], ['Present', $p['present_days']], ['Leave', $p['leave_days']], ['Holidays', (string) $p['holidays']], ['Weekly offs', (string) $p['weekly_offs']]])
            . '</div></div><div class="card"><div class="card-header"><h2 class="card-title">Earnings</h2></div><div class="card-body text-sm">' . $lines([['Basic', $p['basic']], ['HRA', $p['hra']], ['Conveyance', $p['conveyance']], ['Special allowance', $p['special_allowance']], ['Other', $p['other_earnings']], ['Overtime', $p['overtime_pay']], ['Incentives', $p['incentives']], ['Bonus', $p['bonus']]])
            . '<div class="mt-2 flex justify-between border-t border-ink-100 pt-2 font-semibold dark:border-ink-800"><span>Gross</span><span>' . e(money($p['gross_earnings'])) . '</span></div>' . (M::isZero($p['reimbursements']) ? '' : '<div class="flex justify-between py-1"><span class="text-muted">Reimbursements</span><span>' . e(money($p['reimbursements'])) . '</span></div>') . '</div></div>'
            . '<div class="card"><div class="card-header"><h2 class="card-title">Deductions</h2></div><div class="card-body text-sm">' . $lines([['PF', $p['pf_employee']], ['ESI', $p['esi_employee']], ['Professional tax', $p['professional_tax']], ['TDS', $p['tds']], ['Advance', $p['advance_recovery']], ['Loan', $p['loan_recovery']], ['Other', $p['other_deductions']]])
            . '<div class="mt-2 flex justify-between border-t border-ink-100 pt-2 font-semibold dark:border-ink-800"><span>Total</span><span>' . e(money($p['total_deductions'])) . '</span></div><div class="mt-3 rounded-lg bg-brand-50 p-3 text-center dark:bg-brand-500/10"><div class="text-xs text-ink-500">Net pay</div><div class="text-2xl font-bold text-brand-700 dark:text-brand-300">' . e(money($p['net_pay'])) . '</div></div></div></div></div>'
            . ($p['rules_snapshot'] ? '<div class="card mt-5"><div class="card-header"><h2 class="card-title">Rules applied (snapshot)</h2></div><div class="card-body whitespace-pre-line text-sm text-ink-600 dark:text-ink-300">' . e($p['rules_snapshot']) . '</div></div>' : '')
            . ($items ? '<div class="card mt-5"><div class="card-header"><h2 class="card-title">Line items</h2></div>' . data_table($items, ['label' => ['Item', fn($i) => e($i['label'])], 'type' => ['Type', fn($i) => e(humanize($i['item_type']))], 'amt' => ['Amount', fn($i) => e(money($i['amount']))]]) . '</div>' : '');
        View::show('generic/list', ['title' => trim($emp['first_name'] . ' ' . $emp['last_name']) . ' · ' . date('F Y', strtotime($p['month'])), 'body' => '', 'before' => $html,
            'actions' => btn_link('Payslip PDF', '/payroll/' . $id . '/payslip', 'file-down', 'btn-primary'), 'subtitle' => 'Payment: ' . humanize($p['payment_status']) . ($p['payment_reference'] ? ' · Ref ' . $p['payment_reference'] : ''),
            'crumbs' => can('payroll.view') ? ['Payroll' => '/payroll', date('F Y', strtotime($p['month'])) => '/payroll/runs/' . $p['payroll_run_id'], $emp['employee_code'] => null] : ['My payslips' => '/me/payslips', date('F Y', strtotime($p['month'])) => null]]);
    }

    private function payroll(int $id): array
    {
        $p = DB::one('SELECT p.*, r.status AS run_status FROM payroll p JOIN payroll_runs r ON r.id = p.payroll_run_id WHERE p.id = ?', [$id]) ?? throw new HttpException(404);
        if ((int) $p['employee_id'] === Auth::employeeId()) {
            if (!in_array($p['run_status'], ['locked', 'paid'], true)) throw new HttpException(404); // employees see finalised payslips only
        } else {
            Auth::authorize('payroll.view');
            Scope::assert('employees', (int) $p['employee_id'], self::EMP_SCOPE);
        }
        return $p;
    }

    public function payslip(int $id): void
    {
        $p = $this->payroll($id);
        Audit::log('download', 'payslips', $id);
        $emp = DB::value('SELECT employee_code FROM employees WHERE id = ?', [$p['employee_id']]);
        Response::stream(PayrollService::payslipPdf($p), 'payslip-' . $emp . '-' . substr($p['month'], 0, 7) . '.pdf', 'application/pdf', Request::int('inline') === 1);
    }

    public function mine(): void
    {
        $eid = Auth::employeeId() ?? throw ValidationException::one('employee', 'Your login is not linked to an employee profile.');
        $rows = DB::all("SELECT p.*, s.payslip_no FROM payroll p JOIN payroll_runs r ON r.id = p.payroll_run_id LEFT JOIN payslips s ON s.payroll_id = p.id WHERE p.employee_id = ? AND r.status IN ('locked','paid') ORDER BY p.month DESC", [$eid]);
        $body = data_table($rows, [
            'month' => ['Month', fn($r) => '<span class="font-semibold">' . e(date('F Y', strtotime($r['month']))) . '</span><div class="text-xs text-ink-500">' . e($r['payslip_no'] ?? '') . '</div>'],
            'gross' => ['Gross', fn($r) => e(money($r['gross_earnings']))],
            'ded' => ['Deductions', fn($r) => e(money($r['total_deductions']))],
            'net' => ['Net pay', fn($r) => '<strong>' . e(money($r['net_pay'])) . '</strong>'],
            'pay' => ['Payment', fn($r) => badge($r['payment_status'] === 'paid' ? 'paid' : 'pending', humanize($r['payment_status']))],
            'dl' => ['', fn($r) => '<a class="btn-secondary btn-sm" href="' . e(url('/payroll/' . $r['id'] . '/payslip')) . '">' . icon('download') . 'PDF</a>'],
        ], fn($r) => '/payroll/' . $r['id'], 'ps', empty_state('No payslips yet', 'Payslips appear here once payroll for a month is finalised.', 'file-text'));
        $this->list('My payslips', $body, ['crumbs' => ['My workspace' => '/me', 'Payslips' => null]]);
    }

    public function salaryForm(int $id): void
    {
        $emp = Scope::assert('employees', $id, self::EMP_SCOPE);
        $cur = PayrollService::structureFor($id, date('Y-m-01')) ?? [];
        $cur['effective_from'] = date('Y-m-01');
        $this->form('Salary structure — ' . trim($emp['first_name'] . ' ' . $emp['last_name']), '/employees/' . $id . '/salary', [
            'effective_from' => ['label' => 'Effective from', 'type' => 'date', 'required' => true],
            'ctc_annual' => ['label' => 'Annual CTC (₹)', 'type' => 'money'],
            'basic' => ['label' => 'Basic (monthly ₹)', 'type' => 'money', 'required' => true, 'section' => 'Monthly earnings'],
            'hra' => ['label' => 'HRA', 'type' => 'money', 'required' => true, 'default' => '0'],
            'conveyance' => ['label' => 'Conveyance allowance', 'type' => 'money', 'required' => true, 'default' => '0'],
            'special_allowance' => ['label' => 'Special allowance', 'type' => 'money', 'required' => true, 'default' => '0'],
            'other_earnings' => ['label' => 'Other fixed earnings', 'type' => 'money', 'required' => true, 'default' => '0'],
            'other_deductions' => ['label' => 'Other fixed deductions', 'type' => 'money', 'required' => true, 'default' => '0', 'section' => 'Deductions & statutory'],
            'tds_monthly' => ['label' => 'Monthly TDS (as computed by accounts)', 'type' => 'money', 'required' => true, 'default' => '0'],
            'overtime_hourly_rate' => ['label' => 'Overtime hourly rate (₹)', 'type' => 'money'],
            'pf_applicable' => ['label' => 'PF applicable', 'type' => 'bool'],
            'esi_applicable' => ['label' => 'ESI applicable', 'type' => 'bool'],
            'pt_applicable' => ['label' => 'Professional tax applicable', 'type' => 'bool'],
            'notes' => ['label' => 'Notes', 'type' => 'textarea'],
        ], $cur, ['submit' => 'Save structure', 'intro' => '<p class="mb-4 text-sm text-ink-500">Saving creates a new version from the effective date. Earlier structures and finalised payroll are preserved unchanged.</p>']);
    }

    public function saveSalary(int $id): void
    {
        Scope::assert('employees', $id, self::EMP_SCOPE);
        $this->denySelf($id, 'basic', 'change the salary structure');
        $d = Validator::validate(Request::all(), ['effective_from' => 'required|date', 'ctc_annual' => 'nullable|money', 'basic' => 'required|money', 'hra' => 'required|money', 'conveyance' => 'required|money', 'special_allowance' => 'required|money',
            'other_earnings' => 'required|money', 'other_deductions' => 'required|money', 'tds_monthly' => 'required|money', 'overtime_hourly_rate' => 'nullable|money', 'pf_applicable' => 'bool', 'esi_applicable' => 'bool', 'pt_applicable' => 'bool', 'notes' => 'nullable|len:500']);
        $locked = DB::value("SELECT MAX(p.month) FROM payroll p JOIN payroll_runs r ON r.id = p.payroll_run_id WHERE p.employee_id = ? AND r.status IN ('approved','locked','paid')", [$id]);
        if ($locked && $d['effective_from'] <= date('Y-m-t', strtotime($locked))) throw ValidationException::one('effective_from', 'Payroll is finalised up to ' . date('F Y', strtotime($locked)) . '. Choose a later effective date; use adjustments for arrears.');
        DB::transaction(function () use ($id, $d) {
            if (DB::value('SELECT COUNT(*) FROM employee_salary_structures WHERE employee_id = ? AND effective_from >= ?', [$id, $d['effective_from']])) {
                DB::query('DELETE FROM employee_salary_structures WHERE employee_id = ? AND effective_from >= ? AND id NOT IN (SELECT salary_structure_id FROM payroll WHERE salary_structure_id IS NOT NULL)', [$id, $d['effective_from']]);
            }
            DB::query("UPDATE employee_salary_structures SET effective_to = DATE_SUB(?, INTERVAL 1 DAY), status = 'superseded' WHERE employee_id = ? AND (effective_to IS NULL OR effective_to >= ?) AND effective_from < ?", [$d['effective_from'], $id, $d['effective_from'], $d['effective_from']]);
            $sid = DB::insert('employee_salary_structures', $d + ['employee_id' => $id, 'status' => 'active', 'created_by' => Auth::id()]);
            DB::insert('employee_events', ['employee_id' => $id, 'event_type' => 'salary_revised', 'title' => 'Salary structure updated', 'effective_date' => $d['effective_from'], 'to_value' => 'Monthly gross ' . M::format(M::add($d['basic'], $d['hra'], $d['conveyance'], $d['special_allowance'], $d['other_earnings'])), 'created_by' => Auth::id(), 'created_at' => date('Y-m-d H:i:s')]);
            Audit::log('salary_structure', 'employees', $id, null, $d + ['structure_id' => $sid]);
        });
        Response::success('Salary structure saved.', '/employees/' . $id . '#salary');
    }

    public function exportRun(int $id): void
    {
        $run = $this->findRun($id);
        $rows = [];
        foreach (DB::query('SELECT p.*, e.employee_code, e.first_name, e.last_name FROM payroll p JOIN employees e ON e.id = p.employee_id WHERE p.payroll_run_id = ? ORDER BY e.employee_code', [$id]) as $p) {
            $rows[] = [$p['employee_code'], trim($p['first_name'] . ' ' . $p['last_name']), $p['paid_days'], $p['lop_days'], $p['basic'], $p['hra'], $p['conveyance'], $p['special_allowance'], $p['other_earnings'], $p['overtime_pay'], $p['incentives'], $p['bonus'], $p['gross_earnings'],
                $p['pf_employee'], $p['esi_employee'], $p['professional_tax'], $p['tds'], $p['advance_recovery'], $p['loan_recovery'], $p['other_deductions'], $p['total_deductions'], $p['reimbursements'], $p['net_pay'], $p['pf_employer'], $p['esi_employer'], $p['payment_status'], $p['payment_reference']];
        }
        Audit::log('export', 'payroll', $id);
        Exporter::send(Request::str('format', 'xlsx'), 'Payroll ' . date('M Y', strtotime($run['month'])), ['Code', 'Employee', 'Paid days', 'LOP', 'Basic', 'HRA', 'Conveyance', 'Special', 'Other', 'Overtime', 'Incentives', 'Bonus', 'Gross', 'PF', 'ESI', 'PT', 'TDS', 'Advance', 'Loan', 'Other ded.', 'Total ded.', 'Reimb.', 'Net pay', 'PF (employer)', 'ESI (employer)', 'Payment', 'Reference'], $rows);
    }

    public function bankStatement(int $id): void
    {
        $run = $this->findRun($id);
        if (!in_array($run['status'], ['approved', 'locked', 'paid'], true)) throw ValidationException::one('status', 'Approve the payroll before exporting the bank statement.');
        if (!Auth::can('payroll.pay') && !Auth::can('employees.sensitive')) throw new HttpException(403, 'Bank statements contain account numbers and need payroll payment rights.');
        $rows = [];
        foreach (DB::query("SELECT p.net_pay, e.employee_code, e.first_name, e.last_name, e.bank_name, e.bank_account_enc, e.bank_ifsc FROM payroll p JOIN employees e ON e.id = p.employee_id WHERE p.payroll_run_id = ? AND p.payment_status <> 'paid' AND p.net_pay > 0 ORDER BY e.employee_code", [$id]) as $p) {
            $rows[] = [$p['employee_code'], trim($p['first_name'] . ' ' . $p['last_name']), $p['bank_name'], Crypto::decrypt($p['bank_account_enc']) ?? 'MISSING', $p['bank_ifsc'], $p['net_pay'], 'Salary ' . date('M Y', strtotime($run['month']))];
        }
        Audit::log('bank_statement', 'payroll', $id, null, ['rows' => count($rows)], 'Bank payment file with account numbers exported');
        Exporter::send(Request::str('format', 'csv'), 'Salary bank statement ' . date('M Y', strtotime($run['month'])), ['Employee code', 'Beneficiary name', 'Bank', 'Account number', 'IFSC', 'Amount', 'Narration'], $rows);
    }

    public function recordPayments(int $id): void
    {
        $run = $this->findRun($id);
        if (!in_array($run['status'], ['approved', 'locked', 'paid'], true)) throw ValidationException::one('status', 'Approve the payroll first.');
        $d = Validator::validate(Request::all(), ['payment_date' => 'required|date', 'payment_reference' => 'required|len:100']);
        $ids = array_filter(array_map('intval', explode(',', Request::str('ids'))));
        DB::transaction(function () use ($id, $d, $ids) {
            $sql = "UPDATE payroll SET payment_status = 'paid', payment_date = ?, payment_reference = ? WHERE payroll_run_id = ? AND payment_status <> 'paid'";
            $p = [$d['payment_date'], $d['payment_reference'], $id];
            if ($ids) { $sql .= ' AND id IN (' . DB::in($ids) . ')'; array_push($p, ...$ids); }
            $n = DB::query($sql, $p)->rowCount();
            if (!$n) throw ValidationException::one('payment_reference', 'No unpaid rows selected.');
            DB::query("UPDATE expenses SET status = 'paid', paid_at = ?, payment_reference = ? WHERE payroll_id IN (SELECT id FROM payroll WHERE payroll_run_id = ? AND payment_status = 'paid') AND status = 'accounts_approved'", [$d['payment_date'], $d['payment_reference'], $id]);
            DB::query("UPDATE reimbursements r JOIN expenses x ON x.id = r.expense_id SET r.status = 'paid', r.paid_at = ?, r.payment_reference = ?, r.payroll_id = x.payroll_id WHERE x.payroll_id IN (SELECT id FROM payroll WHERE payroll_run_id = ? AND payment_status = 'paid') AND r.status = 'pending'", [$d['payment_date'], $d['payment_reference'], $id]);
            if (!DB::value("SELECT COUNT(*) FROM payroll WHERE payroll_run_id = ? AND payment_status <> 'paid'", [$id]) && DB::value("SELECT status FROM payroll_runs WHERE id = ?", [$id]) === 'locked') {
                DB::update('payroll_runs', ['status' => 'paid'], 'id = ?', [$id]);
            }
            Audit::log('payment', 'payroll', $id, null, $d + ['rows' => $n]);
        });
        Response::success('Salary payments recorded.', '/payroll/runs/' . $id);
    }
}
