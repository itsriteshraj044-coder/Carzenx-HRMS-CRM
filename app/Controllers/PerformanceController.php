<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Audit;
use App\Core\Auth;
use App\Core\DB;
use App\Core\HttpException;
use App\Core\Notifier;
use App\Core\Request;
use App\Core\Response;
use App\Core\Scope;
use App\Core\ValidationException;
use App\Core\Validator;
use App\Core\View;
use App\Services\PerformanceService;

final class PerformanceController extends Controller
{
    private const EMP_SCOPE = ['branch' => 'branch_id', 'employee' => 'id'];

    private function period(): array
    {
        $from = Request::str('from', date('Y-m-01'));
        $to = Request::str('to', date('Y-m-t'));
        if (!strtotime($from) || !strtotime($to) || $to < $from) [$from, $to] = [date('Y-m-01'), date('Y-m-t')];
        return [$from, $to];
    }

    private function targets(string $from, string $to, ?int $employeeId = null): array
    {
        [$w, $p] = Scope::where('t', ['employee' => 'employee_id', 'branch' => 'branch_id']);
        $sql = "SELECT t.*, k.name AS kpi, k.metric, k.unit, CONCAT(e.first_name, ' ', COALESCE(e.last_name,'')) AS emp_name, b.name AS branch_name, d.name AS dsa_name, dl.showroom_name AS dealer_name
                FROM targets t JOIN kpis k ON k.id = t.kpi_id LEFT JOIN employees e ON e.id = t.employee_id LEFT JOIN branches b ON b.id = t.branch_id
                LEFT JOIN dsa_partners d ON d.id = t.dsa_partner_id LEFT JOIN dealers dl ON dl.id = t.dealer_id WHERE t.period_start <= ? AND t.period_end >= ?";
        $params = [$to, $from];
        if ($employeeId) { $sql .= ' AND t.employee_id = ?'; $params[] = $employeeId; }
        else { $sql .= " AND {$w}"; array_push($params, ...$p); }
        return PerformanceService::targetsWithProgress(DB::all($sql . ' ORDER BY t.period_start DESC LIMIT 200', $params));
    }

    private function targetTable(array $rows): string
    {
        return data_table($rows, [
            'who' => ['Assignee', fn($t) => e($t['emp_name'] ?? $t['branch_name'] ?? $t['dsa_name'] ?? $t['dealer_name'] ?? '—') . '<div class="text-xs text-ink-500">' . e(humanize($t['assignee_type'])) . '</div>'],
            'kpi' => ['KPI', fn($t) => e($t['kpi']) . '<div class="text-xs text-ink-500">' . e(fmt_date($t['period_start']) . ' – ' . fmt_date($t['period_end'])) . '</div>'],
            'target' => ['Target', fn($t) => e($t['unit'] === 'amount' ? money_short($t['target_value']) : (float) $t['target_value'])],
            'ach' => ['Achieved', fn($t) => e($t['unit'] === 'amount' ? money_short($t['achieved']) : $t['achieved'])],
            'pct' => ['Progress', fn($t) => '<div class="flex items-center gap-2"><div class="h-1.5 w-24 rounded-full bg-ink-100 dark:bg-ink-800"><div class="h-1.5 rounded-full ' . ($t['pct'] >= 100 ? 'bg-emerald-500' : ($t['pct'] >= 60 ? 'bg-brand-600' : 'bg-amber-500')) . '" style="width:' . min(100, $t['pct']) . '%"></div></div><span class="text-xs font-semibold">' . e($t['pct']) . '%</span></div>'],
        ], fn($t) => '/targets/' . $t['id'], 'tg', empty_state('No targets for this period', 'Create targets to track achievement automatically from CRM data.', 'crosshair'));
    }

