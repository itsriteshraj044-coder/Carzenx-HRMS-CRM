<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Audit;
use App\Core\Auth;
use App\Core\DB;
use App\Core\Money as M;
use App\Core\Notifier;
use App\Core\Numbering;
use App\Core\ValidationException;

/**
 * Monthly payroll. Every amount is computed with bcmath and stored on the payroll row together
 * with the rules used, so approved / locked payroll never changes when settings change later.
 */
final class PayrollService
{
    public static function structureFor(int $employeeId, string $monthStart): ?array
    {
        $monthEnd = date('Y-m-t', strtotime($monthStart));
        return DB::one('SELECT * FROM employee_salary_structures WHERE employee_id = ? AND effective_from <= ? AND (effective_to IS NULL OR effective_to >= ?) ORDER BY effective_from DESC, id DESC LIMIT 1', [$employeeId, $monthEnd, $monthStart]);
    }

    /**
     * Salary structure to pay a month with. When the structure changes inside the month (revision, or a
     * structure that ends mid-month) every pay component is weighted by the calendar days each version was
     * in effect, instead of paying the whole month at the newest rate. Flags, TDS and the overtime rate come
     * from the newest version.
     */
    public static function monthStructure(int $employeeId, string $monthStart): ?array
    {
        $monthEnd = date('Y-m-t', strtotime($monthStart));
        $rows = DB::all('SELECT * FROM employee_salary_structures WHERE employee_id = ? AND effective_from <= ? AND (effective_to IS NULL OR effective_to >= ?) ORDER BY effective_from ASC, id ASC', [$employeeId, $monthEnd, $monthStart]);
        if (count($rows) <= 1) return $rows[0] ?? null;
        $days = [];
        for ($d = $monthStart; $d <= $monthEnd; $d = date('Y-m-d', strtotime($d . ' +1 day'))) {
            $owner = null;
            foreach ($rows as $i => $r) if ($r['effective_from'] <= $d && ($r['effective_to'] === null || $r['effective_to'] >= $d)) $owner = $i; // newest version wins
            if ($owner !== null) $days[$owner] = ($days[$owner] ?? 0) + 1;
        }
        $latest = $rows[array_key_last($rows)];
        if (count($days) <= 1) return $rows[array_key_first($days)] ?? $latest;
        $covered = (string) array_sum($days);
        $blend = $latest;
        foreach (['basic', 'hra', 'conveyance', 'special_allowance', 'other_earnings', 'other_deductions'] as $k) {
            $num = '0';
            foreach ($days as $i => $n) $num = M::add($num, M::mul($rows[$i][$k], (string) $n));
            $blend[$k] = M::div($num, $covered, 6);
        }
        $blend['_proration'] = 'Salary revised in month, pro-rated by days: ' . implode(', ', array_map(fn($i, $n) => 'structure #' . $rows[$i]['id'] . ' × ' . $n . 'd', array_keys($days), $days));
        return $blend;
    }

    private static function rule(string $type, string $month, ?string $state = null): ?array
    {
        $sql = 'SELECT * FROM statutory_rules WHERE rule_type = ? AND is_active = 1 AND effective_from <= ? AND (effective_to IS NULL OR effective_to >= ?)';
        $p = [$type, date('Y-m-t', strtotime($month)), $month];
        if ($type === 'pt') { $sql .= ' AND (state = ? OR state IS NULL) ORDER BY state IS NULL, effective_from DESC'; $p[] = $state; }
        else $sql .= ' ORDER BY effective_from DESC';
        return DB::one($sql . ' LIMIT 1', $p);
    }

