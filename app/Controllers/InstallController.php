<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Config;
use App\Core\Csrf;
use App\Core\DB;
use App\Core\Env;
use App\Core\Request;
use App\Core\Response;
use App\Core\Session;
use App\Core\Validator;
use App\Core\ValidationException;
use App\Core\View;
use App\Services\Migrator;

/**
 * First-time installation wizard.
 * Protected by a one-time setup secret: either SETUP_SECRET in .env, or a random code written to
 * storage/setup.secret (readable only via File Manager / FTP, never via the web).
 * Once storage/installed.lock exists this controller is unreachable (see public/index.php).
 */
final class InstallController
{
    private const SECRET_FILE = STORAGE_PATH . '/setup.secret';

    public function handle(): void
    {
        if (Config::get('app.installed')) Response::redirect('/login');
        $step = Request::str('step', 'secret');
        try {
            if (Request::method() === 'POST') {
                Csrf::verify();
                match ($step) {
                    'secret' => $this->checkSecret(),
                    'install' => $this->install(),
                    default => null,
                };
            }
        } catch (ValidationException $e) {
            Session::flash('errors', $e->errors);
            Session::flash('error', $e->getMessage());
            Session::flash('old', array_diff_key($_POST, array_flip(['db_password', 'admin_password', 'admin_password_confirmation', '_token'])));
            Response::redirect('/install' . ($step === 'install' ? '?step=install' : ''));
        }
        if (!Session::get('install_ok')) {
            View::show('install/secret', ['title' => 'Install', 'secretSource' => $this->secretSource()], 'layouts/guest');
        }
        View::show('install/wizard', ['title' => 'Install', 'checks' => $this->checks()], 'layouts/guest');
    }

    private function secretSource(): string
    {
        if ((string) Env::get('SETUP_SECRET', '') !== '') return 'env';
        if (!is_file(self::SECRET_FILE)) {
            @file_put_contents(self::SECRET_FILE, strtoupper(bin2hex(random_bytes(6))) . "\n", LOCK_EX);
            @chmod(self::SECRET_FILE, 0600);
        }
        return 'file';
    }

    private function expectedSecret(): string
    {
        $env = (string) Env::get('SETUP_SECRET', '');
        if ($env !== '') return $env;
        return is_file(self::SECRET_FILE) ? trim((string) file_get_contents(self::SECRET_FILE)) : '';
    }

    private function checkSecret(): void
    {
        $ip = Request::ip();
        $file = STORAGE_PATH . '/cache/install-attempts-' . md5($ip);
        $attempts = is_file($file) ? (int) file_get_contents($file) : 0;
        if ($attempts >= 10) throw ValidationException::one('secret', 'Too many attempts. Delete storage/cache/install-attempts-* via File Manager to retry.');
        $expected = $this->expectedSecret();
        if ($expected === '' || !hash_equals($expected, trim(Request::str('secret')))) {
            file_put_contents($file, (string) ($attempts + 1));
            throw ValidationException::one('secret', 'The setup code is incorrect.');
        }
        Session::regenerate();
        Session::set('install_ok', true);
        Response::redirect('/install?step=install');
    }

    public function checks(): array
    {
        $writable = fn($p) => is_dir($p) && is_writable($p);
        return [
            ['PHP 8.2 or newer', PHP_VERSION_ID >= 80200, 'Current: ' . PHP_VERSION, true],
            ['PDO MySQL extension', extension_loaded('pdo_mysql'), '', true],
            ['mbstring extension', extension_loaded('mbstring'), '', true],
            ['OpenSSL extension', extension_loaded('openssl'), 'Required for encryption', true],
            ['BCMath extension', extension_loaded('bcmath'), 'Required for precise money calculations', true],
            ['Fileinfo extension', extension_loaded('fileinfo'), 'Required for upload MIME validation', true],
            ['DOM / XML extensions', extension_loaded('dom') && extension_loaded('xml'), 'Required for PDF generation', true],
            ['GD extension', extension_loaded('gd'), 'Required for images in PDFs and spreadsheets', true],
            ['Zip extension', class_exists(\ZipArchive::class), 'Needed for Excel (.xlsx) import/export; CSV works without it', false],
            ['Composer dependencies (vendor/)', is_file(BASE_PATH . '/vendor/autoload.php'), 'Upload the vendor folder from the release package', true],
            ['storage/ writable', $writable(STORAGE_PATH) && $writable(STORAGE_PATH . '/private') && $writable(STORAGE_PATH . '/logs') && $writable(STORAGE_PATH . '/cache'), 'Set storage/ and sub-folders to 755 (or 775)', true],
            ['Application root writable (to create .env)', is_writable(BASE_PATH) || (is_file(BASE_PATH . '/.env') && is_writable(BASE_PATH . '/.env')), 'Or create .env manually from .env.example', true],
        ];
    }

