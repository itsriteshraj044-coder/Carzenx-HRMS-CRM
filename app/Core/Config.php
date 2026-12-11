<?php
declare(strict_types=1);

namespace App\Core;

/** Reads config/*.php files with dot-notation keys (e.g. "app.timezone"). */
final class Config
{
    private static array $cache = [];

    public static function get(string $key, mixed $default = null): mixed
    {
        $parts = explode('.', $key);
        $file = array_shift($parts);
        if (!array_key_exists($file, self::$cache)) {
            $path = BASE_PATH . '/config/' . $file . '.php';
            self::$cache[$file] = is_file($path) ? require $path : [];
        }
        $val = self::$cache[$file];
        foreach ($parts as $p) {
            if (!is_array($val) || !array_key_exists($p, $val)) return $default;
            $val = $val[$p];
        }
        return $val;
    }

    public static function reset(): void
    {
        self::$cache = [];
    }
}
