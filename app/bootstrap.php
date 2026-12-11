<?php
declare(strict_types=1);

/*
 * Carzenx Business Suite - application bootstrap.
 * Loaded by public/index.php, cron/*.php and tests.
 */

define('BASE_PATH', dirname(__DIR__));
define('APP_PATH', BASE_PATH . '/app');
define('STORAGE_PATH', BASE_PATH . '/storage');
define('APP_VERSION', '1.0.0');

if (PHP_VERSION_ID < 80200) {
    http_response_code(500);
    exit('Carzenx Business Suite requires PHP 8.2 or newer.');
}

$autoload = BASE_PATH . '/vendor/autoload.php';
if (is_file($autoload)) {
    require $autoload;
} else {
    // Fallback autoloader so the installer can at least explain what is missing.
    spl_autoload_register(static function (string $class): void {
        if (str_starts_with($class, 'App\\')) {
            $file = APP_PATH . '/' . str_replace('\\', '/', substr($class, 4)) . '.php';
            if (is_file($file)) require $file;
        }
    });
    require APP_PATH . '/Helpers/functions.php';
}

App\Core\Env::load(BASE_PATH . '/.env');

date_default_timezone_set(App\Core\Config::get('app.timezone', 'Asia/Kolkata'));
mb_internal_encoding('UTF-8');
ini_set('default_charset', 'UTF-8');
ini_set('display_errors', App\Core\Config::get('app.debug') ? '1' : '0');
ini_set('log_errors', '1');
ini_set('error_log', STORAGE_PATH . '/logs/php-error.log');
error_reporting(E_ALL);

App\Core\ErrorHandler::register();
