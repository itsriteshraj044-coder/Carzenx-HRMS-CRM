<?php
// Static schema consistency: tables referenced in SQL and columns used in DB::insert/DB::update exist in migrations.
$base = dirname(__DIR__);
$schema = [];
foreach (glob($base . '/database/migrations/*.sql') as $f) {
    preg_match_all('/CREATE TABLE IF NOT EXISTS (\w+) \((.*?)\n\) ENGINE/s', file_get_contents($f), $m, PREG_SET_ORDER);
    foreach ($m as [, $t, $body]) {
        preg_match_all('/^\s+`?(\w+)`?\s+(?:INT|BIGINT|TINYINT|SMALLINT|VARCHAR|CHAR|TEXT|MEDIUMTEXT|DECIMAL|DATE|DATETIME|TIME|ENUM)/m', $body, $c);
        $schema[$t] = array_flip($c[1]);
    }
}
$schema['migrations'] = array_flip(['id', 'migration', 'batch', 'ran_at']);
$bad = 0; $checked = 0;
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($base . '/app'));
$files = array_merge(iterator_to_array($it), [new SplFileInfo($base . '/database/seeders/DefaultSeeder.php')]);
foreach ($files as $f) {
    if ($f->getExtension() !== 'php') continue;
    $src = file_get_contents($f->getPathname());
    // table names in FROM / JOIN / INTO / UPDATE
    preg_match_all('/(?<!KEY )\b(?:FROM|JOIN|INTO|UPDATE)\s+`?([a-z_]+)`?\b/', $src, $m);
    foreach (array_unique($m[1]) as $t) {
        if (in_array($t, ['information_schema', 'set', 'select', 'leads', 'the', 'a', 'x', 'p'], true) && !isset($schema[$t])) continue;
        $checked++;
        if (!isset($schema[$t]) && !in_array($t, ['information_schema'], true)) { echo "Unknown table '{$t}' in " . $f->getFilename() . "\n"; $bad++; }
    }
    // DB::insert('table', [ 'col' => ...]) and DB::update('table', ['col' => ...]) with literal arrays
    preg_match_all("/DB::(insert|update)\('([a-z_]+)',\s*\[((?:[^\[\]]|\[[^\[\]]*\])*)\]/s", $src, $m, PREG_SET_ORDER);
    foreach ($m as [, , $t, $arr]) {
        if (!isset($schema[$t])) { echo "Unknown table '{$t}' in insert/update " . $f->getFilename() . "\n"; $bad++; continue; }
        preg_match_all("/'([a-z_0-9]+)'\s*=>/", $arr, $k);
        foreach ($k[1] as $col) { $checked++; if (!isset($schema[$t][$col])) { echo "Unknown column {$t}.{$col} in " . $f->getFilename() . "\n"; $bad++; } }
    }
}
echo count($schema) . " tables parsed, {$checked} references checked, problems: {$bad}\n";
exit($bad ? 1 : 0);