    /** Generates (or regenerates a draft) payroll run. $branchId 0 = all branches. */
    public static function generate(string $month, int $branchId): int
    {
        $month = date('Y-m-01', strtotime($month));
        if ($month >= date('Y-m-01')) throw ValidationException::one('month', 'Payroll can be generated only for completed months.');
        return DB::transaction(function () use ($month, $branchId) {
            $run = DB::one('SELECT * FROM payroll_runs WHERE month = ? AND branch_key = ? FOR UPDATE', [$month, $branchId]);
            if ($run && $run['status'] !== 'draft') throw ValidationException::one('month', 'Payroll for this month is already ' . $run['status'] . ' and cannot be regenerated.');
            if ($branchId === 0 && DB::value("SELECT COUNT(*) FROM payroll_runs WHERE month = ? AND branch_key <> 0 AND status <> 'cancelled'", [$month])) throw ValidationException::one('branch_id', 'Branch-level runs already exist for this month. Generate per branch.');
            if ($branchId > 0 && DB::value("SELECT COUNT(*) FROM payroll_runs WHERE month = ? AND branch_key = 0 AND status <> 'cancelled'", [$month])) throw ValidationException::one('branch_id', 'A company-wide run already exists for this month.');
            if ($run) {
                self::releaseDraft((int) $run['id']);
                $runId = (int) $run['id'];
            } else {
                $runId = DB::insert('payroll_runs', ['month' => $month, 'branch_key' => $branchId, 'status' => 'draft']);
            }
            $monthEnd = date('Y-m-t', strtotime($month));
            $sql = "SELECT * FROM employees WHERE deleted_at IS NULL AND joining_date <= ? AND (exit_date IS NULL OR exit_date >= ?) AND status NOT IN ('onboarding')";
            $params = [$monthEnd, $month];
            if ($branchId > 0) { $sql .= ' AND branch_id = ?'; $params[] = $branchId; }
            $count = 0;
            $skipped = [];
            foreach (DB::all($sql, $params) as $emp) {
                $struct = self::monthStructure((int) $emp['id'], $month);
                if (!$struct) { $skipped[] = $emp['employee_code']; continue; }
                self::compute($runId, $emp, $struct, $month);
                $count++;
            }
            $t = DB::one('SELECT COUNT(*) c, COALESCE(SUM(gross_earnings),0) g, COALESCE(SUM(total_deductions),0) d, COALESCE(SUM(net_pay),0) n, COALESCE(SUM(pf_employer + esi_employer),0) er FROM payroll WHERE payroll_run_id = ?', [$runId]);
            DB::update('payroll_runs', ['employee_count' => $t['c'], 'total_gross' => $t['g'], 'total_deductions' => $t['d'], 'total_net' => $t['n'], 'total_employer_contrib' => $t['er'],
                'generated_by' => Auth::id(), 'generated_at' => date('Y-m-d H:i:s'), 'notes' => $skipped ? 'Skipped (no salary structure): ' . mb_substr(implode(', ', $skipped), 0, 450) : null], 'id = ?', [$runId]);
            Audit::log('generate', 'payroll', $runId, null, ['month' => $month, 'branch' => $branchId, 'employees' => $count]);
            return $runId;
        });
    }

    private static function releaseDraft(int $runId): void
    {
        DB::query("UPDATE payroll_adjustments SET status = 'pending', payroll_id = NULL WHERE payroll_id IN (SELECT id FROM payroll WHERE payroll_run_id = ?)", [$runId]);
        DB::query('UPDATE expenses SET payroll_id = NULL WHERE payroll_id IN (SELECT id FROM payroll WHERE payroll_run_id = ?)', [$runId]);
        DB::query('DELETE FROM payroll WHERE payroll_run_id = ?', [$runId]);
    }

