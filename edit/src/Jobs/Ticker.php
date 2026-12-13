<?php
declare(strict_types=1);

namespace WYSite\Jobs;

/**
 * TICK-1: scheduled work (due drafts, plugin schedules) triggered by page views, server cron or the dashboard.
 *
 * Public pages are static, so a site without cron relies on visitors: the public bridge sends a beacon to
 * edit/tick.php (at most once per browser every 15 minutes). tick.php first calls isDue(), which reads one
 * small state file and needs no autoloader, settings or plugin code; only when work is due does it boot the
 * app and call run(), which takes a non-blocking lock so concurrent ticks return at once.
 *
 * At most one run attempt per MIN_GAP seconds, whatever the request volume. The state file records when it
 * last ran and what triggered it (shown under Settings → System); visitors are never told.
 */
final class Ticker
{
    public const MIN_GAP = 60;
    /** Look again at least this often even if nothing is scheduled (a draft can be given a date at any time). */
    public const MAX_SLEEP = 900;
    public const STATE_FILE = 'tick.local.json';
    public const LOCK_FILE = 'tick.lock';
    public const TRIGGERS = ['page view', 'cron', 'dashboard'];

    /**
     * @param \Closure(): array{drafts: list<string>, tasks: list<string>, next_due: ?int} $work
     * @param \Closure(string, array<string, mixed>): void $writeState atomic JSON write
     */
    public function __construct(
        private readonly string $storageDir,
        private readonly \Closure $work,
        private readonly \Closure $writeState,
    ) {}

    /** The fast path. Reads one file; true only if work is due and the rate limit allows an attempt. */
    public static function isDue(string $storageDir, ?int $now = null): bool
    {
        $now ??= time();
        $raw = @file_get_contents(rtrim($storageDir, '/') . '/' . self::STATE_FILE);
        $state = is_string($raw) ? json_decode($raw, true) : null;
        if (!is_array($state)) {
            return true;
        }
        if ($now - (int) ($state['last_attempt'] ?? 0) < self::MIN_GAP) {
            return false;
        }
        return $now >= (int) ($state['next_due'] ?? 0);
    }

    /** @return array<string, mixed> */
    public function state(): array
    {
        $raw = @file_get_contents($this->statePath());
        $state = is_string($raw) ? json_decode($raw, true) : null;
        return is_array($state) ? $state : [];
    }

    /**
     * Run due work. Returns null when another run holds the lock, or (unless $force) when nothing is due or the
     * last attempt was under MIN_GAP seconds ago. Cron and the dashboard pass $force; page views don't.
     *
     * @return array{drafts: list<string>, tasks: list<string>, next_due: ?int}|null
     */
    public function run(string $trigger, bool $force = false): ?array
    {
        $trigger = in_array($trigger, self::TRIGGERS, true) ? $trigger : 'page view';
        $fh = @fopen(rtrim($this->storageDir, '/') . '/' . self::LOCK_FILE, 'c');
        if ($fh === false) {
            return null;
        }
        try {
            if (!flock($fh, LOCK_EX | LOCK_NB)) {
                return null;
            }
            $now = time();
            if (!$force && !self::isDue($this->storageDir, $now)) {
                return null;
            }
            $state = $this->state();
            $state['last_attempt'] = $now;
            ($this->writeState)($this->statePath(), $state);

            try {
                $result = ($this->work)();
                $state['last_error'] = '';
            } catch (\Throwable $e) {
                error_log('[WYSite] Scheduled work failed: ' . $e->getMessage());
                $result = ['drafts' => [], 'tasks' => [], 'next_due' => null];
                $state['last_error'] = get_class($e);
            }
            $nextDue = $result['next_due'] ?? null;
            $state['next_due'] = max($now + self::MIN_GAP, min($nextDue ?? PHP_INT_MAX, $now + self::MAX_SLEEP));
            $state['last_run'] = gmdate('c', $now);
            $state['last_trigger'] = $trigger;
            $state['last_drafts'] = count($result['drafts']);
            $state['last_tasks'] = count($result['tasks']);
            $state['runs'][$trigger] = gmdate('c', $now);
            ($this->writeState)($this->statePath(), $state);
            return $result;
        } finally {
            flock($fh, LOCK_UN);
            fclose($fh);
        }
    }

    private function statePath(): string
    {
        return rtrim($this->storageDir, '/') . '/' . self::STATE_FILE;
    }
}
