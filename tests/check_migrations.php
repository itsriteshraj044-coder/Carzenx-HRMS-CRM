<?php
declare(strict_types=1);

/*
 * Data-safety gate for automatic deployments (runs in CI before anything is uploaded).
 *   php tests/check_migrations.php [<previous-commit-sha>]
 *
 * 1. Migration files are named NNN_description.sql with unique numbers.
 * 2. No migration contains destructive SQL (DROP TABLE/DATABASE/COLUMN, TRUNCATE, DELETE FROM,
 *    RENAME, MODIFY/CHANGE COLUMN). Schema changes must be additive: new tables, ADD COLUMN, ADD INDEX.
 *    A deliberately reviewed destructive statement can be allowed by putting
 *    "-- @allow-destructive: <reason>" on the line directly above it.
 * 3. With a previous commit sha: already-committed migrations must not be edited, renamed or deleted
 *    (production has already run them; changes must go in a NEW migration file).
 */
$base = dirname(__DIR__);
$dir = $base . '/database/migrations';
$bad = 0;
$files = glob($dir . '/*.sql') ?: [];
sort($files, SORT_STRING);

$numbers = [];
foreach ($files as $f) {
    $name = basename($f);
    if (!preg_match('/^(\d{3,})_[a-z0-9_]+\.sql$/', $name, $m)) { echo "BAD NAME {$name} (use NNN_description.sql)\n"; $bad++; continue; }
    if (isset($numbers[$m[1]])) { echo "DUPLICATE NUMBER {$m[1]}: {$numbers[$m[1]]} and {$name}\n"; $bad++; }
    $numbers[$m[1]] = $name;
}

$destructive = '/\b(DROP\s+(TABLE|DATABASE|SCHEMA|COLUMN|PRIMARY\s+KEY|FOREIGN\s+KEY)|TRUNCATE\b|DELETE\s+FROM|RENAME\s+(TABLE|COLUMN|TO)|MODIFY\s+(COLUMN\s+)?`?\w+`?\s|CHANGE\s+(COLUMN\s+)?`?\w+`?\s+`?\w+`?\s)/i';
foreach ($files as $f) {
    $lines = preg_split('/\R/', (string) file_get_contents($f)) ?: [];
    foreach ($lines as $i => $line) {
        if (preg_match('/^\s*--/', $line)) continue;
        if (!preg_match($destructive, $line, $m)) continue;
        // DROP ... IF EXISTS on a table that the SAME file re-creates is still data loss in production -> also blocked.
        $prev = $lines[$i - 1] ?? '';
        if (preg_match('/^\s*--\s*@allow-destructive:\s*\S/', $prev)) continue;
        echo "DESTRUCTIVE SQL in " . basename($f) . ':' . ($i + 1) . " -> " . trim($m[0]) . "\n";
        $bad++;
    }
}

$prev = $argv[1] ?? '';
if ($prev !== '' && !preg_match('/^0+$/', $prev) && preg_match('/^[0-9a-f]{7,40}$/i', $prev)) {
    $cmd = 'git -C ' . escapeshellarg($base) . ' diff --name-status ' . escapeshellarg($prev) . ' HEAD -- database/migrations 2>&1';
    exec($cmd, $out, $code);
    if ($code !== 0) {
        echo "NOTE: could not diff against {$prev} (" . implode(' ', $out) . "); immutability check skipped.\n";
    } else {
        foreach ($out as $row) {
            $status = $row[0] ?? '';
            if ($status === 'A') continue;
            echo "EDITED OLD MIGRATION ({$row}) - already-applied migrations are immutable; add a new NNN_*.sql file instead.\n";
            $bad++;
        }
    }
}

echo $bad ? "\n{$bad} migration safety problem(s).\n" : "Migrations OK: " . count($files) . " files, additive only.\n";
exit($bad ? 1 : 0);