    public function index(): void
    {
        [$from, $to] = $this->period();
        $users = Auth::scope() === 'company' ? null : Scope::teamUserIds();
        if (Auth::scope() === 'branch') $users = array_map('intval', DB::column('SELECT id FROM users WHERE branch_id IN (' . DB::in(Auth::branchIds() ?: [0]) . ')', Auth::branchIds() ?: [0]));
        $board = PerformanceService::leaderboard($from, $to, $users, 15);
        foreach ($board as $i => &$b) $b['rank'] = $i + 1;
        unset($b);
        $lb = data_table($board, [
            'rank' => ['#', fn($r) => '<span class="grid h-7 w-7 place-items-center rounded-full ' . ($r['rank'] <= 3 ? 'bg-amber-100 text-amber-800' : 'bg-ink-100 text-ink-600') . ' text-xs font-bold">' . $r['rank'] . '</span>'],
            'name' => ['Employee', fn($r) => '<span class="font-semibold">' . e($r['name']) . '</span>'],
            'leads' => ['Leads', fn($r) => (int) $r['leads']], 'conv' => ['Converted', fn($r) => (int) $r['converted'] . ' <span class="text-xs text-ink-500">(' . pct($r['converted'], max(1, $r['leads'])) . ')</span>'],
            'cases' => ['Disbursed cases', fn($r) => (int) $r['cases']], 'amt' => ['Disbursed amount', fn($r) => '<strong>' . e(money_short($r['amount'])) . '</strong>'],
        ], null, 'lb', empty_state('No disbursements in this period', '', 'trophy'));
        $html = '<div class="grid gap-5 xl:grid-cols-2"><div class="card"><div class="card-header"><h2 class="card-title">Leaderboard · disbursements</h2></div>' . $lb . '</div>'
            . '<div class="card"><div class="card-header"><h2 class="card-title">Targets & achievement</h2>' . (can('performance.create') ? btn_link('New target', '/targets/create', 'plus', 'btn-secondary btn-sm', ['data-slideover' => '', 'data-title' => 'New target']) : '') . '</div>' . $this->targetTable($this->targets($from, $to)) . '</div></div>';
        $actions = btn_link('Reviews', '/reviews', 'clipboard-check') . btn_link('Goals', '/goals', 'flag') . (can('performance.review') ? btn_link('PIPs', '/pips', 'life-buoy') : '') . btn_link('KPIs', '/kpis', 'gauge');
        $filters = '<input type="date" name="from" value="' . e($from) . '" class="input sm:w-44" aria-label="From"><input type="date" name="to" value="' . e($to) . '" class="input sm:w-44" aria-label="To">';
        View::show('generic/list', ['title' => 'Performance', 'subtitle' => 'Achievement is calculated live from leads, applications, disbursements and follow-ups.', 'actions' => $actions, 'before' => '<form method="get" class="card mb-5 flex flex-wrap gap-2 p-3">' . $filters . '<button class="btn-secondary">Apply</button></form>' . $html, 'body' => '', 'crumbs' => ['Performance' => null]]);
    }

    public function mine(): void
    {
        $eid = Auth::employeeId();
        if (!$eid) {
            \App\Core\Session::flash('info', 'Your login is not linked to an employee profile, so there is no personal performance page.');
            Response::redirect(Auth::can('performance.view') ? '/performance' : '/dashboard');
        }
        [$from, $to] = $this->period();
        $reviews = DB::all('SELECT * FROM performance_reviews WHERE employee_id = ? ORDER BY period_end DESC', [$eid]);
        $goals = DB::all('SELECT * FROM goals WHERE employee_id = ? ORDER BY due_date', [$eid]);
        $html = '<div class="grid gap-5 xl:grid-cols-2"><div class="card xl:col-span-2"><div class="card-header"><h2 class="card-title">My targets</h2></div>' . $this->targetTable($this->targets($from, $to, $eid)) . '</div>'
            . '<div class="card"><div class="card-header"><h2 class="card-title">My reviews</h2></div>' . data_table($reviews, ['p' => ['Period', fn($r) => e($r['period_label'])], 's' => ['Status', fn($r) => badge($r['status'])], 'r' => ['Final rating', fn($r) => e($r['final_rating'] ?? '—')]], fn($r) => '/reviews/' . $r['id'], 'rv', empty_state('No reviews yet', '', 'clipboard-check')) . '</div>'
            . '<div class="card"><div class="card-header"><h2 class="card-title">My goals</h2></div>' . data_table($goals, ['t' => ['Goal', fn($g) => e($g['title'])], 'd' => ['Due', fn($g) => e(fmt_date($g['due_date']))], 'p' => ['Progress', fn($g) => (int) $g['progress'] . '%'], 's' => ['Status', fn($g) => badge($g['status'])]], null, 'gl', empty_state('No goals yet', '', 'flag')) . '</div></div>';
        View::show('generic/list', ['title' => 'My performance', 'body' => '', 'before' => $html, 'crumbs' => ['My workspace' => '/me', 'Performance' => null]]);
    }

