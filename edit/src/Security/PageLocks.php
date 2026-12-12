<?php
declare(strict_types=1);

namespace WYSite\Security;

use InvalidArgumentException;
use WYSite\Jobs\JobRunner;
use WYSite\Storage\JsonStore;

/**
 * Page locks: an editing safeguard (not visitor access control).
 *
 * Rules live in edit/storage/locks.local.json as {"rules": [{path, level, note, by, at}]}.
 * - path ""            the whole site
 * - path "2019/"       a folder (always ends with "/")
 * - path "about.html"  one page
 * Levels: "none" (an explicit exception), "layout" (no adopt-into-theme, no import overwrite),
 * "full" (no change of any kind). The nearest rule wins: the page's own rule, then the deepest folder
 * rule, then the site rule. Member-area keys ("@area/…") are not covered by the site rule; their area
 * supplies its own default.
 */
final class PageLocks
{
    public const LEVELS = ['none', 'layout', 'full'];

    /** Every operation WYSite checks. */
    public const OPS = [
        'edit',             // block, selection, title and metadata saves; new pages; publish
        'adopt-theme',
        'adopt-in-place',
        'import-overwrite',
        'move',
        'delete',
        'bulk',             // search/replace, site-report fixes, security-rescan apply, media reference rewrites
        'plugin',           // embed re-renders
        'shared-sync',      // menu and shared-block propagation
        'rebuild',          // re-rendering adopted or generated pages from templates
    ];

    /** Operations a layout lock blocks; a full lock blocks every operation. */
    private const LAYOUT_BLOCKS = ['adopt-theme', 'import-overwrite'];

    private const MAX_REPORTED = 20;

    private readonly string $file;

    /** @var list<array<string, string>>|null */
    private ?array $cache = null;
    private int|false $cacheMtime = false;

    /** @var array<string, int> areas' default levels: '@id/' => level */
    private array $areaDefaults = [];

    /** @var list<array{key: string, op: string, level: string}> pages skipped since the last take */
    private array $skipped = [];

    public function __construct(
        private readonly JsonStore $store,
        string $storageDir,
    ) {
        $this->file = rtrim($storageDir, '/') . '/locks.local.json';
    }

    public function file(): string
    {
        return $this->file;
    }

    /**
     * Register a member area's default lock (PA-1). It applies to every key under "@id/" that has no
     * nearer rule of its own.
     */
    public function setAreaDefault(string $areaId, string $level): void
    {
        if (!in_array($level, self::LEVELS, true)) {
            throw new InvalidArgumentException('Unknown lock level: ' . $level);
        }
        $this->areaDefaults['@' . $areaId . '/'] = array_search($level, self::LEVELS, true);
    }

    /**
     * Normalize a rule path: "" (site), "folder/" or "page.html". Folders are anything not ending in
     * .html/.htm. Rejects traversal, absolute paths and control characters.
     */
    public static function normalizePath(string $path): string
    {
        $path = trim(str_replace('\\', '/', $path));
        if (preg_match('/[\x00-\x1F\x7F]/', $path)) {
            throw new InvalidArgumentException('A lock path cannot contain control characters.');
        }
        $path = ltrim($path, '/');
        if ($path === '' || $path === '.' || $path === './') {
            return '';
        }
        if (preg_match('#^[a-z][a-z0-9+.-]*:#i', $path)) {
            throw new InvalidArgumentException('A lock path is a site path, not a URL.');
        }
        $isFolder = str_ends_with($path, '/') || !preg_match('/\.html?$/i', $path);
        $parts = [];
        foreach (explode('/', $path) as $seg) {
            if ($seg === '' || $seg === '.') {
                continue;
            }
            if ($seg === '..') {
                throw new InvalidArgumentException('A lock path cannot contain "..".');
            }
            $parts[] = $seg;
        }
        if ($parts === []) {
            return '';
        }
        $norm = implode('/', $parts);
        return $isFolder ? $norm . '/' : $norm;
    }

    /** A human description of a rule path. */
    public static function describePath(string $path): string
    {
        if ($path === '') {
            return 'the whole site';
        }
        return str_ends_with($path, '/') ? 'the folder ' . $path : 'the page ' . $path;
    }

