<?php
declare(strict_types=1);

namespace App\Core;

/** Fixed-window rate limiter stored in MySQL (works on shared hosting without Redis). */
final class RateLimiter
{
    /** Records a hit; returns false when the limit for the window is exceeded. */
    public static function hit(string $key, int $max, int $windowSeconds): bool
    {
        $k = substr(hash('sha256', $key), 0, 64);
        $row = DB::one('SELECT hits, UNIX_TIMESTAMP(window_start) AS ws FROM rate_limits WHERE `key` = ?', [$k]);
        $now = time();
        if (!$row || $now - (int) $row['ws'] >= $windowSeconds) {
            DB::query('INSERT INTO rate_limits (`key`, hits, window_start) VALUES (?, 1, FROM_UNIXTIME(?))
                       ON DUPLICATE KEY UPDATE hits = 1, window_start = FROM_UNIXTIME(?)', [$k, $now, $now]);
            return true;
        }
        DB::query('UPDATE rate_limits SET hits = hits + 1 WHERE `key` = ?', [$k]);
        return ((int) $row['hits'] + 1) <= $max;
    }

    public static function clear(string $key): void
    {
        DB::query('DELETE FROM rate_limits WHERE `key` = ?', [substr(hash('sha256', $key), 0, 64)]);
    }

    public static function purge(): void
    {
        DB::query('DELETE FROM rate_limits WHERE window_start < (NOW() - INTERVAL 1 DAY)');
    }
}
