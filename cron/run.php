<?php
declare(strict_types=1);

/*
 * Carzenx Business Suite scheduler. Hostinger hPanel -> Advanced -> Cron Jobs, every 5 minutes:
 *   /usr/bin/php /home/<user>/domains/<domain>/carzenx-suite/cron/run.php
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require dirname(__DIR__) . '/app/bootstrap.php';
if (!App\Core\Config::get('app.installed')) { fwrite(STDERR, "Not installed.\n"); exit(1); }
$result = App\Services\CronService::run();
echo date('c') . ' ' . json_encode($result) . PHP_EOL;
