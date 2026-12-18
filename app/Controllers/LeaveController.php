<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Audit;
use App\Core\Auth;
use App\Core\DB;
use App\Core\Files;
use App\Core\HttpException;
use App\Core\Notifier;
use App\Core\Request;
use App\Core\Response;
use App\Core\Scope;
use App\Core\ValidationException;
use App\Core\Validator;
use App\Core\View;
use App\Services\AttendanceService;
use App\Services\Exporter;
use App\Services\LeaveService;

final class LeaveController extends Controller
{
    private const EMP_SCOPE = ['branch' => 'branch_id', 'employee' => 'id'];
    private const STATUSES = ['pending' => 'Pending', 'approved' => 'Approved', 'rejected' => 'Rejected', 'cancelled' => 'Cancelled', 'cancel_requested' => 'Cancellation requested'];

    public function mine(): void
    {
        $emp = AttendanceService::employeeForUser();
        $fy = LeaveService::fyYear();
        $types = DB::all("SELECT * FROM leave_types WHERE is_active = 1 AND (gender_restriction = 'any' OR gender_restriction = ?) ORDER BY name", [$emp['gender'] ?? '']);
        $balances = [];
        foreach ($types as $t) $balances[] = $t + LeaveService::balance((int) $emp['id'], (int) $t['id'], $fy);
        $requests = DB::all('SELECT lr.*, lt.name AS type_name FROM leave_requests lr JOIN leave_types lt ON lt.id = lr.leave_type_id WHERE lr.employee_id = ? ORDER BY lr.from_date DESC LIMIT 50', [$emp['id']]);
        $cards = '<div class="mb-5 grid grid-cols-2 gap-3 md:grid-cols-4">';
        foreach ($balances as $b) {
            if (!(int) $b['is_paid'] && $b['available'] == 0) continue;
            $cards .= kpi_card($b['name'], rtrim(rtrim(number_format($b['available'], 2), '0'), '.') ?: '0', 'plane', (int) $b['is_paid'] ? 'brand' : 'amber', 'Used ' . (float) $b['used'] . ($b['pending'] ? ' · pending ' . (float) $b['pending'] : ''));
        }
        $cards .= '</div>';
        $body = data_table($requests, [
            'type' => ['Leave', fn($r) => '<span class="font-semibold">' . e($r['type_name']) . '</span>'],
            'dates' => ['Dates', fn($r) => e(fmt_date($r['from_date']) . ' – ' . fmt_date($r['to_date']))],
            'days' => ['Days', fn($r) => e((float) $r['days'])],
            'status' => ['Status', fn($r) => badge($r['status'], self::STATUSES[$r['status']]) . ($r['rejection_reason'] ? '<div class="text-xs text-ink-500">' . e($r['rejection_reason']) . '</div>' : '')],
            'act' => ['', fn($r) => in_array($r['status'], ['pending', 'approved'], true) && ($r['status'] === 'pending' || $r['to_date'] >= date('Y-m-d'))
                ? post_button($r['status'] === 'pending' ? 'Cancel' : 'Request cancellation', '/me/leave/' . $r['id'] . '/cancel', 'btn-ghost btn-sm text-red-600', '', ['ajax' => true, 'confirm' => 'Cancel this leave?', 'input' => 'reason', 'input_label' => 'Reason', 'required' => $r['status'] === 'approved']) : ''],
        ], null, 'myleave', empty_state('No leave requests yet', '', 'plane', btn_link('Apply for leave', '/me/leave/apply', 'plus', 'btn-primary')));
        $this->list('My leave', $body, ['subtitle' => 'Financial year ' . \App\Core\Settings::financialYear()['label'], 'actions' => btn_link('Apply for leave', '/me/leave/apply', 'plus', 'btn-primary'), 'before' => $cards, 'crumbs' => ['My workspace' => '/me', 'Leave' => null]]);
    }

