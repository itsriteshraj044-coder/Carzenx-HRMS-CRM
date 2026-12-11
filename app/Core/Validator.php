<?php
declare(strict_types=1);

namespace App\Core;

/**
 * Server-side validation. Rules are pipe-separated strings:
 *   required, nullable, string, email, int, numeric, money, date, time, datetime, bool,
 *   min:n, max:n (length for strings, value for numbers), in:a,b,c, mobile, pan, ifsc, gstin,
 *   pincode, vehicle_reg, year, unique:table,column[,ignoreId], exists:table[,column],
 *   after_or_equal:field, confirmed, password, url
 * Returns normalised values (empty strings -> null, trimmed, numbers as strings).
 */
final class Validator
{
    public static function validate(array $data, array $rules, array $labels = []): array
    {
        $errors = [];
        $clean = [];
        foreach ($rules as $field => $ruleStr) {
            $rules_ = is_array($ruleStr) ? $ruleStr : explode('|', $ruleStr);
            $label = $labels[$field] ?? ucfirst(str_replace(['_id', '_'], ['', ' '], $field));
            $v = $data[$field] ?? null;
            if (is_string($v)) {
                $v = trim(preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $v) ?? '');
                if ($v === '') $v = null;
            }
            $required = in_array('required', $rules_, true);
            if ($v === null || $v === [] ) {
                if ($required) $errors[$field] = "{$label} is required.";
                $clean[$field] = in_array('bool', $rules_, true) ? 0 : null;
                continue;
            }
            $isNum = (bool) array_intersect(['int', 'numeric', 'money', 'decimal'], $rules_);
            foreach ($rules_ as $r) {
                [$name, $arg] = array_pad(explode(':', $r, 2), 2, null);
                $err = self::check($name, $arg, $v, $data, $label, $field, $isNum);
                if ($err === true) continue;
                if (is_string($err)) { $errors[$field] = $err; break; }
                if (is_array($err)) $v = $err[0]; // normaliser
            }
            $clean[$field] = $v;
        }
        if ($errors) throw new ValidationException($errors);
        return $clean;
    }

    /** @return true|string|array{0:mixed} true = ok, string = error, [value] = ok with normalised value */
    private static function check(string $name, ?string $arg, mixed $v, array $data, string $label, string $field, bool $isNum = false): true|string|array
    {
        $s = is_scalar($v) ? (string) $v : '';
        switch ($name) {
            case 'required': case 'nullable': case 'string': return is_array($v) ? "{$label} is invalid." : true;
            case 'email':
                return filter_var($s, FILTER_VALIDATE_EMAIL) ? [mb_strtolower($s)] : "{$label} must be a valid email address.";
            case 'int':
                return preg_match('/^-?\d+$/', $s) ? [(int) $s] : "{$label} must be a whole number.";
            case 'numeric':
                return is_numeric($s) ? [$s] : "{$label} must be a number.";
            case 'money':
                $m = str_replace([',', ' ', '₹'], '', $s);
                if (!preg_match('/^\d{1,13}(\.\d{1,2})?$/', $m)) return "{$label} must be a valid amount (up to 2 decimals).";
                return [$m];
            case 'decimal':
                return preg_match('/^-?\d{1,13}(\.\d{1,4})?$/', $s) ? [$s] : "{$label} must be a valid decimal number.";
            case 'bool':
                return [in_array($s, ['1', 'true', 'on', 'yes'], true) ? 1 : 0];
            case 'date':
                $d = \DateTime::createFromFormat('!Y-m-d', $s);
                return $d && $d->format('Y-m-d') === $s ? true : "{$label} must be a valid date.";
            case 'time':
                return preg_match('/^([01]\d|2[0-3]):[0-5]\d(:[0-5]\d)?$/', $s) ? [strlen($s) === 5 ? $s . ':00' : $s] : "{$label} must be a valid time.";
            case 'datetime':
                $ts = strtotime(str_replace('T', ' ', $s));
                return $ts ? [date('Y-m-d H:i:s', $ts)] : "{$label} must be a valid date and time.";
            case 'min':
                if ($isNum) return (float) $s >= (float) $arg ? true : "{$label} must be at least {$arg}.";
                return mb_strlen($s) >= (int) $arg ? true : "{$label} must be at least {$arg} characters.";
            case 'max':
                if ($isNum) return (float) $s <= (float) $arg ? true : "{$label} may not be greater than {$arg}.";
                return mb_strlen($s) <= (int) $arg ? true : "{$label} may not exceed {$arg} characters.";
            case 'len':
                return mb_strlen($s) <= (int) $arg ? true : "{$label} may not exceed {$arg} characters.";
            case 'in':
                return in_array($s, explode(',', (string) $arg), true) ? true : "{$label} has an invalid value.";
            case 'mobile':
                $p = preg_replace('/[\s\-()]/', '', $s) ?? '';
                $p = preg_replace('/^(\+91|0091|91(?=\d{10}$)|0(?=\d{10}$))/', '', $p) ?? '';
                return preg_match('/^[6-9]\d{9}$/', $p) ? [$p] : "{$label} must be a valid 10-digit Indian mobile number.";
            case 'phone':
                $p = preg_replace('/[^\d+]/', '', $s) ?? '';
                return preg_match('/^\+?\d{6,15}$/', $p) ? [$p] : "{$label} must be a valid phone number.";
            case 'pan':
                $p = strtoupper($s);
                return preg_match('/^[A-Z]{5}\d{4}[A-Z]$/', $p) ? [$p] : "{$label} must be a valid PAN (e.g. ABCDE1234F).";
            case 'ifsc':
                $p = strtoupper($s);
                return preg_match('/^[A-Z]{4}0[A-Z0-9]{6}$/', $p) ? [$p] : "{$label} must be a valid IFSC code.";
            case 'gstin':
                $p = strtoupper($s);
                return preg_match('/^\d{2}[A-Z]{5}\d{4}[A-Z][1-9A-Z]Z[0-9A-Z]$/', $p) ? [$p] : "{$label} must be a valid GSTIN.";
            case 'pincode':
                return preg_match('/^[1-9]\d{5}$/', $s) ? true : "{$label} must be a valid 6-digit PIN code.";
            case 'vehicle_reg':
                $p = strtoupper(preg_replace('/[\s-]/', '', $s) ?? '');
                return preg_match('/^([A-Z]{2}\d{1,2}[A-Z]{0,3}\d{1,4}|\d{2}BH\d{4}[A-Z]{1,2})$/', $p) ? [$p] : "{$label} must be a valid registration number.";
            case 'year':
                $y = (int) $s;
                return preg_match('/^\d{4}$/', $s) && $y >= 1980 && $y <= (int) date('Y') + 1 ? [$y] : "{$label} must be a valid year.";
            case 'bank_account':
                $p = preg_replace('/\s/', '', $s) ?? '';
                return preg_match('/^\d{6,20}$/', $p) ? [$p] : "{$label} must be 6-20 digits.";
            case 'url':
                return filter_var($s, FILTER_VALIDATE_URL) && preg_match('#^https?://#i', $s) ? true : "{$label} must be a valid URL.";
            case 'unique':
                [$table, $col, $ignore] = array_pad(explode(',', (string) $arg), 3, null);
                $sql = 'SELECT COUNT(*) FROM ' . DB::ident($table) . ' WHERE ' . DB::ident($col) . ' = ?';
                $params = [$v];
                if (DB::value("SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = ? AND column_name = 'deleted_at'", [$table])) $sql .= ' AND deleted_at IS NULL';
                if ($ignore) { $sql .= ' AND id <> ?'; $params[] = (int) $ignore; }
                return (int) DB::value($sql, $params) === 0 ? true : "This {$label} is already in use.";
            case 'exists':
                [$table, $col] = array_pad(explode(',', (string) $arg), 2, 'id');
                return DB::value('SELECT COUNT(*) FROM ' . DB::ident($table) . ' WHERE ' . DB::ident($col ?: 'id') . ' = ?', [$v]) ? [is_numeric($v) ? (int) $v : $v] : "Selected {$label} is invalid.";
            case 'after_or_equal':
                $other = $data[$arg] ?? null;
                return !$other || strtotime($s) >= strtotime((string) $other) ? true : "{$label} must be on or after " . str_replace('_', ' ', (string) $arg) . '.';
            case 'confirmed':
                return ($data[$field . '_confirmation'] ?? null) === $v ? true : "{$label} confirmation does not match.";
            case 'password':
                $e = Auth::validatePasswordStrength($s);
                return $e ?? true;
            default:
                return true;
        }
    }
}