    /** @return list<array{path: string, level: string, note: string, by: string, at: string}> sorted by path */
    public function rules(): array
    {
        clearstatcache(true, $this->file);
        $mtime = @filemtime($this->file);
        if ($this->cache !== null && $mtime === $this->cacheMtime) {
            return $this->cache;
        }
        $data = $this->store->read($this->file, ['rules' => []]);
        $rules = [];
        foreach ((array) ($data['rules'] ?? []) as $r) {
            if (!is_array($r) || !in_array((string) ($r['level'] ?? ''), self::LEVELS, true)) {
                continue;
            }
            try {
                $path = self::normalizePath((string) ($r['path'] ?? ''));
            } catch (InvalidArgumentException) {
                continue;
            }
            $rules[$path] = [
                'path' => $path,
                'level' => (string) $r['level'],
                'note' => (string) ($r['note'] ?? ''),
                'by' => (string) ($r['by'] ?? ''),
                'at' => (string) ($r['at'] ?? ''),
            ];
        }
        ksort($rules, SORT_STRING);
        $this->cache = array_values($rules);
        $this->cacheMtime = $mtime;
        return $this->cache;
    }

    /**
     * Add or replace the rule for a path.
     *
     * @return array{path: string, level: string, note: string, by: string, at: string}
     */
    public function set(string $path, string $level, string $note = '', string $by = ''): array
    {
        if (!in_array($level, self::LEVELS, true)) {
            throw new InvalidArgumentException('Lock level must be one of: ' . implode(', ', self::LEVELS) . '.');
        }
        $path = self::normalizePath($path);
        $note = trim(preg_replace('/[\x00-\x1F\x7F]+/', ' ', $note) ?? '');
        if (mb_strlen($note) > 300) {
            $note = mb_substr($note, 0, 300);
        }
        $rule = ['path' => $path, 'level' => $level, 'note' => $note, 'by' => $by, 'at' => gmdate('c')];
        $this->store->update($this->file, static function (array $data) use ($rule): array {
            $rules = array_values(array_filter(
                (array) ($data['rules'] ?? []),
                static fn($r): bool => is_array($r) && (string) ($r['path'] ?? '') !== $rule['path']
            ));
            $rules[] = $rule;
            return ['rules' => $rules];
        }, ['rules' => []]);
        $this->cache = null;
        return $rule;
    }

    /** Remove the rule for exactly this path. Returns the removed rule, or null if there was none. */
    public function remove(string $path): ?array
    {
        $path = self::normalizePath($path);
        $removed = null;
        $this->store->update($this->file, static function (array $data) use ($path, &$removed): array {
            $keep = [];
            foreach ((array) ($data['rules'] ?? []) as $r) {
                if (is_array($r) && (string) ($r['path'] ?? '') === $path) {
                    $removed = $r;
                    continue;
                }
                $keep[] = $r;
            }
            return ['rules' => $keep];
        }, ['rules' => []]);
        $this->cache = null;
        return $removed;
    }

    /** The rule for exactly this path, if any. */
    public function ruleAt(string $path): ?array
    {
        $path = self::normalizePath($path);
        foreach ($this->rules() as $r) {
            if ($r['path'] === $path) {
                return $r;
            }
        }
        return null;
    }

    /**
     * The rule that governs a page key (nearest wins), or null when nothing applies.
     * Draft keys are not locked: drafts are private until published, and publishing is checked
     * against the public path.
     *
     * @return array{path: string, level: string, note: string, by: string, at: string, area_default?: bool}|null
     */
    public function ruleFor(string $pageKey): ?array
    {
        $key = self::pageKeyOf($pageKey);
        if ($key === null) {
            return null;
        }
        $best = null;
        $bestLen = -1;
        foreach ($this->rules() as $r) {
            $p = $r['path'];
            if ($p === $key) {
                return $r;
            }
            if ($p === '') {
                if (!str_starts_with($key, '@') && $bestLen < 0) {
                    $best = $r;
                    $bestLen = 0;
                }
                continue;
            }
            if (str_ends_with($p, '/') && str_starts_with($key, $p) && strlen($p) > $bestLen) {
                $best = $r;
                $bestLen = strlen($p);
            }
        }
        foreach ($this->areaDefaults as $prefix => $levelIdx) {
            if (str_starts_with($key, $prefix) && strlen($prefix) > $bestLen) {
                $best = ['path' => $prefix, 'level' => self::LEVELS[$levelIdx], 'note' => 'Member area default', 'by' => '', 'at' => '', 'area_default' => true];
                $bestLen = strlen($prefix);
            }
        }
        return $best;
    }

    public function levelFor(string $pageKey): string
    {
        return (string) ($this->ruleFor($pageKey)['level'] ?? 'none');
    }