    public function applyForm(): void
    {
        $emp = AttendanceService::employeeForUser();
        $this->form('Apply for leave', '/me/leave/apply', [
            'leave_type_id' => ['label' => 'Leave type', 'type' => 'select', 'required' => true, 'col' => 'full'],
            'from_date' => ['label' => 'From', 'type' => 'date', 'required' => true],
            'from_session' => ['label' => 'Starting', 'type' => 'select', 'required' => true, 'options' => ['full' => 'Full day', 'second_half' => 'From second half']],
            'to_date' => ['label' => 'To', 'type' => 'date', 'required' => true],
            'to_session' => ['label' => 'Ending', 'type' => 'select', 'required' => true, 'options' => ['full' => 'Full day', 'first_half' => 'After first half']],
            'reason' => ['label' => 'Reason', 'type' => 'textarea', 'required' => true],
            'attachment' => ['label' => 'Attachment (e.g. medical certificate)', 'type' => 'file', 'col' => 'full'],
        ], ['from_date' => date('Y-m-d'), 'to_date' => date('Y-m-d')], ['optionsMap' => ['leave_type_id' => DB::pairs("SELECT id, name FROM leave_types WHERE is_active = 1 AND (gender_restriction = 'any' OR gender_restriction = ?) ORDER BY name", [$emp['gender'] ?? ''])],
            'submit' => 'Submit request', 'back' => '/me/leave', 'subtitle' => 'Weekly offs and holidays are excluded automatically.', 'crumbs' => ['My leave' => '/me/leave', 'Apply' => null]]);
    }

    public function apply(): void
    {
        $emp = AttendanceService::employeeForUser();
        $d = Validator::validate(Request::all(), ['leave_type_id' => 'required|int', 'from_date' => 'required|date', 'to_date' => 'required|date|after_or_equal:from_date', 'from_session' => 'required|in:full,second_half', 'to_session' => 'required|in:full,first_half', 'reason' => 'required|len:1000']);
        $id = DB::transaction(function () use ($emp, $d) {
            $fid = ($f = Request::file('attachment')) ? Files::store($f, 'leave') : null;
            return LeaveService::apply($emp, $d, $fid);
        });
        Audit::log('apply', 'leave', $id);
        Response::success('Leave request submitted for approval.', '/me/leave');
    }

    public function cancel(int $id): void
    {
        $lr = DB::one('SELECT * FROM leave_requests WHERE id = ? AND employee_id = ?', [$id, Auth::employeeId()]) ?? throw new HttpException(404);
        // Conditional updates: if the approver acted on the request meanwhile, nothing changes and the user is told.
        $changed = 'This request was just actioned by your approver. Refresh the page and try again.';
        if ($lr['status'] === 'pending') {
            if (!DB::update('leave_requests', ['status' => 'cancelled', 'cancel_reason' => Request::str('reason') ?: null], "id = ? AND status = 'pending'", [$id])) throw ValidationException::one('reason', $changed);
            $msg = 'Leave request cancelled.';
        } elseif ($lr['status'] === 'approved') {
            if (Request::str('reason') === '') throw ValidationException::one('reason', 'Give a reason for cancellation.');
            if (!DB::update('leave_requests', ['status' => 'cancel_requested', 'cancel_reason' => Request::str('reason')], "id = ? AND status = 'approved'", [$id])) throw ValidationException::one('reason', $changed);
            $mgr = Notifier::managerUserOf((int) $lr['employee_id']);
            if ($mgr) Notifier::send($mgr, 'leave', 'Leave cancellation requested', fmt_date($lr['from_date']) . ' – ' . fmt_date($lr['to_date']), '/leave/' . $id);
            else Notifier::toPermission('leave.approve', 'leave', 'Leave cancellation requested', fmt_date($lr['from_date']) . ' – ' . fmt_date($lr['to_date']), '/leave/' . $id);
            $msg = 'Cancellation request sent to your approver.';
        } else throw ValidationException::one('reason', 'This leave cannot be cancelled.');
        Audit::log('cancel', 'leave', $id);
        Response::success($msg, '/me/leave');
    }

    private function scoped(): array
    {
        [$w, $p] = Scope::where('e', self::EMP_SCOPE);
        return [$w, $p];
    }

