<?php
declare(strict_types=1);

/*
 * Carzenx Business Suite — unit tests that run without a database.
 *   php tests/run.php
 * Database-backed end-to-end tests: tests/e2e.php (requires a configured MySQL/MariaDB test database).
 */

define('BASE_PATH', dirname(__DIR__));
define('APP_PATH', BASE_PATH . '/app');
define('STORAGE_PATH', BASE_PATH . '/storage');
define('APP_VERSION', 'test');
putenv('APP_KEY=' . str_repeat('ab', 32));
putenv('APP_DEBUG=false');
require BASE_PATH . '/vendor/autoload.php';
date_default_timezone_set('Asia/Kolkata');

use App\Core\Crypto;
use App\Core\Money as M;
use App\Core\Router;
use App\Core\Validator;
use App\Core\ValidationException;

$pass = 0; $fail = 0;
function t(string $name, callable $fn): void
{
    global $pass, $fail;
    try { $fn(); $pass++; echo "  ✓ {$name}\n"; }
    catch (Throwable $e) { $fail++; echo "  ✗ {$name}\n      " . $e->getMessage() . "\n"; }
}
function eq(mixed $a, mixed $b, string $msg = ''): void { if ($a !== $b) throw new RuntimeException(($msg ? $msg . ': ' : '') . 'expected ' . var_export($b, true) . ', got ' . var_export($a, true)); }
function ok(bool $c, string $msg): void { if (!$c) throw new RuntimeException($msg); }
function rejects(callable $fn, string $field): void { try { $fn(); } catch (ValidationException $e) { if (isset($e->errors[$field])) return; throw new RuntimeException('wrong field: ' . implode(',', array_keys($e->errors))); } throw new RuntimeException("expected validation error on {$field}"); }

echo "Money\n";
t('adds without float drift', fn() => eq(M::add('0.1', '0.2'), '0.30'));
t('percent with half-up rounding', fn() => eq(M::pct('1234.56', '1.5'), '18.52'));
t('negative rounding', fn() => eq(M::round('-2.345'), '-2.35'));
t('division by zero returns 0.00', fn() => eq(M::div('10', '0'), '0.00'));
t('Indian grouping', fn() => eq(M::format('12345678.9'), '₹1,23,45,678.90'));
t('short format crore/lakh', function () { eq(M::short('12500000'), '₹1.25 Cr'); eq(M::short('450000'), '₹4.5 L'); });
t('min/max/cmp', function () { eq(M::max('5', '7.5'), '7.50'); eq(M::min('5', '7.5'), '5.00'); eq(M::cmp('1.00', '1'), 0); });
t('strips currency symbols and commas', fn() => eq(M::add('₹1,000.50', '0'), '1000.50'));
t('pro-rated salary (29.5 / 31 days of 30,000)', fn() => eq(M::div(M::mul('30000', '29.5', 6), '31'), '28548.39'));

echo "Validator\n";
t('normalises +91 mobile', fn() => eq(Validator::validate(['m' => '+91 98765-43210'], ['m' => 'required|mobile'])['m'], '9876543210'));
t('rejects non-Indian mobile', fn() => rejects(fn() => Validator::validate(['m' => '5876543210'], ['m' => 'required|mobile']), 'm'));
t('PAN upper-cased and validated', fn() => eq(Validator::validate(['p' => 'abcde1234f'], ['p' => 'pan'])['p'], 'ABCDE1234F'));
t('rejects bad PAN', fn() => rejects(fn() => Validator::validate(['p' => 'ABC1234'], ['p' => 'pan']), 'p'));
t('IFSC format', fn() => eq(Validator::validate(['i' => 'hdfc0001234'], ['i' => 'ifsc'])['i'], 'HDFC0001234'));
t('GSTIN format', fn() => eq(Validator::validate(['g' => '27abcde1234f1z5'], ['g' => 'gstin'])['g'], '27ABCDE1234F1Z5'));
t('money accepts commas, max 2 decimals', function () { eq(Validator::validate(['a' => '1,50,000.5'], ['a' => 'money'])['a'], '150000.5'); rejects(fn() => Validator::validate(['a' => '1.234'], ['a' => 'money']), 'a'); });
t('date must be real', fn() => rejects(fn() => Validator::validate(['d' => '2025-02-30'], ['d' => 'date']), 'd'));
t('max is length for text, value for numbers', function () { rejects(fn() => Validator::validate(['s' => 'abcdef'], ['s' => 'max:5']), 's'); Validator::validate(['n' => '9876543210'], ['n' => 'int|max:99999999999']); });
t('required + empty string', fn() => rejects(fn() => Validator::validate(['x' => '   '], ['x' => 'required']), 'x'));
t('control characters stripped', fn() => eq(Validator::validate(['x' => "Ra\x07vi"], ['x' => 'required'])['x'], 'Ravi'));
t('vehicle registration normalised', fn() => eq(Validator::validate(['r' => 'mh 01-ab 1234'], ['r' => 'vehicle_reg'])['r'], 'MH01AB1234'));
t('after_or_equal', fn() => rejects(fn() => Validator::validate(['a' => '2025-05-02', 'b' => '2025-05-01'], ['a' => 'date', 'b' => 'date|after_or_equal:a']), 'b'));

