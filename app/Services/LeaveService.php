<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Auth;
use App\Core\DB;
use App\Core\Money;
use App\Core\Settings;
use App\Core\ValidationException;

/** Leave balances, day counting, overlap prevention and attendance synchronisation. */
final class LeaveService
{
    public static function fyYear(?string $date = null): int
    {
        return (int) Settings::financialYear($date)['start_year'];
    }

    /** Working days in [from, to] excluding weekly offs and holidays, honouring half-day sessions. */
    public static function countDays(array $emp, string $from, string $to, string $fromSession = 'full', string $toSession = 'full'): float
    {
        $days = 0.0;
        for ($ts = strtotime($from); $ts <= strtotime($to); $ts += 86400) {
            $d = date('Y-m-d', $ts);
            $shift = AttendanceService::shiftFor((int) $emp['id'], $d);
            if (AttendanceService::isWeeklyOff($shift, $d) || AttendanceService::holiday($d, $emp['branch_id'] ? (int) $emp['branch_id'] : null)) continue;
            $portion = 1.0;
            if ($d === $from && $fromSession === 'second_half') $portion = 0.5;
            if ($d === $to && $toSession === 'first_half') $portion = 0.5;
            $days += $portion;
        }
        return $days;
    }

    public static function balance(int $employeeId, int $leaveTypeId, ?int $fy = null, bool $lock = false): array
    {
        $fy ??= self::fyYear();
        self::ensureBalance($employeeId, $leaveTypeId, $fy);
        // With $lock the row is read with FOR UPDATE (latest committed values, held until commit) so two
        // approvals running at the same time cannot both spend the same balance.
        $b = DB::one('SELECT * FROM leave_balances WHERE employee_id = ? AND leave_type_id = ? AND fy_start_year = ?' . ($lock ? ' FOR UPDATE' : ''), [$employeeId, $leaveTypeId, $fy]);
        $fyr = self::fyRange($fy);
        $pending = (float) DB::value("SELECT COALESCE(SUM(days), 0) FROM leave_requests WHERE employee_id = ? AND leave_type_id = ? AND status = 'pending' AND from_date BETWEEN ? AND ?",
            [$employeeId, $leaveTypeId, $fyr['start'], $fyr['end']]);
        $projected = 0.0;
        if (!self::carryForwardFinal($fy)) {
            // The previous year is still running: show what would carry forward today (fixed once the year starts).
            $type = DB::find('leave_types', $leaveTypeId);
            if ($type) $projected = self::carryForwardFrom($employeeId, $type, $fy);
        }
        $available = (float) $b['opening'] + (float) $b['accrued'] + (float) $b['carried_forward'] + $projected + (float) $b['adjusted'] - (float) $b['used'];
        return $b + ['available' => round($available, 2), 'pending' => $pending, 'projected_carry_forward' => $projected];
    }

    private static function fyRange(int $fy): array
    {
        return Settings::financialYear(sprintf('%04d-%02d-15', $fy, (int) Settings::get('company.fy_start_month', 4)));
    }

    /** Carry-forward into $fy is fixed only once that financial year has started (the previous one is over). */
    private static function carryForwardFinal(int $fy): bool
    {
        return date('Y-m-d') >= self::fyRange($fy)['start'];
    }

    /** Days left in FY $fy-1 that may be carried into $fy (0 when the type does not carry forward). */
    private static function carryForwardFrom(int $employeeId, array $type, int $fy): float
    {
        if (!(int) $type['carry_forward']) return 0.0;
        $prev = DB::one('SELECT * FROM leave_balances WHERE employee_id = ? AND leave_type_id = ? AND fy_start_year = ?', [$employeeId, $type['id'], $fy - 1]);
        if (!$prev) return 0.0;
        $left = (float) $prev['opening'] + (float) $prev['accrued'] + (float) $prev['carried_forward'] + (float) $prev['adjusted'] - (float) $prev['used'];
        return round(max(0, $type['max_carry_forward'] !== null ? min($left, (float) $type['max_carry_forward']) : $left), 2);
    }