    public function index(): void
    {
        [$w, $p] = $this->scoped();
        $status = Request::str('status', 'pending');
        $where = $w;
        if ($status !== 'all') { $where .= ' AND lr.status ' . ($status === 'pending' ? "IN ('pending','cancel_requested')" : '= ?'); if ($status !== 'pending') $p[] = $status; }
        if (Request::int('leave_type_id')) { $where .= ' AND lr.leave_type_id = ?'; $p[] = Request::int('leave_type_id'); }
        if (($q = Request::str('q')) !== '') { $where .= ' AND (e.first_name LIKE ? OR e.last_name LIKE ? OR e.employee_code LIKE ?)'; array_push($p, ...array_fill(0, 3, $this->like($q))); }
        [$rows, $total, $page, $per] = $this->paginate('SELECT lr.*, lt.name AS type_name, e.first_name, e.last_name, e.employee_code',
            "FROM leave_requests lr JOIN leave_types lt ON lt.id = lr.leave_type_id JOIN employees e ON e.id = lr.employee_id WHERE {$where}", $p, 'lr.from_date DESC');
        $canApprove = can('leave.approve');
        $me = Auth::employeeId();
        $body = data_table($rows, [
            'emp' => ['Employee', fn($r) => '<span class="font-semibold">' . e(trim($r['first_name'] . ' ' . $r['last_name'])) . '</span><div class="text-xs text-ink-500">' . e($r['employee_code']) . '</div>'],
            'type' => ['Leave', fn($r) => e($r['type_name'])],
            'dates' => ['Dates', fn($r) => e(fmt_date($r['from_date']) . ' – ' . fmt_date($r['to_date']))],
            'days' => ['Days', fn($r) => e((float) $r['days'])],
            'reason' => ['Reason', fn($r) => e(str_limit($r['cancel_reason'] && $r['status'] === 'cancel_requested' ? 'Cancel: ' . $r['cancel_reason'] : $r['reason'], 60))],
            'status' => ['Status', fn($r) => badge($r['status'], self::STATUSES[$r['status']])],
            'act' => ['', fn($r) => $canApprove && in_array($r['status'], ['pending', 'cancel_requested'], true) && (int) $r['employee_id'] !== $me ? '<div class="flex justify-end gap-1">'
                . post_button('Approve', '/leave/' . $r['id'] . '/review', 'btn-success btn-sm', '', ['fields' => ['decision' => 'approve'], 'ajax' => true, 'confirm' => $r['status'] === 'cancel_requested' ? 'Approve cancellation and restore the balance?' : 'Approve this leave?'])
                . post_button('Reject', '/leave/' . $r['id'] . '/review', 'btn-secondary btn-sm', '', ['fields' => ['decision' => 'reject'], 'ajax' => true, 'confirm' => 'Reject?', 'input' => 'reason', 'input_label' => 'Reason', 'required' => true]) . '</div>' : ''],
        ], fn($r) => '/leave/' . $r['id'], 'lv', empty_state('No leave requests', '', 'plane')) . ($rows ? pagination($total, $page, $per) : '');
        $tabs = $this->tabLinks(['pending' => ['Awaiting action', '/leave'], 'approved' => ['Approved', '/leave?status=approved'], 'rejected' => ['Rejected', '/leave?status=rejected'], 'all' => ['All', '/leave?status=all']], $status);
        $actions = btn_link('Calendar', '/leave/calendar', 'calendar-days') . btn_link('Balances', '/leave/balances', 'scale') . btn_link('Leave types', '/leave-types', 'settings-2') . (can('leave.export') ? export_menu('/leave/export') : '');
        $this->list('Leave management', $body, ['tabs' => $tabs, 'actions' => $actions, 'filters' => $this->search('Employee') . $this->select('leave_type_id', DB::pairs('SELECT id, name FROM leave_types ORDER BY name'), 'All leave types') . '<input type="hidden" name="status" value="' . e($status) . '">', 'crumbs' => ['Leave' => null]]);
    }

