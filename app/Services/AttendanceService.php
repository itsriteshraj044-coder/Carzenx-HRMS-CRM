<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Auth;
use App\Core\DB;
use App\Core\Request;
use App\Core\ValidationException;

/**
 * Attendance rules. All timestamps are server-side (Asia/Kolkata); the client never supplies times
 * for self check-in. GPS is captured only at check-in/out when the policy requires it.
 */
final class AttendanceService
{
    public static function shiftFor(int $employeeId, string $date): ?array
    {
        $s = DB::one('SELECT s.* FROM shift_assignments sa JOIN shifts s ON s.id = sa.shift_id WHERE sa.employee_id = ? AND sa.effective_from <= ? AND (sa.effective_to IS NULL OR sa.effective_to >= ?) ORDER BY sa.effective_from DESC, sa.id DESC LIMIT 1', [$employeeId, $date, $date]);
        $s ??= DB::one('SELECT s.* FROM employees e JOIN shifts s ON s.id = e.shift_id WHERE e.id = ?', [$employeeId]);
        $s ??= DB::one('SELECT * FROM shifts WHERE is_default = 1 AND is_active = 1 LIMIT 1');
        return $s;
    }

    public static function policyFor(array $emp): array
    {
        $p = $emp['branch_id'] ? DB::one('SELECT p.* FROM branches b JOIN attendance_policies p ON p.id = b.attendance_policy_id WHERE b.id = ? AND p.is_active = 1', [$emp['branch_id']]) : null;
        $p ??= DB::one('SELECT * FROM attendance_policies WHERE is_default = 1 AND is_active = 1 LIMIT 1');
        return $p ?? ['allow_wfh' => 0, 'allow_field' => 1, 'require_gps' => 0, 'geofence_enabled' => 0, 'geofence_radius_m' => null, 'late_grace_minutes' => 0,
            'half_day_late_minutes' => null, 'early_leave_grace_minutes' => 0, 'min_minutes_full_day' => null, 'min_minutes_half_day' => null, 'overtime_enabled' => 0, 'allow_self_checkin' => 1];
    }

    public static function isWeeklyOff(?array $shift, string $date): bool
    {
        $offs = array_map('intval', explode(',', (string) ($shift['weekly_offs'] ?? '0')));
        return in_array((int) date('w', strtotime($date)), $offs, true);
    }

    public static function holiday(string $date, ?int $branchId): ?array
    {
        return DB::one('SELECT * FROM holidays WHERE date = ? AND type <> \'optional\' AND (branch_id IS NULL OR branch_id = ?) LIMIT 1', [$date, $branchId]);
    }

    /** [shiftStartTs, shiftEndTs] for the attendance date (night shifts end next day). */
    public static function shiftWindow(array $shift, string $date): array
    {
        $start = strtotime($date . ' ' . $shift['start_time']);
        $end = strtotime($date . ' ' . $shift['end_time']);
        if ($end <= $start) $end += 86400;
        return [$start, $end];
    }

    public static function employeeForUser(): array
    {
        $eid = Auth::employeeId();
        if (!$eid) throw ValidationException::one('employee', 'Your login is not linked to an employee profile. HR can link it: Employees → open the profile → "Link an existing login".');
        $emp = DB::one('SELECT * FROM employees WHERE id = ? AND deleted_at IS NULL', [$eid]);
        if (!$emp || in_array($emp['status'], ['resigned', 'terminated', 'exited', 'inactive'], true)) throw ValidationException::one('employee', 'Your employee profile is not active.');
        return $emp;
    }

    /** Attendance "day" for now: before shift start minus 4h on a night shift belongs to the previous day. */
    public static function attendanceDate(array $emp): string
    {
        $today = date('Y-m-d');
        $y = date('Y-m-d', strtotime('-1 day'));
        $open = DB::one('SELECT * FROM attendance WHERE employee_id = ? AND date = ? AND check_in_at IS NOT NULL AND check_out_at IS NULL', [$emp['id'], $y]);
        if ($open) {
            $shift = self::shiftFor((int) $emp['id'], $y);
            if ($shift) {
                [, $end] = self::shiftWindow($shift, $y);
                if (time() <= $end + 6 * 3600) return $y;
            }
        }
        return $today;
    }

