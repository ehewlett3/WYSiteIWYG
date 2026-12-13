<?php
declare(strict_types=1);

namespace WYSite\Jobs;

use InvalidArgumentException;
use RuntimeException;
use WYSite\Storage\Filesystem;
use WYSite\Storage\JsonStore;

/**
 * ONE unified, flock-locked, resumable job runner powering ALL long-running operations
 * across both Web (smooth 8s auto-continuing slices — zero proxy timeouts, zero manual batch caps!)
 * and CLI (continuous non-stop loop to completion).
 *
 * Also extensible by plugins via registerHandler().
 */
final class JobRunner
{
    private const MAX_LOG_ENTRIES = 120;
    private const MAX_STORED_JOBS = 30;

    /** @var array<string, callable(array<string, mixed>, float): array<string, mixed>> */
    private array $handlers = [];

    /** @var array<string, callable(array<string, mixed>): string> */
    private array $cancelNotes = [];

    private readonly string $jobsDir;

    public function __construct(
        private readonly Filesystem $fs,
        private readonly JsonStore $store,
        string $storageDir,
    ) {
        $this->jobsDir = rtrim($storageDir, '/') . '/jobs';
    }

    /**
     * Register a step handler for a job type.
     * Handler receives ($jobState, $deadlineTimestamp) and returns updated $jobState.
     * Setting $jobState['status'] = 'completed' or 'failed' ends the job.
     *
     * @param callable(array<string, mixed>, float): array<string, mixed> $handler
     */
    /** @var list<callable(array<string, mixed>|null): mixed> */
    private array $tickObservers = [];

    /**
     * Observe every tick: called with null just before the handler runs, then with the job after it
     * (the observer returns the job, possibly annotated).
     */
    public function addTickObserver(callable $observer): void
    {
        $this->tickObservers[] = $observer;
    }

    public function registerHandler(string $type, callable $handler): void
    {
        $this->handlers[$type] = $handler;
    }

    /**
     * Register a note to write into a job's log when it is cancelled part-way, for job types whose
     * early steps change the site (the note should say how to finish or undo). Return '' for nothing.
     *
     * @param callable(array<string, mixed>): string $note receives the stored job
     */
    public function registerCancelNote(string $type, callable $note): void
    {
        $this->cancelNotes[$type] = $note;
    }

    /**
     * Start a job of $type, first cancelling any queued/running job of the same type.
     * For jobs where only the newest request matters (e.g. rebuild-all after another settings
     * save): two concurrent runs would just race to write the same pages.
     *
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    public function startReplacing(string $type, string $label, array $params = [], string $actor = 'system'): array
    {
        foreach ($this->listRecent(self::MAX_STORED_JOBS) as $existing) {
            if ($existing['type'] === $type && in_array($existing['status'], ['queued', 'running', 'paused'], true)) {
                $this->cancel((string) $existing['id']);
            }
        }
        return $this->create($type, $label, $params, $actor);
    }

    /**
     * Create and persist a new job ready to tick.
     *
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    public function create(string $type, string $label, array $params = [], string $actor = 'system'): array
    {
        if (!isset($this->handlers[$type])) {
            throw new InvalidArgumentException('Unknown job type: ' . $type);
        }
        $id = gmdate('Ymd-His') . '-' . bin2hex(random_bytes(4));
        $job = [
            'id' => $id,
            'type' => $type,
            'label' => $label,
            'actor' => $actor,
            'status' => 'queued', // queued | running | paused | completed | failed | cancelled
            'phase' => 'Starting…',
            'processed' => 0,
            'total' => 0,
            'percent' => 0,
            'params' => $params,
            'state' => [],
            'stats' => [],
            'summary' => '',
            'error' => '',
            'log' => [],
            'created_at' => gmdate('Y-m-d\TH:i:s\Z'),
            'updated_at' => gmdate('Y-m-d\TH:i:s\Z'),
        ];

        $this->store->write($this->jobFile($id), $job);
        $this->pruneOldJobs();
        return $this->publicView($job);
    }

    /**
     * Execute one time-bounded slice (default 8 seconds for web responsiveness; 0 = unlimited for CLI)
     * while holding an exclusive flock so concurrent browser tabs never corrupt state!
     *
     * @return array<string, mixed>
     */
    public function tick(string $id, float $maxSeconds = 8.0): array
    {
        $file = $this->jobFile($id);
        if (!is_file($file)) {
            throw new InvalidArgumentException('Job not found: ' . $id);
        }

        return $this->fs->withLock($file, function () use ($file, $maxSeconds): array {
            $job = $this->store->read($file, []);
            if ($job === [] || empty($job['type'])) {
                throw new InvalidArgumentException('Corrupt job state.');
            }
            if (in_array($job['status'], ['completed', 'failed', 'cancelled'], true)) {
                return $this->publicView($job);
            }
            if ($this->isCancelFlagged($job['id'])) {
                $job = $this->markCancelled($job, 'Cancelled');
                $this->store->write($file, $job);
                return $this->publicView($job);
            }

            $handler = $this->handlers[$job['type']] ?? null;
            if ($handler === null) {
                throw new RuntimeException('No handler registered for job type: ' . $job['type']);
            }

            $job['status'] = 'running';
            $deadline = $maxSeconds > 0 ? (microtime(true) + $maxSeconds) : (microtime(true) + 86400.0);

            foreach ($this->tickObservers as $observer) {
                $observer(null);
            }
            try {
                $job = $handler($job, $deadline);
            } catch (\Throwable $e) {
                $job['status'] = 'failed';
                $job['error'] = $e->getMessage();
                $job['phase'] = 'Failed';
                $job = self::appendLog($job, 'Error: ' . $e->getMessage());
            }
            foreach ($this->tickObservers as $observer) {
                $job = $observer($job);
            }

            // Recompute percentage cleanly
            if ($job['status'] === 'completed') {
                $job['percent'] = 100;
            } elseif ((int) ($job['total'] ?? 0) > 0) {
                $job['percent'] = min(99, (int) round(((int) $job['processed'] / max(1, (int) $job['total'])) * 100));
            }
            $job['updated_at'] = gmdate('Y-m-d\TH:i:s\Z');

            $this->store->write($file, $job);
            return $this->publicView($job);
        });
    }