    public function reviews(): void
    {
        [$w, $p] = Scope::where('e', self::EMP_SCOPE);
        $rows = DB::all("SELECT r.*, e.first_name, e.last_name, e.employee_code FROM performance_reviews r JOIN employees e ON e.id = r.employee_id WHERE {$w} ORDER BY r.period_end DESC, r.id DESC LIMIT 200", $p);
        $create = '';
        if (can('performance.create')) {
            $emps = DB::pairs("SELECT e.id, CONCAT(e.first_name, ' ', COALESCE(e.last_name,''), ' · ', e.employee_code) FROM employees e WHERE e.deleted_at IS NULL AND e.status NOT IN ('exited','terminated') AND {$w} ORDER BY e.first_name", $p);
            $create = '<div class="card mb-5"><div class="card-header"><h2 class="card-title">Start a review cycle</h2></div><div class="card-body"><form method="post" action="' . e(url('/reviews')) . '" data-ajax data-on-success="reload" class="grid gap-3 sm:grid-cols-5">' . csrf_field()
                . form_field('employee_id', ['label' => 'Employee', 'type' => 'select', 'placeholder_option' => 'All employees in my scope'], null, $emps)
                . form_field('period_label', ['label' => 'Period label', 'required' => true, 'placeholder' => 'Q1 FY ' . \App\Core\Settings::financialYear()['label']])
                . form_field('period_start', ['label' => 'From', 'type' => 'date', 'required' => true]) . form_field('period_end', ['label' => 'To', 'type' => 'date', 'required' => true])
                . '<div class="flex items-end"><button class="btn-primary w-full" type="submit">Create</button></div></form></div></div>';
        }
        $body = data_table($rows, [
            'emp' => ['Employee', fn($r) => '<span class="font-semibold">' . e(trim($r['first_name'] . ' ' . $r['last_name'])) . '</span><div class="text-xs text-ink-500">' . e($r['employee_code']) . '</div>'],
            'period' => ['Period', fn($r) => e($r['period_label'])], 'self' => ['Self rating', fn($r) => e($r['self_rating'] ?? '—')], 'mgr' => ['Manager rating', fn($r) => e($r['manager_rating'] ?? '—')],
            'final' => ['Final', fn($r) => e($r['final_rating'] ?? '—')], 'inc' => ['Incentive eligible', fn($r) => $r['incentive_eligible'] ? badge('active', 'Yes') : '—'], 'status' => ['Status', fn($r) => badge($r['status'])],
        ], fn($r) => '/reviews/' . $r['id'], 'rvw', empty_state('No reviews yet', '', 'clipboard-check'));
        $this->list('Performance reviews', $body, ['before' => $create, 'crumbs' => ['Performance' => '/performance', 'Reviews' => null]]);
    }

    public function createReview(): void
    {
        $d = Validator::validate(Request::all(), ['employee_id' => 'nullable|int', 'period_label' => 'required|len:40', 'period_start' => 'required|date', 'period_end' => 'required|date|after_or_equal:period_start']);
        [$w, $p] = Scope::where('e', self::EMP_SCOPE);
        $ids = $d['employee_id'] ? [(int) $d['employee_id']] : array_map('intval', DB::column("SELECT e.id FROM employees e WHERE e.deleted_at IS NULL AND e.status NOT IN ('exited','terminated','onboarding') AND {$w}", $p));
        $n = 0;
        DB::transaction(function () use ($ids, $d, &$n) {
            foreach ($ids as $eid) {
                $emp = Scope::assert('employees', $eid, self::EMP_SCOPE);
                if (DB::value('SELECT COUNT(*) FROM performance_reviews WHERE employee_id = ? AND period_start = ? AND period_end = ?', [$eid, $d['period_start'], $d['period_end']])) continue;
                $rid = DB::insert('performance_reviews', ['employee_id' => $eid, 'reviewer_employee_id' => $emp['reporting_manager_id'], 'period_label' => $d['period_label'], 'period_start' => $d['period_start'], 'period_end' => $d['period_end'], 'status' => 'self_review', 'created_by' => Auth::id()]);
                if ($emp['user_id']) Notifier::send((int) $emp['user_id'], 'deadline', 'Self-assessment due', $d['period_label'], '/reviews/' . $rid);
                $n++;
            }
        });
        Response::success("{$n} review(s) created.", '/reviews');
    }

