<?php
declare(strict_types=1);

namespace App\Core;

/**
 * Precise decimal arithmetic for money using bcmath (strings in, strings out).
 * All results are rounded half-up to the requested scale (default 2).
 */
final class Money
{
    private const S = 6; // internal working scale

    public static function n(mixed $v): string
    {
        if ($v === null || $v === '') return '0';
        if (is_float($v)) $v = sprintf('%.6F', $v);
        $v = str_replace([',', ' ', '₹'], '', (string) $v);
        if (!preg_match('/^-?\d+(\.\d+)?$/', $v)) return '0';
        return $v;
    }

    public static function add(mixed ...$vals): string
    {
        $t = '0';
        foreach ($vals as $v) $t = bcadd($t, self::n($v), self::S);
        return self::round($t);
    }

    public static function sub(mixed $a, mixed $b): string { return self::round(bcsub(self::n($a), self::n($b), self::S)); }
    public static function mul(mixed $a, mixed $b, int $scale = 2): string { return self::round(bcmul(self::n($a), self::n($b), self::S + 2), $scale); }

    public static function div(mixed $a, mixed $b, int $scale = 2): string
    {
        $b = self::n($b);
        if (bccomp($b, '0', self::S) === 0) return self::round('0', $scale);
        return self::round(bcdiv(self::n($a), $b, self::S + 2), $scale);
    }

    /** $pct percent of $amount, e.g. pct(10000, 12) = 1200.00 */
    public static function pct(mixed $amount, mixed $pct, int $scale = 2): string
    {
        return self::round(bcdiv(bcmul(self::n($amount), self::n($pct), self::S + 4), '100', self::S + 2), $scale);
    }

    /** Rounds up to the next whole rupee (e.g. ESI contributions: 112.01 -> 113.00). */
    public static function ceil(mixed $v): string
    {
        $v = self::n($v);
        $whole = bcadd($v, '0', 0); // truncates toward zero
        if (bccomp($v, $whole, self::S) > 0) $whole = bcadd($whole, '1', 0);
        return bcadd($whole, '0', 2);
    }

    public static function round(string $v, int $scale = 2): string
    {
        $v = self::n($v);
        $offset = '0.' . str_repeat('0', $scale) . '5';
        $r = str_starts_with($v, '-') ? bcsub($v, $offset, $scale) : bcadd($v, $offset, $scale);
        if (bccomp($r, '0', $scale) === 0) $r = bcadd('0', '0', $scale); // avoid "-0.00"
        return $r;
    }

    public static function cmp(mixed $a, mixed $b): int { return bccomp(self::n($a), self::n($b), self::S); }
    public static function max(mixed $a, mixed $b): string { return self::cmp($a, $b) >= 0 ? self::round(self::n($a)) : self::round(self::n($b)); }
    public static function min(mixed $a, mixed $b): string { return self::cmp($a, $b) <= 0 ? self::round(self::n($a)) : self::round(self::n($b)); }
    public static function isZero(mixed $a): bool { return self::cmp($a, '0') === 0; }

    /** Indian-grouped currency display, e.g. ₹12,34,567.00 */
    public static function format(mixed $v, bool $symbol = true, int $decimals = 2): string
    {
        $v = self::round(self::n($v), $decimals);
        $neg = str_starts_with($v, '-');
        $v = ltrim($v, '-');
        [$int, $dec] = array_pad(explode('.', $v), 2, '');
        if (strlen($int) > 3) {
            $last3 = substr($int, -3);
            $rest = substr($int, 0, -3);
            $rest = preg_replace('/\B(?=(\d{2})+(?!\d))/', ',', $rest);
            $int = $rest . ',' . $last3;
        }
        $out = $int . ($decimals > 0 ? '.' . $dec : '');
        return ($neg ? '-' : '') . ($symbol ? '₹' : '') . $out;
    }

    /** Compact form for dashboards: ₹1.25 Cr, ₹45.2 L, ₹12.5 K */
    public static function short(mixed $v): string
    {
        $f = (float) self::n($v);
        $abs = abs($f);
        $s = $f < 0 ? '-' : '';
        return match (true) {
            $abs >= 1e7 => $s . '₹' . rtrim(rtrim(number_format($abs / 1e7, 2), '0'), '.') . ' Cr',
            $abs >= 1e5 => $s . '₹' . rtrim(rtrim(number_format($abs / 1e5, 2), '0'), '.') . ' L',
            $abs >= 1e3 => $s . '₹' . rtrim(rtrim(number_format($abs / 1e3, 1), '0'), '.') . ' K',
            default => self::format($f, true, 0),
        };
    }
}