    public static function compute(int $runId, array $emp, array $st, string $month): int
    {
        $sum = AttendanceService::monthSummary($emp, $month);
        $dim = (string) $sum['days_in_month'];
        $ratio = fn($amt) => M::div(M::mul($amt, (string) $sum['paid_days'], 6), $dim);
        $basic = $ratio($st['basic']);
        $hra = $ratio($st['hra']);
        $conv = $ratio($st['conveyance']);
        $special = $ratio($st['special_allowance']);
        $other = $ratio($st['other_earnings']);
        $items = [];
        $adj = ['performance_incentive' => '0', 'sales_incentive' => '0', 'bonus' => '0', 'overtime' => '0', 'other_earning' => '0', 'other_deduction' => '0'];
        $adjRows = DB::all("SELECT * FROM payroll_adjustments WHERE employee_id = ? AND month = ? AND status = 'pending'", [$emp['id'], $month]);
        foreach ($adjRows as $a) $adj[$a['type']] = M::add($adj[$a['type']], $a['amount']);
        $otPay = '0';
        if ($st['overtime_hourly_rate'] !== null && $sum['overtime_minutes'] > 0) $otPay = M::div(M::mul($st['overtime_hourly_rate'], (string) $sum['overtime_minutes'], 6), '60');
        $otPay = M::add($otPay, $adj['overtime']);
        $incentives = M::add($adj['performance_incentive'], $adj['sales_incentive']);
        $other = M::add($other, $adj['other_earning']);
        $gross = M::add($basic, $hra, $conv, $special, $other, $otPay, $incentives, $adj['bonus']);

        $snap = isset($st['_proration']) ? [$st['_proration']] : [];
        $pfE = $pfR = $esiE = $esiR = $pt = '0';
        if ((int) $st['pf_applicable'] && ($r = self::rule('pf', $month))) {
            $base = $r['wage_base'] === 'gross' ? $gross : $basic;
            if ($r['wage_ceiling'] !== null) $base = M::min($base, $r['wage_ceiling']);
            $pfE = M::round(M::pct($base, $r['employee_rate'] ?? 0), 0);
            $pfR = M::round(M::pct($base, $r['employer_rate'] ?? 0), 0);
            $snap[] = "PF rule #{$r['id']} ({$r['employee_rate']}%/{$r['employer_rate']}% on " . M::format($base) . ')';
        } elseif ((int) $st['pf_applicable']) $snap[] = 'PF applicable but no active PF rule for this month';
        if ((int) $st['esi_applicable'] && ($r = self::rule('esi', $month))) {
            // Coverage is tested on regular wages; overtime and bonus do not push an employee out of ESI.
            $coverageWage = M::sub(M::sub($gross, $otPay), $adj['bonus']);
            if ($r['wage_ceiling'] === null || M::cmp($coverageWage, $r['wage_ceiling']) <= 0) {
                $base = $r['wage_base'] === 'basic' ? $basic : $gross;
                // ESIC rounds contributions up to the next higher rupee.
                $esiE = M::ceil(M::pct($base, $r['employee_rate'] ?? 0));
                $esiR = M::ceil(M::pct($base, $r['employer_rate'] ?? 0));
                $snap[] = "ESI rule #{$r['id']} ({$r['employee_rate']}%/{$r['employer_rate']}%)";
            } else $snap[] = "ESI rule #{$r['id']} not applied: gross above threshold";
        }
        if ((int) $st['pt_applicable']) {
            $state = $emp['pt_state'] ?: DB::value('SELECT state FROM branches WHERE id = ?', [$emp['branch_id']]);
            if ($r = self::rule('pt', $month, $state)) {
                $mn = (int) date('n', strtotime($month));
                $slabs = DB::all('SELECT * FROM pt_slabs WHERE statutory_rule_id = ? AND min_gross <= ? AND (max_gross IS NULL OR max_gross >= ?) AND (gender = \'any\' OR gender = ?) ORDER BY month IS NULL, gender = \'any\'', [$r['id'], $gross, $gross, $emp['gender'] ?? 'any']);
                foreach ($slabs as $s) { if ($s['month'] === null || (int) $s['month'] === $mn) { $pt = M::round($s['amount']); break; } }
                $snap[] = "PT rule #{$r['id']}" . ($state ? " ({$state})" : '') . ': ' . M::format($pt);
            } else $snap[] = 'PT applicable but no PT rule for ' . ($state ?: 'state');
        }
        $tds = M::round($st['tds_monthly']);
        $otherDed = M::add($ratio($st['other_deductions']), $adj['other_deduction']);

        // Reimbursements approved for payroll payout
        $reimbRows = DB::all("SELECT id, amount, expense_no FROM expenses WHERE employee_id = ? AND status = 'accounts_approved' AND payment_mode = 'payroll' AND payroll_id IS NULL AND deleted_at IS NULL", [$emp['id']]);
        $reimb = '0';
        foreach ($reimbRows as $x) $reimb = M::add($reimb, $x['amount']);

        // Advance / loan recovery (applied to balances only when the run is approved)
        $advance = $loan = '0';
        foreach (DB::all("SELECT * FROM salary_advances WHERE employee_id = ? AND status = 'active' AND recovery_start_month <= ?", [$emp['id'], $month]) as $sa) {
            $due = M::min($sa['monthly_recovery'], M::sub($sa['amount'], $sa['recovered_amount']));
            if (M::cmp($due, 0) <= 0) continue;
            if ($sa['advance_type'] === 'loan') $loan = M::add($loan, $due); else $advance = M::add($advance, $due);
            $items[] = ['deduction', $sa['advance_type'] === 'loan' ? 'LOAN' : 'ADV', ($sa['advance_type'] === 'loan' ? 'Loan' : 'Advance') . ' recovery #' . $sa['id'], $due, 'salary_advance', (int) $sa['id']];
        }
        $statutory = M::add($pfE, $esiE, $pt, $tds, $otherDed);
        // Never let recoveries push net pay below zero
        $room = M::sub(M::add($gross, $reimb), $statutory);
        if (M::cmp(M::add($advance, $loan), $room) > 0) {
            $snap[] = 'Advance/loan recovery reduced to keep net pay non-negative';
            $scale = M::cmp($room, 0) > 0 ? M::div($room, M::add($advance, $loan), 6) : '0';
            $advance = M::mul($advance, $scale);
            $loan = M::mul($loan, $scale);
            foreach ($items as &$it) $it[3] = M::mul($it[3], $scale);
            unset($it);
        }
        $totalDed = M::add($statutory, $advance, $loan);
        $net = M::sub(M::add($gross, $reimb), $totalDed);

        $pid = DB::insert('payroll', [
            'payroll_run_id' => $runId, 'employee_id' => $emp['id'], 'salary_structure_id' => $st['id'], 'month' => $month,
            'days_in_month' => $sum['days_in_month'], 'paid_days' => $sum['paid_days'], 'lop_days' => $sum['lop'], 'present_days' => $sum['present'],
            'leave_days' => $sum['leave_paid'] + $sum['leave_unpaid'], 'holidays' => $sum['holidays'], 'weekly_offs' => $sum['weekly_offs'], 'overtime_minutes' => $sum['overtime_minutes'],
            'basic' => $basic, 'hra' => $hra, 'conveyance' => $conv, 'special_allowance' => $special, 'other_earnings' => $other, 'overtime_pay' => $otPay,
            'incentives' => $incentives, 'bonus' => M::round($adj['bonus']), 'reimbursements' => $reimb, 'gross_earnings' => $gross,
            'pf_employee' => $pfE, 'esi_employee' => $esiE, 'professional_tax' => $pt, 'tds' => $tds, 'advance_recovery' => $advance, 'loan_recovery' => $loan,
            'other_deductions' => $otherDed, 'total_deductions' => $totalDed, 'net_pay' => $net, 'pf_employer' => $pfR, 'esi_employer' => $esiR,
            'rules_snapshot' => implode("\n", $snap) ?: null, 'bank_account_last4' => $emp['bank_account_last4'],
        ]);
        foreach ($adjRows as $a) {
            DB::update('payroll_adjustments', ['payroll_id' => $pid], 'id = ?', [$a['id']]);
            $items[] = [$a['type'] === 'other_deduction' ? 'deduction' : 'earning', strtoupper($a['type']), $a['description'], $a['amount'], 'adjustment', (int) $a['id']];
        }
        foreach ($reimbRows as $x) {
            DB::update('expenses', ['payroll_id' => $pid], 'id = ?', [$x['id']]);
            $items[] = ['earning', 'REIMB', 'Reimbursement ' . $x['expense_no'], $x['amount'], 'expense', (int) $x['id']];
        }
        foreach ($items as [$type, $code, $label, $amt, $srcT, $srcId]) {
            DB::insert('payroll_items', ['payroll_id' => $pid, 'item_type' => $type, 'code' => $code, 'label' => mb_substr($label, 0, 120), 'amount' => M::round($amt), 'source_type' => $srcT, 'source_id' => $srcId]);
        }
        return $pid;
    }