    /**
     * Shift date a check-in belongs to. A check-in after midnight on a shift that started the previous
     * evening (e.g. 22:00-06:00, checking in at 00:30) belongs to the previous day's shift, so the late
     * minutes are right and the real shift day is not marked absent.
     */
    public static function checkInDate(array $emp, ?int $now = null): string
    {
        $now ??= time();
        $today = date('Y-m-d', $now);
        $y = date('Y-m-d', strtotime($today . ' -1 day'));
        $shift = self::shiftFor((int) $emp['id'], $y);
        if (!$shift || (int) $shift['is_flexible']) return $today;
        [$start, $end] = self::shiftWindow($shift, $y);
        if (date('Y-m-d', $end) !== $today || $now > $end) return $today; // not an overnight shift, or it is over
        $att = DB::one('SELECT check_in_at, status FROM attendance WHERE employee_id = ? AND date = ?', [$emp['id'], $y]);
        if ($att && ($att['check_in_at'] || $att['status'] === 'leave')) return $today;
        return $y;
    }

    public static function checkIn(string $mode, ?string $lat, ?string $lng, ?string $remarks = null): array
    {
        $emp = self::employeeForUser();
        $policy = self::policyFor($emp);
        if (!(int) $policy['allow_self_checkin']) throw ValidationException::one('mode', 'Self check-in is disabled by your attendance policy. Contact your manager.');
        if (!in_array($mode, ['office', 'wfh', 'field'], true)) $mode = 'office';
        if ($mode === 'wfh' && !(int) $policy['allow_wfh']) throw ValidationException::one('mode', 'Work-from-home check-in is not allowed by your policy.');
        if ($mode === 'field' && !(int) $policy['allow_field']) throw ValidationException::one('mode', 'Field check-in is not allowed by your policy.');
        [$lat, $lng] = self::coords($lat, $lng, (bool) (int) $policy['require_gps']);
        $date = self::checkInDate($emp);
        $existing = DB::one('SELECT * FROM attendance WHERE employee_id = ? AND date = ?', [$emp['id'], $date]);
        if ($existing && $existing['check_in_at']) throw ValidationException::one('mode', 'You have already checked in today at ' . fmt_time($existing['check_in_at']) . '.');
        if ($existing && $existing['status'] === 'leave') throw ValidationException::one('mode', 'You are on approved leave today. Cancel the leave first if you are working.');
        $distance = null;
        if ($mode === 'office' && (int) $policy['geofence_enabled']) $distance = self::checkGeofence($emp, $lat, $lng, $policy);
        $shift = self::shiftFor((int) $emp['id'], $date);
        $now = time();
        $late = 0;
        if ($shift && !(int) $shift['is_flexible'] && !self::isWeeklyOff($shift, $date)) {
            [$start] = self::shiftWindow($shift, $date);
            $late = max(0, intdiv($now - ($start + ((int) $shift['grace_minutes'] + (int) $policy['late_grace_minutes']) * 60), 60));
        }
        $row = [
            'employee_id' => $emp['id'], 'date' => $date, 'shift_id' => $shift['id'] ?? null, 'check_in_at' => date('Y-m-d H:i:s', $now),
            'check_in_lat' => $lat, 'check_in_lng' => $lng, 'check_in_ip' => Request::ip(), 'distance_m' => $distance, 'mode' => $mode,
            'late_minutes' => $late, 'is_late' => $late > 0 ? 1 : 0, 'status' => 'present', 'source' => 'self', 'remarks' => $remarks, 'marked_by' => Auth::id(),
        ];
        if ($existing) {
            DB::update('attendance', $row, 'id = ?', [$existing['id']]);
            $row['id'] = (int) $existing['id'];
        } else {
            try {
                $row['id'] = DB::insert('attendance', $row);
            } catch (\PDOException $e) {
                if ($e->getCode() === '23000') throw ValidationException::one('mode', 'You have already checked in today.');
                throw $e;
            }
        }
        return $row;
    }

    public static function checkOut(?string $lat, ?string $lng): array
    {
        $emp = self::employeeForUser();
        $policy = self::policyFor($emp);
        [$lat, $lng] = self::coords($lat, $lng, (bool) (int) $policy['require_gps']);
        $date = self::attendanceDate($emp);
        $att = DB::one('SELECT * FROM attendance WHERE employee_id = ? AND date = ?', [$emp['id'], $date]);
        if (!$att || !$att['check_in_at']) throw ValidationException::one('mode', 'You have not checked in yet.');
        if ($att['check_out_at']) throw ValidationException::one('mode', 'You have already checked out at ' . fmt_time($att['check_out_at']) . '.');
        DB::query('UPDATE attendance_breaks SET end_at = NOW() WHERE attendance_id = ? AND end_at IS NULL', [$att['id']]);
        DB::update('attendance', ['check_out_at' => date('Y-m-d H:i:s'), 'check_out_lat' => $lat, 'check_out_lng' => $lng, 'check_out_ip' => Request::ip()], 'id = ?', [$att['id']]);
        return self::recalculate((int) $att['id']);
    }

