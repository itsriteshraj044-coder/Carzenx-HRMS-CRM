<?php
declare(strict_types=1);

namespace App\Core;

final class Request
{
    private static ?array $json = null;
    public static array $params = [];

    public static function method(): string
    {
        return strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
    }

    public static function path(): string
    {
        $uri = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
        $base = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/')), '/');
        if ($base !== '' && $base !== '/' && str_starts_with($uri, $base)) $uri = substr($uri, strlen($base));
        $uri = '/' . trim(rawurldecode($uri), '/');
        return $uri;
    }

    public static function json(): array
    {
        if (self::$json === null) {
            self::$json = [];
            if (str_contains($_SERVER['CONTENT_TYPE'] ?? '', 'application/json')) {
                $d = json_decode((string) file_get_contents('php://input', false, null, 0, 1048576), true);
                self::$json = is_array($d) ? $d : [];
            }
        }
        return self::$json;
    }

    public static function all(): array
    {
        return array_merge($_GET, $_POST, self::json());
    }

    public static function input(string $key, mixed $default = null): mixed
    {
        $all = self::all();
        $v = $all[$key] ?? $default;
        return is_string($v) ? trim($v) : $v;
    }

    public static function str(string $key, string $default = ''): string
    {
        $v = self::input($key, $default);
        return is_scalar($v) ? (string) $v : $default;
    }

    public static function int(string $key, int $default = 0): int
    {
        $v = self::input($key);
        return is_numeric($v) ? (int) $v : $default;
    }

    public static function arr(string $key): array
    {
        $v = self::input($key, []);
        return is_array($v) ? $v : [];
    }

    public static function only(array $keys): array
    {
        $all = self::all();
        $out = [];
        foreach ($keys as $k) $out[$k] = isset($all[$k]) && is_string($all[$k]) ? trim($all[$k]) : ($all[$k] ?? null);
        return $out;
    }

    public static function has(string $key): bool
    {
        return array_key_exists($key, self::all());
    }

    public static function file(string $key): ?array
    {
        $f = $_FILES[$key] ?? null;
        if (!$f || is_array($f['name']) || ($f['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) return null;
        return $f;
    }

    public static function isAjax(): bool
    {
        return ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'XMLHttpRequest';
    }

    public static function wantsJson(): bool
    {
        return self::isAjax() || str_contains($_SERVER['HTTP_ACCEPT'] ?? '', 'application/json');
    }

    public static function ip(): string
    {
        // Hostinger terminates TLS in front of PHP; REMOTE_ADDR is the client in standard setups.
        $ip = $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';
        return filter_var($ip, FILTER_VALIDATE_IP) ? $ip : '0.0.0.0';
    }

    public static function userAgent(): string
    {
        return mb_substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 255);
    }

    public static function isSecure(): bool
    {
        return (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
            || ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https'
            || (int) ($_SERVER['SERVER_PORT'] ?? 0) === 443;
    }

    public static function param(string $key): ?string
    {
        return self::$params[$key] ?? null;
    }

    /** Current query string merged with overrides (used for pagination/sort links). */
    public static function queryWith(array $overrides): string
    {
        $q = array_merge($_GET, $overrides);
        $q = array_filter($q, fn($v) => $v !== null && $v !== '');
        return $q ? '?' . http_build_query($q) : '';
    }
}
