<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\DB;
use App\Core\Request;
use App\Core\Scope;
use App\Core\View;
use App\Services\LeadService;
use App\Services\LoanService;

/** Role-aware executive dashboard. Every number comes from live database queries within the user's data scope. */
final class DashboardController extends Controller
{
    public function index(): void
    {
        $from = Request::str('from', date('Y-m-01'));
        $to = Request::str('to', date('Y-m-d'));
        if (!strtotime($from) || !strtotime($to) || $to < $from) [$from, $to] = [date('Y-m-01'), date('Y-m-d')];
        $to2 = date('Y-m-d', strtotime($to . ' +1 day'));
        $dept = Request::int('department_id');
        $today = date('Y-m-d');
        $d = ['from' => $from, 'to' => $to, 'dept' => $dept];

        if (Auth::can('employees.view') || Auth::can('attendance.view')) {
            [$ew, $ep] = Scope::where('e', ['branch' => 'branch_id', 'employee' => 'id']);
            if ($dept) { $ew .= ' AND e.department_id = ?'; $ep[] = $dept; }
            $base = "FROM employees e WHERE e.deleted_at IS NULL AND {$ew}";
            $d['hr'] = DB::one("SELECT COUNT(*) total, SUM(e.status NOT IN ('resigned','terminated','exited','inactive')) active, SUM(e.status IN ('onboarding','probation')) probation {$base}", $ep);
            $active = "e.status NOT IN ('resigned','terminated','exited','inactive')";
            $d['att'] = DB::one("SELECT SUM(a.status IN ('present','half_day','on_duty')) present, SUM(a.status = 'leave') on_leave, SUM(a.is_late) late FROM attendance a JOIN employees e ON e.id = a.employee_id WHERE a.date = ? AND e.deleted_at IS NULL AND {$ew}", [$today, ...$ep]);
            $d['att']['absent'] = max(0, (int) $d['hr']['active'] - (int) $d['att']['present'] - (int) $d['att']['on_leave']);
            $d['pendingLeave'] = (int) DB::value("SELECT COUNT(*) FROM leave_requests lr JOIN employees e ON e.id = lr.employee_id WHERE lr.status IN ('pending','cancel_requested') AND {$ew}", $ep);
            $d['pendingCorr'] = (int) DB::value("SELECT COUNT(*) FROM attendance_corrections c JOIN employees e ON e.id = c.employee_id WHERE c.status = 'pending' AND {$ew}", $ep);
            // Upcoming 30-day window on month-day, handling the December -> January wrap.
            $md1 = date('m-d');
            $md2 = date('m-d', strtotime('+30 days'));
            $win = fn(string $col) => $md1 <= $md2 ? "DATE_FORMAT({$col}, '%m-%d') BETWEEN '{$md1}' AND '{$md2}'" : "(DATE_FORMAT({$col}, '%m-%d') >= '{$md1}' OR DATE_FORMAT({$col}, '%m-%d') <= '{$md2}')";
            $order = fn(string $col) => "(DATE_FORMAT({$col}, '%m-%d') < '{$md1}'), DATE_FORMAT({$col}, '%m-%d')";
            $d['birthdays'] = DB::all("SELECT e.id, e.first_name, e.last_name, e.dob FROM employees e WHERE e.deleted_at IS NULL AND {$active} AND e.dob IS NOT NULL AND {$ew} AND " . $win('e.dob') . ' ORDER BY ' . $order('e.dob') . ' LIMIT 6', $ep);
            $d['anniversaries'] = DB::all("SELECT e.id, e.first_name, e.last_name, e.joining_date FROM employees e WHERE e.deleted_at IS NULL AND {$active} AND {$ew} AND e.joining_date < DATE_SUB(CURDATE(), INTERVAL 300 DAY) AND " . $win('e.joining_date') . ' ORDER BY ' . $order('e.joining_date') . ' LIMIT 6', $ep);
            $d['deptDist'] = DB::all("SELECT COALESCE(dp.name, 'Unassigned') name, COUNT(*) n FROM employees e LEFT JOIN departments dp ON dp.id = e.department_id WHERE e.deleted_at IS NULL AND {$active} AND {$ew} GROUP BY dp.name ORDER BY n DESC LIMIT 8", $ep);
            if (Auth::can('payroll.view')) $d['payroll'] = DB::all("SELECT r.month, SUM(r.total_gross + r.total_employer_contrib) cost FROM payroll_runs r WHERE r.status IN ('approved','locked','paid') AND r.month >= ? GROUP BY r.month ORDER BY r.month", [date('Y-m-01', strtotime('-11 months'))]);
        }

        if (Auth::can('leads.view')) {
            [$lw, $lp] = Scope::where('l', LeadService::SCOPE);
            $d['leads'] = DB::one("SELECT COUNT(*) total, SUM(ws.code = 'new_lead') fresh, SUM(l.assigned_to IS NOT NULL) assigned, SUM(l.converted_at IS NOT NULL) converted
                FROM leads l JOIN workflow_stages ws ON ws.id = l.stage_id WHERE l.deleted_at IS NULL AND l.created_at >= ? AND l.created_at < ? AND {$lw}", [$from, $to2, ...$lp]);
            $d['leads']['rate'] = (int) $d['leads']['total'] ? round((int) $d['leads']['converted'] / (int) $d['leads']['total'] * 100, 1) : 0;
            [$fw, $fp] = Scope::where('f', ['branch' => 'branch_id', 'owners' => ['assigned_to', 'created_by']]);
            $d['fu'] = DB::one("SELECT SUM(f.status = 'pending' AND DATE(f.scheduled_at) = CURDATE()) today, SUM(f.status = 'pending' AND f.scheduled_at < NOW()) overdue FROM follow_ups f WHERE {$fw}", $fp);
            $d['sources'] = DB::all("SELECT COALESCE(ls.name, 'Unknown') name, COUNT(*) n, SUM(l.converted_at IS NOT NULL) conv FROM leads l LEFT JOIN lead_sources ls ON ls.id = l.lead_source_id WHERE l.deleted_at IS NULL AND l.created_at >= ? AND l.created_at < ? AND {$lw} GROUP BY ls.name ORDER BY n DESC LIMIT 8", [$from, $to2, ...$lp]);
            $d['funnel'] = DB::all("SELECT ws.id, ws.name, COUNT(l.id) n FROM workflow_stages ws LEFT JOIN leads l ON l.stage_id = ws.id AND l.deleted_at IS NULL AND l.archived_at IS NULL AND {$lw} WHERE ws.entity = 'lead' AND ws.is_active = 1 GROUP BY ws.id, ws.name, ws.sort_order ORDER BY ws.sort_order", $lp);
        }

        if (Auth::can('loans.view')) {
            [$aw, $ap] = Scope::where('la', LoanService::SCOPE);
            $d['loans'] = DB::one("SELECT SUM(ws.is_terminal = 0) active, SUM(ws.code IN ('documents_pending','additional_docs_required')) docs, SUM(ws.code IN ('submitted_to_bank','under_bank_review')) at_bank FROM loan_applications la JOIN workflow_stages ws ON ws.id = la.stage_id WHERE la.deleted_at IS NULL AND {$aw}", $ap);
            $d['period'] = DB::one("SELECT SUM(la.sanction_date BETWEEN ? AND ?) sanctioned, SUM(la.disbursement_date BETWEEN ? AND ?) disbursed, COALESCE(SUM(CASE WHEN la.disbursement_date BETWEEN ? AND ? THEN la.disbursed_amount END), 0) amount,
                SUM(ws.code = 'rejected' AND la.closed_at >= ? AND la.closed_at < ?) rejected FROM loan_applications la JOIN workflow_stages ws ON ws.id = la.stage_id WHERE la.deleted_at IS NULL AND {$aw}", [$from, $to, $from, $to, $from, $to, $from, $to2, ...$ap]);
            $d['monthly'] = DB::all("SELECT DATE_FORMAT(la.disbursement_date, '%Y-%m') m, COUNT(*) n, SUM(la.disbursed_amount) v FROM loan_applications la WHERE la.deleted_at IS NULL AND la.disbursement_date >= ? AND {$aw} GROUP BY m ORDER BY m", [date('Y-m-01', strtotime('-11 months')), ...$ap]);
            $d['bankWise'] = DB::all("SELECT b.name, COUNT(*) n, SUM(bs.disbursed_amount) v FROM bank_submissions bs JOIN bank_partners b ON b.id = bs.bank_partner_id JOIN loan_applications la ON la.id = bs.loan_application_id WHERE bs.status = 'disbursed' AND bs.disbursement_date BETWEEN ? AND ? AND {$aw} GROUP BY b.name ORDER BY v DESC LIMIT 8", [$from, $to, ...$ap]);
            $d['branchWise'] = DB::all("SELECT COALESCE(b.name, '—') name, COUNT(*) n, SUM(la.disbursed_amount) v FROM loan_applications la LEFT JOIN branches b ON b.id = la.branch_id WHERE la.deleted_at IS NULL AND la.disbursement_date BETWEEN ? AND ? AND {$aw} GROUP BY b.name ORDER BY v DESC LIMIT 8", [$from, $to, ...$ap]);
            $d['partnerWise'] = DB::all("SELECT x.kind, x.name, COUNT(*) n, SUM(x.v) v FROM (SELECT 'DSA' kind, d.name, la.disbursed_amount v FROM loan_applications la JOIN dsa_partners d ON d.id = la.dsa_partner_id WHERE la.deleted_at IS NULL AND la.disbursement_date BETWEEN ? AND ? AND {$aw}
                UNION ALL SELECT 'Dealer', dl.showroom_name, la.disbursed_amount FROM loan_applications la JOIN dealers dl ON dl.id = la.dealer_id WHERE la.deleted_at IS NULL AND la.disbursement_date BETWEEN ? AND ? AND {$aw}) x GROUP BY x.kind, x.name ORDER BY v DESC LIMIT 8", [$from, $to, ...$ap, $from, $to, ...$ap]);
            $d['leaders'] = \App\Services\PerformanceService::leaderboard($from, $to, Auth::scope() === 'company' ? null : (Auth::scope() === 'team' ? Scope::teamUserIds() : array_map('intval', DB::column('SELECT id FROM users WHERE branch_id IN (' . DB::in(Auth::branchIds() ?: [0]) . ')', Auth::branchIds() ?: [0]))), 6);
        }

        if (Auth::can('dashboard.finance') && Auth::can('commissions.view')) {
            $d['fin'] = DB::one("SELECT COALESCE(SUM(CASE WHEN direction = 'receivable' AND disbursement_date BETWEEN ? AND ? AND status NOT IN ('cancelled','reversed') THEN net_amount END), 0) earned,
                COALESCE(SUM(CASE WHEN direction = 'receivable' AND status IN ('calculated','approved','partially_received') THEN net_amount - received_amount END), 0) receivable,
                COALESCE(SUM(CASE WHEN direction = 'payable' AND status IN ('calculated','approved','in_payout') THEN net_amount END), 0) payable FROM commissions", [$from, $to]);
            $d['fin']['pending_payouts'] = DB::value("SELECT COALESCE(SUM(net_amount),0) FROM payouts WHERE status IN ('draft','pending_approval','approved')");
            $d['fin']['revenue'] = \App\Core\Money::add($d['fin']['earned'], DB::value("SELECT COALESCE(SUM(service_charge),0) FROM rto_requests WHERE status = 'completed' AND deleted_at IS NULL AND DATE(completed_at) BETWEEN ? AND ?", [$from, $to]));
        }
        $d['myTasks'] = Auth::can('tasks.view') ? (int) DB::value("SELECT COUNT(*) FROM tasks WHERE deleted_at IS NULL AND status NOT IN ('done','cancelled') AND (assigned_to = ? OR id IN (SELECT task_id FROM task_participants WHERE user_id = ?))", [Auth::id(), Auth::id()]) : null;
        $d['announcements'] = \App\Services\AnnouncementService::visible(3);
        $d['setup'] = Auth::isSuper() || Auth::hasRole('company_admin') ? $this->setupChecklist() : [];
        $d['departments'] = DB::pairs('SELECT id, name FROM departments WHERE deleted_at IS NULL ORDER BY name');
        $d['recent'] = \App\Services\Recent::list(6);
        View::show('dashboard/index', ['title' => 'Dashboard', 'd' => $d]);
    }

    /** Configuration gaps an administrator should close before go-live. Computed from real data. */
    private function setupChecklist(): array
    {
        $items = [
            ['Add branches', (bool) DB::value('SELECT COUNT(*) FROM branches WHERE deleted_at IS NULL'), '/branches'],
            ['Add departments & designations', (bool) DB::value('SELECT COUNT(*) FROM designations WHERE deleted_at IS NULL'), '/designations'],
            ['Review default shift timings', (bool) DB::value('SELECT COUNT(*) FROM shifts WHERE updated_at IS NOT NULL OR id > 1'), '/shifts'],
            ['Set leave quotas', (bool) DB::value('SELECT COUNT(*) FROM leave_types WHERE annual_quota > 0'), '/leave-types'],
            ['Enter PF / ESI / PT rules', (bool) DB::value('SELECT COUNT(*) FROM statutory_rules WHERE is_active = 1'), '/statutory-rules'],
            ['Add banks / NBFCs and their product criteria', (bool) DB::value('SELECT COUNT(*) FROM bank_products'), '/bank-partners'],
            ['Configure loan product documents', (bool) DB::value('SELECT COUNT(*) FROM loan_product_documents'), '/loan-products'],
            ['Create commission rules', (bool) DB::value('SELECT COUNT(*) FROM commission_rules WHERE deleted_at IS NULL'), '/commission-rules'],
            ['Configure SMTP email', \App\Core\Mailer::configured(), '/settings#email'],
            ['Add employees and logins', (int) DB::value('SELECT COUNT(*) FROM users') > 1, '/employees'],
            ['Create website lead API key', (bool) DB::value('SELECT COUNT(*) FROM api_keys WHERE revoked_at IS NULL'), '/api-keys'],
            ['Set up cron job', (bool) DB::value("SELECT COUNT(*) FROM cron_runs WHERE status = 'ok' AND started_at > NOW() - INTERVAL 2 DAY"), '/settings#cron'],
        ];
        return array_filter($items, fn($i) => !$i[1]) ? $items : [];
    }
}
