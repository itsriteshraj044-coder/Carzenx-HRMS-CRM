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
use App\Services\AttendanceService as AS_;
use App\Services\Exporter;

final class AttendanceController extends Controller
{
    private const EMP_SCOPE = ['branch' => 'branch_id', 'employee' => 'id'];

    /* ---------------- Self-service ---------------- */

    public function mine(): void
    {
        $emp = AS_::employeeForUser();
        $date = AS_::attendanceDate($emp);
        $today = DB::one('SELECT * FROM attendance WHERE employee_id = ? AND date = ?', [$emp['id'], $date]);
        $onBreak = $today ? (bool) DB::value('SELECT COUNT(*) FROM attendance_breaks WHERE attendance_id = ? AND end_at IS NULL', [$today['id']]) : false;
        $month = Request::str('month', date('Y-m'));
        if (!preg_match('/^\d{4}-\d{2}$/', $month)) $month = date('Y-m');
        View::show('attendance/mine', [
            'title' => 'My attendance', 'emp' => $emp, 'today' => $today, 'onBreak' => $onBreak, 'policy' => AS_::policyFor($emp),
            'shift' => AS_::shiftFor((int) $emp['id'], date('Y-m-d')), 'month' => $month, 'calendar' => $this->calendar($emp, $month),
            'corrections' => DB::all('SELECT * FROM attendance_corrections WHERE employee_id = ? ORDER BY id DESC LIMIT 10', [$emp['id']]),
            'shifts' => DB::pairs('SELECT id, name FROM shifts WHERE is_active = 1 ORDER BY name'),
            'crumbs' => ['My workspace' => '/me', 'Attendance' => null],
        ]);
    }

    public function checkIn(): void
    {
        $row = AS_::checkIn(Request::str('mode', 'office'), Request::str('lat'), Request::str('lng'), mb_substr(Request::str('remarks'), 0, 255) ?: null);
        Response::success('Checked in at ' . fmt_time($row['check_in_at']) . ($row['late_minutes'] > 0 ? " · {$row['late_minutes']} min late" : '') . '.', '/me/attendance');
    }

    public function checkOut(): void
    {
        $row = AS_::checkOut(Request::str('lat'), Request::str('lng'));
        Response::success('Checked out. Worked ' . minutes_to_hm((int) $row['worked_minutes']) . '.', '/me/attendance');
    }

    public function toggleBreak(): void
    {
        $r = AS_::toggleBreak();
        Response::success($r === 'started' ? 'Break started.' : 'Break ended.', '/me/attendance');
    }

    public function requestCorrection(): void
    {
        $emp = AS_::employeeForUser();
        $d = Validator::validate(Request::all(), ['date' => 'required|date', 'requested_check_in' => 'nullable|time', 'requested_check_out' => 'nullable|time', 'requested_status' => 'required|in:present,half_day,on_duty', 'reason' => 'required|len:500']);
        if ($d['date'] > date('Y-m-d')) throw ValidationException::one('date', 'You cannot request a correction for a future date.');
        if (strtotime($d['date']) < strtotime('-60 days')) throw ValidationException::one('date', 'Corrections are allowed only for the last 60 days.');
        if (DB::value("SELECT COUNT(*) FROM attendance_corrections WHERE employee_id = ? AND date = ? AND status = 'pending'", [$emp['id'], $d['date']])) throw ValidationException::one('date', 'A correction for this date is already pending.');
        $att = DB::one('SELECT id FROM attendance WHERE employee_id = ? AND date = ?', [$emp['id'], $d['date']]);
        $in = $d['requested_check_in'] ? $d['date'] . ' ' . $d['requested_check_in'] : null;
        $out = $d['requested_check_out'] ? $d['date'] . ' ' . $d['requested_check_out'] : null;
        if ($in && $out && strtotime($out) <= strtotime($in)) $out = date('Y-m-d H:i:s', strtotime($out . ' +1 day'));
        $id = DB::insert('attendance_corrections', ['employee_id' => $emp['id'], 'attendance_id' => $att['id'] ?? null, 'date' => $d['date'], 'requested_check_in' => $in, 'requested_check_out' => $out, 'requested_status' => $d['requested_status'], 'reason' => $d['reason']]);
        $mgr = Notifier::managerUserOf((int) $emp['id']);
        $title = 'Attendance correction request';
        $body = trim($emp['first_name'] . ' ' . $emp['last_name']) . ' · ' . fmt_date($d['date']);
        $mgr ? Notifier::send($mgr, 'attendance_correction', $title, $body, '/attendance/corrections') : Notifier::toPermission('attendance.approve', 'attendance_correction', $title, $body, '/attendance/corrections', $emp['branch_id'] ? (int) $emp['branch_id'] : null);
        Audit::log('request', 'attendance_corrections', $id);
        Response::success('Correction request submitted for approval.', '/me/attendance');
    }