    public static function toggleBreak(): string
    {
        $emp = self::employeeForUser();
        $att = DB::one('SELECT * FROM attendance WHERE employee_id = ? AND date = ? AND check_in_at IS NOT NULL AND check_out_at IS NULL', [$emp['id'], self::attendanceDate($emp)]);
        if (!$att) throw ValidationException::one('mode', 'Check in before starting a break.');
        $open = DB::one('SELECT id FROM attendance_breaks WHERE attendance_id = ? AND end_at IS NULL', [$att['id']]);
        if ($open) {
            DB::query('UPDATE attendance_breaks SET end_at = NOW() WHERE id = ?', [$open['id']]);
            return 'ended';
        }
        DB::insert('attendance_breaks', ['attendance_id' => $att['id'], 'start_at' => date('Y-m-d H:i:s')]);
        return 'started';
    }

    /** Recomputes worked/late/early/overtime/status for an attendance row from its times. */
    public static function recalculate(int $attendanceId): array
    {
        $a = DB::one('SELECT * FROM attendance WHERE id = ?', [$attendanceId]);
        $emp = DB::one('SELECT * FROM employees WHERE id = ?', [$a['employee_id']]);
        $policy = self::policyFor($emp);
        $shift = $a['shift_id'] ? DB::find('shifts', (int) $a['shift_id']) : self::shiftFor((int) $emp['id'], $a['date']);
        $upd = [];
        if ($a['check_in_at'] && $a['check_out_at']) {
            $in = strtotime($a['check_in_at']);
            $out = strtotime($a['check_out_at']);
            $breaks = (int) DB::value('SELECT COALESCE(SUM(TIMESTAMPDIFF(MINUTE, start_at, COALESCE(end_at, start_at))), 0) FROM attendance_breaks WHERE attendance_id = ?', [$a['id']]);
            $worked = max(0, intdiv($out - $in, 60) - $breaks);
            $upd['break_minutes'] = $breaks;
            $upd['worked_minutes'] = min($worked, 65535);
            $late = 0; $early = 0; $ot = 0;
            $full = (int) ($policy['min_minutes_full_day'] ?: ($shift['full_day_minutes'] ?? 480));
            $half = (int) ($policy['min_minutes_half_day'] ?: ($shift['half_day_minutes'] ?? 240));
            if ($shift && !(int) $shift['is_flexible']) {
                [$start, $end] = self::shiftWindow($shift, $a['date']);
                $late = max(0, intdiv($in - ($start + ((int) $shift['grace_minutes'] + (int) $policy['late_grace_minutes']) * 60), 60));
                $early = max(0, intdiv(($end - (int) $policy['early_leave_grace_minutes'] * 60) - $out, 60));
            }
            if ((int) $policy['overtime_enabled'] && $shift && $shift['overtime_after_minutes'] !== null) $ot = max(0, $worked - (int) $shift['overtime_after_minutes']);
            $status = $worked >= $full ? 'present' : ($worked >= $half ? 'half_day' : 'absent');
            if ($status === 'present' && $policy['half_day_late_minutes'] !== null && $late > (int) $policy['half_day_late_minutes']) $status = 'half_day';
            if ($a['status'] === 'on_duty') $status = 'on_duty';
            $upd += ['late_minutes' => $late, 'is_late' => $late > 0 ? 1 : 0, 'early_minutes' => $early, 'overtime_minutes' => $ot, 'status' => $status];
        }
        if ($upd) DB::update('attendance', $upd, 'id = ?', [$a['id']]);
        return array_merge($a, $upd);
    }

    private static function coords(?string $lat, ?string $lng, bool $required): array
    {
        $ok = is_numeric($lat) && is_numeric($lng) && abs((float) $lat) <= 90 && abs((float) $lng) <= 180;
        if (!$ok) {
            if ($required) throw ValidationException::one('lat', 'Location permission is required by your attendance policy.');
            return [null, null];
        }
        return [round((float) $lat, 7), round((float) $lng, 7)];
    }

