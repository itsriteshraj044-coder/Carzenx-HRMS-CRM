<?php
declare(strict_types=1);

namespace App\Core;

final class Response
{
    public static function json(array $data, int $status = 200): never
    {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        exit;
    }

    public static function redirect(string $to, int $status = 302): never
    {
        if (!preg_match('#^https?://#', $to)) $to = url($to);
        header('Location: ' . $to, true, $status);
        exit;
    }

    public static function back(string $fallback = '/'): never
    {
        $ref = $_SERVER['HTTP_REFERER'] ?? '';
        $host = $_SERVER['HTTP_HOST'] ?? '';
        if ($ref && parse_url($ref, PHP_URL_HOST) === $host) {
            header('Location: ' . $ref, true, 302);
            exit;
        }
        self::redirect($fallback);
    }

    /** Success response for AJAX (JSON) or classic (flash + redirect) requests. */
    public static function success(string $message, string $redirect = '', array $extra = []): never
    {
        if (Request::wantsJson()) self::json(['ok' => true, 'message' => $message, 'redirect' => $redirect ? url($redirect) : null] + $extra);
        Session::flash('success', $message);
        $redirect ? self::redirect($redirect) : self::back();
    }

    public static function download(string $path, string $name, string $mime = 'application/octet-stream', bool $inline = false): never
    {
        if (!is_file($path)) throw new HttpException(404);
        while (ob_get_level()) ob_end_clean();
        $safe = preg_replace('/[^A-Za-z0-9._-]+/', '_', $name) ?: 'file';
        header('Content-Type: ' . $mime);
        header('Content-Length: ' . filesize($path));
        header('Content-Disposition: ' . ($inline ? 'inline' : 'attachment') . '; filename="' . $safe . '"');
        header('X-Content-Type-Options: nosniff');
        header('Cache-Control: private, no-store');
        readfile($path);
        exit;
    }

    public static function stream(string $content, string $name, string $mime, bool $inline = false): never
    {
        while (ob_get_level()) ob_end_clean();
        $safe = preg_replace('/[^A-Za-z0-9._-]+/', '_', $name) ?: 'file';
        header('Content-Type: ' . $mime);
        header('Content-Length: ' . strlen($content));
        header('Content-Disposition: ' . ($inline ? 'inline' : 'attachment') . '; filename="' . $safe . '"');
        header('Cache-Control: private, no-store');
        echo $content;
        exit;
    }
}
