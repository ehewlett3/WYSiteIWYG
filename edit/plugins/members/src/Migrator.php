<?php
declare(strict_types=1);

namespace WYSiteIWYG\PluginMembers;

defined('WYSITE_APP') || exit;

use PDO;
use RuntimeException;

/** Numbered SQL migrations (migrations/NNN_name.sql), each applied once in a transaction. */
final class Migrator
{
    public static function run(PDO $pdo, string $dir): int
    {
        $pdo->exec('CREATE TABLE IF NOT EXISTS migrations (version INTEGER PRIMARY KEY, name TEXT NOT NULL, applied_at INTEGER NOT NULL)');
        $done = array_map('intval', $pdo->query('SELECT version FROM migrations')->fetchAll(PDO::FETCH_COLUMN));
        $applied = 0;
        $files = glob($dir . '/[0-9][0-9][0-9]_*.sql') ?: [];
        sort($files);
        foreach ($files as $file) {
            $version = (int) basename($file);
            if (in_array($version, $done, true)) {
                continue;
            }
            $sql = (string) file_get_contents($file);
            $pdo->exec('BEGIN IMMEDIATE');
            try {
                // Another request may have applied it while we waited for the lock.
                $stmt = $pdo->prepare('SELECT 1 FROM migrations WHERE version = ?');
                $stmt->execute([$version]);
                if ($stmt->fetchColumn() === false) {
                    $pdo->exec($sql);
                    $pdo->prepare('INSERT INTO migrations (version, name, applied_at) VALUES (?, ?, ?)')->execute([$version, basename($file, '.sql'), time()]);
                    $applied++;
                }
                $pdo->exec('COMMIT');
            } catch (\Throwable $error) {
                if ($pdo->inTransaction()) {
                    $pdo->exec('ROLLBACK');
                }
                throw new RuntimeException('Members migration ' . basename($file) . ' failed: ' . $error->getMessage(), 0, $error);
            }
        }

        return $applied;
    }
}