    /** Builds [date => info] for a month calendar. */
    private function calendar(array $emp, string $month): array
    {
        $start = $month . '-01';
        $end = date('Y-m-t', strtotime($start));
        $att = [];
        foreach (DB::all('SELECT * FROM attendance WHERE employee_id = ? AND date BETWEEN ? AND ?', [$emp['id'], $start, $end]) as $a) $att[$a['date']] = $a;
        $leave = \App\Services\LeaveService::leaveDayMap((int) $emp['id'], $start, $end);
        $out = [];
        for ($ts = strtotime($start); $ts <= strtotime($end); $ts += 86400) {
            $d = date('Y-m-d', $ts);
            $shift = AS_::shiftFor((int) $emp['id'], $d);
            $hol = AS_::holiday($d, $emp['branch_id'] ? (int) $emp['branch_id'] : null);
            $a = $att[$d] ?? null;
            $status = $a['status'] ?? (isset($leave[$d]) ? 'leave' : ($hol ? 'holiday' : (AS_::isWeeklyOff($shift, $d) ? 'weekly_off' : ($d < date('Y-m-d') && $d >= $emp['joining_date'] ? 'absent' : ''))));
            $out[$d] = ['status' => $status, 'a' => $a, 'holiday' => $hol['name'] ?? null];
        }
        return $out;
    }

    /* ---------------- Manager / HR ---------------- */

