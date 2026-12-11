<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\DB;
use App\Core\Money as M;
use App\Core\Request;
use App\Core\Response;
use App\Core\Scope;
use App\Core\View;
use App\Services\Exporter;
use App\Services\Pdf;

/**
 * Management finance view. Distinguishes loan disbursement VOLUME (customers' loans, not Carzenx money)
 * from Carzenx REVENUE (lender commissions + RTO service charges). Not a statutory accounting system.
 */
final class FinanceController extends Controller
{
    private function period(): array
    {
        $fy = \App\Core\Settings::financialYear();
        $from = Request::str('from', $fy['start']);
        $to = Request::str('to', min($fy['end'], date('Y-m-d')));
        if (!strtotime($from) || !strtotime($to) || $to < $from) [$from, $to] = [$fy['start'], date('Y-m-d')];
        return [$from, $to];
    }

    private function branchSql(string $col): array
    {
        $b = (int) \App\Core\Session::get('branch_filter', 0);
        if (\App\Core\Auth::scope() !== 'company') {
            $ids = \App\Core\Auth::branchIds() ?: [0];
            if ($b && in_array($b, $ids, true)) $ids = [$b];
            return [" AND {$col} IN (" . DB::in($ids) . ')', $ids];
        }
        return $b ? [" AND {$col} = ?", [$b]] : ['', []];
    }

    public function summary(string $from, string $to): array
    {
        [$bc, $bp] = $this->branchSql('c.branch_id');
        [$bl, $blp] = $this->branchSql('la.branch_id');
        [$bx, $bxp] = $this->branchSql('x.branch_id');
        [$br, $brp] = $this->branchSql('r.branch_id');
        $s = [];
        $s['volume'] = DB::value("SELECT COALESCE(SUM(la.disbursed_amount),0) FROM loan_applications la WHERE la.deleted_at IS NULL AND la.disbursement_date BETWEEN ? AND ?{$bl}", [$from, $to, ...$blp]);
        $s['cases'] = (int) DB::value("SELECT COUNT(*) FROM loan_applications la WHERE la.deleted_at IS NULL AND la.disbursement_date BETWEEN ? AND ?{$bl}", [$from, $to, ...$blp]);
        $s['comm_earned'] = DB::value("SELECT COALESCE(SUM(c.net_amount),0) FROM commissions c WHERE c.direction = 'receivable' AND c.status NOT IN ('cancelled','reversed') AND c.disbursement_date BETWEEN ? AND ?{$bc}", [$from, $to, ...$bp]);
        $s['comm_received'] = DB::value("SELECT COALESCE(SUM(cr.amount),0) FROM commission_receipts cr JOIN commissions c ON c.id = cr.commission_id WHERE cr.received_on BETWEEN ? AND ?{$bc}", [$from, $to, ...$bp]);
        $s['receivable_outstanding'] = DB::value("SELECT COALESCE(SUM(c.net_amount - c.received_amount),0) FROM commissions c WHERE c.direction = 'receivable' AND c.status IN ('calculated','approved','partially_received'){$bc}", $bp);
        $s['partner_payable'] = DB::value("SELECT COALESCE(SUM(c.net_amount),0) FROM commissions c WHERE c.direction = 'payable' AND c.party_type IN ('dsa','dealer','distributor') AND c.status NOT IN ('cancelled','reversed') AND c.disbursement_date BETWEEN ? AND ?{$bc}", [$from, $to, ...$bp]);
        $s['employee_incentives'] = DB::value("SELECT COALESCE(SUM(c.net_amount),0) FROM commissions c WHERE c.direction = 'payable' AND c.party_type IN ('employee','team_leader','branch') AND c.status NOT IN ('cancelled','reversed') AND c.disbursement_date BETWEEN ? AND ?{$bc}", [$from, $to, ...$bp]);
        $s['payables_outstanding'] = DB::value("SELECT COALESCE(SUM(c.net_amount),0) FROM commissions c WHERE c.direction = 'payable' AND c.status IN ('calculated','approved','in_payout'){$bc}", $bp);
        $s['payouts_paid'] = DB::value("SELECT COALESCE(SUM(net_amount),0) FROM payouts WHERE status = 'paid' AND paid_at BETWEEN ? AND ?", [$from, $to]);
        $s['rto_revenue'] = DB::value("SELECT COALESCE(SUM(r.service_charge),0) FROM rto_requests r WHERE r.deleted_at IS NULL AND r.status = 'completed' AND DATE(r.completed_at) BETWEEN ? AND ?{$br}", [$from, $to, ...$brp]);
        $runs = DB::all("SELECT p.employee_id, p.gross_earnings, p.reimbursements, p.pf_employer, p.esi_employer, e.branch_id FROM payroll p JOIN payroll_runs r ON r.id = p.payroll_run_id JOIN employees e ON e.id = p.employee_id WHERE r.status IN ('approved','locked','paid') AND p.month BETWEEN ? AND ?", [date('Y-m-01', strtotime($from)), $to]);
        $allowed = \App\Core\Auth::scope() === 'company' && !(int) \App\Core\Session::get('branch_filter', 0) ? null : array_map('intval', array_keys(Scope::allowedBranches()));
        if ((int) \App\Core\Session::get('branch_filter', 0)) $allowed = [(int) \App\Core\Session::get('branch_filter', 0)];
        $s['payroll'] = '0';
        foreach ($runs as $r) if ($allowed === null || in_array((int) $r['branch_id'], $allowed, true)) $s['payroll'] = M::add($s['payroll'], $r['gross_earnings'], $r['pf_employer'], $r['esi_employer']);
        $s['expenses'] = DB::value("SELECT COALESCE(SUM(x.amount),0) FROM expenses x WHERE x.deleted_at IS NULL AND x.status IN ('accounts_approved','paid') AND x.expense_date BETWEEN ? AND ?{$bx}", [$from, $to, ...$bxp]);
        $s['revenue'] = M::add($s['comm_earned'], $s['rto_revenue']);
        $s['costs'] = M::add($s['partner_payable'], $s['employee_incentives'], $s['payroll'], $s['expenses']);
        $s['profit'] = M::sub($s['revenue'], $s['costs']);
        return $s;
    }

