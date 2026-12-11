<?php
declare(strict_types=1);

namespace App\Core;

/** In-app notifications with optional email delivery, honouring per-user preferences. */
final class Notifier
{
    public const TYPES = [
        'lead_assigned' => 'New lead assigned',
        'followup_due' => 'Upcoming follow-up',
        'followup_overdue' => 'Overdue follow-up',
        'loan_status' => 'Loan status change',
        'documents_missing' => 'Missing documents',
        'approval_pending' => 'Pending approvals',
        'leave' => 'Leave applications',
        'attendance_correction' => 'Attendance corrections',
        'payroll' => 'Salary generation',
        'task' => 'Task assignment',
        'deadline' => 'Upcoming deadlines',
        'commission' => 'Commission approval',
        'payout' => 'Payout completion',
        'announcement' => 'Company announcements',
        'system' => 'System',
    ];

    /** @param int|int[] $userIds */
    public static function send(int|array $userIds, string $type, string $title, string $body = '', string $link = ''): void
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', (array) $userIds))));
        if (!$ids) return;
        $prefs = DB::all('SELECT user_id, in_app, email FROM notification_preferences WHERE type = ? AND user_id IN (' . DB::in($ids) . ')', [$type, ...$ids]);
        $map = [];
        foreach ($prefs as $p) $map[(int) $p['user_id']] = $p;
        $emails = DB::pairs('SELECT id, email FROM users WHERE status = \'active\' AND id IN (' . DB::in($ids) . ')', $ids);
        foreach ($ids as $uid) {
            if (!isset($emails[$uid])) continue;
            $pref = $map[$uid] ?? ['in_app' => 1, 'email' => 0];
            if ((int) $pref['in_app'] === 1) {
                DB::insert('notifications', [
                    'user_id' => $uid, 'type' => $type, 'title' => mb_substr($title, 0, 190), 'body' => mb_substr($body, 0, 1000),
                    'link' => $link !== '' ? mb_substr($link, 0, 255) : null, 'is_read' => 0, 'created_at' => date('Y-m-d H:i:s'),
                ]);
            }
            if ((int) $pref['email'] === 1) {
                $href = Config::get('app.url') . $link;
                Mailer::queue($emails[$uid], $title, '<p>' . nl2br(e($body)) . '</p>' . ($link ? '<p><a href="' . e($href) . '">Open in ' . e(app_name()) . '</a></p>' : ''));
            }
        }
    }

    /** Notify every active user holding a permission (e.g. approvers), optionally limited to a branch. */
    public static function toPermission(string $permission, string $type, string $title, string $body = '', string $link = '', ?int $branchId = null): void
    {
        $sql = "SELECT DISTINCT u.id FROM users u JOIN user_roles ur ON ur.user_id = u.id JOIN roles r ON r.id = ur.role_id
                LEFT JOIN role_permissions rp ON rp.role_id = r.id LEFT JOIN permissions p ON p.id = rp.permission_id
                WHERE u.status = 'active' AND u.deleted_at IS NULL AND (r.slug = 'super_admin' OR p.`key` = ?)";
        $params = [$permission];
        if ($branchId) {
            $sql .= " AND (r.data_scope = 'company' OR u.branch_id = ? OR u.id IN (SELECT user_id FROM user_branches WHERE branch_id = ?))";
            array_push($params, $branchId, $branchId);
        }
        self::send(DB::column($sql, $params), $type, $title, $body, $link);
    }

    public static function userForEmployee(?int $employeeId): ?int
    {
        if (!$employeeId) return null;
        $u = DB::value('SELECT user_id FROM employees WHERE id = ?', [$employeeId]);
        return $u ? (int) $u : null;
    }

    public static function managerUserOf(int $employeeId): ?int
    {
        $u = DB::value('SELECT m.user_id FROM employees e JOIN employees m ON m.id = e.reporting_manager_id WHERE e.id = ?', [$employeeId]);
        return $u ? (int) $u : null;
    }
}