    private function install(): void
    {
        if (!Session::get('install_ok')) Response::redirect('/install');
        @set_time_limit(600); // creating ~120 tables can exceed the default 30s on shared hosts
        @ignore_user_abort(true);
        foreach ($this->checks() as [$label, $ok, , $required]) {
            if ($required && !$ok) throw ValidationException::one('requirements', "Requirement not met: {$label}");
        }
        $d = Validator::validate(Request::all(), [
            'company_name' => 'required|len:150',
            'app_url' => 'required|url|len:190',
            'db_host' => 'required|len:120',
            'db_port' => 'required|int',
            'db_name' => 'required|len:64',
            'db_user' => 'required|len:64',
            'db_password' => 'nullable|len:190',
            'admin_name' => 'required|len:120',
            'admin_email' => 'required|email|len:190',
            'admin_password' => 'required|password|confirmed',
            'timezone' => 'required|len:60',
            'currency' => 'required|in:INR',
        ], ['app_url' => 'Application URL', 'db_name' => 'Database name', 'db_user' => 'Database username', 'admin_password' => 'Password']);
        if (!in_array($d['timezone'], \DateTimeZone::listIdentifiers(), true)) throw ValidationException::one('timezone', 'Invalid timezone.');
        $dbPass = (string) ($_POST['db_password'] ?? '');

        try {
            DB::setPdo(null);
            DB::connect(['host' => $d['db_host'], 'port' => (int) $d['db_port'], 'name' => $d['db_name'], 'user' => $d['db_user'], 'pass' => $dbPass]);
        } catch (\PDOException $e) {
            throw ValidationException::one('db_host', 'Could not connect to the database: ' . preg_replace('/\s+/', ' ', mb_substr($e->getMessage(), 0, 200)));
        }
        if ((int) DB::value('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ?', ['users']) > 0
            && (int) DB::value('SELECT COUNT(*) FROM users') > 0) {
            throw ValidationException::one('db_name', 'This database already contains a Carzenx installation. Use an empty database (or restore from backup).');
        }

        $appKey = bin2hex(random_bytes(32));
        // Write .env first so Crypto/Settings work during seeding.
        Env::write([
            'APP_NAME' => 'Carzenx Business Suite', 'APP_ENV' => 'production', 'APP_DEBUG' => false,
            'APP_URL' => rtrim($d['app_url'], '/'), 'APP_TIMEZONE' => $d['timezone'], 'APP_CURRENCY' => $d['currency'],
            'FORCE_HTTPS' => str_starts_with($d['app_url'], 'https://'), 'APP_KEY' => $appKey, 'SETUP_SECRET' => '',
            'DB_HOST' => $d['db_host'], 'DB_PORT' => $d['db_port'], 'DB_DATABASE' => $d['db_name'], 'DB_USERNAME' => $d['db_user'], 'DB_PASSWORD' => $dbPass,
            'MAIL_HOST' => '', 'MAIL_PORT' => 465, 'MAIL_ENCRYPTION' => 'ssl', 'MAIL_USERNAME' => '', 'MAIL_PASSWORD' => '', 'MAIL_FROM_ADDRESS' => '', 'MAIL_FROM_NAME' => 'Carzenx Business Suite',
            'UPLOAD_MAX_MB' => 8, 'SESSION_IDLE_MINUTES' => 60, 'SESSION_ABSOLUTE_HOURS' => 12, 'POLLING_SECONDS' => 60,
            'CRON_TOKEN' => bin2hex(random_bytes(20)),
        ]);
        Config::reset();

        Migrator::run();
        require_once BASE_PATH . '/database/seeders/DefaultSeeder.php';
        DB::transaction(fn() => \DefaultSeeder::run(['company_name' => $d['company_name'], 'company_email' => $d['admin_email'], 'timezone' => $d['timezone'], 'currency' => $d['currency']]));

        DB::transaction(function () use ($d) {
            $uid = DB::insert('users', [
                'name' => $d['admin_name'], 'email' => $d['admin_email'], 'password_hash' => password_hash((string) $_POST['admin_password'], PASSWORD_DEFAULT),
                'status' => 'active', 'password_changed_at' => date('Y-m-d H:i:s'),
            ]);
            DB::query("INSERT INTO user_roles (user_id, role_id) SELECT ?, id FROM roles WHERE slug = 'super_admin'", [$uid]);
        });

        file_put_contents(STORAGE_PATH . '/installed.lock', 'Installed ' . date('c') . "\n", LOCK_EX);
        @unlink(self::SECRET_FILE);
        foreach (glob(STORAGE_PATH . '/cache/install-attempts-*') ?: [] as $f) @unlink($f);
        Session::destroy();
        Session::start();
        Session::flash('success', 'Installation complete. Sign in with your Super Admin account.');
        Response::redirect('/login');
    }
}
