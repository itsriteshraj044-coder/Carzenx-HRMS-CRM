<?php
define('BASE_PATH', dirname(__DIR__)); define('APP_PATH', BASE_PATH . '/app'); define('STORAGE_PATH', BASE_PATH . '/storage'); define('APP_VERSION', 't');
require BASE_PATH . '/vendor/autoload.php';
$schema = [];
foreach (glob(BASE_PATH . '/database/migrations/*.sql') as $f) {
    preg_match_all('/CREATE TABLE IF NOT EXISTS (\w+) \((.*?)\n\) ENGINE/s', file_get_contents($f), $m, PREG_SET_ORDER);
    foreach ($m as [, $t, $body]) { preg_match_all('/^\s+`?(\w+)`?\s+[A-Z]/m', $body, $c); $schema[$t] = array_flip($c[1]); }
}
$bad = 0; $n = 0;
foreach (App\Resources\Resource::registry() as $slug => $cls) {
    $r = new $cls();
    $cols = $schema[$r->table] ?? null;
    if (!$cols) { echo "{$slug}: unknown table {$r->table}\n"; $bad++; continue; }
    foreach ($r->fields() as $name => $f) {
        $n++;
        $need = ($f['type'] ?? '') === 'secret' ? [$name . '_enc', $name . '_last4'] : [$name];
        foreach ($need as $c) if (!isset($cols[$c])) { echo "{$slug}: field '{$c}' not a column of {$r->table}\n"; $bad++; }
        if (($f['type'] ?? '') === 'relation') { [$rt] = $f['relation']; if (!isset($schema[$rt])) { echo "{$slug}: relation table {$rt} missing\n"; $bad++; } }
    }
    foreach (['deleted_at' => $r->softDelete, 'created_at' => true] as $c => $needed) if ($needed && !isset($cols[$c]) && $c !== 'created_at') { echo "{$slug}: softDelete but no deleted_at\n"; $bad++; }
    if ($r->numbering && !isset($cols[$r->numbering['column']])) { echo "{$slug}: numbering column missing\n"; $bad++; }
    foreach ($r->searchable as $s) if (!isset($cols[$s])) { echo "{$slug}: searchable column {$s} missing\n"; $bad++; }
}
echo "{$n} resource fields checked, problems: {$bad}\n";
exit($bad ? 1 : 0);
