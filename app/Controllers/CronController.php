<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Env;
use App\Core\HttpException;
use App\Core\RateLimiter;
use App\Core\Request;
use App\Core\Response;
use App\Services\CronService;

/** URL-triggered cron for hosts where PHP CLI cron is unavailable. Protected by CRON_TOKEN. */
final class CronController
{
    public function web(): void
    {
        $token = (string) Env::get('CRON_TOKEN', '');
        if (!RateLimiter::hit('cron:' . Request::ip(), 30, 600)) throw new HttpException(429);
        // Prefer the X-Cron-Token header (stays out of web-server access logs); ?token= still works for hosts
        // whose URL cron cannot send headers.
        $sent = (string) ($_SERVER['HTTP_X_CRON_TOKEN'] ?? Request::str('token'));
        if ($token === '' || strlen($token) < 20 || !hash_equals($token, $sent)) throw new HttpException(404);
        Response::json(['ok' => true, 'results' => CronService::run()]);
    }
}