    public function show(int $id): void
    {
        $lr = DB::one('SELECT lr.*, lt.name AS type_name, e.first_name, e.last_name, e.employee_code, e.branch_id, u.name AS actioned_name FROM leave_requests lr JOIN leave_types lt ON lt.id = lr.leave_type_id JOIN employees e ON e.id = lr.employee_id LEFT JOIN users u ON u.id = lr.actioned_by WHERE lr.id = ?', [$id]) ?? throw new HttpException(404);
        if ((int) $lr['employee_id'] !== Auth::employeeId()) { Auth::authorize('leave.view'); Scope::assert('employees', (int) $lr['employee_id'], self::EMP_SCOPE); }
        $bal = LeaveService::balance((int) $lr['employee_id'], (int) $lr['leave_type_id'], LeaveService::fyYear($lr['from_date']));
        $overlap = DB::all("SELECT e.first_name, e.last_name, lr.from_date, lr.to_date FROM leave_requests lr JOIN employees e ON e.id = lr.employee_id WHERE lr.status = 'approved' AND e.branch_id <=> ? AND lr.employee_id <> ? AND lr.from_date <= ? AND lr.to_date >= ? LIMIT 10", [$lr['branch_id'], $lr['employee_id'], $lr['to_date'], $lr['from_date']]);
        $html = '<div class="grid gap-5 lg:grid-cols-3"><div class="card lg:col-span-2"><div class="card-body"><dl class="dl">'
            . '<div><dt>Employee</dt><dd>' . e(trim($lr['first_name'] . ' ' . $lr['last_name']) . ' · ' . $lr['employee_code']) . '</dd></div><div><dt>Leave type</dt><dd>' . e($lr['type_name']) . '</dd></div>'
            . '<div><dt>Dates</dt><dd>' . e(fmt_date($lr['from_date']) . ($lr['from_session'] !== 'full' ? ' (2nd half)' : '') . ' – ' . fmt_date($lr['to_date']) . ($lr['to_session'] !== 'full' ? ' (1st half)' : '')) . '</dd></div>'
            . '<div><dt>Working days</dt><dd>' . e((float) $lr['days']) . '</dd></div><div><dt>Status</dt><dd>' . badge($lr['status'], self::STATUSES[$lr['status']]) . '</dd></div><div><dt>Actioned by</dt><dd>' . e(($lr['actioned_name'] ?? '—') . ($lr['actioned_at'] ? ' · ' . fmt_datetime($lr['actioned_at']) : '')) . '</dd></div>'
            . '<div class="sm:col-span-2 lg:col-span-3"><dt>Reason</dt><dd>' . nl2br(e($lr['reason'])) . '</dd></div>'
            . ($lr['rejection_reason'] ? '<div class="sm:col-span-2 lg:col-span-3"><dt>Rejection reason</dt><dd>' . e($lr['rejection_reason']) . '</dd></div>' : '')
            . ($lr['cancel_reason'] ? '<div class="sm:col-span-2 lg:col-span-3"><dt>Cancellation reason</dt><dd>' . e($lr['cancel_reason']) . '</dd></div>' : '')
            . ($lr['attachment_file_id'] ? '<div><dt>Attachment</dt><dd><a class="link" target="_blank" rel="noopener" href="' . e(url('/leave/' . $id . '/attachment')) . '">View attachment</a></dd></div>' : '')
            . '</dl></div></div><div class="space-y-5"><div class="card"><div class="card-header"><h2 class="card-title">Balance (' . e($lr['type_name']) . ')</h2></div><div class="card-body space-y-1 text-sm">'
            . '<div class="flex justify-between"><span class="text-muted">Available</span><strong>' . e($bal['available']) . '</strong></div><div class="flex justify-between"><span class="text-muted">Used</span><span>' . e((float) $bal['used']) . '</span></div><div class="flex justify-between"><span class="text-muted">Pending</span><span>' . e($bal['pending']) . '</span></div></div></div>'
            . '<div class="card"><div class="card-header"><h2 class="card-title">Others away (same branch)</h2></div><div class="card-body text-sm">' . ($overlap ? implode('', array_map(fn($o) => '<div>' . e(trim($o['first_name'] . ' ' . $o['last_name'])) . ' <span class="text-muted">' . e(fmt_date($o['from_date']) . ' – ' . fmt_date($o['to_date'])) . '</span></div>', $overlap)) : '<span class="text-muted">No overlapping approved leave.</span>') . '</div></div></div></div>';
        $actions = '';
        if (can('leave.approve') && in_array($lr['status'], ['pending', 'cancel_requested'], true) && (int) $lr['employee_id'] !== Auth::employeeId()) {
            $actions = post_button('Approve', '/leave/' . $id . '/review', 'btn-success', 'check', ['fields' => ['decision' => 'approve'], 'ajax' => true, 'confirm' => 'Approve?']) . post_button('Reject', '/leave/' . $id . '/review', 'btn-secondary', 'x', ['fields' => ['decision' => 'reject'], 'ajax' => true, 'confirm' => 'Reject?', 'input' => 'reason', 'required' => true]);
        }
        View::show('generic/list', ['title' => 'Leave request', 'actions' => $actions, 'body' => '', 'before' => $html, 'crumbs' => ['Leave' => '/leave', 'Request #' . $id => null]]);
    }