    /**
     * Creates the balance row for the FY and credits accrual/carry-forward (idempotent). Each step runs in a
     * transaction with the balance row locked, so cron and page views at the same moment cannot credit twice.
     */
    public static function ensureBalance(int $employeeId, int $leaveTypeId, int $fy): void
    {
        $type = DB::find('leave_types', $leaveTypeId);
        if (!$type) return;
        // Before crediting carry-forward, bring last year's accrual up to date (it may have had months left).
        if ((int) $type['carry_forward'] && self::carryForwardFinal($fy) && DB::value('SELECT COUNT(*) FROM leave_balances WHERE employee_id = ? AND leave_type_id = ? AND fy_start_year = ?', [$employeeId, $leaveTypeId, $fy - 1])) {
            self::accrue($employeeId, $type, $fy - 1, false);
        }
        self::accrue($employeeId, $type, $fy, true);
    }

    private static function accrue(int $employeeId, array $type, int $fy, bool $withCarryForward): void
    {
        $leaveTypeId = (int) $type['id'];
        DB::transaction(function () use ($employeeId, $type, $leaveTypeId, $fy, $withCarryForward) {
            DB::query('INSERT IGNORE INTO leave_balances (employee_id, leave_type_id, fy_start_year) VALUES (?, ?, ?)', [$employeeId, $leaveTypeId, $fy]);
            $row = DB::one('SELECT * FROM leave_balances WHERE employee_id = ? AND leave_type_id = ? AND fy_start_year = ? FOR UPDATE', [$employeeId, $leaveTypeId, $fy]);
            if ($withCarryForward && (int) $type['carry_forward'] && self::carryForwardFinal($fy) && (float) $row['carried_forward'] == 0.0
                && !DB::value("SELECT COUNT(*) FROM leave_ledger WHERE employee_id = ? AND leave_type_id = ? AND fy_start_year = ? AND entry_type = 'carry_forward'", [$employeeId, $leaveTypeId, $fy])) {
                $cf = self::carryForwardFrom($employeeId, $type, $fy);
                if ($cf > 0) {
                    DB::query('UPDATE leave_balances SET carried_forward = ? WHERE id = ?', [$cf, $row['id']]);
                    self::ledger($employeeId, $leaveTypeId, $fy, $cf, 'carry_forward', 'Carried forward from FY ' . ($fy - 1));
                }
            }
            $quota = (float) $type['annual_quota'];
            if ($quota <= 0 || $type['accrual'] === 'none') return;
            $emp = DB::one('SELECT joining_date, gender FROM employees WHERE id = ?', [$employeeId]);
            if ($type['gender_restriction'] !== 'any' && ($emp['gender'] ?? '') !== $type['gender_restriction']) return;
            $fyInfo = self::fyRange($fy);
            if ($type['accrual'] === 'annual') {
                if ($row['last_accrual_month'] === null) {
                    // Pro-rate for employees who join mid-year.
                    $credit = $quota;
                    if ($emp && $emp['joining_date'] > $fyInfo['start']) {
                        $monthsLeft = max(0, 12 - (int) floor((strtotime($emp['joining_date']) - strtotime($fyInfo['start'])) / (86400 * 30.44)));
                        $credit = round($quota * $monthsLeft / 12 * 2) / 2;
                    }
                    DB::query('UPDATE leave_balances SET accrued = accrued + ?, last_accrual_month = ? WHERE id = ?', [$credit, 'annual', $row['id']]);
                    if ($credit > 0) self::ledger($employeeId, $leaveTypeId, $fy, $credit, 'accrual', 'Annual credit');
                }
                return;
            }
            // Monthly accrual up to the current month (or FY end). The running total is rounded, not each
            // month, so twelve months always add up to exactly the annual quota.
            $start = $fyInfo['start'];
            if ($emp && $emp['joining_date'] > $start) $start = date('Y-m-01', strtotime($emp['joining_date']));
            $startYm = substr($start, 0, 7);
            $months = static fn(?string $upTo): int => $upTo === null || $upTo < $startYm ? 0
                : ((int) substr($upTo, 0, 4) - (int) substr($startYm, 0, 4)) * 12 + (int) substr($upTo, 5, 2) - (int) substr($startYm, 5, 2) + 1;
            $last = $row['last_accrual_month'] !== 'annual' ? $row['last_accrual_month'] : null;
            $limit = substr(min(date('Y-m-01'), date('Y-m-01', strtotime($fyInfo['end']))), 0, 7);
            if ($limit < $startYm || ($last !== null && $last >= $limit)) return;
            $credit = round(round($quota * $months($limit) / 12, 2) - round($quota * $months($last) / 12, 2), 2);
            DB::query('UPDATE leave_balances SET accrued = accrued + ?, last_accrual_month = ? WHERE id = ?', [$credit, $limit, $row['id']]);
            if ($credit != 0.0) self::ledger($employeeId, $leaveTypeId, $fy, $credit, 'accrual', 'Monthly accrual to ' . $limit);
        });
    }

