<?php
declare(strict_types=1);

/*
 * Post-deploy step, run over SSH by the GitHub workflow after the files are synced:
 *   php cron/deploy.php
 * Backs up the database (only when there are new migrations), applies new migrations,
 * re-syncs permissions and clears the cache. Exit code 0 = OK (or not installed yet), 1 = failure.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require dirname(__DIR__) . '/app/bootstrap.php';

if (!App\Core\Config::get('app.installed')) {
    echo "App is not installed yet - open /install in the browser. Nothing to migrate.\n";
    exit(0);
}
try {
    $pending = array_map('basename', App\Services\Migrator::pending());
    echo 'Pending migrations: ' . ($pending ? implode(', ', $pending) : 'none') . "\n";
    $r = App\Services\DeployService::migrate();
    if ($r['backup_id']) echo "Database backup taken first (backup #{$r['backup_id']}, Settings > Backups).\n";
    echo 'Applied: ' . ($r['applied'] ? implode(', ', $r['applied']) : 'nothing') . "\n";
    echo "Permissions synced, {$r['cache_cleared']} cache file(s) cleared.\n";
    exit(0);
} catch (Throwable $e) {
    fwrite(STDERR, 'DEPLOY MIGRATION FAILED: ' . $e->getMessage() . "\n");
    fwrite(STDERR, "The files are updated but the database step did not finish. Any backup taken is in storage/backups.\n");
    exit(1);
}