    private static function checkGeofence(array $emp, ?float $lat, ?float $lng, array $policy): ?int
    {
        $b = $emp['branch_id'] ? DB::find('branches', (int) $emp['branch_id']) : null;
        if (!$b || $b['latitude'] === null || $b['longitude'] === null) return null; // branch location not configured
        if ($lat === null) throw ValidationException::one('lat', 'Location is required to check in at the office.');
        $radius = (int) ($b['geofence_radius_m'] ?: ($policy['geofence_radius_m'] ?: 200));
        $d = (int) round(self::distance($lat, $lng, (float) $b['latitude'], (float) $b['longitude']));
        if ($d > $radius) throw ValidationException::one('lat', "You appear to be {$d} m from the office (allowed {$radius} m). Choose Field or WFH if applicable, or request a correction.");
        return $d;
    }

    public static function distance(float $lat1, float $lng1, float $lat2, float $lng2): float
    {
        $r = 6371000;
        $dLat = deg2rad($lat2 - $lat1);
        $dLng = deg2rad($lng2 - $lng1);
        $a = sin($dLat / 2) ** 2 + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLng / 2) ** 2;
        return 2 * $r * asin(min(1, sqrt($a)));
    }

    /**
     * Month summary used by payroll and reports.
     * Returns days_in_month, present, half_days, leave_paid, leave_unpaid, holidays, weekly_offs, absent, lop, paid_days, overtime_minutes.
     */
    public static function monthSummary(array $emp, string $monthStart): array
    {
        $start = date('Y-m-01', strtotime($monthStart));
        $end = date('Y-m-t', strtotime($start));
        $dim = (int) date('t', strtotime($start));
        $att = [];
        foreach (DB::all('SELECT date, status, overtime_minutes FROM attendance WHERE employee_id = ? AND date BETWEEN ? AND ?', [$emp['id'], $start, $end]) as $r) $att[$r['date']] = $r;
        $leave = LeaveService::leaveDayMap((int) $emp['id'], $start, $end);
        $holidays = DB::column('SELECT date FROM holidays WHERE date BETWEEN ? AND ? AND type <> \'optional\' AND (branch_id IS NULL OR branch_id = ?)', [$start, $end, $emp['branch_id']]);
        $holidays = array_flip($holidays);
        $s = ['days_in_month' => $dim, 'present' => 0.0, 'half_days' => 0, 'leave_paid' => 0.0, 'leave_unpaid' => 0.0, 'holidays' => 0, 'weekly_offs' => 0, 'absent' => 0.0, 'lop' => 0.0, 'overtime_minutes' => 0, 'not_employed' => 0];
        for ($ts = strtotime($start); $ts <= strtotime($end); $ts += 86400) {
            $d = date('Y-m-d', $ts);
            if ($d < $emp['joining_date'] || ($emp['exit_date'] && $d > $emp['exit_date'])) { $s['lop'] += 1; $s['not_employed']++; continue; }
            $shift = self::shiftFor((int) $emp['id'], $d);
            $a = $att[$d] ?? null;
            if ($a) $s['overtime_minutes'] += (int) $a['overtime_minutes'];
            $lv = $leave[$d] ?? null; // ['portion' => 1|0.5, 'paid' => bool]
            if (isset($holidays[$d]) && (!$a || !in_array($a['status'], ['present', 'half_day', 'on_duty'], true))) { $s['holidays']++; continue; }
            if (self::isWeeklyOff($shift, $d) && (!$a || !in_array($a['status'], ['present', 'half_day', 'on_duty'], true))) { $s['weekly_offs']++; continue; }
            $worked = 0.0;
            if ($a && in_array($a['status'], ['present', 'on_duty'], true)) $worked = 1.0;
            elseif ($a && $a['status'] === 'half_day') { $worked = 0.5; $s['half_days']++; }
            $s['present'] += $worked;
            $remaining = 1.0 - $worked;
            if ($remaining <= 0) continue;
            if ($lv) {
                $portion = min($remaining, (float) $lv['portion']);
                if ($lv['paid']) $s['leave_paid'] += $portion; else { $s['leave_unpaid'] += $portion; $s['lop'] += $portion; }
                $remaining -= $portion;
            }
            if ($remaining > 0) { $s['absent'] += $remaining; $s['lop'] += $remaining; }
        }
        $s['paid_days'] = max(0, $dim - $s['lop']);
        return $s;
    }
}