    public function review(int $id): void
    {
        $lr = DB::one('SELECT employee_id FROM leave_requests WHERE id = ?', [$id]) ?? throw new HttpException(404);
        Scope::assert('employees', (int) $lr['employee_id'], self::EMP_SCOPE);
        $decision = Request::str('decision');
        if (!in_array($decision, ['approve', 'reject'], true)) throw ValidationException::one('decision', 'Invalid decision.');
        $res = LeaveService::review($id, $decision, Request::str('reason') ?: null);
        Response::success($res['message'], '/leave');
    }

    public function attachment(int $id): void
    {
        $lr = DB::one('SELECT * FROM leave_requests WHERE id = ?', [$id]) ?? throw new HttpException(404);
        if ((int) $lr['employee_id'] !== Auth::employeeId()) { Auth::authorize('leave.view'); Scope::assert('employees', (int) $lr['employee_id'], self::EMP_SCOPE); }
        if (!$lr['attachment_file_id']) throw new HttpException(404);
        Audit::log('document_access', 'leave', $id);
        Files::serve((int) $lr['attachment_file_id']);
    }

    public function balances(): void
    {
        [$w, $p] = $this->scoped();
        $fy = Request::int('fy', LeaveService::fyYear());
        $types = DB::all('SELECT * FROM leave_types WHERE is_active = 1 ORDER BY name');
        $emps = DB::all("SELECT e.id, e.first_name, e.last_name, e.employee_code, e.gender FROM employees e WHERE e.deleted_at IS NULL AND e.status NOT IN ('exited','terminated') AND {$w} ORDER BY e.first_name LIMIT 300", $p);
        $cols = ['emp' => ['Employee', fn($r) => '<span class="font-semibold">' . e(trim($r['first_name'] . ' ' . $r['last_name'])) . '</span><div class="text-xs text-ink-500">' . e($r['employee_code']) . '</div>']];
        $bal = [];
        foreach ($emps as $e) foreach ($types as $t) $bal[$e['id']][$t['id']] = LeaveService::balance((int) $e['id'], (int) $t['id'], $fy);
        foreach ($types as $t) $cols['t' . $t['id']] = [e($t['code']), fn($r) => e(rtrim(rtrim(number_format($bal[$r['id']][$t['id']]['available'], 2), '0'), '.') ?: '0')];
        $adjust = '';
        if (can('leave.adjust')) {
            $adjust = '<div class="card mb-5"><div class="card-header"><h2 class="card-title">Adjust a balance</h2>' . post_button('Credit annual quotas for FY', '/leave/allocate', 'btn-secondary btn-sm', 'refresh-cw', ['fields' => ['fy' => $fy], 'confirm' => 'Credit configured quotas/accruals for every employee in scope for this financial year? Already-credited balances are not duplicated.']) . '</div><div class="card-body">'
                . '<form method="post" action="' . e(url('/leave/balances/adjust')) . '" data-ajax data-on-success="reload" class="grid gap-3 sm:grid-cols-5">' . csrf_field() . '<input type="hidden" name="fy" value="' . $fy . '">'
                . form_field('employee_id', ['label' => 'Employee', 'type' => 'select', 'required' => true], null, array_column(array_map(fn($e) => ['id' => $e['id'], 'n' => trim($e['first_name'] . ' ' . $e['last_name']) . ' · ' . $e['employee_code']], $emps), 'n', 'id'))
                . form_field('leave_type_id', ['label' => 'Leave type', 'type' => 'select', 'required' => true], null, array_column($types, 'name', 'id'))
                . form_field('days', ['label' => 'Days (+ credit / − debit)', 'type' => 'decimal', 'required' => true])
                . form_field('reason', ['label' => 'Reason', 'required' => true])
                . '<div class="flex items-end"><button class="btn-primary w-full" type="submit">Apply</button></div></form></div></div>';
        }
        $fyStart = (int) \App\Core\Settings::get('company.fy_start_month', 4);
        $fys = [];
        for ($y = LeaveService::fyYear() + 1; $y >= LeaveService::fyYear() - 3; $y--) $fys[$y] = \App\Core\Settings::financialYear(sprintf('%04d-%02d-15', $y, $fyStart))['label'];
        $this->list('Leave balances', data_table($emps, $cols, fn($r) => '/employees/' . $r['id'], 'bal', empty_state('No employees', '', 'users')),
            ['subtitle' => 'Available days per leave type', 'before' => $adjust, 'filters' => $this->select('fy', $fys, 'Financial year'), 'crumbs' => ['Leave' => '/leave', 'Balances' => null]]);
    }

