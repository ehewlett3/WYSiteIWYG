<?php
declare(strict_types=1);

namespace WYSiteIWYG;

use InvalidArgumentException;
use RuntimeException;
use Throwable;

/**
 * THM-3: a small resumable job runner for bulk work (apply a theme, convert an
 * import, rebuild every page, search and replace, security re-scan) so no single
 * web request has to finish it.
 *
 * A job is a list of named steps. A step is either one-shot ('run') or a list of
 * items worked through with a cursor ('items' + 'each'). Every call to run()
 * does about $budget seconds of work and saves its place; the next call (from
 * dashboard.js, the Manager's Resume button or `php edit/cli.php job run <id>`)
 * carries on. Each step must be safe to repeat: a request killed mid-item runs
 * that item again on resume. A step whose items are not naturally repeatable
 * gives a 'fingerprint' (e.g. a hash of the file it rewrites): the runner saves
 * it before the item, and on resume skips the item if the fingerprint changed.
 *
 * State lives in edit/storage/jobs/<id>.json (atomicWrite), a step's item list
 * in <id>.items.json. A lock file (flock) keeps two requests from running one
 * job at once; cancel() works even while a run holds the lock.
 *
 * Adding a job type (core or plugin):
 *
 *   Jobs::extend(static function (Jobs $jobs, array $app): void {
 *       $jobs->define('my-type', [
 *           'label'  => 'Do the thing',
 *           'params' => fn(array $input): array => [...],        // validate the form input
 *           'steps'  => fn(array $params): array => [            // the step list for these params
 *               ['name' => 'backup', 'label' => 'Backup', 'run' => fn(JobContext $job) => ...],
 *               ['name' => 'pages', 'label' => 'Pages', 'items' => fn(JobContext $job): array => [...],
 *                'each' => fn(mixed $item, JobContext $job) => ...],
 *           ],
 *           'wrap'   => fn(callable $work): mixed => $work(),    // optional, around each slice
 *           'redirect' => fn(array $params): string => 'manager', // optional view to return to
 *       ]);
 *   });
 *   $id = Jobs::forApp($app)->start('my-type', $_POST);
 */
final class Jobs
{
    public const DEFAULT_BUDGET = 20.0;
    /** A failed job is finished for now; run() retries the step that failed. */
    public const FINISHED = ['done', 'failed', 'cancelled'];
    public const FINAL = ['done', 'cancelled'];
    private const ID_PATTERN = '/^[0-9]{8}-[0-9]{6}-[a-f0-9]{8}$/';
    /** One-shot and fingerprinted steps save before every unit; others at least this often. */
    private const SAVE_EVERY_SECONDS = 2.0;

    private string $dir;
    /** @var callable(): float */
    private $clock;
    /** @var array<string, array<string, mixed>> */
    private array $types = [];
    /** @var array<string, resource> open lock handles by job id */
    private array $locks = [];

    /** @var array<int, callable(Jobs, array): void> */
    private static array $extensions = [];
    /** @var array<string, Jobs> */
    private static array $instances = [];

    /** @param callable(): float|null $clock seconds, for tests */
    public function __construct(string $dir, ?callable $clock = null)
    {
        $this->dir = rtrim($dir, '/');
        $this->clock = $clock ?? static fn(): float => microtime(true);
    }

    /**
     * The runner for this app, with the core job types and every extension
     * registered (one instance per storage folder and request).
     */
    public static function forApp(array $app): self
    {
        $dir = rtrim((string) ($app['editPath'] ?? $app['edit'] ?? ''), '/') . '/storage/jobs';
        if (isset(self::$instances[$dir])) {
            return self::$instances[$dir];
        }
        $jobs = new self($dir);
        CoreJobs::register($jobs, $app);
        foreach (self::$extensions as $extension) {
            $extension($jobs, $app);
        }

        return self::$instances[$dir] = $jobs;
    }

    /** Register more job types for every runner forApp() builds (plugins). */
    public static function extend(callable $definer): void
    {
        self::$extensions[] = $definer;
        self::$instances = [];
    }

    /** Forget cached runners (tests build several sites in one process). */
    public static function reset(): void
    {
        self::$instances = [];
    }

