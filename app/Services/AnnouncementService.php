<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Auth;
use App\Core\DB;
use App\Core\Notifier;

final class AnnouncementService
{
    /** Announcements visible to the current user (audience: all / role / branch / department). */
    public static function visible(int $limit = 20, int $offset = 0): array
    {
        $u = Auth::user();
        if (!$u) return [];
        $roleIds = array_column($u['roles'], 'id') ?: [0];
        $branches = $u['branch_ids'] ?: [0];
        $dept = (int) ($u['department_id'] ?? 0);
        return DB::all("SELECT a.*, (SELECT COUNT(*) FROM announcement_reads r WHERE r.announcement_id = a.id AND r.user_id = ?) AS is_read FROM announcements a
            WHERE a.deleted_at IS NULL AND a.publish_at <= NOW() AND (a.expires_at IS NULL OR a.expires_at > NOW())
              AND (a.audience = 'all' OR (a.audience = 'role' AND a.role_id IN (" . DB::in($roleIds) . ")) OR (a.audience = 'branch' AND a.branch_id IN (" . DB::in($branches) . ")) OR (a.audience = 'department' AND a.department_id = ?))
            ORDER BY a.is_pinned DESC, a.publish_at DESC LIMIT " . (int) $limit . ' OFFSET ' . (int) $offset, [$u['id'], ...$roleIds, ...$branches, $dept]);
    }

    /** Sends in-app notifications to the announcement's audience. */
    public static function notify(int $id): void
    {
        $a = DB::find('announcements', $id);
        if (!$a) return;
        $sql = "SELECT DISTINCT u.id FROM users u LEFT JOIN user_roles ur ON ur.user_id = u.id LEFT JOIN employees e ON e.user_id = u.id WHERE u.status = 'active' AND u.deleted_at IS NULL";
        $p = [];
        if ($a['audience'] === 'role') { $sql .= ' AND ur.role_id = ?'; $p[] = $a['role_id']; }
        if ($a['audience'] === 'branch') { $sql .= ' AND (u.branch_id = ? OR u.id IN (SELECT user_id FROM user_branches WHERE branch_id = ?))'; array_push($p, $a['branch_id'], $a['branch_id']); }
        if ($a['audience'] === 'department') { $sql .= ' AND e.department_id = ?'; $p[] = $a['department_id']; }
        Notifier::send(DB::column($sql, $p), 'announcement', 'Announcement: ' . $a['title'], str_limit($a['body'], 160), '/news/' . $id);
    }
}
