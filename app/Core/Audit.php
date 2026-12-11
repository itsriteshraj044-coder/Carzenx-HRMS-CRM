<?php
declare(strict_types=1);

namespace App\Core;

/** Append-only audit trail. Sensitive keys are redacted before storage. */
final class Audit
{
    private const REDACT = ['password', 'password_hash', 'token', 'token_hash', 'key_hash', 'secret', 'api_key', 'otp',
        'pan_enc', 'bank_account_enc', 'pan', 'bank_account', 'aadhaar', 'code_hash', 'smtp_password'];

    public static function log(string $action, string $module, ?int $recordId = null, ?array $old = null, ?array $new = null, ?string $note = null): void
    {
        [$old, $new] = self::diff($old, $new);
        $u = Auth::user();
        try {
            DB::insert('audit_logs', [
                'user_id' => $u['id'] ?? null,
                'role' => $u ? implode(',', $u['role_slugs']) : null,
                'action' => mb_substr($action, 0, 60),
                'module' => mb_substr($module, 0, 60),
                'record_id' => $recordId,
                'old_values' => $old ? json_encode($old, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) : null,
                'new_values' => $new ? json_encode($new, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) : null,
                'note' => $note ? mb_substr($note, 0, 500) : null,
                'ip' => PHP_SAPI === 'cli' ? 'cli' : Request::ip(),
                'user_agent' => PHP_SAPI === 'cli' ? 'cli' : Request::userAgent(),
                'created_at' => date('Y-m-d H:i:s'),
            ]);
        } catch (\Throwable $e) {
            ErrorHandler::log($e); // never block the business action because of an audit failure
        }
    }

    /** Keeps only changed keys and redacts sensitive ones. */
    private static function diff(?array $old, ?array $new): array
    {
        $clean = static function (?array $a): ?array {
            if ($a === null) return null;
            foreach ($a as $k => $v) {
                if (in_array($k, self::REDACT, true) || str_ends_with((string) $k, '_enc')) $a[$k] = $v === null || $v === '' ? $v : '[redacted]';
                elseif (is_string($v) && mb_strlen($v) > 500) $a[$k] = mb_substr($v, 0, 500) . '…';
            }
            unset($a['updated_at'], $a['created_at']);
            return $a;
        };
        $old = $clean($old);
        $new = $clean($new);
        if ($old !== null && $new !== null) {
            $o = $n = [];
            foreach ($new as $k => $v) {
                if (!array_key_exists($k, $old) || (string) $old[$k] !== (string) $v) {
                    $o[$k] = $old[$k] ?? null;
                    $n[$k] = $v;
                }
            }
            return [$o ?: null, $n ?: null];
        }
        return [$old, $new];
    }
}