    public static function ledger(int $emp, int $type, int $fy, float $change, string $entry, string $reason, ?int $requestId = null): void
    {
        DB::insert('leave_ledger', ['employee_id' => $emp, 'leave_type_id' => $type, 'fy_start_year' => $fy, 'change_days' => $change, 'entry_type' => $entry, 'reason' => mb_substr($reason, 0, 255), 'leave_request_id' => $requestId, 'created_by' => Auth::id(), 'created_at' => date('Y-m-d H:i:s')]);
    }

    public static function apply(array $emp, array $d, ?int $fileId): int
    {
        $type = DB::one('SELECT * FROM leave_types WHERE id = ? AND is_active = 1', [$d['leave_type_id']]);
        if (!$type) throw ValidationException::one('leave_type_id', 'Select a valid leave type.');
        if ($type['gender_restriction'] !== 'any' && $emp['gender'] !== $type['gender_restriction']) throw ValidationException::one('leave_type_id', 'This leave type is not applicable to you.');
        if ($d['to_date'] < $d['from_date']) throw ValidationException::one('to_date', 'End date must be on or after start date.');
        if (!(int) $type['allow_half_day'] && ($d['from_session'] !== 'full' || $d['to_session'] !== 'full')) throw ValidationException::one('from_session', 'Half days are not allowed for this leave type.');
        if ($d['from_date'] === $d['to_date'] && $d['from_session'] === 'second_half' && $d['to_session'] === 'first_half') throw ValidationException::one('to_session', 'Invalid session combination.');
        if (Settings::financialYear($d['from_date'])['start_year'] !== Settings::financialYear($d['to_date'])['start_year']) throw ValidationException::one('to_date', 'A leave request cannot span two financial years; split it into two requests.');
        if ($type['min_notice_days'] && strtotime($d['from_date']) < strtotime('+' . (int) $type['min_notice_days'] . ' days', strtotime(date('Y-m-d')))) {
            throw ValidationException::one('from_date', "This leave type needs {$type['min_notice_days']} days' notice.");
        }
        $days = self::countDays($emp, $d['from_date'], $d['to_date'], $d['from_session'], $d['to_session']);
        // Serialise requests of one employee (double submit / two tabs) so the overlap and balance checks hold.
        DB::query('SELECT id FROM employees WHERE id = ? FOR UPDATE', [$emp['id']]);
        if ($days <= 0) throw ValidationException::one('from_date', 'The selected dates fall on weekly offs or holidays.');
        if ($type['attachment_after_days'] !== null && $days > (float) $type['attachment_after_days'] && !$fileId) throw ValidationException::one('attachment', 'An attachment is required for this many days.');
        // Overlap prevention
        $overlap = DB::one("SELECT id, from_date, to_date FROM leave_requests WHERE employee_id = ? AND status IN ('pending','approved','cancel_requested') AND from_date <= ? AND to_date >= ? LIMIT 1", [$emp['id'], $d['to_date'], $d['from_date']]);
        if ($overlap) throw ValidationException::one('from_date', 'You already have a leave request covering ' . fmt_date($overlap['from_date']) . ' – ' . fmt_date($overlap['to_date']) . '.');
        $locked = DB::value("SELECT COUNT(*) FROM payroll p JOIN payroll_runs r ON r.id = p.payroll_run_id WHERE p.employee_id = ? AND r.status IN ('approved','locked','paid') AND p.month BETWEEN ? AND ?", [$emp['id'], date('Y-m-01', strtotime($d['from_date'])), date('Y-m-01', strtotime($d['to_date']))]);
        if ($locked) throw ValidationException::one('from_date', 'Payroll for this period is already approved; contact HR.');
        if ((int) $type['is_paid'] && !(int) $type['allow_negative']) {
            $bal = self::balance((int) $emp['id'], (int) $type['id'], self::fyYear($d['from_date']));
            if ($days > $bal['available'] - $bal['pending']) throw ValidationException::one('leave_type_id', 'Insufficient balance: ' . ($bal['available'] - $bal['pending']) . " day(s) available (after pending requests), {$days} requested.");
        }
        $approver = DB::value('SELECT m.user_id FROM employees e JOIN employees m ON m.id = e.reporting_manager_id WHERE e.id = ?', [$emp['id']]);
        $id = DB::insert('leave_requests', [
            'employee_id' => $emp['id'], 'leave_type_id' => $type['id'], 'from_date' => $d['from_date'], 'to_date' => $d['to_date'],
            'from_session' => $d['from_session'], 'to_session' => $d['to_session'], 'days' => $days, 'reason' => $d['reason'],
            'attachment_file_id' => $fileId, 'status' => 'pending', 'approver_id' => $approver ?: null,
        ]);
        $title = 'Leave request from ' . trim($emp['first_name'] . ' ' . $emp['last_name']);
        $body = "{$type['name']}: " . fmt_date($d['from_date']) . ' – ' . fmt_date($d['to_date']) . " ({$days} day(s))";
        if ($approver) \App\Core\Notifier::send((int) $approver, 'leave', $title, $body, '/leave/' . $id);
        else \App\Core\Notifier::toPermission('leave.approve', 'leave', $title, $body, '/leave/' . $id, $emp['branch_id'] ? (int) $emp['branch_id'] : null);
        return $id;
    }

