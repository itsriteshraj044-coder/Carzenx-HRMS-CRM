<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Audit;
use App\Core\Cache;

/**
 * Post-deploy database step: when new migration files exist, takes a full database backup first,
 * then applies ONLY the new files (already-applied ones are never re-run), re-syncs permissions
 * and clears the cache. Existing data is never dropped.
 */
final class DeployService
{
    /** @return array{applied: string[], backup_id: ?int, cache_cleared: int} */
    public static function migrate(): array
    {
        @set_time_limit(900);
        $backupId = null;
        $done = [];
        if (Migrator::pending()) {
            $backupId = BackupService::database('manual');
            $done = Migrator::run();
        }
        require_once BASE_PATH . '/database/seeders/DefaultSeeder.php';
        \DefaultSeeder::rbac();
        $cleared = Cache::clear();
        Audit::log('deploy', 'system', null, null, ['migrations' => $done, 'backup_id' => $backupId, 'version' => APP_VERSION]);
        return ['applied' => $done, 'backup_id' => $backupId, 'cache_cleared' => $cleared];
    }
}