echo "Crypto\n";
t('AES-GCM round trip', fn() => eq(Crypto::decrypt(Crypto::encrypt('ABCDE1234F')), 'ABCDE1234F'));
t('ciphertext is randomised', fn() => ok(Crypto::encrypt('x') !== Crypto::encrypt('x'), 'IV reuse'));
t('tampered ciphertext rejected', function () { $c = Crypto::encrypt('secret'); $c[10] = $c[10] === 'A' ? 'B' : 'A'; eq(Crypto::decrypt($c), null); });
t('masking', fn() => eq(Crypto::mask('123456789012'), '••••••••9012'));

echo "Router\n";
t('matches typed params', function () {
    $r = new Router(); $hit = null;
    $r->get('/leads/{id}', function (int $id) use (&$hit) { $hit = $id; });
    $_SESSION = [];
    $r->dispatch('GET', '/leads/42'); eq($hit, 42);
});
t('{id} does not match non-digits', function () { $r = new Router(); $r->get('/leads/{id}', fn() => null); ok(!$r->has('GET', '/leads/abc'), 'matched'); });
t('POST without CSRF token is rejected', function () {
    $r = new Router(); $r->post('/x', fn() => null); $_SESSION = ['_csrf' => 'abc']; $_POST = [];
    try { $r->dispatch('POST', '/x'); throw new RuntimeException('no exception'); } catch (App\Core\HttpException $e) { eq($e->status, 419); }
});

echo "Database migrations\n";
$files = App\Services\Migrator::files();
t('four migration files in order', fn() => eq(array_map('basename', $files), ['001_core.sql', '002_hrms.sql', '003_crm.sql', '004_finance_ops.sql']));
t('statement splitter matches CREATE/ALTER counts', function () use ($files) {
    foreach ($files as $f) {
        $sql = file_get_contents($f);
        $stmts = App\Services\Migrator::statements($sql);
        $expected = substr_count($sql, 'CREATE TABLE') + substr_count($sql, 'ALTER TABLE') + substr_count($sql, 'SET FOREIGN_KEY_CHECKS');
        eq(count($stmts), $expected, basename($f));
        foreach ($stmts as $s) ok((bool) preg_match('/^(CREATE TABLE|ALTER TABLE|SET FOREIGN_KEY_CHECKS)/', $s), 'unexpected statement: ' . substr($s, 0, 40));
    }
});
t('every table is InnoDB utf8mb4', function () use ($files) { foreach ($files as $f) { $sql = file_get_contents($f); eq(substr_count($sql, 'ENGINE=InnoDB DEFAULT CHARSET=utf8mb4'), substr_count($sql, 'CREATE TABLE'), basename($f)); } });
t('money columns are DECIMAL (no FLOAT/DOUBLE)', function () use ($files) { foreach ($files as $f) ok(!preg_match('/\b(FLOAT|DOUBLE|REAL)\b/i', file_get_contents($f)), basename($f)); });