    /** @param array<string, mixed> $definition see the class comment */
    public function define(string $type, array $definition): void
    {
        if (preg_match('/^[a-z0-9][a-z0-9:-]{0,63}$/', $type) !== 1) {
            throw new InvalidArgumentException('Invalid job type "' . $type . '".');
        }
        if (!isset($definition['steps']) || !is_callable($definition['steps'])) {
            throw new InvalidArgumentException('The job type "' . $type . '" needs a steps callable.');
        }
        $this->types[$type] = $definition + ['label' => $type];
    }

    public function has(string $type): bool
    {
        return isset($this->types[$type]);
    }

    /** @return array<string, mixed> a type's definition (to extend or decorate it) */
    public function definition(string $type): array
    {
        return $this->types[$type] ?? throw new RuntimeException('Unknown job type "' . $type . '".');
    }

    /** @return array<string, string> type => label */
    public function types(): array
    {
        return array_map(static fn(array $definition): string => (string) $definition['label'], $this->types);
    }

    /**
     * Create a job (validating $input through the type's 'params') and return
     * its id. Nothing runs until run() is called.
     */
    public function start(string $type, array $input = [], array $meta = []): string
    {
        $definition = $this->types[$type] ?? throw new RuntimeException('Unknown job type "' . $type . '".');
        foreach ($this->all() as $other) {
            if (!in_array($other['status'], self::FINISHED, true) && $this->isLocked((string) $other['id'])) {
                throw new RuntimeException('Another job (' . $other['label'] . ') is running. Wait for it to finish, or cancel it in Manager → Jobs.');
            }
        }
        $params = isset($definition['params']) ? ($definition['params'])($input) : $input;
        $steps = $this->steps($type, $params);
        $now = time();
        $id = gmdate('Ymd-His', $now) . '-' . bin2hex(random_bytes(4));
        $state = [
            'id' => $id,
            'type' => $type,
            'label' => (string) $definition['label'],
            'params' => $params,
            'meta' => $meta,
            'status' => 'pending',
            'created' => $now,
            'updated' => $now,
            'step' => 0,
            'step_names' => array_column($steps, 'name'),
            'step_labels' => array_column($steps, 'label'),
            'cursor' => 0,
            'total' => 0,
            'items_ready' => false,
            'inflight' => null,
            'data' => [],
            'messages' => [],
            'error' => '',
            'runs' => 0,
        ];
        $this->save($state);
        $this->prune();

        return $id;
    }

    /**
     * Do up to $budget seconds of work on job $id (at least one unit), save, and
     * return its progress. Returns 'busy' => true without doing anything when
     * another request is running the job.
     *
     * @return array<string, mixed> see progress()
     */
    public function run(string $id, ?float $budget = null): array
    {
        $budget ??= self::DEFAULT_BUDGET;
        $state = $this->load($id);
        if (in_array($state['status'], self::FINAL, true)) {
            return $this->progress($state);
        }
        if (!$this->lock($id)) {
            return ['busy' => true] + $this->progress($state);
        }

        $previousAbort = function_exists('ignore_user_abort') ? (int) @ignore_user_abort(true) : null;
        if (function_exists('set_time_limit')) {
            @set_time_limit(is_finite($budget) ? (int) ceil($budget) + 120 : 0);
        }
        try {
            $state = $this->load($id); // re-read under the lock
            if (in_array($state['status'], self::FINAL, true)) {
                return $this->progress($state);
            }
            $state = $this->slice($state, $budget);

            return $this->progress($state);
        } finally {
            $this->unlock($id);
            if ($previousAbort !== null) {
                @ignore_user_abort((bool) $previousAbort);
            }
        }
    }

    /** Run $id until it is finished, in one call (old single-request routes, CLI). */
    public function runToEnd(string $id): array
    {
        do {
            $progress = $this->run($id, INF);
            if (!empty($progress['busy'])) {
                throw new RuntimeException('This job is already running in another request.');
            }
        } while (!in_array($progress['status'], self::FINISHED, true));

        return $progress;
    }

    /**
     * Ask job $id to stop. A job nobody is running stops at once; a running one
     * stops at its next item (the flag file is checked between items).
     */
    public function cancel(string $id): array
    {
        $state = $this->load($id);
        if (in_array($state['status'], self::FINAL, true)) {
            return $this->progress($state);
        }
        if ($this->lock($id)) {
            try {
                $state = $this->load($id);
                $state = $this->markCancelled($state);
            } finally {
                $this->unlock($id);
            }
            return $this->progress($state);
        }
        Filesystem::atomicWrite($this->path($id, 'cancel'), (string) time());

        return ['cancel_requested' => true] + $this->progress($state);
    }

