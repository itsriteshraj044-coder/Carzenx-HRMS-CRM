<?php
declare(strict_types=1);

namespace App\Core;

/** Key/value application settings (system_settings table) with per-request + file cache. */
final class Settings
{
    private static ?array $cache = null;

    public static function all(): array
    {
        if (self::$cache !== null) return self::$cache;
        $cached = Cache::get('settings');
        if (is_array($cached)) return self::$cache = $cached;
        try {
            self::$cache = DB::pairs('SELECT `key`, value FROM system_settings');
        } catch (\Throwable) {
            self::$cache = [];
        }
        Cache::put('settings', self::$cache, 600);
        return self::$cache;
    }

    public static function get(string $key, mixed $default = null): mixed
    {
        $v = self::all()[$key] ?? null;
        return ($v === null || $v === '') ? $default : $v;
    }

    public static function set(string $key, ?string $value, string $group = 'general'): void
    {
        DB::query('INSERT INTO system_settings (`key`, value, `group`, updated_by, updated_at) VALUES (?, ?, ?, ?, NOW())
                   ON DUPLICATE KEY UPDATE value = VALUES(value), updated_by = VALUES(updated_by), updated_at = NOW()',
            [$key, $value, $group, Auth::id()]);
        self::flush();
    }

    public static function flush(): void
    {
        self::$cache = null;
        Cache::forget('settings');
    }

    /** Financial year containing $date: ['start'=>'Y-m-d','end'=>'Y-m-d','label'=>'2025-26']. */
    public static function financialYear(?string $date = null): array
    {
        $startMonth = max(1, min(12, (int) self::get('company.fy_start_month', 4)));
        $ts = strtotime($date ?? date('Y-m-d'));
        $y = (int) date('Y', $ts);
        $m = (int) date('n', $ts);
        $startYear = $m >= $startMonth ? $y : $y - 1;
        $start = sprintf('%04d-%02d-01', $startYear, $startMonth);
        $end = date('Y-m-d', strtotime($start . ' +1 year -1 day'));
        $label = $startMonth === 1 ? (string) $startYear : $startYear . '-' . substr((string) ($startYear + 1), 2);
        return ['start' => $start, 'end' => $end, 'label' => $label, 'start_year' => $startYear];
    }
}