    /**
     * Run a job continuously to completion (used by CLI and tests).
     *
     * @param (callable(array<string, mixed>): void)|null $onProgress
     * @return array<string, mixed>
     */
    public function runToCompletion(string $id, float $sliceSeconds = 15.0, ?callable $onProgress = null): array
    {
        do {
            $view = $this->tick($id, $sliceSeconds);
            if ($onProgress !== null) {
                $onProgress($view);
            }
        } while (in_array($view['status'], ['queued', 'running'], true));

        return $view;
    }

    public function cancel(string $id): array
    {
        $file = $this->jobFile($id);
        if (!is_file($file)) {
            throw new InvalidArgumentException('Job not found.');
        }
        $this->fs->atomicWrite($this->cancelFile($id), '1', 0600, true);
        return $this->fs->withLock($file, function () use ($file): array {
            $job = $this->store->read($file, []);
            if (in_array($job['status'] ?? '', ['queued', 'running', 'paused'], true)) {
                $job = $this->markCancelled($job, 'Cancelled by user');
                $this->store->write($file, $job);
            }
            return $this->publicView($job);
        });
    }

    /**
     * @param array<string, mixed> $job
     * @return array<string, mixed>
     */
    private function markCancelled(array $job, string $phase): array
    {
        $job['status'] = 'cancelled';
        $job['phase'] = $phase;
        $job['updated_at'] = gmdate('Y-m-d\TH:i:s\Z');
        $type = (string) ($job['type'] ?? '');
        $note = isset($this->cancelNotes[$type]) ? ($this->cancelNotes[$type])($job) : '';
        return $note !== '' ? self::appendLog($job, $note) : $job;
    }

    /** @return array<string, mixed> */
    public function status(string $id): array
    {
        $file = $this->jobFile($id);
        if (!is_file($file)) {
            throw new InvalidArgumentException('Job not found.');
        }
        return $this->publicView($this->store->read($file, []));
    }

    /** @return list<array<string, mixed>> */
    public function listRecent(int $limit = 15): array
    {
        if (!is_dir($this->jobsDir)) {
            return [];
        }
        $files = glob($this->jobsDir . '/*.json') ?: [];
        rsort($files, SORT_STRING);
        $out = [];
        foreach (array_slice($files, 0, $limit) as $f) {
            $job = $this->store->read($f, []);
            if (!empty($job['id'])) {
                $out[] = $this->publicView($job);
            }
        }
        return $out;
    }

    /** @param array<string, mixed> $job */
    public static function appendLog(array $job, string $message): array
    {
        $log = is_array($job['log'] ?? null) ? $job['log'] : [];
        $log[] = gmdate('H:i:s') . ' ' . $message;
        if (count($log) > self::MAX_LOG_ENTRIES) {
            $log = array_slice($log, -self::MAX_LOG_ENTRIES);
        }
        $job['log'] = $log;
        return $job;
    }

    /**
     * Compact public projection (never sends giant internal crawl queues over the wire!).
     *
     * @param array<string, mixed> $job
     * @return array<string, mixed>
     */
    private function publicView(array $job): array
    {
        return [
            'id' => (string) ($job['id'] ?? ''),
            'type' => (string) ($job['type'] ?? ''),
            'label' => (string) ($job['label'] ?? ''),
            'status' => (string) ($job['status'] ?? 'unknown'),
            'phase' => (string) ($job['phase'] ?? ''),
            'processed' => (int) ($job['processed'] ?? 0),
            'total' => (int) ($job['total'] ?? 0),
            'percent' => (int) ($job['percent'] ?? 0),
            'stats' => is_array($job['stats'] ?? null) ? $job['stats'] : [],
            'summary' => (string) ($job['summary'] ?? ''),
            'error' => (string) ($job['error'] ?? ''),
            'log' => array_slice(is_array($job['log'] ?? null) ? $job['log'] : [], -25),
            'created_at' => (string) ($job['created_at'] ?? ''),
            'updated_at' => (string) ($job['updated_at'] ?? ''),
        ];
    }

    private function jobFile(string $id): string
    {
        if (!preg_match('/^[0-9]{8}-[0-9]{6}-[a-f0-9]{8}$/', $id)) {
            throw new InvalidArgumentException('Invalid job id.');
        }
        return $this->jobsDir . '/' . $id . '.json';
    }

    private function cancelFile(string $id): string
    {
        return $this->jobsDir . '/' . $id . '.cancel';
    }

    private function isCancelFlagged(string $id): bool
    {
        return is_file($this->cancelFile($id));
    }

    private function pruneOldJobs(): void
    {
        $files = glob($this->jobsDir . '/*.json') ?: [];
        if (count($files) <= self::MAX_STORED_JOBS) {
            return;
        }
        rsort($files, SORT_STRING);
        foreach (array_slice($files, self::MAX_STORED_JOBS) as $old) {
            @unlink($old);
            @unlink(substr($old, 0, -5) . '.cancel');
            @unlink($old . '.lock');
        }
    }
}
