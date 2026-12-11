<?php
declare(strict_types=1);

namespace App\Core;

/** Simple file cache in storage/cache (serialised PHP values with expiry). */
final class Cache
{
    private static function path(string $key): string
    {
        return STORAGE_PATH . '/cache/' . hash('sha256', $key) . '.cache';
    }

    public static function get(string $key): mixed
    {
        $f = self::path($key);
        if (!is_file($f)) return null;
        $raw = @file_get_contents($f);
        if ($raw === false) return null;
        $data = @unserialize($raw, ['allowed_classes' => false]);
        if (!is_array($data) || ($data['e'] ?? 0) < time()) {
            @unlink($f);
            return null;
        }
        return $data['v'];
    }

    public static function put(string $key, mixed $value, int $ttl = 300): void
    {
        @file_put_contents(self::path($key), serialize(['e' => time() + $ttl, 'v' => $value]), LOCK_EX);
    }

    public static function forget(string $key): void
    {
        @unlink(self::path($key));
    }

    public static function remember(string $key, int $ttl, callable $fn): mixed
    {
        $v = self::get($key);
        if ($v !== null) return $v;
        $v = $fn();
        self::put($key, $v, $ttl);
        return $v;
    }

    public static function clear(): int
    {
        $n = 0;
        foreach (glob(STORAGE_PATH . '/cache/*.cache') ?: [] as $f) if (@unlink($f)) $n++;
        return $n;
    }
}