    public function index(): void
    {
        $date = Request::str('date', date('Y-m-d'));
        if (!strtotime($date)) $date = date('Y-m-d');
        [$w, $p] = Scope::where('e', self::EMP_SCOPE);
        $where = "e.deleted_at IS NULL AND e.status NOT IN ('exited','terminated','resigned') AND e.joining_date <= ? AND {$w}";
        $params = [$date, ...$p];
        if (Request::int('branch_id')) { $where .= ' AND e.branch_id = ?'; $params[] = Request::int('branch_id'); }
        if (($q = Request::str('q')) !== '') { $where .= ' AND (e.first_name LIKE ? OR e.last_name LIKE ? OR e.employee_code LIKE ?)'; array_push($params, ...array_fill(0, 3, $this->like($q))); }
        $rows = DB::all("SELECT e.id, e.employee_code, e.first_name, e.last_name, e.branch_id, b.name AS branch, a.id AS att_id, a.check_in_at, a.check_out_at, a.status, a.mode, a.late_minutes, a.worked_minutes, a.source, a.distance_m
            FROM employees e LEFT JOIN branches b ON b.id = e.branch_id LEFT JOIN attendance a ON a.employee_id = e.id AND a.date = ? WHERE {$where} ORDER BY e.first_name", [$date, ...$params]);
        foreach ($rows as &$r) {
            if (!$r['status']) {
                $shift = AS_::shiftFor((int) $r['id'], $date);
                $r['status'] = AS_::holiday($date, $r['branch_id'] ? (int) $r['branch_id'] : null) ? 'holiday' : (AS_::isWeeklyOff($shift, $date) ? 'weekly_off' : ($date < date('Y-m-d') ? 'absent' : 'not_marked'));
            }
        }
        unset($r);
        $counts = array_count_values(array_column($rows, 'status'));
        $late = count(array_filter($rows, fn($r) => (int) $r['late_minutes'] > 0));
        $kpis = '<div class="mb-5 grid grid-cols-2 gap-3 lg:grid-cols-5">' . kpi_card('Employees', (string) count($rows), 'users') . kpi_card('Present', (string) (($counts['present'] ?? 0) + ($counts['on_duty'] ?? 0) + ($counts['half_day'] ?? 0)), 'user-check', 'green')
            . kpi_card('On leave', (string) ($counts['leave'] ?? 0), 'plane', 'sky') . kpi_card('Late arrivals', (string) $late, 'alarm-clock', 'amber') . kpi_card($date < date('Y-m-d') ? 'Absent' : 'Not marked', (string) (($counts['absent'] ?? 0) + ($counts['not_marked'] ?? 0)), 'user-x', 'red') . '</div>';
        $body = data_table($rows, [
            'emp' => ['Employee', fn($r) => '<a class="font-semibold hover:underline" href="' . e(url('/attendance/monthly?employee_id=' . $r['id'] . '&month=' . substr($date, 0, 7))) . '">' . e(trim($r['first_name'] . ' ' . $r['last_name'])) . '</a><div class="text-xs text-ink-500">' . e($r['employee_code'] . ' · ' . ($r['branch'] ?? '')) . '</div>'],
            'status' => ['Status', fn($r) => badge($r['status'] === 'not_marked' ? 'pending' : $r['status'], humanize($r['status'])) . ($r['mode'] && $r['mode'] !== 'office' ? ' ' . badge('info', strtoupper($r['mode'])) : '')],
            'in' => ['Check-in', fn($r) => e(fmt_time($r['check_in_at'])) . ((int) $r['late_minutes'] > 0 ? '<div class="text-xs text-amber-600">' . (int) $r['late_minutes'] . ' min late</div>' : '')],
            'out' => ['Check-out', fn($r) => e(fmt_time($r['check_out_at']))],
            'worked' => ['Worked', fn($r) => $r['worked_minutes'] ? e(minutes_to_hm((int) $r['worked_minutes'])) : '—'],
            'src' => ['Source', fn($r) => e(humanize($r['source'] ?? '')) . ($r['distance_m'] !== null ? '<div class="text-xs text-ink-500">' . (int) $r['distance_m'] . ' m from office</div>' : '')],
        ], null, 'att', empty_state('No employees in scope', '', 'calendar-check'));
        $actions = btn_link('Corrections', '/attendance/corrections', 'pencil-line') . (can('attendance.create') ? btn_link('Manual entry', '/attendance/manual?date=' . $date, 'plus', 'btn-secondary', ['data-slideover' => '', 'data-title' => 'Manual attendance']) : '')
            . (can('attendance.export') ? export_menu('/attendance/export') : '') . btn_link('Holidays', '/holidays', 'calendar-heart') . (can('attendance.configure') ? btn_link('Policies', '/attendance-policies', 'shield-check') : '');
        $filters = '<input type="date" name="date" value="' . e($date) . '" class="input sm:w-44" aria-label="Date">' . $this->search('Employee name or code') . $this->select('branch_id', Scope::allowedBranches(), 'All branches');
        $this->list('Attendance', $body, ['subtitle' => 'Daily attendance for ' . fmt_date($date), 'actions' => $actions, 'filters' => $filters, 'before' => $kpis, 'crumbs' => ['Attendance' => null]]);
    }

    public function monthly(): void
    {
        $empId = Request::int('employee_id') ?: (int) Auth::employeeId();
        if (!$empId) {
            \App\Core\Session::flash('info', 'Choose an employee to view their monthly attendance.');
            Response::redirect('/attendance');
        }
        [$w, $p] = Scope::where('e', self::EMP_SCOPE);
        $emp = DB::one("SELECT e.* FROM employees e WHERE e.id = ? AND e.deleted_at IS NULL AND {$w}", [$empId, ...$p]) ?? throw new HttpException(404);
        $month = Request::str('month', date('Y-m'));
        if (!preg_match('/^\d{4}-\d{2}$/', $month)) $month = date('Y-m');
        $summary = AS_::monthSummary($emp, $month . '-01');
        View::show('attendance/monthly', ['title' => 'Monthly attendance', 'emp' => $emp, 'month' => $month, 'calendar' => $this->calendar($emp, $month), 'summary' => $summary,
            'employees' => DB::pairs("SELECT e.id, CONCAT(e.first_name, ' ', COALESCE(e.last_name,''), ' · ', e.employee_code) FROM employees e WHERE e.deleted_at IS NULL AND {$w} ORDER BY e.first_name", $p),
            'crumbs' => ['Attendance' => '/attendance', 'Monthly' => null]]);
    }

    public function manualForm(): void
    {
        [$w, $p] = Scope::where('e', self::EMP_SCOPE);
        $this->form('Manual attendance entry', '/attendance/manual', [
            'employee_id' => ['label' => 'Employee', 'type' => 'select', 'required' => true, 'col' => 'full'],
            'date' => ['label' => 'Date', 'type' => 'date', 'required' => true],
            'status' => ['label' => 'Status', 'type' => 'select', 'required' => true, 'options' => ['present' => 'Present', 'half_day' => 'Half day', 'on_duty' => 'On duty', 'absent' => 'Absent']],
            'check_in' => ['label' => 'Check-in time', 'type' => 'time'],
            'check_out' => ['label' => 'Check-out time', 'type' => 'time'],
            'mode' => ['label' => 'Mode', 'type' => 'select', 'required' => true, 'options' => ['office' => 'Office', 'field' => 'Field', 'wfh' => 'Work from home'], 'default' => 'office'],
            'remarks' => ['label' => 'Reason (recorded in audit log)', 'type' => 'textarea', 'required' => true],
        ], ['date' => Request::str('date', date('Y-m-d'))], ['optionsMap' => ['employee_id' => DB::pairs("SELECT e.id, CONCAT(e.first_name, ' ', COALESCE(e.last_name,''), ' · ', e.employee_code) FROM employees e WHERE e.deleted_at IS NULL AND e.status NOT IN ('exited','terminated') AND {$w} ORDER BY e.first_name", $p)], 'submit' => 'Save attendance']);
    }

    public function manual(): void
    {
        $d = Validator::validate(Request::all(), ['employee_id' => 'required|int', 'date' => 'required|date', 'status' => 'required|in:present,half_day,on_duty,absent', 'check_in' => 'nullable|time', 'check_out' => 'nullable|time', 'mode' => 'required|in:office,field,wfh', 'remarks' => 'required|len:500']);
        Scope::assert('employees', (int) $d['employee_id'], self::EMP_SCOPE);
        $this->denySelf((int) $d['employee_id'], 'employee_id', 'enter manual attendance');
        $this->writeAttendance((int) $d['employee_id'], $d['date'], $d['check_in'], $d['check_out'], $d['status'], 'manual', $d['remarks'], $d['mode']);
        Response::success('Attendance saved.', '/attendance?date=' . $d['date']);
    }

    private function writeAttendance(int $empId, string $date, ?string $in, ?string $out, string $status, string $source, string $remarks, string $mode = 'office'): void
    {
        if ($date > date('Y-m-d')) throw ValidationException::one('date', 'Cannot record attendance for a future date.');
        $locked = DB::value("SELECT COUNT(*) FROM payroll p JOIN payroll_runs r ON r.id = p.payroll_run_id WHERE p.employee_id = ? AND p.month = ? AND r.status IN ('approved','locked','paid')", [$empId, date('Y-m-01', strtotime($date))]);
        if ($locked) throw ValidationException::one('date', 'Payroll for this month is approved/locked; attendance cannot change.');
        $inTs = $in ? $date . ' ' . (strlen($in) === 5 ? $in . ':00' : substr($in, -8)) : null;
        $outTs = $out ? $date . ' ' . (strlen($out) === 5 ? $out . ':00' : substr($out, -8)) : null;
        if ($inTs && $outTs && strtotime($outTs) <= strtotime($inTs)) $outTs = date('Y-m-d H:i:s', strtotime($outTs . ' +1 day'));
        DB::transaction(function () use ($empId, $date, $inTs, $outTs, $status, $source, $remarks, $mode) {
            $old = DB::one('SELECT * FROM attendance WHERE employee_id = ? AND date = ?', [$empId, $date]);
            $shift = AS_::shiftFor($empId, $date);
            $row = ['shift_id' => $shift['id'] ?? null, 'check_in_at' => $inTs, 'check_out_at' => $outTs, 'status' => $status, 'source' => $source, 'mode' => $mode, 'remarks' => $remarks, 'marked_by' => Auth::id(),
                'worked_minutes' => 0, 'late_minutes' => 0, 'early_minutes' => 0, 'overtime_minutes' => 0, 'is_late' => 0];
            if ($old) { DB::update('attendance', $row, 'id = ?', [$old['id']]); $id = (int) $old['id']; }
            else $id = DB::insert('attendance', $row + ['employee_id' => $empId, 'date' => $date]);
            if ($inTs && $outTs) {
                $calc = AS_::recalculate($id);
                // Manual/approved status wins over computed status when explicitly given.
                if ($calc['status'] !== $status) DB::update('attendance', ['status' => $status], 'id = ?', [$id]);
            }
            Audit::log($source === 'manual' ? 'manual_entry' : 'correction_applied', 'attendance', $id, $old, $row);
        });
    }

    public function corrections(): void
    {
        [$w, $p] = Scope::where('e', self::EMP_SCOPE);
        $status = Request::str('status', 'pending');
        $where = "{$w}";
        if ($status !== 'all') { $where .= ' AND c.status = ?'; $p[] = $status; }
        [$rows, $total, $page, $per] = $this->paginate("SELECT c.*, e.first_name, e.last_name, e.employee_code, a.check_in_at, a.check_out_at, a.status AS current_status",
            "FROM attendance_corrections c JOIN employees e ON e.id = c.employee_id LEFT JOIN attendance a ON a.id = c.attendance_id WHERE {$where}", $p, 'c.id DESC');
        $canApprove = can('attendance.approve');
        $body = data_table($rows, [
            'emp' => ['Employee', fn($r) => '<span class="font-semibold">' . e(trim($r['first_name'] . ' ' . $r['last_name'])) . '</span><div class="text-xs text-ink-500">' . e($r['employee_code']) . '</div>'],
            'date' => ['Date', fn($r) => e(fmt_date($r['date']))],
            'current' => ['Recorded', fn($r) => e(fmt_time($r['check_in_at']) . ' – ' . fmt_time($r['check_out_at'])) . '<div class="text-xs">' . e(humanize($r['current_status'] ?? 'none')) . '</div>'],
            'req' => ['Requested', fn($r) => e(fmt_time($r['requested_check_in']) . ' – ' . fmt_time($r['requested_check_out'])) . '<div class="text-xs">' . e(humanize($r['requested_status'])) . '</div>'],
            'reason' => ['Reason', fn($r) => e(str_limit($r['reason'], 80))],
            'status' => ['Status', fn($r) => badge($r['status']) . ($r['review_remarks'] ? '<div class="text-xs text-ink-500">' . e($r['review_remarks']) . '</div>' : '')],
            'act' => ['', fn($r) => $canApprove && $r['status'] === 'pending' && (int) $r['employee_id'] !== (int) Auth::employeeId() ? '<div class="flex justify-end gap-1">' . post_button('Approve', '/attendance/corrections/' . $r['id'] . '/review', 'btn-success btn-sm', '', ['fields' => ['decision' => 'approve'], 'ajax' => true, 'confirm' => 'Apply this correction to the attendance record?'])
                . post_button('Reject', '/attendance/corrections/' . $r['id'] . '/review', 'btn-secondary btn-sm', '', ['fields' => ['decision' => 'reject'], 'ajax' => true, 'confirm' => 'Reject this correction?', 'input' => 'remarks', 'input_label' => 'Reason', 'required' => true]) . '</div>' : ''],
        ], null, 'corr', empty_state('No correction requests', '', 'pencil-line')) . ($rows ? pagination($total, $page, $per) : '');
        $tabs = $this->tabLinks(['pending' => ['Pending', '/attendance/corrections'], 'approved' => ['Approved', '/attendance/corrections?status=approved'], 'rejected' => ['Rejected', '/attendance/corrections?status=rejected'], 'all' => ['All', '/attendance/corrections?status=all']], $status);
        $this->list('Attendance corrections', $body, ['tabs' => $tabs, 'crumbs' => ['Attendance' => '/attendance', 'Corrections' => null]]);
    }

    public function reviewCorrection(int $id): void
    {
        $c = DB::one('SELECT * FROM attendance_corrections WHERE id = ?', [$id]) ?? throw new HttpException(404);
        Scope::assert('employees', (int) $c['employee_id'], self::EMP_SCOPE);
        if ($c['status'] !== 'pending') throw ValidationException::one('decision', 'Already reviewed.');
        if ((int) $c['employee_id'] === (int) Auth::employeeId()) throw ValidationException::one('decision', 'You cannot approve your own correction.');
        $decision = Request::str('decision');
        $remarks = Request::str('remarks');
        if ($decision === 'reject' && $remarks === '') throw ValidationException::one('remarks', 'Give a reason.');
        DB::transaction(function () use ($c, $decision, $remarks, $id) {
            if ($decision === 'approve') {
                $old = DB::one('SELECT * FROM attendance WHERE employee_id = ? AND date = ?', [$c['employee_id'], $c['date']]);
                $in = $c['requested_check_in'] ?? $old['check_in_at'] ?? null;
                $out = $c['requested_check_out'] ?? $old['check_out_at'] ?? null;
                $this->writeAttendance((int) $c['employee_id'], $c['date'], $in ? substr($in, 11) : null, $out ? substr($out, 11) : null, $c['requested_status'], 'correction', 'Correction #' . $id . ': ' . $c['reason'], $old['mode'] ?? 'office');
            } elseif ($decision !== 'reject') throw ValidationException::one('decision', 'Invalid decision.');
            DB::update('attendance_corrections', ['status' => $decision === 'approve' ? 'approved' : 'rejected', 'reviewed_by' => Auth::id(), 'reviewed_at' => date('Y-m-d H:i:s'), 'review_remarks' => $remarks ?: null], 'id = ?', [$id]);
        });
        $uid = Notifier::userForEmployee((int) $c['employee_id']);
        if ($uid) Notifier::send($uid, 'attendance_correction', 'Attendance correction ' . ($decision === 'approve' ? 'approved' : 'rejected'), fmt_date($c['date']) . ($remarks ? ': ' . $remarks : ''), '/me/attendance');
        Response::success('Correction ' . ($decision === 'approve' ? 'approved and applied.' : 'rejected.'), '/attendance/corrections');
    }

    public function export(): void
    {
        $from = Request::str('date_from', date('Y-m-01'));
        $to = Request::str('date_to', date('Y-m-d'));
        if (!strtotime($from) || !strtotime($to) || $to < $from) throw ValidationException::one('date_from', 'Invalid date range.');
        if ((strtotime($to) - strtotime($from)) / 86400 > 370) throw ValidationException::one('date_to', 'Export at most one year at a time.');
        [$w, $p] = Scope::where('e', self::EMP_SCOPE);
        $rows = [];
        foreach (DB::query("SELECT a.*, e.employee_code, e.first_name, e.last_name, b.name AS branch FROM attendance a JOIN employees e ON e.id = a.employee_id LEFT JOIN branches b ON b.id = e.branch_id WHERE a.date BETWEEN ? AND ? AND {$w} ORDER BY a.date, e.employee_code", [$from, $to, ...$p]) as $a) {
            $rows[] = [$a['date'], $a['employee_code'], trim($a['first_name'] . ' ' . $a['last_name']), $a['branch'], $a['status'], $a['mode'], $a['check_in_at'] ? substr($a['check_in_at'], 11, 5) : '', $a['check_out_at'] ? substr($a['check_out_at'], 11, 5) : '',
                $a['worked_minutes'], $a['late_minutes'], $a['early_minutes'], $a['overtime_minutes'], $a['source']];
        }
        Audit::log('export', 'attendance', null, null, ['from' => $from, 'to' => $to, 'rows' => count($rows)]);
        Exporter::send(Request::str('format', 'xlsx'), 'Attendance ' . $from . ' to ' . $to, ['Date', 'Code', 'Employee', 'Branch', 'Status', 'Mode', 'In', 'Out', 'Worked min', 'Late min', 'Early min', 'OT min', 'Source'], $rows);
    }
}
