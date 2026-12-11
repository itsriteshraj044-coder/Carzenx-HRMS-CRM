<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\DB;

/** Runs versioned SQL migrations in database/migrations in filename order, once each. */
final class Migrator
{
    public static function files(): array
    {
        $files = glob(BASE_PATH . '/database/migrations/*.sql') ?: [];
        sort($files, SORT_STRING);
        return $files;
    }

    public static function ensureTable(): void
    {
        DB::query('CREATE TABLE IF NOT EXISTS migrations (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            migration VARCHAR(190) NOT NULL,
            batch INT UNSIGNED NOT NULL,
            ran_at DATETIME NOT NULL,
            UNIQUE KEY uq_migration (migration)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
    }

    public static function pending(): array
    {
        self::ensureTable();
        $ran = array_flip(DB::column('SELECT migration FROM migrations'));
        return array_values(array_filter(self::files(), fn($f) => !isset($ran[basename($f)])));
    }

    /** @return string[] names of migrations applied */
    public static function run(): array
    {
        $pending = self::pending();
        if (!$pending) return [];
        $batch = (int) DB::value('SELECT COALESCE(MAX(batch), 0) + 1 FROM migrations');
        $done = [];
        foreach ($pending as $file) {
            foreach (self::statements((string) file_get_contents($file)) as $sql) {
                try {
                    DB::pdo()->exec($sql);
                } catch (\PDOException $e) {
                    throw new \RuntimeException(basename($file) . ': ' . $e->getMessage() . "\nStatement: " . mb_substr($sql, 0, 300), 0, $e);
                }
            }
            DB::insert('migrations', ['migration' => basename($file), 'batch' => $batch, 'ran_at' => date('Y-m-d H:i:s')]);
            $done[] = basename($file);
        }
        return $done;
    }

    /** Splits a SQL file into statements (statements end with ";" at end of line; "--" comments removed). */
    public static function statements(string $sql): array
    {
        $lines = [];
        foreach (preg_split('/\R/', $sql) ?: [] as $line) {
            if (preg_match('/^\s*--/', $line)) continue;
            $lines[] = $line;
        }
        $parts = preg_split('/;\s*$/m', implode("\n", $lines)) ?: [];
        return array_values(array_filter(array_map('trim', $parts), fn($s) => $s !== ''));
    }
}