    public function index(): void
    {
        [$from, $to] = $this->period();
        $s = $this->summary($from, $to);
        [$bl, $blp] = $this->branchSql('la.branch_id');
        $months = [];
        for ($ts = strtotime(date('Y-m-01', strtotime($from))); $ts <= strtotime($to); $ts = strtotime('+1 month', $ts)) $months[date('Y-m', $ts)] = ['rev' => 0.0, 'exp' => 0.0, 'vol' => 0.0];
        foreach (DB::all("SELECT DATE_FORMAT(c.disbursement_date, '%Y-%m') m, SUM(c.net_amount) v FROM commissions c WHERE c.direction = 'receivable' AND c.status NOT IN ('cancelled','reversed') AND c.disbursement_date BETWEEN ? AND ? GROUP BY m", [$from, $to]) as $r) if (isset($months[$r['m']])) $months[$r['m']]['rev'] += (float) $r['v'];
        foreach (DB::all("SELECT DATE_FORMAT(expense_date, '%Y-%m') m, SUM(amount) v FROM expenses WHERE deleted_at IS NULL AND status IN ('accounts_approved','paid') AND expense_date BETWEEN ? AND ? GROUP BY m", [$from, $to]) as $r) if (isset($months[$r['m']])) $months[$r['m']]['exp'] += (float) $r['v'];
        foreach (DB::all("SELECT DATE_FORMAT(la.disbursement_date, '%Y-%m') m, SUM(la.disbursed_amount) v FROM loan_applications la WHERE la.deleted_at IS NULL AND la.disbursement_date BETWEEN ? AND ?{$bl} GROUP BY m", [$from, $to, ...$blp]) as $r) if (isset($months[$r['m']])) $months[$r['m']]['vol'] += (float) $r['v'];
        $branch = DB::all("SELECT b.name, COALESCE((SELECT SUM(c.net_amount) FROM commissions c WHERE c.branch_id = b.id AND c.direction = 'receivable' AND c.status NOT IN ('cancelled','reversed') AND c.disbursement_date BETWEEN ? AND ?),0) rev,
                COALESCE((SELECT SUM(x.amount) FROM expenses x WHERE x.branch_id = b.id AND x.deleted_at IS NULL AND x.status IN ('accounts_approved','paid') AND x.expense_date BETWEEN ? AND ?),0) exp
            FROM branches b WHERE b.deleted_at IS NULL AND b.id IN (" . DB::in(array_keys(Scope::allowedBranches()) ?: [0]) . ') ORDER BY rev DESC', [$from, $to, $from, $to, ...(array_keys(Scope::allowedBranches()) ?: [0])]);
        View::show('finance/index', ['title' => 'Finance', 's' => $s, 'from' => $from, 'to' => $to, 'months' => $months, 'branch' => $branch, 'crumbs' => ['Finance' => null]]);
    }

    public function reconciliation(): void
    {
        [$from, $to] = $this->period();
        $rows = DB::all("SELECT c.*, la.application_no, b.name AS bank, DATEDIFF(CURDATE(), c.disbursement_date) AS age FROM commissions c JOIN loan_applications la ON la.id = c.loan_application_id JOIN bank_submissions bs ON bs.id = c.bank_submission_id JOIN bank_partners b ON b.id = bs.bank_partner_id
            WHERE c.direction = 'receivable' AND c.status NOT IN ('cancelled','reversed') AND c.disbursement_date BETWEEN ? AND ? ORDER BY (c.net_amount - c.received_amount) DESC, c.disbursement_date", [$from, $to]);
        $missing = DB::all("SELECT la.id, la.application_no, la.disbursed_amount, la.disbursement_date, b.name AS bank FROM loan_applications la JOIN bank_submissions bs ON bs.id = la.final_bank_submission_id JOIN bank_partners b ON b.id = bs.bank_partner_id
            WHERE la.deleted_at IS NULL AND la.disbursement_date BETWEEN ? AND ? AND NOT EXISTS (SELECT 1 FROM commissions c WHERE c.bank_submission_id = bs.id AND c.direction = 'receivable') ORDER BY la.disbursement_date", [$from, $to]);
        $byBank = [];
        foreach ($rows as $r) {
            $byBank[$r['bank']] ??= ['expected' => '0', 'received' => '0', 'cases' => 0, 'aged' => 0];
            $byBank[$r['bank']]['expected'] = M::add($byBank[$r['bank']]['expected'], $r['net_amount']);
            $byBank[$r['bank']]['received'] = M::add($byBank[$r['bank']]['received'], $r['received_amount']);
            $byBank[$r['bank']]['cases']++;
            if ((int) $r['age'] > 60 && M::cmp($r['received_amount'], $r['net_amount']) < 0) $byBank[$r['bank']]['aged']++;
        }
        if (Request::str('format') !== '') {
            $out = [];
            foreach ($rows as $r) $out[] = [$r['bank'], $r['commission_no'], $r['application_no'], $r['disbursement_date'], $r['base_amount'], $r['net_amount'], $r['received_amount'], M::sub($r['net_amount'], $r['received_amount']), $r['age'], $r['status']];
            Exporter::send(Request::str('format'), 'Commission reconciliation', ['Lender', 'Commission', 'Application', 'Disbursed on', 'Disbursed amt', 'Expected', 'Received', 'Difference', 'Age (days)', 'Status'], $out);
        }
        View::show('finance/reconciliation', ['title' => 'Commission reconciliation', 'rows' => $rows, 'byBank' => $byBank, 'missing' => $missing, 'from' => $from, 'to' => $to, 'crumbs' => ['Finance' => '/finance', 'Reconciliation' => null]]);
    }

    public function statement(): void
    {
        [$from, $to] = $this->period();
        $s = $this->summary($from, $to);
        $lines = [['Loan disbursement volume (not company revenue)', $s['volume']], ['Commission earned from lenders', $s['comm_earned']], ['RTO service revenue', $s['rto_revenue']], ['Total revenue', $s['revenue']],
            ['Partner commissions payable', $s['partner_payable']], ['Employee / branch incentives', $s['employee_incentives']], ['Payroll cost (gross + employer contributions)', $s['payroll']], ['Operational expenses', $s['expenses']], ['Total costs', $s['costs']],
            ['Estimated operating profit', $s['profit']], ['Commission received (cash)', $s['comm_received']], ['Commission receivable outstanding', $s['receivable_outstanding']], ['Payables outstanding', $s['payables_outstanding']], ['Partner payouts paid', $s['payouts_paid']]];
        if (Request::str('format') === 'pdf') {
            $h = '<h1>Management finance statement</h1><p class="meta">' . e(fmt_date($from) . ' – ' . fmt_date($to)) . ' · Management estimate, not statutory accounts.</p><table><tbody>' . implode('', array_map(fn($l) => '<tr' . (in_array($l[0], ['Total revenue', 'Total costs', 'Estimated operating profit'], true) ? ' class="total"' : '') . '><td>' . e($l[0]) . '</td><td class="right">' . e(M::format($l[1])) . '</td></tr>', $lines)) . '</tbody></table>';
            Response::stream(Pdf::render($h), 'finance-statement-' . $from . '-' . $to . '.pdf', 'application/pdf');
        }
        Exporter::send(Request::str('format', 'xlsx'), 'Finance statement ' . $from . ' to ' . $to, ['Line', 'Amount (INR)'], array_map(fn($l) => [$l[0], $l[1]], $lines));
    }
}