    /** Approve / reject / approve-cancellation with balance + attendance sync, inside a transaction. */
    public static function review(int $id, string $decision, ?string $reason): array
    {
        return DB::transaction(function () use ($id, $decision, $reason) {
            $lr = DB::one('SELECT * FROM leave_requests WHERE id = ? FOR UPDATE', [$id]);
            if (!$lr) throw new \App\Core\HttpException(404);
            if ((int) $lr['employee_id'] === (int) Auth::employeeId() && !Auth::isSuper()) throw ValidationException::one('decision', 'You cannot approve your own leave.');
            $type = DB::find('leave_types', (int) $lr['leave_type_id']);
            $fy = self::fyYear($lr['from_date']);
            if ($decision === 'approve' && in_array($lr['status'], ['pending', 'cancel_requested'], true)) {
                // Approving (or cancelling) leave changes paid days; not allowed once that month's payroll is final.
                $locked = DB::value("SELECT COUNT(*) FROM payroll p JOIN payroll_runs r ON r.id = p.payroll_run_id WHERE p.employee_id = ? AND r.status IN ('approved','locked','paid') AND p.month BETWEEN ? AND ?",
                    [$lr['employee_id'], date('Y-m-01', strtotime($lr['from_date'])), date('Y-m-01', strtotime($lr['to_date']))]);
                if ($locked) throw ValidationException::one('decision', 'Payroll covering these dates is already approved. Reject this request, or ask HR to settle it as a payroll adjustment.');
            }
            if ($decision === 'approve' && $lr['status'] === 'pending') {
                $bal = self::balance((int) $lr['employee_id'], (int) $lr['leave_type_id'], $fy, true);
                if ((int) $type['is_paid'] && !(int) $type['allow_negative']) {
                    if ((float) $lr['days'] > $bal['available']) throw ValidationException::one('decision', 'Insufficient leave balance to approve.');
                }
                DB::query('UPDATE leave_balances SET used = used + ? WHERE employee_id = ? AND leave_type_id = ? AND fy_start_year = ?', [$lr['days'], $lr['employee_id'], $lr['leave_type_id'], $fy]);
                self::ledger((int) $lr['employee_id'], (int) $lr['leave_type_id'], $fy, -(float) $lr['days'], 'used', 'Leave approved', $id);
                DB::update('leave_requests', ['status' => 'approved', 'actioned_by' => Auth::id(), 'actioned_at' => date('Y-m-d H:i:s')], 'id = ?', [$id]);
                self::syncAttendance($lr, true);
                $msg = 'approved';
            } elseif ($decision === 'reject' && in_array($lr['status'], ['pending', 'cancel_requested'], true)) {
                if (!$reason) throw ValidationException::one('reason', 'A rejection reason is required.');
                $new = $lr['status'] === 'pending' ? 'rejected' : 'approved'; // rejecting a cancellation keeps it approved
                DB::update('leave_requests', ['status' => $new, 'rejection_reason' => $reason, 'actioned_by' => Auth::id(), 'actioned_at' => date('Y-m-d H:i:s')], 'id = ?', [$id]);
                $msg = $new === 'rejected' ? 'rejected' : 'cancellation declined';
            } elseif ($decision === 'approve' && $lr['status'] === 'cancel_requested') {
                self::reverse($lr, $fy, 'Cancellation approved');
                DB::update('leave_requests', ['status' => 'cancelled', 'actioned_by' => Auth::id(), 'actioned_at' => date('Y-m-d H:i:s')], 'id = ?', [$id]);
                $msg = 'cancellation approved';
            } else {
                throw ValidationException::one('decision', 'This request can no longer be changed.');
            }
            \App\Core\Audit::log('leave_' . str_replace(' ', '_', $msg), 'leave', $id, null, ['reason' => $reason]);
            $uid = \App\Core\Notifier::userForEmployee((int) $lr['employee_id']);
            if ($uid) \App\Core\Notifier::send($uid, 'leave', 'Leave ' . $msg, fmt_date($lr['from_date']) . ' – ' . fmt_date($lr['to_date']) . ($reason ? ': ' . $reason : ''), '/me/leave');
            return ['message' => 'Leave ' . $msg . '.'];
        });
    }

