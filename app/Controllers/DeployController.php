<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Audit;
use App\Core\Cache;
use App\Core\Env;
use App\Core\HttpException;
use App\Core\RateLimiter;
use App\Core\Request;
use App\Core\Response;
use App\Services\BackupService;
use App\Services\Migrator;

/**
 * Post-deploy hook called by the GitHub Actions workflow after the files are uploaded.
 * Takes a database backup, applies only NEW migration files (never re-runs old ones),
 * re-syncs permissions and clears the cache. Existing data is never dropped.
 * Protected by DEPLOY_TOKEN (sent in the X-Deploy-Token header); unknown/missing token -> 404.
 */
final class DeployController
{
    public function migrate(): void
    {
        if (!RateLimiter::hit('deploy:' . Request::ip(), 10, 600)) throw new HttpException(429);
        $token = (string) Env::get('DEPLOY_TOKEN', '');
        $sent = (string) ($_SERVER['HTTP_X_DEPLOY_TOKEN'] ?? '');
        if (strlen($token) < 32 || !hash_equals($token, $sent)) throw new HttpException(404);

        @set_time_limit(900);
        $pending = array_map('basename', Migrator::pending());
        $backupId = null;
        $done = [];
        try {
            if ($pending) {
                $backupId = BackupService::database('deploy');
                $done = Migrator::run();
            }
            require_once BASE_PATH . '/database/seeders/DefaultSeeder.php';
            \DefaultSeeder::rbac();
            $cleared = Cache::clear();
        } catch (\Throwable $e) {
            error_log('[deploy] migration failed: ' . $e->getMessage());
            Response::json(['ok' => false, 'error' => $e->getMessage(), 'backup_id' => $backupId, 'applied' => $done], 500);
        }
        Audit::log('deploy', 'system', null, null, ['migrations' => $done, 'backup_id' => $backupId, 'version' => APP_VERSION]);
        Response::json(['ok' => true, 'applied' => $done, 'backup_id' => $backupId, 'cache_cleared' => $cleared]);
    }
}
