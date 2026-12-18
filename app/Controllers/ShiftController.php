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
use App\Services\AttendanceService;

/** Shift assignments (incl. rotation via date-ranged rows) and shift change requests. */
final class ShiftController extends Controller
{
    private const EMP_SCOPE = ['branch' => 'branch_id', 'employee' => 'id'];

    public function assignments(): void
    {
        [$w, $p] = Scope::where('e', self::EMP_SCOPE);
        [$rows, $total, $page, $per] = $this->paginate('SELECT sa.*, s.name AS shift, e.first_name, e.last_name, e.employee_code',
            "FROM shift_assignments sa JOIN shifts s ON s.id = sa.shift_id JOIN employees e ON e.id = sa.employee_id WHERE {$w}", $p, 'sa.effective_from DESC, sa.id DESC');
        $body = data_table($rows, [
            'emp' => ['Employee', fn($r) => e(trim($r['first_name'] . ' ' . $r['last_name'])) . '<div class="text-xs text-ink-500">' . e($r['employee_code']) . '</div>'],
            'shift' => ['Shift', fn($r) => e($r['shift'])],
            'from' => ['From', fn($r) => e(fmt_date($r['effective_from']))],
            'to' => ['To', fn($r) => $r['effective_to'] ? e(fmt_date($r['effective_to'])) : 'Ongoing'],
            'notes' => ['Notes', fn($r) => e($r['notes'] ?? '')],
        ], null, 'sa', empty_state('No shift assignments', 'Employees use their default shift until assigned.', 'clock')) . ($rows ? pagination($total, $page, $per) : '');
        $actions = btn_link('Shifts', '/shifts', 'clock') . btn_link('Change requests', '/shift-requests', 'inbox') . (can('shifts.edit') ? btn_link('Assign / rotate shift', '/shift-assignments/create', 'plus', 'btn-primary', ['data-slideover' => '', 'data-title' => 'Assign shift']) : '');
        $this->list('Shift assignments', $body, ['actions' => $actions, 'subtitle' => 'Date-ranged assignments support rotation schedules.', 'crumbs' => ['Shifts' => '/shifts', 'Assignments' => null]]);
    }

    public function assignForm(): void
    {
        [$w, $p] = Scope::where('e', self::EMP_SCOPE);
        $emps = DB::all("SELECT e.id, CONCAT(e.first_name, ' ', COALESCE(e.last_name,''), ' · ', e.employee_code) AS n FROM employees e WHERE e.deleted_at IS NULL AND e.status NOT IN ('exited','terminated') AND {$w} ORDER BY e.first_name", $p);
        $list = '<div class="max-h-56 space-y-1 overflow-y-auto rounded-lg border border-ink-200 p-2 dark:border-ink-700" data-bulk-scope><label class="flex items-center gap-2 border-b border-ink-100 pb-1 text-xs font-semibold"><input type="checkbox" class="checkbox" data-bulk-all>Select all</label>';
        foreach ($emps as $e) $list .= '<label class="flex items-center gap-2 text-sm"><input type="checkbox" class="checkbox" name="employee_ids[]" value="' . (int) $e['id'] . '" data-bulk-item>' . e($e['n']) . '</label>';
        $list .= '</div>';
        $this->form('Assign shift', '/shift-assignments', [
            'emps' => ['type' => 'html', 'html' => '<span class="label">Employees *</span>' . $list],
            'shift_id' => ['label' => 'Shift', 'type' => 'select', 'required' => true],
            'effective_from' => ['label' => 'Effective from', 'type' => 'date', 'required' => true],
            'effective_to' => ['label' => 'Effective to (optional — for rotations)', 'type' => 'date'],
            'set_default' => ['label' => "Also set as employee's default shift", 'type' => 'bool'],
            'notes' => ['label' => 'Notes', 'col' => 'full'],
        ], ['effective_from' => date('Y-m-d')], ['optionsMap' => ['shift_id' => DB::pairs('SELECT id, name FROM shifts WHERE is_active = 1 ORDER BY name')], 'submit' => 'Assign']);
    }

    public function assign(): void
    {
        $d = Validator::validate(Request::all(), ['shift_id' => 'required|int|exists:shifts', 'effective_from' => 'required|date', 'effective_to' => 'nullable|date|after_or_equal:effective_from', 'set_default' => 'bool', 'notes' => 'nullable|len:255']);
        $ids = array_values(array_unique(array_filter(array_map('intval', Request::arr('employee_ids')))));
        if (!$ids) throw ValidationException::one('employee_ids', 'Select at least one employee.');
        DB::transaction(function () use ($ids, $d) {
            foreach ($ids as $eid) {
                Scope::assert('employees', $eid, self::EMP_SCOPE);
                DB::insert('shift_assignments', ['employee_id' => $eid, 'shift_id' => $d['shift_id'], 'effective_from' => $d['effective_from'], 'effective_to' => $d['effective_to'], 'notes' => $d['notes'], 'created_by' => Auth::id()]);
                if ($d['set_default']) DB::update('employees', ['shift_id' => $d['shift_id']], 'id = ?', [$eid]);
            }
            Audit::log('assign', 'shifts', (int) $d['shift_id'], null, ['employees' => $ids, 'from' => $d['effective_from'], 'to' => $d['effective_to']]);
        });
        Response::success('Shift assigned to ' . count($ids) . ' employee(s).', '/shift-assignments');
    }

