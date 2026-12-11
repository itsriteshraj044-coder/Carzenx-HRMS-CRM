<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Auth;
use App\Core\DB;
use App\Core\Settings;

/**
 * Shared-hosting friendly backups (no shell / mysqldump needed).
 * Database: streamed SQL dump, gzip-compressed. Documents: zip of storage/private.
 * Files are written to storage/backups (outside the web root, deny-all .htaccess).
 */
final class BackupService
{
    public const DIR = STORAGE_PATH . '/backups';

    public static function database(string $trigger = 'manual'): int
    {
        @set_time_limit(600);
        $name = 'db-' . date('Ymd-His') . '-' . bin2hex(random_bytes(3)) . '.sql.gz';
        $id = DB::insert('backups', ['type' => 'database', 'file_name' => $name, 'status' => 'running', 'trigger_type' => $trigger, 'created_by' => Auth::id(), 'created_at' => date('Y-m-d H:i:s')]);
        $path = self::DIR . '/' . $name;
        try {
            $gz = gzopen($path, 'wb6');
            if (!$gz) throw new \RuntimeException('Cannot write backup file.');
            gzwrite($gz, "-- Carzenx Business Suite database backup\n-- Created " . date('c') . "\nSET NAMES utf8mb4;\nSET FOREIGN_KEY_CHECKS = 0;\n\n");
            $pdo = DB::pdo();
            foreach (DB::column('SHOW FULL TABLES WHERE Table_type = \'BASE TABLE\'') as $table) {
                $create = DB::one('SHOW CREATE TABLE ' . DB::ident($table));
                gzwrite($gz, "DROP TABLE IF EXISTS `{$table}`;\n" . $create['Create Table'] . ";\n\n");
                $offset = 0;
                do {
                    $rows = $pdo->query('SELECT * FROM ' . DB::ident($table) . ' LIMIT 1000 OFFSET ' . $offset)->fetchAll(\PDO::FETCH_ASSOC);
                    if ($rows) {
                        $cols = '`' . implode('`,`', array_keys($rows[0])) . '`';
                        $vals = [];
                        foreach ($rows as $r) $vals[] = '(' . implode(',', array_map(fn($v) => $v === null ? 'NULL' : $pdo->quote((string) $v), $r)) . ')';
                        gzwrite($gz, "INSERT INTO `{$table}` ({$cols}) VALUES\n" . implode(",\n", $vals) . ";\n");
                    }
                    $offset += 1000;
                } while (count($rows) === 1000);
                gzwrite($gz, "\n");
            }
            gzwrite($gz, "SET FOREIGN_KEY_CHECKS = 1;\n");
            gzclose($gz);
            @chmod($path, 0600);
            DB::update('backups', ['status' => 'completed', 'size' => filesize($path), 'sha256' => hash_file('sha256', $path), 'completed_at' => date('Y-m-d H:i:s')], 'id = ?', [$id]);
        } catch (\Throwable $e) {
            @unlink($path);
            DB::update('backups', ['status' => 'failed', 'notes' => mb_substr($e->getMessage(), 0, 500)], 'id = ?', [$id]);
            throw $e;
        }
        self::prune();
        return $id;
    }

    public static function documents(string $trigger = 'manual'): int
    {
        @set_time_limit(900);
        $name = 'documents-' . date('Ymd-His') . '-' . bin2hex(random_bytes(3)) . '.zip';
        $id = DB::insert('backups', ['type' => 'documents', 'file_name' => $name, 'status' => 'running', 'trigger_type' => $trigger, 'created_by' => Auth::id(), 'created_at' => date('Y-m-d H:i:s')]);
        $path = self::DIR . '/' . $name;
        try {
            if (!class_exists(\ZipArchive::class)) throw new \RuntimeException('PHP zip extension is not available; back up storage/private via Hostinger File Manager instead.');
            $zip = new \ZipArchive();
            if ($zip->open($path, \ZipArchive::CREATE) !== true) throw new \RuntimeException('Cannot create zip.');
            $root = realpath(STORAGE_PATH . '/private');
            $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));
            foreach ($it as $f) if ($f->isFile() && $f->getFilename() !== '.gitkeep') $zip->addFile($f->getPathname(), 'private/' . str_replace('\\', '/', substr($f->getPathname(), strlen($root) + 1)));
            $zip->close();
            @chmod($path, 0600);
            DB::update('backups', ['status' => 'completed', 'size' => filesize($path), 'sha256' => hash_file('sha256', $path), 'completed_at' => date('Y-m-d H:i:s')], 'id = ?', [$id]);
        } catch (\Throwable $e) {
            @unlink($path);
            DB::update('backups', ['status' => 'failed', 'notes' => mb_substr($e->getMessage(), 0, 500)], 'id = ?', [$id]);
            throw $e;
        }
        self::prune();
        return $id;
    }

    /** Keeps the newest N completed backups per type. */
    public static function prune(): void
    {
        $keep = max(1, (int) Settings::get('backup.retention_count', 10));
        foreach (['database', 'documents'] as $type) {
            foreach (DB::all("SELECT * FROM backups WHERE type = ? AND status = 'completed' ORDER BY id DESC LIMIT 1000 OFFSET " . $keep, [$type]) as $b) {
                @unlink(self::DIR . '/' . basename($b['file_name']));
                DB::update('backups', ['status' => 'deleted'], 'id = ?', [$b['id']]);
            }
        }
    }
}
