<?php
declare(strict_types=1);

/*
 * Builds the Hostinger deployment ZIP (no Node / Composer needed on the server).
 *   php scripts/package.php            -> dist/carzenx-business-suite-<version>.zip
 * Requires the PHP zip extension on the BUILD machine. Excludes secrets, dev tooling and runtime data.
 */
$root = dirname(__DIR__);
if (!class_exists(ZipArchive::class)) { fwrite(STDERR, "PHP zip extension is required to build the package.\n"); exit(1); }
foreach (['vendor/autoload.php', 'public/assets/css/app.css', 'public/assets/vendor/chart.umd.min.js', 'public/assets/vendor/lucide.min.js'] as $req) {
    if (!is_file("{$root}/{$req}")) { fwrite(STDERR, "Missing {$req}. Run composer install --no-dev and npm run build first.\n"); exit(1); }
}
$version = '1.0.0';
@mkdir("{$root}/dist", 0755, true);
$out = "{$root}/dist/carzenx-business-suite-{$version}.zip";
@unlink($out);
$zip = new ZipArchive();
$zip->open($out, ZipArchive::CREATE);
$exclude = ['#^\.git(/|$)#', '#^node_modules/#', '#^dist/#', '#^\.env$#', '#^\.env\.tmp$#', '#^storage/(private|logs|cache|backups|tmp)/(?!\.gitkeep$|\.htaccess$).+#', '#^storage/installed\.lock$#', '#^storage/setup\.secret$#', '#^resources/#', '#^scripts/#', '#^package(-lock)?\.json$#', '#^tailwind\.config\.js$#', '#(^|/)\.DS_Store$#'];
$count = 0;
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
foreach ($it as $f) {
    $rel = str_replace('\\', '/', substr($f->getPathname(), strlen($root) + 1));
    foreach ($exclude as $rx) if (preg_match($rx, $rel)) continue 2;
    $zip->addFile($f->getPathname(), 'carzenx-suite/' . $rel);
    $count++;
}
foreach (['private', 'logs', 'cache', 'backups', 'tmp'] as $d) $zip->addEmptyDir("carzenx-suite/storage/{$d}");
$zip->close();
echo "Packaged {$count} files -> {$out} (" . round(filesize($out) / 1048576, 1) . " MB)\n";
