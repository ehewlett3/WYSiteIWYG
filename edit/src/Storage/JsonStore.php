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

    /**
     * @param bool $strict for state that must never silently reset (accounts): an existing file that is
     *                     unreadable, empty or not a JSON object throws instead of returning the default.
     * @return array<string, mixed>
     */
    public function read(string $absPath, array $default = [], bool $strict = false): array
    {
        if (!file_exists($absPath)) {
            return $default;
        }
        $raw = is_file($absPath) ? @file_get_contents($absPath) : false;
        if (!is_string($raw) || trim($raw) === '') {
            if ($strict) {
                throw new StateUnreadableException('Cannot read ' . basename($absPath) . '.');
            }
            return $default;
        }
        $decoded = json_decode($raw, true);
        if (!is_array($decoded) && $strict) {
            throw new StateUnreadableException(basename($absPath) . ' is not valid JSON.');
        }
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
    public function update(string $absPath, callable $mutator, array $default = [], bool $strict = false): array
    {
        return $this->fs->withLock($absPath, function () use ($absPath, $mutator, $default, $strict): array {
            $current = $this->read($absPath, $default, $strict);
            $next = $mutator($current);
            $this->write($absPath, $next);
            return $next;
        });
    }
}
