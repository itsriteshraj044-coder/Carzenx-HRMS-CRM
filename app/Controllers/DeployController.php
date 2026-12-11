<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Env;
use App\Core\HttpException;
use App\Core\RateLimiter;
use App\Core\Request;
use App\Core\Response;
use App\Services\DeployService;

/**
 * HTTP fallback of cron/deploy.php for hosts without SSH: POST /deploy/migrate with header
 * X-Deploy-Token = DEPLOY_TOKEN from .env. Unknown/missing token -> 404.
 */
final class DeployController
{
    public function migrate(): void
    {
        if (!RateLimiter::hit('deploy:' . Request::ip(), 10, 600)) throw new HttpException(429);
        $token = (string) Env::get('DEPLOY_TOKEN', '');
        $sent = (string) ($_SERVER['HTTP_X_DEPLOY_TOKEN'] ?? '');
        if (strlen($token) < 32 || !hash_equals($token, $sent)) throw new HttpException(404);
        try {
            Response::json(['ok' => true] + DeployService::migrate());
        } catch (\Throwable $e) {
            error_log('[deploy] migration failed: ' . $e->getMessage());
            Response::json(['ok' => false, 'error' => $e->getMessage()], 500);
        }
    }
}
