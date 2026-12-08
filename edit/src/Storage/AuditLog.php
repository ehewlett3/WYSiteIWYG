<?php
declare(strict_types=1);

namespace WYSite\Storage;

/**
 * Append-only 0600 JSONL audit log.
 */
final class AuditLog
{
    private const MAX_BYTES = 5 * 1024 * 1024;
    private readonly string $logPath;

    public function __construct(
        private readonly Filesystem $fs,
        string $storageDir,
    ) {
        $this->logPath = rtrim($storageDir, '/') . '/audit.local.jsonl';
    }

    /** @param array<string, mixed> $details */
    public function record(string $actor, string $action, string $target = '', array $details = [], string $ip = ''): void
    {
        if (is_file($this->logPath) && (@filesize($this->logPath) ?: 0) > self::MAX_BYTES) {
            $rotated = $this->logPath . '.1';
            @rename($this->logPath, $rotated);
            @chmod($rotated, 0600);
        }

        $entry = [
            'at' => gmdate('Y-m-d\TH:i:s\Z'),
            'actor' => $actor,
            'action' => $action,
            'target' => $target,
            'ip' => $ip,
            'details' => $details,
        ];
        $line = json_encode($entry, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if (is_string($line)) {
            $this->fs->appendPrivateLine($this->logPath, $line);
        }
    }

    /** @return list<array<string, mixed>> */
    public function recent(int $limit = 100): array
    {
        if (!is_file($this->logPath)) {
            return [];
        }
        $lines = @file($this->logPath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        if (!is_array($lines)) {
            return [];
        }
        $slice = array_slice($lines, -max(1, $limit));
        $out = [];
        foreach (array_reverse($slice) as $line) {
            $decoded = json_decode($line, true);
            if (is_array($decoded)) {
                $out[] = $decoded;
            }
        }
        return $out;
    }
}