    /** @return array<string, mixed> see progress() */
    public function status(string $id): array
    {
        return $this->progress($this->load($id));
    }

    /** @return array<string, mixed> the raw saved state */
    public function load(string $id): array
    {
        $this->assertId($id);
        $file = $this->path($id, 'json');
        $state = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
        if (!is_array($state) || ($state['id'] ?? '') !== $id) {
            throw new RuntimeException('That job no longer exists.');
        }

        return $state;
    }

    /** @return array<int, array<string, mixed>> progress of every job, newest first */
    public function all(): array
    {
        $jobs = [];
        foreach (glob($this->dir . '/*.json') ?: [] as $file) {
            $id = basename($file, '.json');
            if (preg_match(self::ID_PATTERN, $id) !== 1) {
                continue;
            }
            try {
                $jobs[] = $this->progress($this->load($id));
            } catch (RuntimeException) {
                continue;
            }
        }
        usort($jobs, static fn(array $a, array $b): int => strcmp((string) $b['id'], (string) $a['id']));

        return $jobs;
    }

    /** @return array<int, array<string, mixed>> jobs that are not done, failed jobs included (Resume retries the step) */
    public function unfinished(): array
    {
        return array_values(array_filter($this->all(), static fn(array $job): bool => !in_array($job['status'], ['done', 'cancelled'], true)));
    }

    /** Remove a finished job's files. */
    public function delete(string $id): void
    {
        $state = $this->load($id);
        if (!in_array($state['status'], self::FINISHED, true)) {
            throw new RuntimeException('Cancel the job before removing it.');
        }
        foreach (['json', 'items.json', 'cancel', 'lock'] as $suffix) {
            @unlink($this->path($id, $suffix));
        }
    }

    /** The view a finished job returns to ('dashboard', 'themes', …). */
    public function redirectView(string $id): string
    {
        $state = $this->load($id);
        $redirect = $this->types[$state['type']]['redirect'] ?? null;

        return is_callable($redirect) ? (string) $redirect((array) $state['params']) : 'manager';
    }

    /**
     * The client-facing view of a job.
     *
     * @return array{id:string, type:string, label:string, status:string, step:int, steps:int, step_name:string, step_label:string, done:int, total:int, percent:int, messages:string[], error:string, report:array, created:int, updated:int, busy:bool}
     */
    public function progress(array $state): array
    {
        $steps = count((array) $state['step_names']);
        $step = (int) $state['step'];
        $total = (int) $state['total'];
        $fraction = $total > 0 ? min(1, (int) $state['cursor'] / $total) : 0;
        $status = (string) $state['status'];
        if ($status === 'running' && !$this->isLocked((string) $state['id'])) {
            $status = 'interrupted';
        }
        $percent = $status === 'done' ? 100 : ($steps > 0 ? (int) floor(100 * ($step + $fraction) / $steps) : 0);

        return [
            'id' => (string) $state['id'],
            'type' => (string) $state['type'],
            'label' => (string) $state['label'],
            'status' => $status,
            'step' => $step,
            'steps' => $steps,
            'step_name' => (string) ($state['step_names'][$step] ?? ''),
            'step_label' => (string) ($state['step_labels'][$step] ?? ($status === 'done' ? 'Finished' : '')),
            'done' => (int) $state['cursor'],
            'total' => $total,
            'percent' => max(0, min(100, $percent)),
            'messages' => array_values(array_map('strval', (array) $state['messages'])),
            'error' => (string) $state['error'],
            'report' => (array) ($state['data']['report'] ?? []),
            'created' => (int) $state['created'],
            'updated' => (int) $state['updated'],
            'busy' => false,
        ];
    }

    /** True while some request holds job $id's lock. */
    public function isLocked(string $id): bool
    {
        if (isset($this->locks[$id])) {
            return true;
        }
        $file = $this->path($id, 'lock');
        if (!is_file($file)) {
            return false;
        }
        $handle = @fopen($file, 'c');
        if ($handle === false) {
            return false;
        }
        $free = flock($handle, LOCK_EX | LOCK_NB);
        if ($free) {
            flock($handle, LOCK_UN);
        }
        fclose($handle);

        return !$free;
    }

    // ---- internals ----

