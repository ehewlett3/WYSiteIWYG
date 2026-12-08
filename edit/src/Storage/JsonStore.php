<?php
declare(strict_types=1);

namespace WYSite\Storage;

use RuntimeException;

/**
 * Locked, atomic, 0600 JSON persistence for all flat-file state (zero databases).
 */
final class JsonStore
{
    public function __construct(
        private readonly Filesystem $fs,
    ) {}

    /** @return array<string, mixed> */
    public function read(string $absPath, array $default = []): array
    {
        if (!is_file($absPath)) {
            return $default;
        }
        $raw = @file_get_contents($absPath);
        if (!is_string($raw) || trim($raw) === '') {
            return $default;
        }
        $decoded = json_decode($raw, true);
        return is_array($decoded) ? $decoded : $default;
    }

    /** @param array<string, mixed> $data */
    public function write(string $absPath, array $data): void
    {
        $json = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if (!is_string($json)) {
            throw new RuntimeException('Failed to encode JSON state.');
        }
        $this->fs->atomicWrite($absPath, $json . "\n", 0600, true);
    }

    /**
     * Atomic locked read-modify-write.
     *
     * @param callable(array<string, mixed>): array<string, mixed> $mutator
     * @return array<string, mixed>
     */
    public function update(string $absPath, callable $mutator, array $default = []): array
    {
        return $this->fs->withLock($absPath, function () use ($absPath, $mutator, $default): array {
            $current = $this->read($absPath, $default);
            $next = $mutator($current);
            $this->write($absPath, $next);
            return $next;
        });
    }
}