    public function adjust(): void
    {
        $d = Validator::validate(Request::all(), ['employee_id' => 'required|int', 'leave_type_id' => 'required|int|exists:leave_types', 'days' => 'required|decimal', 'reason' => 'required|len:255', 'fy' => 'required|int']);
        Scope::assert('employees', (int) $d['employee_id'], self::EMP_SCOPE);
        $this->denySelf((int) $d['employee_id'], 'employee_id', 'adjust the leave balance');
        if ((float) $d['days'] == 0.0) throw ValidationException::one('days', 'Enter a non-zero adjustment.');
        DB::transaction(function () use ($d) {
            LeaveService::ensureBalance((int) $d['employee_id'], (int) $d['leave_type_id'], (int) $d['fy']);
            DB::query('UPDATE leave_balances SET adjusted = adjusted + ? WHERE employee_id = ? AND leave_type_id = ? AND fy_start_year = ?', [$d['days'], $d['employee_id'], $d['leave_type_id'], $d['fy']]);
            LeaveService::ledger((int) $d['employee_id'], (int) $d['leave_type_id'], (int) $d['fy'], (float) $d['days'], 'adjustment', $d['reason']);
            Audit::log('balance_adjust', 'leave', (int) $d['employee_id'], null, $d);
        });
        Response::success('Balance adjusted.', '/leave/balances');
    }

    public function allocate(): void
    {
        $fy = Request::int('fy', LeaveService::fyYear());
        [$w, $p] = $this->scoped();
        $n = 0;
        DB::transaction(function () use ($w, $p, $fy, &$n) {
            $types = DB::column('SELECT id FROM leave_types WHERE is_active = 1');
            foreach (DB::column("SELECT e.id FROM employees e WHERE e.deleted_at IS NULL AND e.status NOT IN ('exited','terminated') AND {$w}", $p) as $eid) {
                foreach ($types as $t) LeaveService::ensureBalance((int) $eid, (int) $t, $fy);
                $n++;
            }
        });
        Audit::log('allocate', 'leave', null, null, ['fy' => $fy, 'employees' => $n]);
        Response::success("Balances credited for {$n} employee(s).", '/leave/balances?fy=' . $fy);
    }