    public static function reverse(array $lr, int $fy, string $why): void
    {
        DB::query('UPDATE leave_balances SET used = GREATEST(0, used - ?) WHERE employee_id = ? AND leave_type_id = ? AND fy_start_year = ?', [$lr['days'], $lr['employee_id'], $lr['leave_type_id'], $fy]);
        self::ledger((int) $lr['employee_id'], (int) $lr['leave_type_id'], $fy, (float) $lr['days'], 'reversal', $why, (int) $lr['id']);
        self::syncAttendance($lr, false);
    }

    /** Writes / removes attendance rows marked as leave for full-day leave dates without a check-in. */
    public static function syncAttendance(array $lr, bool $add): void
    {
        $emp = DB::find('employees', (int) $lr['employee_id']);
        for ($ts = strtotime($lr['from_date']); $ts <= strtotime($lr['to_date']); $ts += 86400) {
            $d = date('Y-m-d', $ts);
            $half = ($d === $lr['from_date'] && $lr['from_session'] === 'second_half') || ($d === $lr['to_date'] && $lr['to_session'] === 'first_half');
            if ($add) {
                if ($half) continue; // half-day leave: attendance remains as worked
                $shift = AttendanceService::shiftFor((int) $emp['id'], $d);
                if (AttendanceService::isWeeklyOff($shift, $d) || AttendanceService::holiday($d, $emp['branch_id'] ? (int) $emp['branch_id'] : null)) continue;
                DB::query("INSERT INTO attendance (employee_id, date, status, source, remarks, marked_by) VALUES (?, ?, 'leave', 'leave', ?, ?)
                           ON DUPLICATE KEY UPDATE status = IF(check_in_at IS NULL, 'leave', status), source = IF(check_in_at IS NULL, 'leave', source)", [$emp['id'], $d, 'Leave #' . $lr['id'], Auth::id()]);
            } else {
                DB::query("DELETE FROM attendance WHERE employee_id = ? AND date = ? AND source = 'leave' AND check_in_at IS NULL", [$emp['id'], $d]);
            }
        }
    }

    /** date => ['portion' => float, 'paid' => bool] for approved leave in range (used by payroll). */
    public static function leaveDayMap(int $employeeId, string $from, string $to): array
    {
        $map = [];
        $rows = DB::all("SELECT lr.*, lt.is_paid FROM leave_requests lr JOIN leave_types lt ON lt.id = lr.leave_type_id WHERE lr.employee_id = ? AND lr.status IN ('approved','cancel_requested') AND lr.from_date <= ? AND lr.to_date >= ?", [$employeeId, $to, $from]);
        foreach ($rows as $lr) {
            for ($ts = strtotime($lr['from_date']); $ts <= strtotime($lr['to_date']); $ts += 86400) {
                $d = date('Y-m-d', $ts);
                if ($d < $from || $d > $to) continue;
                $portion = (($d === $lr['from_date'] && $lr['from_session'] === 'second_half') || ($d === $lr['to_date'] && $lr['to_session'] === 'first_half')) ? 0.5 : 1.0;
                $map[$d] = ['portion' => min(1.0, ($map[$d]['portion'] ?? 0) + $portion), 'paid' => (bool) (int) $lr['is_paid']];
            }
        }
        return $map;
    }
}
