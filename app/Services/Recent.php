<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Auth;
use App\Core\DB;

/** "Recently viewed" records per user (shown in global search / dashboard). */
final class Recent
{
    public static function touch(string $module, int $id, string $label, string $url): void
    {
        $uid = Auth::id();
        if (!$uid) return;
        DB::query('INSERT INTO recent_records (user_id, module, record_id, label, url, viewed_at) VALUES (?, ?, ?, ?, ?, NOW())
                   ON DUPLICATE KEY UPDATE label = VALUES(label), url = VALUES(url), viewed_at = NOW()', [$uid, $module, $id, mb_substr($label, 0, 190), $url]);
    }

    public static function list(int $limit = 8): array
    {
        return DB::all('SELECT module, record_id, label, url, viewed_at FROM recent_records WHERE user_id = ? ORDER BY viewed_at DESC LIMIT ' . (int) $limit, [Auth::id()]);
    }
}