    public function requestChange(): void
    {
        $emp = AttendanceService::employeeForUser();
        $d = Validator::validate(Request::all(), ['to_shift_id' => 'required|int|exists:shifts', 'date_from' => 'required|date', 'date_to' => 'nullable|date|after_or_equal:date_from', 'reason' => 'required|len:500']);
        if ($d['date_from'] < date('Y-m-d')) throw ValidationException::one('date_from', 'Choose today or a future date.');
        $current = AttendanceService::shiftFor((int) $emp['id'], $d['date_from']);
        $id = DB::insert('shift_change_requests', $d + ['employee_id' => $emp['id'], 'from_shift_id' => $current['id'] ?? null]);
        $mgr = Notifier::managerUserOf((int) $emp['id']);
        $mgr ? Notifier::send($mgr, 'approval_pending', 'Shift change request', trim($emp['first_name'] . ' ' . $emp['last_name']), '/shift-requests')
            : Notifier::toPermission('shifts.approve', 'approval_pending', 'Shift change request', trim($emp['first_name'] . ' ' . $emp['last_name']), '/shift-requests');
        Audit::log('request', 'shift_change_requests', $id);
        Response::success('Shift change request submitted.', '/me/attendance');
    }

    public function requests(): void
    {
        [$w, $p] = Scope::where('e', self::EMP_SCOPE);
        $rows = DB::all("SELECT r.*, e.first_name, e.last_name, e.employee_code, f.name AS from_shift, t.name AS to_shift FROM shift_change_requests r JOIN employees e ON e.id = r.employee_id
            LEFT JOIN shifts f ON f.id = r.from_shift_id JOIN shifts t ON t.id = r.to_shift_id WHERE {$w} ORDER BY r.status = 'pending' DESC, r.id DESC LIMIT 200", $p);
        $canApprove = can('shifts.approve');
        $body = data_table($rows, [
            'emp' => ['Employee', fn($r) => e(trim($r['first_name'] . ' ' . $r['last_name'])) . '<div class="text-xs text-ink-500">' . e($r['employee_code']) . '</div>'],
            'change' => ['Change', fn($r) => e(($r['from_shift'] ?? 'Default') . ' → ' . $r['to_shift'])],
            'dates' => ['Dates', fn($r) => e(fmt_date($r['date_from']) . ($r['date_to'] ? ' – ' . fmt_date($r['date_to']) : ' onwards'))],
            'reason' => ['Reason', fn($r) => e(str_limit($r['reason'], 70))],
            'status' => ['Status', fn($r) => badge($r['status'])],
            'act' => ['', fn($r) => $canApprove && $r['status'] === 'pending' ? '<div class="flex justify-end gap-1">' . post_button('Approve', '/shift-requests/' . $r['id'] . '/review', 'btn-success btn-sm', '', ['fields' => ['decision' => 'approve'], 'ajax' => true])
                . post_button('Reject', '/shift-requests/' . $r['id'] . '/review', 'btn-secondary btn-sm', '', ['fields' => ['decision' => 'reject'], 'ajax' => true, 'input' => 'remarks', 'confirm' => 'Reject this request?', 'required' => true]) . '</div>' : ''],
        ], null, 'scr', empty_state('No shift change requests', '', 'inbox'));
        $this->list('Shift change requests', $body, ['crumbs' => ['Shifts' => '/shifts', 'Requests' => null], 'actions' => btn_link('Assignments', '/shift-assignments', 'calendar-range')]);
    }

    public function review(int $id): void
    {
        $r = DB::one('SELECT * FROM shift_change_requests WHERE id = ?', [$id]) ?? throw new HttpException(404);
        Scope::assert('employees', (int) $r['employee_id'], self::EMP_SCOPE);
        if ($r['status'] !== 'pending') throw ValidationException::one('decision', 'Already reviewed.');
        $this->denySelf((int) $r['employee_id'], 'decision', 'review a shift change request');
        $approve = Request::str('decision') === 'approve';
        DB::transaction(function () use ($r, $approve, $id) {
            if ($approve) DB::insert('shift_assignments', ['employee_id' => $r['employee_id'], 'shift_id' => $r['to_shift_id'], 'effective_from' => $r['date_from'], 'effective_to' => $r['date_to'], 'notes' => 'Change request #' . $id, 'created_by' => Auth::id()]);
            DB::update('shift_change_requests', ['status' => $approve ? 'approved' : 'rejected', 'reviewed_by' => Auth::id(), 'reviewed_at' => date('Y-m-d H:i:s'), 'review_remarks' => Request::str('remarks') ?: null], 'id = ?', [$id]);
            Audit::log($approve ? 'approve' : 'reject', 'shift_change_requests', $id);
        });
        $uid = Notifier::userForEmployee((int) $r['employee_id']);
        if ($uid) Notifier::send($uid, 'approval_pending', 'Shift change ' . ($approve ? 'approved' : 'rejected'), '', '/me/attendance');
        Response::success('Request ' . ($approve ? 'approved.' : 'rejected.'), '/shift-requests');
    }
}