    public static function levelBlocks(string $level, string $op): bool
    {
        if (!in_array($op, self::OPS, true)) {
            throw new InvalidArgumentException('Unknown lock operation: ' . $op);
        }
        return match ($level) {
            'full' => true,
            'layout' => in_array($op, self::LAYOUT_BLOCKS, true),
            default => false,
        };
    }

    public function allows(string $pageKey, string $op): bool
    {
        return !self::levelBlocks($this->levelFor($pageKey), $op);
    }

    /** Throw LockedException when the page's lock blocks the operation. */
    public function check(string $pageKey, string $op): void
    {
        $rule = $this->ruleFor($pageKey);
        if ($rule !== null && self::levelBlocks($rule['level'], $op)) {
            throw new LockedException((string) self::pageKeyOf($pageKey), $op, $rule);
        }
    }

    /**
     * For bulk work: true when the operation may go ahead; otherwise records the page as skipped (see
     * takeSkipped()) and returns false.
     */
    public function permitOrSkip(string $pageKey, string $op): bool
    {
        $level = $this->levelFor($pageKey);
        if (!self::levelBlocks($level, $op)) {
            return true;
        }
        $this->skipped[] = ['key' => (string) self::pageKeyOf($pageKey), 'op' => $op, 'level' => $level];
        return false;
    }

    public function noteSkipped(string $pageKey, string $op): void
    {
        $this->skipped[] = ['key' => (string) self::pageKeyOf($pageKey), 'op' => $op, 'level' => $this->levelFor($pageKey)];
    }

    /**
     * Pages skipped because of locks since the last call, de-duplicated.
     *
     * @return array{count: int, paths: list<string>}
     */
    public function takeSkipped(): array
    {
        $keys = array_values(array_unique(array_column($this->skipped, 'key')));
        $this->skipped = [];
        return ['count' => count($keys), 'paths' => array_slice($keys, 0, self::MAX_REPORTED)];
    }

    /**
     * Merge pages skipped during a job tick into the job: a running total and the first paths in its
     * state, a log line per tick, and a note in the summary when the job ends.
     *
     * @param array<string, mixed> $job
     * @return array<string, mixed>
     */
    public function annotateJob(array $job): array
    {
        $taken = $this->takeSkipped();
        $prev = is_array($job['locks_skipped'] ?? null) ? $job['locks_skipped'] : ['count' => 0, 'paths' => []];
        if ($taken['count'] > 0) {
            $paths = array_values(array_unique(array_merge((array) $prev['paths'], $taken['paths'])));
            $prev = ['count' => (int) $prev['count'] + $taken['count'], 'paths' => array_slice($paths, 0, self::MAX_REPORTED)];
            $job['locks_skipped'] = $prev;
            $job = JobRunner::appendLog($job, 'Skipped ' . $taken['count'] . ' locked page(s): ' . implode(', ', $taken['paths']) . ($taken['count'] > count($taken['paths']) ? ', …' : ''));
        }
        if ((int) $prev['count'] > 0 && in_array((string) ($job['status'] ?? ''), ['completed', 'failed'], true) && empty($job['locks_noted'])) {
            $job['summary'] = trim((string) ($job['summary'] ?? '') . ' Skipped ' . (int) $prev['count'] . ' locked page(s).');
            $job['locks_noted'] = true;
        }
        return $job;
    }

    /**
     * How many of the given page keys a rule path covers, and which of them it actually governs
     * (no nearer rule overrides it).
     *
     * @param list<string> $pageKeys
     * @return array{covered: int, governed: int}
     */
    public function coverage(string $rulePath, array $pageKeys): array
    {
        $rulePath = self::normalizePath($rulePath);
        $covered = 0;
        $governed = 0;
        foreach ($pageKeys as $k) {
            $key = self::pageKeyOf($k);
            if ($key === null) {
                continue;
            }
            $inside = $rulePath === ''
                ? !str_starts_with($key, '@')
                : ($key === $rulePath || (str_ends_with($rulePath, '/') && str_starts_with($key, $rulePath)));
            if (!$inside) {
                continue;
            }
            $covered++;
            if (($this->ruleFor($key)['path'] ?? null) === $rulePath) {
                $governed++;
            }
        }
        return ['covered' => $covered, 'governed' => $governed];
    }

    /** Normalized public page key, or null for drafts and keys that can't be locked. */
    private static function pageKeyOf(string $pageKey): ?string
    {
        $k = ltrim(str_replace('\\', '/', trim($pageKey)), '/');
        if ($k === '' || str_starts_with($k, 'draft:')) {
            return null;
        }
        return $k;
    }
}