    public function calendar(): void
    {
        [$w, $p] = $this->scoped();
        $month = Request::str('month', date('Y-m'));
        if (!preg_match('/^\d{4}-\d{2}$/', $month)) $month = date('Y-m');
        $start = $month . '-01';
        $end = date('Y-m-t', strtotime($start));
        $rows = DB::all("SELECT lr.*, lt.code, e.first_name, e.last_name FROM leave_requests lr JOIN leave_types lt ON lt.id = lr.leave_type_id JOIN employees e ON e.id = lr.employee_id
            WHERE lr.status IN ('approved','pending') AND lr.from_date <= ? AND lr.to_date >= ? AND {$w}", [$end, $start, ...$p]);
        $days = [];
        foreach ($rows as $r) for ($ts = max(strtotime($r['from_date']), strtotime($start)); $ts <= min(strtotime($r['to_date']), strtotime($end)); $ts += 86400) $days[date('Y-m-d', $ts)][] = $r;
        $holidays = DB::pairs('SELECT date, name FROM holidays WHERE date BETWEEN ? AND ? AND branch_id IS NULL', [$start, $end]);
        $h = '<div class="card-body"><div class="mb-3 flex items-center justify-between"><a class="btn-ghost btn-sm" href="?month=' . e(date('Y-m', strtotime($start . ' -1 month'))) . '">' . icon('chevron-left') . '</a><h2 class="font-semibold">' . e(date('F Y', strtotime($start))) . '</h2><a class="btn-ghost btn-sm" href="?month=' . e(date('Y-m', strtotime($start . ' +1 month'))) . '">' . icon('chevron-right') . '</a></div>';
        $h .= '<div class="cal-grid mb-1 text-center text-[0.68rem] font-semibold uppercase text-ink-400"><div>Sun</div><div>Mon</div><div>Tue</div><div>Wed</div><div>Thu</div><div>Fri</div><div>Sat</div></div><div class="cal-grid">' . str_repeat('<div></div>', (int) date('w', strtotime($start)));
        for ($ts = strtotime($start); $ts <= strtotime($end); $ts += 86400) {
            $d = date('Y-m-d', $ts);
            $h .= '<div class="cal-cell"><div class="font-semibold">' . date('j', $ts) . '</div>' . (isset($holidays[$d]) ? '<div class="truncate text-violet-600">' . e($holidays[$d]) . '</div>' : '');
            foreach (array_slice($days[$d] ?? [], 0, 3) as $r) $h .= '<div class="mt-0.5 truncate rounded px-1 ' . ($r['status'] === 'approved' ? 'bg-sky-100 text-sky-800 dark:bg-sky-500/20 dark:text-sky-200' : 'bg-amber-100 text-amber-800 dark:bg-amber-500/20 dark:text-amber-200') . '">' . e($r['first_name'] . ' · ' . $r['code']) . '</div>';
            if (count($days[$d] ?? []) > 3) $h .= '<div class="text-ink-500">+' . (count($days[$d]) - 3) . ' more</div>';
            $h .= '</div>';
        }
        $h .= '</div><p class="mt-3 text-xs text-ink-500">Blue = approved, amber = pending.</p></div>';
        $this->list('Leave calendar', $h, ['crumbs' => ['Leave' => '/leave', 'Calendar' => null]]);
    }

    public function export(): void
    {
        [$w, $p] = $this->scoped();
        $from = Request::str('date_from', date('Y-01-01'));
        $to = Request::str('date_to', date('Y-12-31'));
        $rows = [];
        foreach (DB::query("SELECT lr.*, lt.name AS type_name, e.employee_code, e.first_name, e.last_name FROM leave_requests lr JOIN leave_types lt ON lt.id = lr.leave_type_id JOIN employees e ON e.id = lr.employee_id WHERE lr.from_date <= ? AND lr.to_date >= ? AND {$w} ORDER BY lr.from_date", [$to, $from, ...$p]) as $r) {
            $rows[] = [$r['employee_code'], trim($r['first_name'] . ' ' . $r['last_name']), $r['type_name'], $r['from_date'], $r['to_date'], $r['days'], $r['status'], $r['reason']];
        }
        Audit::log('export', 'leave', null, null, ['rows' => count($rows)]);
        Exporter::send(Request::str('format', 'xlsx'), 'Leave requests', ['Code', 'Employee', 'Type', 'From', 'To', 'Days', 'Status', 'Reason'], $rows);
    }
}
