<?php
declare(strict_types=1);

namespace App\Core;

/** Minimal .env loader (no external dependency). Values are exposed through Env::get(). */
final class Env
{
    private static array $vars = [];

    public static function load(string $file): void
    {
        if (!is_file($file)) return;
        foreach (file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
            $line = trim($line);
            if ($line === '' || $line[0] === '#' || !str_contains($line, '=')) continue;
            [$k, $v] = array_map('trim', explode('=', $line, 2));
            if (strlen($v) >= 2 && ($v[0] === '"' || $v[0] === "'") && $v[-1] === $v[0]) {
                $v = substr($v, 1, -1);
                $v = str_replace(['\\n', '\\"'], ["\n", '"'], $v);
            }
            self::$vars[$k] = $v;
        }
    }

    public static function get(string $key, mixed $default = null): mixed
    {
        $v = self::$vars[$key] ?? getenv($key);
        if ($v === false || $v === null) return $default;
        return match (strtolower((string) $v)) {
            'true' => true,
            'false' => false,
            'null' => null,
            default => $v,
        };
    }

    public static function exists(): bool
    {
        return is_file(BASE_PATH . '/.env');
    }

    /** Writes a .env file atomically (used by the installer). */
    public static function write(array $values): void
    {
        $out = "# Carzenx Business Suite environment - generated " . date('Y-m-d H:i:s') . "\n";
        $out .= "# Keep this file private. It must never be web-accessible.\n";
        foreach ($values as $k => $v) {
            if (is_bool($v)) $v = $v ? 'true' : 'false';
            $v = (string) $v;
            if ($v === '' || preg_match('/[\s#"\'=]/', $v)) $v = '"' . str_replace('"', '\\"', $v) . '"';
            $out .= $k . '=' . $v . "\n";
        }
        $tmp = BASE_PATH . '/.env.tmp';
        file_put_contents($tmp, $out, LOCK_EX);
        rename($tmp, BASE_PATH . '/.env');
        @chmod(BASE_PATH . '/.env', 0600);
        self::$vars = [];
        self::load(BASE_PATH . '/.env');
    }
}
