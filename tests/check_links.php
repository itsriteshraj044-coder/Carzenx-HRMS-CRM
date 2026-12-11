<?php
// Finds internal links in code (btn_link / url / redirect / post_button / href literals) that match no GET/POST route.
define('BASE_PATH', dirname(__DIR__));
define('APP_PATH', BASE_PATH . '/app'); define('STORAGE_PATH', BASE_PATH . '/storage'); define('APP_VERSION', 'test');
require BASE_PATH . '/vendor/autoload.php';
final class CollectRouter { public array $r = []; private string $p = '';
  public function get($path, $h, $mw = []) { $this->r[] = $this->rx($this->p . $path); }
  public function post($path, $h, $mw = []) { $this->r[] = $this->rx($this->p . $path); }
  public function group($prefix, $mw, $fn) { $o = $this->p; $this->p .= $prefix; $fn($this); $this->p = $o; }
  private function rx($p) { return '#^' . preg_replace('/\\{\w+\\}/', '[A-Za-z0-9_-]+', preg_quote('/' . trim($p, '/'), '#')) . '$#'; } }
$router = new CollectRouter();
require BASE_PATH . '/routes/web.php'; require BASE_PATH . '/routes/api.php';
$bad = 0; $n = 0;
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(APP_PATH)) as $f) {
  if ($f->getExtension() !== 'php') continue;
  $src = file_get_contents($f->getPathname());
  preg_match_all("#(?:btn_link\(|url\(|redirect\(|post_button\([^,]+,\s*|'link' => fn\([^)]*\) => |=> fn\(\\$\w+\) => |return |, )'(/[a-z][a-z0-9/_-]*)(?:[?\#'])#i", $src, $m);
  foreach (array_unique($m[1]) as $path) {
    $n++;
    $test = rtrim(preg_replace('#/$#', '', $path), '/') ?: '/';
    $probe = preg_replace('#/(?=[^/]*$)$#', '', $test);
    $ok = false;
    foreach ([$test, $test . '1', $test . '1/x'] as $cand) foreach ($router->r as $rx) if (preg_match($rx, $cand)) { $ok = true; break 2; }
    if (!$ok) { echo "No route for '{$path}' in {$f->getFilename()}\n"; $bad++; }
  }
}
echo "{$n} link literals checked, unmatched: {$bad}\n";