    public static function approve(int $runId): void
    {
        DB::transaction(function () use ($runId) {
            $run = DB::one('SELECT * FROM payroll_runs WHERE id = ? FOR UPDATE', [$runId]);
            if (!$run || $run['status'] !== 'draft') throw ValidationException::one('status', 'Only draft payroll can be approved.');
            if ((int) $run['employee_count'] === 0) throw ValidationException::one('status', 'This run has no employees.');
            // Maker-checker: the person who generated the run cannot also approve it.
            if ((int) $run['generated_by'] === Auth::id() && !Auth::isSuper()) throw ValidationException::one('status', 'A different user must approve payroll that you generated.');
            DB::query("UPDATE payroll_adjustments SET status = 'applied' WHERE payroll_id IN (SELECT id FROM payroll WHERE payroll_run_id = ?)", [$runId]);
            foreach (DB::all("SELECT pi.source_id, pi.amount FROM payroll_items pi JOIN payroll p ON p.id = pi.payroll_id WHERE p.payroll_run_id = ? AND pi.source_type = 'salary_advance'", [$runId]) as $it) {
                // Another run approved since this draft was generated may already have recovered part of the advance.
                $sa = DB::one('SELECT * FROM salary_advances WHERE id = ? FOR UPDATE', [$it['source_id']]);
                if (!$sa || M::cmp($it['amount'], M::sub($sa['amount'], $sa['recovered_amount'])) > 0) {
                    throw ValidationException::one('status', 'Advance/loan #' . $it['source_id'] . ' has less left to recover than this draft deducts (another payroll was approved meanwhile). Regenerate this draft, then approve.');
                }
                DB::query("UPDATE salary_advances SET recovered_amount = recovered_amount + ?, status = IF(recovered_amount >= amount, 'closed', status) WHERE id = ?", [$it['amount'], $it['source_id']]);
            }
            DB::update('payroll_runs', ['status' => 'approved', 'approved_by' => Auth::id(), 'approved_at' => date('Y-m-d H:i:s')], 'id = ?', [$runId]);
            Audit::log('approve', 'payroll', $runId, ['status' => 'draft'], ['status' => 'approved']);
        });
    }

