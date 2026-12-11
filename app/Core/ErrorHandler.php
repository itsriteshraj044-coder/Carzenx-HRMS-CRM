<?php
declare(strict_types=1);

namespace App\Core;

use Throwable;

/** Converts errors to exceptions, logs them, and renders safe error pages (no stack traces in production). */
final class ErrorHandler
{
    public static function register(): void
    {
        set_error_handler(static function (int $no, string $str, string $file, int $line): bool {
            if (!(error_reporting() & $no)) return false;
            throw new \ErrorException($str, 0, $no, $file, $line);
        });
        set_exception_handler([self::class, 'handle']);
    }

    public static function log(Throwable $e): string
    {
        $id = strtoupper(bin2hex(random_bytes(4)));
        $msg = sprintf("[%s] #%s %s: %s in %s:%d\n%s\n", date('Y-m-d H:i:s'), $id, $e::class, $e->getMessage(), $e->getFile(), $e->getLine(), $e->getTraceAsString());
        @file_put_contents(STORAGE_PATH . '/logs/app-' . date('Y-m-d') . '.log', $msg, FILE_APPEND | LOCK_EX);
        return $id;
    }

    public static function handle(Throwable $e): void
    {
        if ($e instanceof HttpException) {
            self::render($e->status, $e->getMessage(), null);
            return;
        }
        $id = self::log($e);
        $debug = Config::get('app.debug');
        $msg = $debug ? $e->getMessage() . ' (' . basename($e->getFile()) . ':' . $e->getLine() . ')' : 'Something went wrong. Please try again or contact your administrator.';
        if ($e instanceof \PDOException && !$debug) $msg = 'A database error occurred. Please try again or contact your administrator.';
        self::render(500, $msg, $id);
    }

    public static function render(int $status, string $message, ?string $ref): void
    {
        if (!headers_sent()) http_response_code($status);
        if (PHP_SAPI === 'cli') {
            fwrite(STDERR, "Error {$status}: {$message}" . ($ref ? " (ref {$ref})" : '') . "\n");
            return;
        }
        $wantsJson = str_contains($_SERVER['HTTP_ACCEPT'] ?? '', 'application/json')
            || ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'XMLHttpRequest'
            || str_starts_with($_SERVER['REQUEST_URI'] ?? '', '/api/');
        if ($wantsJson) {
            if (!headers_sent()) header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['ok' => false, 'error' => $message, 'ref' => $ref]);
            return;
        }
        $title = match ($status) { 403 => 'Access denied', 404 => 'Page not found', 419 => 'Session expired', 429 => 'Too many requests', default => 'Something went wrong' };
        $view = APP_PATH . '/Views/errors/error.php';
        if (is_file($view)) {
            $e = static fn($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
            include $view;
        } else {
            echo '<h1>' . htmlspecialchars($title) . '</h1><p>' . htmlspecialchars($message) . '</p>';
        }
    }
}