    private function findReview(int $id): array
    {
        $r = DB::one("SELECT r.*, e.first_name, e.last_name, e.employee_code, e.user_id AS emp_user, m.user_id AS mgr_user FROM performance_reviews r JOIN employees e ON e.id = r.employee_id LEFT JOIN employees m ON m.id = r.reviewer_employee_id WHERE r.id = ?", [$id]) ?? throw new HttpException(404);
        $self = (int) $r['employee_id'] === Auth::employeeId();
        $isMgr = (int) $r['mgr_user'] === Auth::id();
        if (!$self && !$isMgr) { Auth::authorize('performance.view'); Scope::assert('employees', (int) $r['employee_id'], self::EMP_SCOPE); }
        return $r + ['_self' => $self, '_mgr' => $isMgr || Auth::can('performance.review')];
    }

    public function review(int $id): void
    {
        $r = $this->findReview($id);
        $emp = DB::find('employees', (int) $r['employee_id']);
        $who = ['user_id' => (int) $emp['user_id']];
        $metrics = [];
        foreach (['leads_created' => 'Leads created', 'leads_converted' => 'Leads converted', 'disbursement_count' => 'Loans disbursed', 'disbursement_amount' => 'Disbursement amount', 'followups_completed' => 'Follow-ups completed'] as $m => $l) {
            $v = $emp['user_id'] ? PerformanceService::achieved($m, $r['period_start'], $r['period_end'], $who) : 0;
            $metrics[] = [$l, $m === 'disbursement_amount' ? money_short($v) : (string) $v];
        }
        $att = DB::one("SELECT SUM(status IN ('present','on_duty')) p, SUM(status = 'half_day') h, SUM(is_late) l FROM attendance WHERE employee_id = ? AND date BETWEEN ? AND ?", [$r['employee_id'], $r['period_start'], $r['period_end']]);
        $metrics[] = ['Days present', (string) (int) $att['p']];
        $metrics[] = ['Late marks', (string) (int) $att['l']];
        View::show('performance/review', ['title' => 'Review · ' . trim($r['first_name'] . ' ' . $r['last_name']), 'r' => $r, 'metrics' => $metrics, 'crumbs' => ['Reviews' => can('performance.view') ? '/reviews' : '/me/performance', $r['period_label'] => null]]);
    }

    public function saveReview(int $id): void
    {
        $r = $this->findReview($id);
        $stage = Request::str('stage');
        if ($stage === 'self') {
            if (!$r['_self'] || $r['status'] !== 'self_review') throw ValidationException::one('self_assessment', 'Self-assessment is not open.');
            $d = Validator::validate(Request::all(), ['self_assessment' => 'required|len:5000', 'self_rating' => 'required|decimal|min:1|max:5']);
            DB::update('performance_reviews', $d + ['status' => 'manager_review'], 'id = ?', [$id]);
            if ($r['mgr_user']) Notifier::send((int) $r['mgr_user'], 'approval_pending', 'Review ready for manager feedback', trim($r['first_name'] . ' ' . $r['last_name']), '/reviews/' . $id);
        } elseif ($stage === 'manager') {
            if (!$r['_mgr'] || $r['_self'] || !in_array($r['status'], ['manager_review', 'self_review'], true)) throw ValidationException::one('manager_feedback', 'Manager review is not open for you.');
            $d = Validator::validate(Request::all(), ['manager_feedback' => 'required|len:5000', 'manager_rating' => 'required|decimal|min:1|max:5', 'final_rating' => 'required|decimal|min:1|max:5', 'incentive_eligible' => 'bool']);
            DB::update('performance_reviews', $d + ['status' => 'completed', 'completed_at' => date('Y-m-d H:i:s')], 'id = ?', [$id]);
            if ($r['emp_user']) Notifier::send((int) $r['emp_user'], 'system', 'Performance review completed', $r['period_label'], '/reviews/' . $id);
        } else throw ValidationException::one('stage', 'Invalid stage.');
        Audit::log('review_' . $stage, 'performance_reviews', $id);
        Response::success('Review saved.', '/reviews/' . $id);
    }
}
