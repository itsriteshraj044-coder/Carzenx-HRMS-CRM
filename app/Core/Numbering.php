<?php
declare(strict_types=1);

namespace App\Core;

/**
 * Generates human-readable record numbers from configurable formats, e.g.
 *   "EMP-{SEQ:4}"            -> EMP-0001
 *   "LD-{YY}{MM}-{SEQ:5}"    -> LD-2512-00001 (sequence resets monthly)
 *   "LA/{FY}/{SEQ:5}"        -> LA/2025-26/00001 (sequence resets each financial year)
 * Sequences are row-locked (SELECT ... FOR UPDATE) so concurrent requests never collide.
 */
final class Numbering
{
    public const DEFAULTS = [
        'employee' => 'CZX-EMP-{SEQ:4}',
        'lead' => 'LD-{YY}{MM}-{SEQ:5}',
        'customer' => 'CUS-{SEQ:6}',
        'loan_application' => 'LA-{FY}-{SEQ:5}',
        'dsa' => 'DSA-{SEQ:4}',
        'dealer' => 'DLR-{SEQ:4}',
        'distributor' => 'DST-{SEQ:4}',
        'rto' => 'RTO-{YY}{MM}-{SEQ:4}',
        'expense' => 'EXP-{YY}{MM}-{SEQ:4}',
        'payout' => 'PO-{FY}-{SEQ:5}',
        'commission' => 'CM-{FY}-{SEQ:6}',
        'task' => 'T-{SEQ:5}',
        'ticket' => 'HR-{YY}{MM}-{SEQ:4}',
        'payslip' => 'PS-{YYYY}{MM}-{SEQ:5}',
        'job' => 'JOB-{SEQ:4}',
        'letter' => 'LTR-{FY}-{SEQ:4}',
        'branch' => 'BR{SEQ:3}',
    ];

    public static function next(string $type, ?string $date = null): string
    {
        $format = (string) Settings::get('numbering.' . $type, self::DEFAULTS[$type] ?? strtoupper($type) . '-{SEQ:5}');
        $ts = strtotime($date ?? date('Y-m-d'));
        $fy = Settings::financialYear(date('Y-m-d', $ts));
        $period = 'all';
        if (str_contains($format, '{MM}')) $period = date('Y-m', $ts);
        elseif (str_contains($format, '{FY}')) $period = 'FY' . $fy['label'];
        elseif (str_contains($format, '{YYYY}') || str_contains($format, '{YY}')) $period = date('Y', $ts);

        $seq = DB::transaction(static function () use ($type, $period): int {
            // One atomic upsert: the first number of a new period no longer races (deadlock / duplicate key)
            // between "row missing" and "insert". The row stays locked by this transaction until commit.
            DB::query('INSERT INTO sequences (name, period, next_value) VALUES (?, ?, 2) ON DUPLICATE KEY UPDATE next_value = next_value + 1', [$type, $period]);
            return (int) DB::value('SELECT next_value FROM sequences WHERE name = ? AND period = ? FOR UPDATE', [$type, $period]) - 1;
        });

        return (string) preg_replace_callback('/\{(SEQ(?::(\d+))?|YYYY|YY|MM|FY|DD)\}/', static function ($m) use ($seq, $ts, $fy) {
            return match (true) {
                str_starts_with($m[1], 'SEQ') => str_pad((string) $seq, (int) ($m[2] ?? 4) ?: 4, '0', STR_PAD_LEFT),
                $m[1] === 'YYYY' => date('Y', $ts),
                $m[1] === 'YY' => date('y', $ts),
                $m[1] === 'MM' => date('m', $ts),
                $m[1] === 'DD' => date('d', $ts),
                $m[1] === 'FY' => $fy['label'],
                default => $m[0],
            };
        }, $format);
    }
}
