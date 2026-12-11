<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Audit;
use App\Core\Auth;
use App\Core\DB;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\Scope;
use App\Core\View;
use App\Services\Exporter;
use App\Services\LeadService;
use App\Services\LoanService;

/**
 * Report catalogue. Every report: permission-checked, data-scoped (branch / team / own),
 * date-filtered, sortable, paginated on screen, and exportable to Excel / CSV / PDF / print.
 */
final class ReportController extends Controller
{
    private const EMP = ['branch' => 'branch_id', 'employee' => 'id'];

    /** slug => [title, group, permission, description, builder(from, to, branch): [headers, sql, params, moneyCols]] */
    private function catalog(): array
    {
        $la = fn() => Scope::where('la', LoanService::SCOPE);
        $l = fn() => Scope::where('l', LeadService::SCOPE);
        $e = fn() => Scope::where('e', self::EMP);
        $br = fn(string $col, int $b) => $b ? [" AND {$col} = ?", [$b]] : ['', []];
        return [
            'employee-master' => ['Employee master', 'HR', 'reports.hr', 'All employees with employment details', function ($f, $t, $b) use ($e, $br) {
                [$w, $p] = $e(); [$bw, $bp] = $br('e.branch_id', $b);
                return [['Code', 'Name', 'Mobile', 'Work email', 'Branch', 'Department', 'Designation', 'Type', 'Joined', 'Status', 'Manager'],
                    "SELECT e.employee_code, CONCAT(e.first_name,' ',COALESCE(e.last_name,'')), e.mobile, e.work_email, b.name, dp.name, d.name, e.employment_type, e.joining_date, e.status, CONCAT(m.first_name,' ',COALESCE(m.last_name,''))
                     FROM employees e LEFT JOIN branches b ON b.id = e.branch_id LEFT JOIN departments dp ON dp.id = e.department_id LEFT JOIN designations d ON d.id = e.designation_id LEFT JOIN employees m ON m.id = e.reporting_manager_id
                     WHERE e.deleted_at IS NULL AND {$w}{$bw} ORDER BY e.employee_code", [...$p, ...$bp], []]; }],
            'attendance-summary' => ['Attendance summary', 'HR', 'reports.hr', 'Per-employee attendance counts for the period', function ($f, $t, $b) use ($e, $br) {
                [$w, $p] = $e(); [$bw, $bp] = $br('e.branch_id', $b);
                return [['Code', 'Employee', 'Present', 'Half days', 'Absent (marked)', 'Leave', 'Late marks', 'Worked hours', 'Overtime hours'],
                    "SELECT e.employee_code, CONCAT(e.first_name,' ',COALESCE(e.last_name,'')), SUM(a.status IN ('present','on_duty')), SUM(a.status='half_day'), SUM(a.status='absent'), SUM(a.status='leave'), SUM(a.is_late), ROUND(SUM(a.worked_minutes)/60,1), ROUND(SUM(a.overtime_minutes)/60,1)
                     FROM employees e LEFT JOIN attendance a ON a.employee_id = e.id AND a.date BETWEEN ? AND ? WHERE e.deleted_at IS NULL AND {$w}{$bw} GROUP BY e.id, e.employee_code, e.first_name, e.last_name ORDER BY e.employee_code", [$f, $t, ...$p, ...$bp], []]; }],
            'leave' => ['Leave report', 'HR', 'reports.hr', 'Leave requests overlapping the period', function ($f, $t, $b) use ($e, $br) {
                [$w, $p] = $e(); [$bw, $bp] = $br('e.branch_id', $b);
                return [['Code', 'Employee', 'Leave type', 'From', 'To', 'Days', 'Status', 'Paid'],
                    "SELECT e.employee_code, CONCAT(e.first_name,' ',COALESCE(e.last_name,'')), lt.name, lr.from_date, lr.to_date, lr.days, lr.status, IF(lt.is_paid,'Yes','No') FROM leave_requests lr JOIN employees e ON e.id = lr.employee_id JOIN leave_types lt ON lt.id = lr.leave_type_id
                     WHERE lr.from_date <= ? AND lr.to_date >= ? AND {$w}{$bw} ORDER BY lr.from_date", [$t, $f, ...$p, ...$bp], []]; }],
            'payroll' => ['Payroll register', 'HR', 'payroll.view', 'Approved / locked payroll in the period', function ($f, $t, $b) use ($e, $br) {
                [$w, $p] = $e(); [$bw, $bp] = $br('e.branch_id', $b);
                return [['Month', 'Code', 'Employee', 'Paid days', 'Gross', 'PF', 'ESI', 'PT', 'TDS', 'Other ded.', 'Net pay', 'Payment'],
                    "SELECT DATE_FORMAT(py.month,'%b %Y'), e.employee_code, CONCAT(e.first_name,' ',COALESCE(e.last_name,'')), py.paid_days, py.gross_earnings, py.pf_employee, py.esi_employee, py.professional_tax, py.tds, py.advance_recovery + py.loan_recovery + py.other_deductions, py.net_pay, py.payment_status
                     FROM payroll py JOIN payroll_runs r ON r.id = py.payroll_run_id JOIN employees e ON e.id = py.employee_id WHERE r.status IN ('approved','locked','paid') AND py.month BETWEEN ? AND ? AND {$w}{$bw} ORDER BY py.month, e.employee_code", [date('Y-m-01', strtotime($f)), $t, ...$p, ...$bp], [4, 5, 6, 7, 8, 9, 10]]; }],
            'recruitment' => ['Recruitment funnel', 'HR', 'recruitment.view', 'Candidates by job and stage', fn($f, $t, $b) => [['Job', 'Applied', 'Screening/shortlisted', 'Interview', 'Selected/offered', 'Hired', 'Rejected/withdrawn'],
                "SELECT COALESCE(j.title,'General'), COUNT(*), SUM(c.stage IN ('screening','shortlisted')), SUM(c.stage='interview'), SUM(c.stage IN ('selected','offered')), SUM(c.stage='hired'), SUM(c.stage IN ('rejected','withdrawn'))
                 FROM candidates c LEFT JOIN recruitment_jobs j ON j.id = c.job_id WHERE c.deleted_at IS NULL AND c.created_at BETWEEN ? AND ? GROUP BY j.title ORDER BY COUNT(*) DESC", [$f, $t . ' 23:59:59'], []]],
            'target-achievement' => ['Target achievement', 'HR', 'performance.view', 'Targets overlapping the period with live achievement', null],
            'lead-generation' => ['Lead generation (daily)', 'CRM', 'reports.crm', 'Leads created per day', function ($f, $t, $b) use ($l, $br) {
                [$w, $p] = $l(); [$bw, $bp] = $br('l.branch_id', $b);
                return [['Date', 'Leads', 'Assigned', 'Converted', 'Lost/rejected'], "SELECT DATE(l.created_at) d, COUNT(*), SUM(l.assigned_to IS NOT NULL), SUM(l.converted_at IS NOT NULL), SUM(ws.outcome='lost') FROM leads l JOIN workflow_stages ws ON ws.id = l.stage_id
                     WHERE l.deleted_at IS NULL AND l.created_at BETWEEN ? AND ? AND {$w}{$bw} GROUP BY d ORDER BY d", [$f, $t . ' 23:59:59', ...$p, ...$bp], []]; }],
            'lead-sources' => ['Lead source performance', 'CRM', 'reports.crm', 'Volume, conversion and disbursement by source', function ($f, $t, $b) use ($l, $br) {
                [$w, $p] = $l(); [$bw, $bp] = $br('l.branch_id', $b);
                return [['Source', 'Leads', 'Converted', 'Conversion %', 'Disbursed loans', 'Disbursed amount'], "SELECT COALESCE(ls.name,'Unknown'), COUNT(DISTINCT l.id), COUNT(DISTINCT CASE WHEN l.converted_at IS NOT NULL THEN l.id END), ROUND(COUNT(DISTINCT CASE WHEN l.converted_at IS NOT NULL THEN l.id END) / COUNT(DISTINCT l.id) * 100, 1),
                     COUNT(DISTINCT CASE WHEN la.disbursement_date IS NOT NULL THEN la.id END), COALESCE(SUM(la.disbursed_amount),0)
                     FROM leads l LEFT JOIN lead_sources ls ON ls.id = l.lead_source_id LEFT JOIN loan_applications la ON la.lead_id = l.id AND la.deleted_at IS NULL WHERE l.deleted_at IS NULL AND l.created_at BETWEEN ? AND ? AND {$w}{$bw} GROUP BY ls.name ORDER BY COUNT(DISTINCT l.id) DESC", [$f, $t . ' 23:59:59', ...$p, ...$bp], [5]]; }],
            'lead-conversion' => ['Employee-wise leads & conversion', 'CRM', 'reports.crm', 'Leads per owner and conversion', function ($f, $t, $b) use ($l, $br) {
                [$w, $p] = $l(); [$bw, $bp] = $br('l.branch_id', $b);
                return [['Owner', 'Leads', 'Contacted+', 'Converted', 'Lost', 'Conversion %'], "SELECT COALESCE(u.name,'Unassigned'), COUNT(*), SUM(ws.code NOT IN ('new_lead','assigned')), SUM(l.converted_at IS NOT NULL), SUM(ws.outcome='lost'), ROUND(SUM(l.converted_at IS NOT NULL)/COUNT(*)*100,1)
                     FROM leads l JOIN workflow_stages ws ON ws.id = l.stage_id LEFT JOIN users u ON u.id = l.assigned_to WHERE l.deleted_at IS NULL AND l.created_at BETWEEN ? AND ? AND {$w}{$bw} GROUP BY u.name ORDER BY COUNT(*) DESC", [$f, $t . ' 23:59:59', ...$p, ...$bp], []]; }],
            'followups' => ['Follow-up performance', 'CRM', 'reports.crm', 'Scheduled vs completed follow-ups per user', function ($f, $t, $b) use ($br) {
                [$w, $p] = Scope::where('fu', ['branch' => 'branch_id', 'owners' => ['assigned_to', 'created_by']]); [$bw, $bp] = $br('fu.branch_id', $b);
                return [['User', 'Scheduled', 'Completed', 'Completed on time', 'Missed/overdue', 'Connected outcomes'], "SELECT u.name, COUNT(*), SUM(fu.status='completed'), SUM(fu.status='completed' AND fu.completed_at <= fu.scheduled_at + INTERVAL 1 DAY), SUM(fu.status='pending' AND fu.scheduled_at < NOW()) + SUM(fu.status='missed'), SUM(fu.outcome IN ('connected','interested','meeting_done'))
                     FROM follow_ups fu JOIN users u ON u.id = fu.assigned_to WHERE fu.scheduled_at BETWEEN ? AND ? AND {$w}{$bw} GROUP BY u.name ORDER BY COUNT(*) DESC", [$f, $t . ' 23:59:59', ...$p, ...$bp], []]; }],
            'loan-pipeline' => ['Loan pipeline by stage', 'CRM', 'reports.crm', 'Current applications at each stage', function ($f, $t, $b) use ($la, $br) {
                [$w, $p] = $la(); [$bw, $bp] = $br('la.branch_id', $b);
                return [['Stage', 'Applications', 'Requested amount', 'Avg. days since created'], "SELECT ws.name, COUNT(la.id), COALESCE(SUM(la.requested_amount),0), ROUND(AVG(DATEDIFF(CURDATE(), la.created_at)),0) FROM workflow_stages ws LEFT JOIN loan_applications la ON la.stage_id = ws.id AND la.deleted_at IS NULL AND {$w}{$bw}
                     WHERE ws.entity = 'application' GROUP BY ws.id, ws.name, ws.sort_order ORDER BY ws.sort_order", [...$p, ...$bp], [2]]; }],
            'lender-decisions' => ['Loan approval & rejection by lender', 'CRM', 'reports.crm', 'Lender outcomes on submissions made in the period', function ($f, $t, $b) use ($la, $br) {
                [$w, $p] = $la(); [$bw, $bp] = $br('la.branch_id', $b);
                return [['Lender', 'Submitted', 'Sanctioned/disbursed', 'Rejected', 'Pending', 'Approval %', 'Top rejection reason'], "SELECT bp.name, COUNT(*), SUM(bs.status IN ('sanctioned','disbursed')), SUM(bs.status='rejected'), SUM(bs.status IN ('submitted','under_review','additional_docs')),
                     ROUND(SUM(bs.status IN ('sanctioned','disbursed')) / NULLIF(SUM(bs.status IN ('sanctioned','disbursed','rejected')),0) * 100, 1),
                     (SELECT x.rejection_reason FROM bank_submissions x WHERE x.bank_partner_id = bp.id AND x.status = 'rejected' AND x.rejection_reason IS NOT NULL GROUP BY x.rejection_reason ORDER BY COUNT(*) DESC LIMIT 1)
                     FROM bank_submissions bs JOIN bank_partners bp ON bp.id = bs.bank_partner_id JOIN loan_applications la ON la.id = bs.loan_application_id WHERE bs.submitted_at BETWEEN ? AND ? AND {$w}{$bw} GROUP BY bp.id, bp.name ORDER BY COUNT(*) DESC", [$f, $t . ' 23:59:59', ...$p, ...$bp], []]; }],
            'loan-disbursement' => ['Loan disbursements', 'CRM', 'reports.crm', 'Every disbursement recorded in the period', function ($f, $t, $b) use ($la, $br) {
                [$w, $p] = $la(); [$bw, $bp] = $br('la.branch_id', $b);
                return [['Date', 'Application', 'Customer', 'Product', 'Lender', 'Disbursed', 'Rate %', 'Tenure', 'Branch', 'Owner', 'DSA / dealer'], "SELECT la.disbursement_date, la.application_no, c.name, lp.name, bp.name, la.disbursed_amount, la.interest_rate, la.tenure_months, b.name, u.name, COALESCE(d.name, dl.showroom_name)
                     FROM loan_applications la JOIN customers c ON c.id = la.customer_id JOIN loan_products lp ON lp.id = la.loan_product_id LEFT JOIN bank_submissions bs ON bs.id = la.final_bank_submission_id LEFT JOIN bank_partners bp ON bp.id = bs.bank_partner_id
                     LEFT JOIN branches b ON b.id = la.branch_id LEFT JOIN users u ON u.id = la.sales_owner_id LEFT JOIN dsa_partners d ON d.id = la.dsa_partner_id LEFT JOIN dealers dl ON dl.id = la.dealer_id
                     WHERE la.deleted_at IS NULL AND la.disbursement_date BETWEEN ? AND ? AND {$w}{$bw} ORDER BY la.disbursement_date", [$f, $t, ...$p, ...$bp], [5]]; }],
            'business-by' => ['Business by lender / product / partner / branch', 'CRM', 'reports.crm', 'Disbursement volume grouped by the chosen dimension', null],
            'commission' => ['Commission register', 'Finance', 'reports.finance', 'Commissions on disbursements in the period', function ($f, $t, $b) use ($la, $br) {
                [$w, $p] = $la(); [$bw, $bp] = $br('c.branch_id', $b);
                return [['Commission', 'Application', 'Disbursed on', 'Direction', 'Party', 'Base', 'Gross', 'TDS', 'Adjustments', 'Net', 'Received', 'Status'], "SELECT c.commission_no, la.application_no, c.disbursement_date, c.direction, c.party_name, c.base_amount, c.gross_amount, c.tds_amount, c.adjustments_total, c.net_amount, c.received_amount, c.status
                     FROM commissions c JOIN loan_applications la ON la.id = c.loan_application_id WHERE c.disbursement_date BETWEEN ? AND ? AND {$w}{$bw} ORDER BY c.disbursement_date", [$f, $t, ...$p, ...$bp], [5, 6, 7, 8, 9, 10]]; }],
            'payouts' => ['Payouts', 'Finance', 'payouts.view', 'Payouts created in the period', fn($f, $t, $b) => [['Payout', 'Party', 'Type', 'Period', 'Gross', 'TDS', 'Net', 'Status', 'Paid on', 'Reference'],
                "SELECT payout_no, party_name, party_type, CONCAT(period_from,' to ',period_to), gross_amount, tds_amount, net_amount, status, paid_at, payment_reference FROM payouts WHERE created_at BETWEEN ? AND ? ORDER BY id", [$f, $t . ' 23:59:59'], [4, 5, 6]]],
            'expenses' => ['Expenses by branch & category', 'Finance', 'reports.finance', 'Approved and paid expenses', function ($f, $t, $b) use ($br) {
                [$w, $p] = Scope::where('x', ['branch' => 'branch_id', 'employee' => 'employee_id', 'owners' => ['created_by']]); [$bw, $bp] = $br('x.branch_id', $b);
                return [['Month', 'Branch', 'Category', 'Claims', 'Amount'], "SELECT DATE_FORMAT(x.expense_date,'%Y-%m') m, COALESCE(br.name,'—'), ec.name, COUNT(*), SUM(x.amount) FROM expenses x JOIN expense_categories ec ON ec.id = x.category_id LEFT JOIN branches br ON br.id = x.branch_id
                     WHERE x.deleted_at IS NULL AND x.status IN ('accounts_approved','paid') AND x.expense_date BETWEEN ? AND ? AND {$w}{$bw} GROUP BY m, br.name, ec.name ORDER BY m, br.name", [$f, $t, ...$p, ...$bp], [4]]; }],
            'revenue' => ['Monthly revenue (management)', 'Finance', 'reports.finance', 'Lender commission + RTO service revenue by month (volume shown separately)', fn($f, $t, $b) => [['Month', 'Disbursement volume (not revenue)', 'Commission earned', 'Commission received', 'RTO revenue'],
                "SELECT m.m, (SELECT COALESCE(SUM(disbursed_amount),0) FROM loan_applications WHERE deleted_at IS NULL AND DATE_FORMAT(disbursement_date,'%Y-%m') = m.m),
                    (SELECT COALESCE(SUM(net_amount),0) FROM commissions WHERE direction='receivable' AND status NOT IN ('cancelled','reversed') AND DATE_FORMAT(disbursement_date,'%Y-%m') = m.m),
                    (SELECT COALESCE(SUM(amount),0) FROM commission_receipts WHERE DATE_FORMAT(received_on,'%Y-%m') = m.m),
                    (SELECT COALESCE(SUM(service_charge),0) FROM rto_requests WHERE deleted_at IS NULL AND status='completed' AND DATE_FORMAT(completed_at,'%Y-%m') = m.m)
                 FROM (SELECT DISTINCT DATE_FORMAT(disbursement_date,'%Y-%m') m FROM loan_applications WHERE disbursement_date BETWEEN ? AND ? UNION SELECT DISTINCT DATE_FORMAT(completed_at,'%Y-%m') FROM rto_requests WHERE completed_at BETWEEN ? AND ?) m WHERE m.m IS NOT NULL ORDER BY m.m",
                [$f, $t, $f, $t . ' 23:59:59'], [1, 2, 3, 4]]],
            'rto' => ['RTO services', 'CRM', 'rto.view', 'RTO requests created in the period', function ($f, $t, $b) use ($br) {
                [$w, $p] = Scope::where('r', ['branch' => 'branch_id', 'owners' => ['assigned_to', 'created_by']]); [$bw, $bp] = $br('r.branch_id', $b);
                return [['Request', 'Service', 'Customer', 'Status', 'Charge', 'Govt fee', 'Received', 'Expected', 'Completed'], "SELECT r.request_no, r.service_type, c.name, r.status, r.service_charge, r.govt_fee, r.amount_received, r.expected_completion_date, r.completed_at FROM rto_requests r JOIN customers c ON c.id = r.customer_id
                     WHERE r.deleted_at IS NULL AND r.created_at BETWEEN ? AND ? AND {$w}{$bw} ORDER BY r.id", [$f, $t . ' 23:59:59', ...$p, ...$bp], [4, 5, 6]]; }],
            'audit' => ['Audit activity', 'Admin', 'reports.audit', 'Audit events per user and module', fn($f, $t, $b) => [['User', 'Module', 'Action', 'Events', 'Last at'],
                "SELECT COALESCE(u.name,'System'), a.module, a.action, COUNT(*), MAX(a.created_at) FROM audit_logs a LEFT JOIN users u ON u.id = a.user_id WHERE a.created_at BETWEEN ? AND ? GROUP BY u.name, a.module, a.action ORDER BY COUNT(*) DESC", [$f, $t . ' 23:59:59'], []]],
        ];
    }

    public function index(): void
    {
        $groups = [];
        foreach ($this->catalog() as $slug => [$title, $group, $perm, $desc]) if (Auth::can($perm)) $groups[$group][] = [$slug, $title, $desc];
        $h = '';
        foreach ($groups as $g => $items) {
            $h .= '<h2 class="mb-3 mt-2 text-sm font-semibold uppercase tracking-wide text-ink-500">' . e($g) . '</h2><div class="mb-6 grid gap-3 sm:grid-cols-2 xl:grid-cols-3">';
            foreach ($items as [$slug, $title, $desc]) $h .= '<a href="' . e(url('/reports/' . $slug)) . '" class="card flex items-start gap-3 p-4 transition hover:border-brand-300 hover:shadow-pop"><span class="grid h-9 w-9 shrink-0 place-items-center rounded-lg bg-brand-50 text-brand-600 dark:bg-brand-500/10">' . icon('file-bar-chart', 'h-4 w-4') . '</span><span><span class="block font-semibold">' . e($title) . '</span><span class="text-xs text-ink-500">' . e($desc) . '</span></span></a>';
            $h .= '</div>';
        }
        View::show('generic/list', ['title' => 'Reports', 'subtitle' => 'All reports respect your permissions and branch access.', 'body' => '', 'before' => $h ?: empty_state('No reports available for your role', '', 'file-bar-chart'), 'crumbs' => ['Reports' => null]]);
    }

    public function show(string $slug): void
    {
        $cat = $this->catalog();
        if (!isset($cat[$slug])) throw new HttpException(404);
        [$title, , $perm, $desc, $builder] = $cat[$slug];
        Auth::authorize($perm);
        $from = Request::str('from', date('Y-m-01'));
        $to = Request::str('to', date('Y-m-d'));
        if (!strtotime($from) || !strtotime($to) || $to < $from) [$from, $to] = [date('Y-m-01'), date('Y-m-d')];
        $branch = Request::int('branch_id');
        if ($branch && !array_key_exists($branch, Scope::allowedBranches())) $branch = 0;
        $extra = '';
        if ($slug === 'target-achievement') {
            [$headers, $rows, $money] = $this->targets($from, $to, $branch);
        } elseif ($slug === 'business-by') {
            $dim = Request::str('by', 'lender');
            $extra = '<select name="by" class="input sm:w-48" data-autosubmit aria-label="Group by">' . options(['lender' => 'By lender', 'product' => 'By product', 'dsa' => 'By DSA', 'dealer' => 'By dealer', 'branch' => 'By branch', 'owner' => 'By sales owner'], $dim) . '</select>';
            [$headers, $rows, $money] = $this->businessBy($dim, $from, $to, $branch);
        } else {
            [$headers, $sql, $params, $money] = $builder($from, $to, $branch);
            $rows = DB::query($sql . ' LIMIT 20000', $params)->fetchAll(\PDO::FETCH_NUM);
        }
        if (in_array(Request::str('format'), ['csv', 'xlsx', 'pdf'], true)) {
            if (!Auth::can('reports.export')) throw new HttpException(403);
            Audit::log('export', 'reports', null, null, ['report' => $slug, 'rows' => count($rows), 'from' => $from, 'to' => $to]);
            Exporter::send(Request::str('format'), $title, $headers, $rows, ['Period' => fmt_date($from) . ' – ' . fmt_date($to)]);
        }
        // Totals for money / numeric columns
        $totals = [];
        foreach ($money as $i) $totals[$i] = \App\Core\Money::add(...array_map(fn($r) => $r[$i] ?? 0, $rows ?: [[$i => 0]]));
        $sortCol = Request::int('sort', -1);
        if ($sortCol >= 0 && $sortCol < count($headers)) usort($rows, fn($a, $b) => Request::str('dir') === 'desc' ? ($b[$sortCol] <=> $a[$sortCol]) : ($a[$sortCol] <=> $b[$sortCol]));
        $page = max(1, Request::int('page', 1));
        $per = 50;
        $slice = array_slice($rows, ($page - 1) * $per, $per);
        $h = '<div class="table-wrap"><table class="table" id="report"><thead><tr>';
        foreach ($headers as $i => $hd) $h .= '<th><a class="hover:text-ink-800" href="' . e(Request::queryWith(['sort' => $i, 'dir' => $sortCol === $i && Request::str('dir') !== 'desc' ? 'desc' : 'asc', 'page' => null])) . '">' . e($hd) . ($sortCol === $i ? (Request::str('dir') === 'desc' ? ' ↓' : ' ↑') : '') . '</a></th>';
        $h .= '</tr></thead><tbody>';
        foreach ($slice as $r) {
            $h .= '<tr>';
            foreach ($r as $i => $v) $h .= '<td class="' . (in_array($i, $money, true) ? 'num' : '') . '">' . e(in_array($i, $money, true) ? money($v) : ($v ?? '—')) . '</td>';
            $h .= '</tr>';
        }
        if ($totals && $rows) { $h .= '<tr class="font-semibold">'; foreach ($headers as $i => $_) $h .= '<td class="' . (isset($totals[$i]) ? 'num' : '') . '">' . ($i === 0 ? 'Total (all rows)' : (isset($totals[$i]) ? e(money($totals[$i])) : '')) . '</td>'; $h .= '</tr>'; }
        $h .= '</tbody></table></div>' . ($rows ? pagination(count($rows), $page, $per) : empty_state('No data for this period', 'Try a wider date range.', 'file-bar-chart'));
        $filters = '<input type="date" name="from" value="' . e($from) . '" class="input sm:w-44" aria-label="From"><input type="date" name="to" value="' . e($to) . '" class="input sm:w-44" aria-label="To">' . (count($b = Scope::allowedBranches()) > 1 ? $this->select('branch_id', $b, 'All branches') : '') . $extra;
        $actions = '<button type="button" class="btn-secondary" data-print>' . icon('printer') . 'Print</button>' . (can('reports.export') ? export_menu('/reports/' . $slug) : '');
        $this->list($title, $h, ['subtitle' => $desc . ' · ' . number_format(count($rows)) . ' rows', 'filters' => $filters, 'actions' => $actions, 'crumbs' => ['Reports' => '/reports', $title => null]]);
    }

    private function businessBy(string $dim, string $f, string $t, int $b): array
    {
        [$w, $p] = Scope::where('la', LoanService::SCOPE);
        [$grp, $join] = match ($dim) {
            'product' => ['lp.name', 'JOIN loan_products lp ON lp.id = la.loan_product_id'],
            'dsa' => ["COALESCE(d.name, 'Direct (no DSA)')", 'LEFT JOIN dsa_partners d ON d.id = la.dsa_partner_id'],
            'dealer' => ["COALESCE(dl.showroom_name, 'No dealer')", 'LEFT JOIN dealers dl ON dl.id = la.dealer_id'],
            'branch' => ["COALESCE(br.name, '—')", 'LEFT JOIN branches br ON br.id = la.branch_id'],
            'owner' => ["COALESCE(u.name, '—')", 'LEFT JOIN users u ON u.id = la.sales_owner_id'],
            default => ["COALESCE(bp.name, '—')", 'LEFT JOIN bank_submissions bs ON bs.id = la.final_bank_submission_id LEFT JOIN bank_partners bp ON bp.id = bs.bank_partner_id'],
        };
        $bw = $b ? ' AND la.branch_id = ?' : '';
        $rows = DB::query("SELECT {$grp} g, COUNT(*), SUM(la.disbursed_amount), ROUND(AVG(la.disbursed_amount),2), ROUND(AVG(la.interest_rate),2) FROM loan_applications la {$join} WHERE la.deleted_at IS NULL AND la.disbursement_date BETWEEN ? AND ? AND {$w}{$bw} GROUP BY g ORDER BY SUM(la.disbursed_amount) DESC", [$f, $t, ...$p, ...($b ? [$b] : [])])->fetchAll(\PDO::FETCH_NUM);
        return [[ucfirst($dim), 'Disbursed loans', 'Disbursed amount', 'Average ticket', 'Avg. rate %'], $rows, [2, 3]];
    }

    private function targets(string $f, string $t, int $b): array
    {
        [$w, $p] = Scope::where('tg', ['employee' => 'employee_id', 'branch' => 'branch_id']);
        $sql = "SELECT tg.*, k.name AS kpi, k.metric, k.unit, COALESCE(CONCAT(e.first_name,' ',COALESCE(e.last_name,'')), br.name, d.name, dl.showroom_name) AS who FROM targets tg JOIN kpis k ON k.id = tg.kpi_id LEFT JOIN employees e ON e.id = tg.employee_id LEFT JOIN branches br ON br.id = tg.branch_id
                LEFT JOIN dsa_partners d ON d.id = tg.dsa_partner_id LEFT JOIN dealers dl ON dl.id = tg.dealer_id WHERE tg.period_start <= ? AND tg.period_end >= ? AND {$w}" . ($b ? ' AND (tg.branch_id = ? OR e.branch_id = ?)' : '');
        $rows = \App\Services\PerformanceService::targetsWithProgress(DB::all($sql, [$t, $f, ...$p, ...($b ? [$b, $b] : [])]));
        return [['Assignee', 'Type', 'KPI', 'Period', 'Target', 'Achieved', 'Achievement %'], array_map(fn($r) => [$r['who'], $r['assignee_type'], $r['kpi'], $r['period_start'] . ' to ' . $r['period_end'], $r['target_value'], $r['achieved'], $r['pct']], $rows), []];
    }
}