    /** @return array<int, array<string, mixed>> */
    private function steps(string $type, array $params): array
    {
        $definition = $this->types[$type] ?? throw new RuntimeException('Unknown job type "' . $type . '".');
        $steps = array_values(($definition['steps'])($params));
        foreach ($steps as $index => $step) {
            if (!isset($step['name']) || (!isset($step['run']) && !(isset($step['items'], $step['each'])))) {
                throw new InvalidArgumentException('Step ' . $index . ' of job type "' . $type . '" needs a name and run, or items and each.');
            }
            $steps[$index] += ['label' => (string) $step['name']];
        }

        return $steps;
    }

    private function slice(array $state, float $budget): array
    {
        $started = ($this->clock)();
        $state['status'] = 'running';
        $state['runs'] = (int) $state['runs'] + 1;
        $state['error'] = '';
        $this->save($state);

        $definition = $this->types[$state['type']] ?? null;
        if ($definition === null) {
            $state['status'] = 'failed';
            $state['error'] = 'This kind of job (' . $state['type'] . ') is not available any more.';
            $this->save($state);
            return $state;
        }
        $steps = $this->steps((string) $state['type'], (array) $state['params']);
        $wrap = $definition['wrap'] ?? static fn(callable $work): mixed => $work();
        $outOfTime = fn(): bool => ($this->clock)() - $started >= $budget;

        try {
            $state = $wrap(function () use ($state, $steps, $outOfTime): array {
                $lastSave = ($this->clock)();
                $didWork = false;
                while ((int) $state['step'] < count($steps)) {
                    $step = $steps[(int) $state['step']];
                    if ($this->cancelRequested((string) $state['id'])) {
                        return $this->markCancelled($state);
                    }
                    if ($didWork && $outOfTime()) {
                        return $state;
                    }
                    $job = new JobContext((string) $state['id'], (array) $state['params'], (array) $state['data'], (array) $state['messages']);

                    if (isset($step['run'])) {
                        $job->resumed = ($state['inflight']['step'] ?? null) === (int) $state['step'];
                        $state['inflight'] = ['step' => (int) $state['step'], 'cursor' => -1, 'fingerprint' => ''];
                        $this->save($state);
                        ($step['run'])($job);
                        $didWork = true;
                        $state = $this->advance($state, $job);
                        $this->save($state);
                        $lastSave = ($this->clock)();
                        continue;
                    }

                    if (!$state['items_ready']) {
                        $items = array_values((array) ($step['items'])($job));
                        Filesystem::atomicWrite($this->path((string) $state['id'], 'items.json'), (string) json_encode($items, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
                        $state['data'] = $job->data;
                        $state['messages'] = $job->messages;
                        $state['items_ready'] = true;
                        $state['cursor'] = 0;
                        $state['total'] = count($items);
                        $state['inflight'] = null;
                        $this->save($state);
                        $didWork = true;
                    } else {
                        $items = json_decode((string) @file_get_contents($this->path((string) $state['id'], 'items.json')), true);
                        if (!is_array($items)) {
                            throw new RuntimeException('The saved work list of this job is missing; start the job again.');
                        }
                    }

                    $fingerprint = $step['fingerprint'] ?? null;
                    while ((int) $state['cursor'] < count($items)) {
                        if ($this->cancelRequested((string) $state['id'])) {
                            return $this->markCancelled($state);
                        }
                        if ($didWork && $outOfTime()) {
                            $state['data'] = $job->data;
                            $state['messages'] = $job->messages;
                            $this->save($state);
                            return $state;
                        }
                        $cursor = (int) $state['cursor'];
                        $item = $items[$cursor];
                        if (is_callable($fingerprint)) {
                            $now = (string) $fingerprint($item, $job);
                            $inflight = $state['inflight'];
                            if (is_array($inflight) && $inflight['step'] === (int) $state['step'] && $inflight['cursor'] === $cursor && $inflight['fingerprint'] !== $now) {
                                // The interrupted request finished this item before it died.
                                $job->data['_resumed_items'] = (int) ($job->data['_resumed_items'] ?? 0) + 1;
                            } else {
                                $state['inflight'] = ['step' => (int) $state['step'], 'cursor' => $cursor, 'fingerprint' => $now];
                                $state['data'] = $job->data;
                                $state['messages'] = $job->messages;
                                $this->save($state);
                                ($step['each'])($item, $job);
                            }
                        } else {
                            ($step['each'])($item, $job);
                        }
                        $didWork = true;
                        $state['cursor'] = $cursor + 1;
                        if (is_callable($fingerprint) || ($this->clock)() - $lastSave >= self::SAVE_EVERY_SECONDS) {
                            $state['inflight'] = null;
                            $state['data'] = $job->data;
                            $state['messages'] = $job->messages;
                            $this->save($state);
                            $lastSave = ($this->clock)();
                        }
                    }
                    @unlink($this->path((string) $state['id'], 'items.json'));
                    $state = $this->advance($state, $job);
                    $this->save($state);
                    $lastSave = ($this->clock)();
                }

                $state['status'] = 'done';
                $state['finished'] = time();
                $this->save($state);

                return $state;
            });
        } catch (Throwable $error) {
            $state = $this->load((string) $state['id']);
            $state['status'] = 'failed';
            $state['error'] = $error->getMessage();
            $state['messages'][] = 'Stopped at "' . ($state['step_labels'][(int) $state['step']] ?? '') . '": ' . $error->getMessage();
            $this->save($state);
        }

        return $state;
    }

    private function advance(array $state, JobContext $job): array
    {
        $state['data'] = $job->data;
        $state['messages'] = $job->messages;
        $state['step'] = (int) $state['step'] + 1;
        $state['cursor'] = 0;
        $state['total'] = 0;
        $state['items_ready'] = false;
        $state['inflight'] = null;

        return $state;
    }

    private function markCancelled(array $state): array
    {
        $state['status'] = 'cancelled';
        $state['messages'][] = 'Cancelled at "' . ($state['step_labels'][(int) $state['step']] ?? '') . '". The backup taken at the start is in Manager → Backups.';
        $this->save($state);
        @unlink($this->path((string) $state['id'], 'cancel'));
        @unlink($this->path((string) $state['id'], 'items.json'));

        return $state;
    }

    private function cancelRequested(string $id): bool
    {
        return is_file($this->path($id, 'cancel'));
    }

    private function save(array $state): void
    {
        $state['updated'] = time();
        Filesystem::atomicWrite($this->path((string) $state['id'], 'json'), (string) json_encode($state, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), 0600);
    }

    private function lock(string $id): bool
    {
        if (isset($this->locks[$id])) {
            return false;
        }
        Filesystem::ensureDirectory($this->dir);
        $handle = @fopen($this->path($id, 'lock'), 'c');
        if ($handle === false) {
            throw new RuntimeException('Unable to lock the job.');
        }
        if (!flock($handle, LOCK_EX | LOCK_NB)) {
            fclose($handle);
            return false;
        }
        $this->locks[$id] = $handle;

        return true;
    }

    private function unlock(string $id): void
    {
        if (!isset($this->locks[$id])) {
            return;
        }
        flock($this->locks[$id], LOCK_UN);
        fclose($this->locks[$id]);
        unset($this->locks[$id]);
    }

    /** Drop finished jobs older than 30 days, keeping the newest 20. */
    private function prune(): void
    {
        $finished = array_values(array_filter($this->all(), static fn(array $job): bool => in_array($job['status'], self::FINISHED, true)));
        foreach (array_slice($finished, 20) as $job) {
            if ((int) $job['updated'] < time() - 30 * 86400) {
                $this->delete((string) $job['id']);
            }
        }
    }

    private function assertId(string $id): void
    {
        if (preg_match(self::ID_PATTERN, $id) !== 1) {
            throw new RuntimeException('That job no longer exists.');
        }
    }

    private function path(string $id, string $suffix): string
    {
        return $this->dir . '/' . $id . '.' . $suffix;
    }
}

/**
 * What a step sees: the job's parameters, a data bag carried between steps and
 * requests (JSON-serializable values only), and the message log shown to the
 * admin. $resumed is true when a one-shot step is re-entered after a request
 * died inside it.
 */
final class JobContext
{
    public bool $resumed = false;

    /**
     * @param array<string, mixed> $params
     * @param array<string, mixed> $data
     * @param string[] $messages
     */
    public function __construct(
        public readonly string $id,
        public readonly array $params,
        public array $data = [],
        public array $messages = []
    ) {
    }

    public function get(string $key, mixed $default = null): mixed
    {
        return $this->data[$key] ?? $default;
    }

    public function set(string $key, mixed $value): void
    {
        $this->data[$key] = $value;
    }

    public function message(string $line): void
    {
        $this->messages[] = $line;
    }

    /** Merge $values into the final report (shown when the job ends). */
    public function report(array $values): void
    {
        $this->data['report'] = array_merge((array) ($this->data['report'] ?? []), $values);
    }
}