    public static function lock(int $runId): void
    {
        DB::transaction(function () use ($runId) {
            $run = DB::one('SELECT * FROM payroll_runs WHERE id = ? FOR UPDATE', [$runId]);
            if (!$run || $run['status'] !== 'approved') throw ValidationException::one('status', 'Only approved payroll can be locked.');
            foreach (DB::all('SELECT p.id, p.employee_id FROM payroll p LEFT JOIN payslips s ON s.payroll_id = p.id WHERE p.payroll_run_id = ? AND s.id IS NULL', [$runId]) as $p) {
                DB::insert('payslips', ['payroll_id' => $p['id'], 'payslip_no' => Numbering::next('payslip', $run['month']), 'generated_at' => date('Y-m-d H:i:s')]);
                $uid = Notifier::userForEmployee((int) $p['employee_id']);
                if ($uid) Notifier::send($uid, 'payroll', 'Payslip available', 'Your payslip for ' . date('F Y', strtotime($run['month'])) . ' is ready.', '/me/payslips');
            }
            DB::update('payroll_runs', ['status' => 'locked', 'locked_by' => Auth::id(), 'locked_at' => date('Y-m-d H:i:s')], 'id = ?', [$runId]);
            Audit::log('lock', 'payroll', $runId, ['status' => 'approved'], ['status' => 'locked']);
        });
    }

    public static function cancelDraft(int $runId): void
    {
        DB::transaction(function () use ($runId) {
            $run = DB::one('SELECT * FROM payroll_runs WHERE id = ? FOR UPDATE', [$runId]);
            if (!$run || $run['status'] !== 'draft') throw ValidationException::one('status', 'Only draft payroll can be discarded.');
            self::releaseDraft($runId);
            DB::query('DELETE FROM payroll_runs WHERE id = ?', [$runId]);
            Audit::log('discard', 'payroll', $runId, $run, null);
        });
    }

