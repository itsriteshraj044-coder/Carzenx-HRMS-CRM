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
        if ($token === '' || strlen($token) < 20 || !hash_equals($token, Request::str('token'))) throw new HttpException(404);
        Response::json(['ok' => true, 'results' => CronService::run()]);
    }
}
