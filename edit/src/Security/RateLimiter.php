<?php
declare(strict_types=1);

namespace WYSite\Security;

use WYSite\Storage\JsonStore;

/**
 * Dual-bucket rate limiter (per-key+IP and per-IP) stored in locked 0600 JSON.
 */
final class RateLimiter
{
    private const MAX_BUCKETS = 2000;
    private const LONGEST_WINDOW = 3600;

    public function __construct(
        private readonly JsonStore $store,
        private readonly string $filePath,
    ) {}

    public function isLimited(string $bucket, int $maxAttempts, int $windowSeconds, ?int $now = null): bool
    {
        $now ??= time();
        $data = $this->store->read($this->filePath, []);
        $events = $this->pruneWindow($data[$bucket] ?? [], $now, $windowSeconds);
        return count($events) >= $maxAttempts;
    }

    /** Counts an attempt before it is made, in one locked step, so parallel requests can't slip past the limit. False: over the limit. */
    public function attempt(string $bucket, int $maxAttempts, int $windowSeconds): bool
    {
        $allowed = false;
        $this->store->update($this->filePath, function (array $data) use ($bucket, $maxAttempts, $windowSeconds, &$allowed): array {
            $now = time();
            $events = $this->pruneWindow($data[$bucket] ?? [], $now, $windowSeconds);
            $allowed = count($events) < $maxAttempts;
            if ($allowed) {
                $events[] = $now;
            }
            unset($data[$bucket]);
            $data[$bucket] = $events;
            return $data;
        });
        return $allowed;
    }

    public function recordFailure(string $bucket, int $windowSeconds, ?int $now = null): void
    {
        $now ??= time();
        $this->store->update($this->filePath, function (array $data) use ($bucket, $windowSeconds, $now): array {
            $events = $this->pruneWindow($data[$bucket] ?? [], $now, $windowSeconds);
            $events[] = $now;
            unset($data[$bucket]);
            $data[$bucket] = $events;   // moved to the end: the cap below drops the longest-idle buckets

            // Prune expired buckets and cap total entries to prevent unbounded disk growth
            if (count($data) > self::MAX_BUCKETS) {
                $cleaned = [];
                foreach ($data as $k => $tsList) {
                    $valid = $this->pruneWindow(is_array($tsList) ? $tsList : [], $now, max($windowSeconds, self::LONGEST_WINDOW));
                    if ($valid !== []) {
                        $cleaned[$k] = $valid;
                    }
                }
                if (count($cleaned) > self::MAX_BUCKETS) {
                    $cleaned = array_slice($cleaned, -self::MAX_BUCKETS, null, true);
                }
                $data = $cleaned;
            }
            return $data;
        });
    }

    public function clear(string $bucket): void
    {
        if (!is_file($this->filePath)) {
            return;
        }
        $this->store->update($this->filePath, static function (array $data) use ($bucket): array {
            unset($data[$bucket]);
            return $data;
        });
    }

    public function retryAfterSeconds(string $bucket, int $maxAttempts, int $windowSeconds, ?int $now = null): int
    {
        $now ??= time();
        $data = $this->store->read($this->filePath, []);
        $events = $this->pruneWindow($data[$bucket] ?? [], $now, $windowSeconds);
        if (count($events) < $maxAttempts) {
            return 0;
        }
        $oldest = min($events);
        return max(1, ($oldest + $windowSeconds) - $now);
    }

    /**
     * @param mixed $list
     * @return list<int>
     */
    private function pruneWindow(mixed $list, int $now, int $windowSeconds): array
    {
        if (!is_array($list)) {
            return [];
        }
        $cutoff = $now - $windowSeconds;
        $out = [];
        foreach ($list as $ts) {
            if (is_int($ts) && $ts >= $cutoff) {
                $out[] = $ts;
            }
        }
        return $out;
    }
}