    public static function payslipPdf(array $p): string
    {
        $emp = DB::one('SELECT e.*, d.name AS designation, dp.name AS department, b.name AS branch FROM employees e LEFT JOIN designations d ON d.id = e.designation_id LEFT JOIN departments dp ON dp.id = e.department_id LEFT JOIN branches b ON b.id = e.branch_id WHERE e.id = ?', [$p['employee_id']]);
        $slip = DB::one('SELECT * FROM payslips WHERE payroll_id = ?', [$p['id']]);
        $items = DB::all('SELECT * FROM payroll_items WHERE payroll_id = ? AND source_type IN (\'adjustment\',\'salary_advance\')', [$p['id']]);
        $earn = [['Basic', $p['basic']], ['HRA', $p['hra']], ['Conveyance', $p['conveyance']], ['Special allowance', $p['special_allowance']], ['Other earnings', $p['other_earnings']], ['Overtime', $p['overtime_pay']], ['Incentives', $p['incentives']], ['Bonus', $p['bonus']]];
        $ded = [['Provident Fund', $p['pf_employee']], ['ESI', $p['esi_employee']], ['Professional Tax', $p['professional_tax']], ['TDS', $p['tds']], ['Advance recovery', $p['advance_recovery']], ['Loan recovery', $p['loan_recovery']], ['Other deductions', $p['other_deductions']]];
        $rows = fn($list) => implode('', array_map(fn($x) => M::isZero($x[1]) ? '' : '<tr><td>' . e($x[0]) . '</td><td class="right">' . e(M::format($x[1])) . '</td></tr>', $list));
        $html = '<h1>Payslip — ' . e(date('F Y', strtotime($p['month']))) . '</h1><p class="meta">' . e($slip ? 'Payslip no. ' . $slip['payslip_no'] : 'DRAFT — not final') . '</p>'
            . '<div class="box"><table class="plain"><tr><td><strong>' . e(trim($emp['first_name'] . ' ' . $emp['last_name'])) . '</strong><br>Employee ID: ' . e($emp['employee_code']) . '<br>' . e($emp['designation'] ?? '') . ($emp['department'] ? ' · ' . e($emp['department']) : '') . '</td>'
            . '<td class="right">Branch: ' . e($emp['branch'] ?? '—') . '<br>Bank a/c: ' . e($p['bank_account_last4'] ? '••••' . $p['bank_account_last4'] : '—') . '<br>PAN: ' . e($emp['pan_last4'] ? '••••' . $emp['pan_last4'] : '—') . '</td></tr></table></div>'
            . '<div class="box"><table class="plain"><tr><td>Days in month: ' . (int) $p['days_in_month'] . '</td><td>Paid days: ' . e($p['paid_days']) . '</td><td>LOP days: ' . e($p['lop_days']) . '</td><td>Present: ' . e($p['present_days']) . '</td><td>Leave: ' . e($p['leave_days']) . '</td></tr></table></div>'
            . '<table><tr><td style="width:50%;vertical-align:top;padding:0;border:0"><table><thead><tr><th>Earnings</th><th class="right">Amount</th></tr></thead><tbody>' . $rows($earn) . '<tr class="total"><td>Gross earnings</td><td class="right">' . e(M::format($p['gross_earnings'])) . '</td></tr></tbody></table></td>'
            . '<td style="width:50%;vertical-align:top;padding:0 0 0 10px;border:0"><table><thead><tr><th>Deductions</th><th class="right">Amount</th></tr></thead><tbody>' . $rows($ded) . '<tr class="total"><td>Total deductions</td><td class="right">' . e(M::format($p['total_deductions'])) . '</td></tr></tbody></table></td></tr></table>'
            . (M::isZero($p['reimbursements']) ? '' : '<p>Reimbursements (non-taxable, added to net): <strong>' . e(M::format($p['reimbursements'])) . '</strong></p>')
            . '<div class="box" style="margin-top:12px;font-size:13px"><strong>Net pay: ' . e(M::format($p['net_pay'])) . '</strong></div>'
            . ($items ? '<h2>Details</h2><table><tbody>' . implode('', array_map(fn($i) => '<tr><td>' . e($i['label']) . '</td><td class="right">' . e(M::format($i['amount'])) . '</td></tr>', $items)) . '</tbody></table>' : '')
            . '<p class="muted" style="margin-top:20px">Employer contributions — PF: ' . e(M::format($p['pf_employer'])) . ', ESI: ' . e(M::format($p['esi_employer'])) . '. This is a computer-generated payslip.</p>';
        return Pdf::render($html);
    }
}
