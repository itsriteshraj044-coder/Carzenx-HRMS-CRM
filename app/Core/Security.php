<?php
declare(strict_types=1);

namespace App\Core;

final class Security
{
    private static bool $sent = false;

    /** Security headers + CSP. Scripts/styles are all self-hosted; no inline script is used. */
    public static function headers(): void
    {
        if (self::$sent || headers_sent()) return;
        self::$sent = true;
        header('X-Frame-Options: DENY');
        header('X-Content-Type-Options: nosniff');
        header('Referrer-Policy: strict-origin-when-cross-origin');
        header('Permissions-Policy: geolocation=(self), camera=(), microphone=(), payment=()');
        header('Cross-Origin-Opener-Policy: same-origin');
        header("Content-Security-Policy: default-src 'self'; script-src 'self'; style-src 'self' 'unsafe-inline'; img-src 'self' data: blob:; font-src 'self'; connect-src 'self'; frame-ancestors 'none'; base-uri 'self'; form-action 'self'; object-src 'none'");
        if (Request::isSecure()) header('Strict-Transport-Security: max-age=31536000; includeSubDomains');
        header_remove('X-Powered-By');
    }

    public static function enforceHttps(): void
    {
        if (PHP_SAPI === 'cli' || !Config::get('app.force_https') || Request::isSecure()) return;
        $host = $_SERVER['HTTP_HOST'] ?? '';
        if ($host === '' || preg_match('/^(localhost|127\.0\.0\.1)(:\d+)?$/', $host)) return;
        header('Location: https://' . $host . ($_SERVER['REQUEST_URI'] ?? '/'), true, 301);
        exit;
    }
}
