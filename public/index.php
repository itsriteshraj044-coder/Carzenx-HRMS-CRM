<?php
declare(strict_types=1);

/* Carzenx Business Suite - single public entry point. */

// Local development with `php -S`: let the built-in server serve existing static files.
if (PHP_SAPI === 'cli-server' && is_file(__DIR__ . parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH))) return false;

require dirname(__DIR__) . '/app/bootstrap.php';

use App\Core\Config;
use App\Core\Request;
use App\Core\Response;
use App\Core\Router;
use App\Core\Security;
use App\Core\Session;

Security::enforceHttps();
Security::headers();

$path = Request::path();

// Not installed yet: only the installer is reachable.
if (!Config::get('app.installed')) {
    if (!str_starts_with($path, '/install')) Response::redirect('/install');
    Session::start();
    Session::ageFlash();
    (new App\Controllers\InstallController())->handle();
    exit;
}

// Public website lead API is stateless (no session / cookies).
if (str_starts_with($path, '/api/v1/')) {
    $router = new Router();
    require BASE_PATH . '/routes/api.php';
    $router->dispatch(Request::method(), $path);
    exit;
}

Session::start();
Session::ageFlash();
$router = new Router();
require BASE_PATH . '/routes/web.php';
$router->dispatch(Request::method(), $path);
