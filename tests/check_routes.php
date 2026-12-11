<?php
// Static integrity check: every route handler and every View::show/render/partial target exists.
define('BASE_PATH', dirname(__DIR__));
define('APP_PATH', BASE_PATH . '/app');
define('STORAGE_PATH', BASE_PATH . '/storage');
define('APP_VERSION', 'test');
require BASE_PATH . '/vendor/autoload.php';
final class CollectRouter { public array $r = []; private string $p = '';
  public function get($path, $h, $mw = []) { $this->r[] = ['GET', $this->p . $path, $h]; }
  public function post($path, $h, $mw = []) { $this->r[] = ['POST', $this->p . $path, $h]; }
  public function group($prefix, $mw, $fn) { $o = $this->p; $this->p .= $prefix; $fn($this); $this->p = $o; } }
$router = new CollectRouter();
require BASE_PATH . '/routes/web.php';
require BASE_PATH . '/routes/api.php';
$bad = 0; $seen = [];
foreach ($router->r as [$m, $path, $h]) {
  $k = $m . ' ' . $path;
  if (isset($seen[$k])) { echo "DUPLICATE ROUTE $k\n"; $bad++; }
  $seen[$k] = true;
  if (is_array($h) && !method_exists($h[0], $h[1])) { echo "MISSING $k -> {$h[0]}::{$h[1]}\n"; $bad++; }
}
$views = 0;
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(APP_PATH));
foreach ($it as $f) {
  if ($f->getExtension() !== 'php') continue;
  $src = file_get_contents($f->getPathname());
  preg_match_all("/View::(?:show|render|partial)\('([a-z0-9_\/-]+)'/i", $src, $m);
  preg_match_all("/'(layouts\/[a-z]+)'/", $src, $m2);
  foreach (array_merge($m[1], $m2[1]) as $v) { $views++; if (!is_file(APP_PATH . '/Views/' . $v . '.php')) { echo "MISSING VIEW $v in {$f->getFilename()}\n"; $bad++; } }
}
echo count($router->r) . " routes, {$views} view references checked, problems: {$bad}\n";
exit($bad ? 1 : 0);