echo "Exports & documents\n";
t('CSV neutralises formula injection', function () { $c = App\Services\Exporter::csv(['a'], [['=HYPERLINK("x")'], ['-5'], ['+cmd']]); ok(str_contains($c, "'=HYPERLINK"), 'formula kept'); ok(str_contains($c, "\n-5"), 'number altered'); ok(str_contains($c, "'+cmd"), '+ kept'); });
t('PDF renders', fn() => ok(str_starts_with(App\Services\Pdf::render('<h1>Test ₹1,000</h1>'), '%PDF'), 'not a PDF'));

echo "Business rules\n";
t('EMI calculation (5L @ 9% for 60m)', fn() => eq(App\Services\LoanService::emi('500000', '9', 60), '10379.18'));
t('EMI zero-rate', fn() => eq(App\Services\LoanService::emi('120000', '0.0001', 12) !== null, true));
t('night shift window ends next day', function () { [$s, $e] = App\Services\AttendanceService::shiftWindow(['start_time' => '22:00:00', 'end_time' => '06:00:00'], '2025-01-10'); eq(date('Y-m-d H:i', $e), '2025-01-11 06:00'); ok($e > $s, 'order'); });
t('haversine distance ~ 1.11 km per 0.01°', fn() => ok(abs(App\Services\AttendanceService::distance(19.0, 72.8, 19.01, 72.8) - 1112) < 5, 'distance'));
t('weekly off detection', fn() => ok(App\Services\AttendanceService::isWeeklyOff(['weekly_offs' => '0,6'], '2025-01-12'), 'Sunday not off'));
t('default role permissions all exist in catalogue', function () {
    $all = App\Services\PermissionCatalog::allKeys();
    foreach (App\Services\PermissionCatalog::defaults() as $role => $mods) foreach ($mods as $m => $acts) {
        ok(isset(App\Services\PermissionCatalog::MODULES[$m]), "{$role}: unknown module {$m}");
        foreach ($acts as $a) if ($a !== '*') ok(isset($all["{$m}.{$a}"]), "{$role}: unknown permission {$m}.{$a}");
    }
});
t('every route perm:* refers to a real permission', function () {
    $all = App\Services\PermissionCatalog::allKeys();
    preg_match_all("/'perm:([a-z_.|]+)'/", file_get_contents(BASE_PATH . '/routes/web.php'), $m);
    foreach (array_unique($m[1]) as $grp) foreach (explode('|', $grp) as $p) ok(isset($all[$p]), "unknown permission {$p}");
});
t('every can()/authorize() key exists', function () {
    $all = App\Services\PermissionCatalog::allKeys();
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(APP_PATH));
    foreach ($it as $f) {
        if ($f->getExtension() !== 'php') continue;
        preg_match_all("/(?:can|authorize|Auth::can)\\('([a-z_]+\\.[a-z_]+)'/", file_get_contents($f->getPathname()), $m);
        foreach ($m[1] as $p) ok(isset($all[$p]), "unknown permission {$p} in " . $f->getFilename());
    }
});
t('resource permission keys exist', function () {
    $all = App\Services\PermissionCatalog::allKeys();
    foreach (App\Resources\Resource::registry() as $cls) { $r = new $cls(); foreach (['view', 'create', 'edit', 'delete'] as $a) ok(isset($all[$r->permission($a)]), $r->slug . ': ' . $r->permission($a)); }
});

echo "URL base path\n";
t('doc root = app folder, root .htaccess forwards to public/', fn() => eq(detect_base_path('/public/index.php', '/login?x=1'), ''));
t('opened as /public/... directly', fn() => eq(detect_base_path('/public/index.php', '/public/login'), '/public'));
t('doc root = public/', fn() => eq(detect_base_path('/index.php', '/leads/5'), ''));
t('app in a subfolder via root .htaccess', fn() => eq(detect_base_path('/suite/public/index.php', '/suite/login'), '/suite'));
t('subfolder pointing at public/', fn() => eq(detect_base_path('/suite/index.php', '/suite/login'), '/suite'));
t('/publicity is not the /public prefix', fn() => eq(detect_base_path('/public/index.php', '/publicity'), ''));

echo "\n{$pass} passed, {$fail} failed\n";
exit($fail ? 1 : 0);
