<?php
declare(strict_types=1);

/*
 * HTTP crawler for a running local instance: logs in and requests every parameter-less GET route
 * (plus extra URLs given on the command line / discovered detail links), reporting non-2xx/3xx responses.
 *   php tests/crawl.php http://127.0.0.1:8765 admin@local.test AdminPass123 [--details]
 * Use only against a local/staging install.
 */
define('BASE_PATH', dirname(__DIR__)); define('APP_PATH', BASE_PATH . '/app'); define('STORAGE_PATH', BASE_PATH . '/storage'); define('APP_VERSION', 't');
require BASE_PATH . '/vendor/autoload.php';
[$_, $base, $email, $pass] = $argv + [null, 'http://127.0.0.1:8765', '', ''];
$details = in_array('--details', $argv, true);
$jar = tempnam(sys_get_temp_dir(), 'czx');

function req(string $url, ?array $post = null, bool $ajax = false): array
{
    global $jar;
    $ch = curl_init($url);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar, CURLOPT_FOLLOWLOCATION => false, CURLOPT_TIMEOUT => 60, CURLOPT_USERAGENT => 'czx-crawler',
        CURLOPT_HTTPHEADER => $ajax ? ['X-Requested-With: XMLHttpRequest', 'Accept: application/json'] : []]);
    if ($post !== null) { curl_setopt($ch, CURLOPT_POST, true); curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($post)); }
    $body = (string) curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $loc = (string) curl_getinfo($ch, CURLINFO_REDIRECT_URL);
    curl_close($ch);
    return [$code, $body, $loc];
}
function token(string $html): string { return preg_match('/name="_token" value="([a-f0-9]+)"/', $html, $m) ? $m[1] : ''; }

[, $html] = req("{$base}/login");
[$c, , $loc] = req("{$base}/login", ['_token' => token($html), 'email' => $email, 'password' => $pass]);
if ($c !== 302 || str_contains($loc, '/login')) { echo "Login failed ({$c} {$loc})\n"; exit(1); }
echo "Logged in → {$loc}\n";

final class CollectRouter { public array $r = []; private string $p = '';
  public function get($path, $h, $mw = []) { $this->r[] = '/' . trim($this->p . $path, '/'); }
  public function post($path, $h, $mw = []) {}
  public function group($prefix, $mw, $fn) { $o = $this->p; $this->p .= $prefix; $fn($this); $this->p = $o; } }
$router = new CollectRouter();
require BASE_PATH . '/routes/web.php';
$urls = array_values(array_filter(array_unique($router->r), fn($u) => !str_contains($u, '{') && !preg_match('#^/(logout|cron|login|forgot-password|partner)#', $u)));
$urls = array_merge($urls, ['/tasks?view=board', '/tasks?view=calendar', '/leads?mine=1', '/settings?tab=email', '/settings?tab=cron', '/settings?tab=numbering', '/follow-ups?tab=overdue', '/reports/business-by?by=dsa']);
foreach (['employee-master', 'attendance-summary', 'leave', 'payroll', 'recruitment', 'target-achievement', 'lead-generation', 'lead-sources', 'lead-conversion', 'followups', 'loan-pipeline', 'lender-decisions', 'loan-disbursement', 'business-by', 'commission', 'payouts', 'expenses', 'revenue', 'rto', 'audit'] as $r) $urls[] = '/reports/' . $r;
$urls = array_merge($urls, array_slice($argv, 4));

$bad = 0; $seen = [];
$queue = $urls;
while ($queue) {
    $u = array_shift($queue);
    if (isset($seen[$u]) || str_starts_with($u, '--')) continue;
    $seen[$u] = true;
    $partial = str_ends_with($u, '/create') || str_ends_with($u, '/edit');
    [$code, $body, $loc] = req($base . $u . ($partial ? (str_contains($u, '?') ? '&' : '?') . 'partial=1' : ''), null, $u === '/search?q=test' || $u === '/notifications/feed');
    $isErr = $code >= 400 && $code !== 403;
    if ($isErr || str_contains($body, 'Something went wrong')) {
        $bad++;
        echo "✗ {$code} {$u}\n";
    } elseif ($code === 403) {
        echo "· 403 {$u}\n";
    }
    if ($details && $code === 200 && count($seen) < 900) {
        preg_match_all('#href="(/(?:[a-z-]+)/\d+(?:/[a-z0-9-]+)?)"#', $body, $m);
        foreach (array_unique($m[1]) as $l) if (!isset($seen[$l]) && !preg_match('#/(delete|download|payslip|statement|resume|view|proof|receipt|attachment|bank-statement|export)$#', $l)) $queue[] = $l;
    }
}
echo count($seen) . " pages requested, errors: {$bad}\n";
exit($bad ? 1 : 0);
