<?php
declare(strict_types=1);

namespace App\Core;

/**
 * Field-level encryption for sensitive values (PAN, bank account numbers, etc.)
 * using AES-256-GCM with the APP_KEY. Stored format: base64(iv | tag | ciphertext) prefixed "v1:".
 */
final class Crypto
{
    private static function key(): string
    {
        $hex = (string) Config::get('app.key');
        if (!preg_match('/^[0-9a-f]{64}$/i', $hex)) throw new \RuntimeException('APP_KEY is missing or invalid.');
        return hex2bin($hex);
    }

    public static function encrypt(?string $plain): ?string
    {
        if ($plain === null || $plain === '') return null;
        $iv = random_bytes(12);
        $tag = '';
        $ct = openssl_encrypt($plain, 'aes-256-gcm', self::key(), OPENSSL_RAW_DATA, $iv, $tag);
        if ($ct === false) throw new \RuntimeException('Encryption failed.');
        return 'v1:' . base64_encode($iv . $tag . $ct);
    }

    public static function decrypt(?string $stored): ?string
    {
        if ($stored === null || $stored === '' || !str_starts_with($stored, 'v1:')) return null;
        $raw = base64_decode(substr($stored, 3), true);
        if ($raw === false || strlen($raw) < 29) return null;
        $pt = openssl_decrypt(substr($raw, 28), 'aes-256-gcm', self::key(), OPENSSL_RAW_DATA, substr($raw, 0, 12), substr($raw, 12, 16));
        return $pt === false ? null : $pt;
    }

    public static function mask(?string $value, int $visible = 4): string
    {
        if ($value === null || $value === '') return '';
        $len = mb_strlen($value);
        if ($len <= $visible) return str_repeat('•', $len);
        return str_repeat('•', min(8, $len - $visible)) . mb_substr($value, -$visible);
    }

    public static function randomToken(int $bytes = 32): string
    {
        return bin2hex(random_bytes($bytes));
    }
}
