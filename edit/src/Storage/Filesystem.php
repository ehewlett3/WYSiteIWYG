<?php
declare(strict_types=1);

namespace WYSite\Storage;

use RuntimeException;

/**
 * Atomic, umask/shared-group-aware filesystem utilities.
 * Never uses global mutable state; hooks (revisions, visibility, embeds) live on the instance.
 */
final class Filesystem
{
    private int $generation = 0;
    private int $revisionsPausedDepth = 0;
    private ?int $configuredFileMode = null;
    private ?int $configuredDirMode = null;

    /** @var list<callable(string, string): string> */
    private array $pageWriteFilters = [];

    /** @var list<callable(string, string): void> */
    private array $beforePageChangeHooks = [];

    /** @var list<callable(string): void> */
    private array $afterPageChangeHooks = [];

    /** @var list<callable(string): void> guards that throw to refuse a page write or delete */
    private array $pageWriteGuards = [];

    /** @var (callable(string): ?string)|null who is writing a page, for edit attribution (null: don't record) */
    private $attribution = null;

    public function __construct(
        private readonly string $rootPath,
        private readonly string $editPath,
    ) {
        $fileModeEnv = getenv('WYSITE_FILE_MODE');
        if (is_string($fileModeEnv) && preg_match('/^0?[0-7]{3,4}$/', trim($fileModeEnv))) {
            $this->configuredFileMode = octdec(trim($fileModeEnv)) & 0777;
        }
        $dirModeEnv = getenv('WYSITE_DIR_MODE');
        if (is_string($dirModeEnv) && preg_match('/^0?[0-7]{3,4}$/', trim($dirModeEnv))) {
            $this->configuredDirMode = octdec(trim($dirModeEnv)) & 02777;
        }
    }

    public function rootPath(): string
    {
        return $this->rootPath;
    }

    public function editPath(): string
    {
        return $this->editPath;
    }

    public function generation(): int
    {
        return $this->generation;
    }

    public function bumpGeneration(): void
    {
        $this->generation++;
    }

    public function addPageWriteFilter(callable $filter): void
    {
        $this->pageWriteFilters[] = $filter;
    }

    public function addBeforePageChangeHook(callable $hook): void
    {
        $this->beforePageChangeHooks[] = $hook;
    }

    public function addAfterPageChangeHook(callable $hook): void
    {
        $this->afterPageChangeHooks[] = $hook;
    }

    /** @var (callable(string, string): void)|null throws when a lock blocks the operation */
    private $lockCheck = null;

    /** @var (callable(string, string): bool)|null false (and the page noted as skipped) when a lock blocks it */
    private $lockPermit = null;

    /**
     * Page locks (see Security\PageLocks), keyed by absolute path. Files that are not site pages
     * (drafts, templates, storage) are never locked.
     */
    public function setPageLockPolicy(callable $check, callable $permit): void
    {
        $this->lockCheck = $check;
        $this->lockPermit = $permit;
    }

    /** Throw a LockedException when the page's lock blocks this operation. */
    public function assertPagePermits(string $absPath, string $op): void
    {
        if ($this->lockCheck !== null) {
            ($this->lockCheck)($absPath, $op);
        }
    }

    /** For bulk work: false (and the page recorded as skipped) when the page's lock blocks this operation. */
    public function permitsPage(string $absPath, string $op): bool
    {
        return $this->lockPermit === null || ($this->lockPermit)($absPath, $op);
    }

    /**
     * May an import write this file? An existing file needs the "import-overwrite" operation (blocked by
     * layout and full locks); a new file needs "edit" (blocked by a full lock on its folder). A refusal
     * is recorded as a skipped page.
     */
    public function permitsImportWrite(string $absPath): bool
    {
        return $this->permitsPage($absPath, is_file($absPath) ? 'import-overwrite' : 'edit');
    }

    /** A guard is called with the target's absolute path before any page write or delete; it throws to refuse. */
    public function addPageWriteGuard(callable $guard): void
    {
        $this->pageWriteGuards[] = $guard;
    }

    /**
     * Edit attribution: $who returns the name to record for a write to this page (null records nothing). Every
     * page write, filtered or not (shared-block syncs, new pages), stamps the blocks it changes.
     *
     * @param callable(string): ?string $who
     */
    public function setAttribution(callable $who): void
    {
        $this->attribution = $who;
    }

    private function guardPage(string $absPath): void
    {
        foreach ($this->pageWriteGuards as $guard) {
            $guard($absPath);
        }
    }

    public function revisionsPaused(): bool
    {
        return $this->revisionsPausedDepth > 0;
    }

    /**
     * Suppress per-page revision snapshots during bulk operations that already took a full backup.
     *
     * @template T
     * @param callable(): T $fn
     * @return T
     */
    public function withoutRevisions(callable $fn): mixed
    {
        $this->revisionsPausedDepth++;
        try {
            return $fn();
        } finally {
            $this->revisionsPausedDepth = max(0, $this->revisionsPausedDepth - 1);
        }
    }

    /**
     * Default file mode for public site files: honors WYSITE_FILE_MODE or process umask (shared-group friendly).
     */
    public function publicFileMode(): int
    {
        if ($this->configuredFileMode !== null) {
            return $this->configuredFileMode;
        }
        $u = umask();
        $mode = 0666 & ~$u;
        return ($mode & 0600) === 0600 ? $mode : 0644;
    }

    public function publicDirMode(): int
    {
        if ($this->configuredDirMode !== null) {
            return $this->configuredDirMode;
        }
        $u = umask();
        $mode = 0777 & ~$u;
        return ($mode & 0700) === 0700 ? $mode : 0755;
    }

    public function ensureDirectory(string $dir, bool $private = false): void
    {
        if (is_dir($dir)) {
            return;
        }
        $mode = $private ? 0700 : $this->publicDirMode();
        if (!@mkdir($dir, $mode, true) && !is_dir($dir)) {
            $this->fail('Unable to create directory', $dir);
        }
        if ($private) {
            @chmod($dir, 0700);
        }
    }

    /**
     * Atomic write using sibling temp file + chmod-before-rename + OPcache invalidation.
     * Private storage files always get 0600 with zero TOCTOU exposure window.
     */
    public function atomicWrite(string $absPath, string $contents, ?int $mode = null, bool $private = false): void
    {
        $dir = dirname($absPath);
        $this->ensureDirectory($dir, $private);

        $existingPerms = is_file($absPath) ? (@fileperms($absPath) ?: null) : null;
        if ($private || $this->isStorageSecretPath($absPath)) {
            $targetMode = 0600;
        } elseif ($mode !== null) {
            $targetMode = $mode;
        } elseif ($existingPerms !== null) {
            $targetMode = $existingPerms & 0666;
            if (($targetMode & 0600) !== 0600) {
                $targetMode |= 0600;
            }
        } else {
            $targetMode = $this->publicFileMode();
        }

        $tmp = $dir . '/.wysite-tmp-' . bin2hex(random_bytes(8));
        $oldUmask = umask($private || $targetMode === 0600 ? 0077 : 0000);
        try {
            $handle = @fopen($tmp, 'xb');
            if ($handle === false) {
                $this->fail('Unable to create temporary file', $absPath);
            }
            @chmod($tmp, $targetMode);
            $written = 0;
            $length = strlen($contents);
            while ($written < $length) {
                $chunk = @fwrite($handle, substr($contents, $written));
                if ($chunk === false || $chunk === 0) {
                    @fclose($handle);
                    @unlink($tmp);
                    $this->fail('Unable to write file contents', $absPath);
                }
                $written += $chunk;
            }
            @fflush($handle);
            @fclose($handle);
            @chmod($tmp, $targetMode);
            $this->keepOwner($tmp, is_file($absPath) ? $absPath : $dir);

            if (!@rename($tmp, $absPath)) {
                @unlink($tmp);
                $this->fail('Unable to replace file atomically', $absPath);
            }
        } finally {
            umask($oldUmask);
        }

        if (str_ends_with(strtolower($absPath), '.php') && function_exists('opcache_invalidate')) {
            @opcache_invalidate($absPath, true);
        }

        $this->generation++;
    }

    /** Run as root (the CLI), a new file gets the owner of the one it replaces, so the web server can still read it. */
    private function keepOwner(string $path, string $like): void
    {
        if (!function_exists('posix_geteuid') || posix_geteuid() !== 0) {
            return;
        }
        clearstatcache(true, $like);
        $owner = @fileowner($like);
        $group = @filegroup($like);
        if ($owner !== false && $group !== false) {
            // lchown: never follow a link someone may have put there.
            @lchgrp($path, $group);
            @lchown($path, $owner);
        }
    }

    /**
     * Write a site HTML page, applying registered page filters (embeds, visibility robots, CSP)
     * and triggering pre/post change hooks (revisions, page index invalidation).
     */
    public function writeSitePage(string $absPath, string $html, bool $runFilters = true): string
    {
        $this->guardPage($absPath);
        $filtered = $html;
        if ($runFilters) {
            foreach ($this->pageWriteFilters as $filter) {
                $filtered = $filter($absPath, $filtered);
            }
        }
        if ($this->attribution !== null && ($who = ($this->attribution)($absPath)) !== null && $who !== '') {
            $before = is_file($absPath) ? @file_get_contents($absPath) : '';
            $filtered = \WYSite\Html\EditAttribution::stamp(is_string($before) ? $before : '', $filtered, $who);
        }

        if (!$this->revisionsPaused() && is_file($absPath)) {
            $previous = @file_get_contents($absPath);
            if (is_string($previous) && $previous !== $filtered) {
                foreach ($this->beforePageChangeHooks as $hook) {
                    $hook($absPath, $previous);
                }
            }
        }

        $this->atomicWrite($absPath, $filtered);

        foreach ($this->afterPageChangeHooks as $hook) {
            $hook($absPath);
        }

        return $filtered;
    }

    public function deleteSitePage(string $absPath): void
    {
        if (!is_file($absPath)) {
            return;
        }
        $this->guardPage($absPath);
        if (!$this->revisionsPaused()) {
            $previous = @file_get_contents($absPath);
            if (is_string($previous)) {
                foreach ($this->beforePageChangeHooks as $hook) {
                    $hook($absPath, $previous);
                }
            }
        }
        if (!@unlink($absPath)) {
            $this->fail('Unable to delete file', $absPath);
        }
        $this->pruneEmptyParentDirs(dirname($absPath));
        $this->generation++;

        foreach ($this->afterPageChangeHooks as $hook) {
            $hook($absPath);
        }
    }

    /**
     * Execute a critical section while holding an exclusive flock on a sibling .lock file.
     *
     * @template T
     * @param callable(): T $fn
     * @return T
     */
    public function withLock(string $targetPath, callable $fn): mixed
    {
        $lockPath = $targetPath . '.lock';
        $this->ensureDirectory(dirname($lockPath), true);

        $oldUmask = umask(0077);
        try {
            $fp = @fopen($lockPath, 'c+');
        } finally {
            umask($oldUmask);
        }
        if ($fp === false) {
            $this->fail('Unable to open lock file', $targetPath);
        }
        @chmod($lockPath, 0600);
        $this->keepOwner($lockPath, is_file($targetPath) ? $targetPath : dirname($targetPath));

        try {
            if (!@flock($fp, LOCK_EX)) {
                $this->fail('Unable to acquire lock', $targetPath);
            }
            return $fn();
        } finally {
            @flock($fp, LOCK_UN);
            @fclose($fp);
        }
    }

    /**
     * Append a line to a private 0600 log file with zero TOCTOU window.
     */
    public function appendPrivateLine(string $absPath, string $line): void
    {
        $this->ensureDirectory(dirname($absPath), true);
        $oldUmask = umask(0077);
        try {
            $fp = @fopen($absPath, 'a+');
        } finally {
            umask($oldUmask);
        }
        if ($fp === false) {
            $this->fail('Unable to open log file', $absPath);
        }
        @chmod($absPath, 0600);
        if ((@filesize($absPath) ?: 0) === 0) {
            $this->keepOwner($absPath, dirname($absPath));
        }
        try {
            if (@flock($fp, LOCK_EX)) {
                @fwrite($fp, rtrim($line, "\r\n") . "\n");
                @fflush($fp);
                @flock($fp, LOCK_UN);
            }
        } finally {
            @fclose($fp);
        }
    }

    public function displayPath(string $absPath): string
    {
        $root = rtrim(str_replace('\\', '/', $this->rootPath), '/');
        $norm = str_replace('\\', '/', $absPath);
        if (str_starts_with($norm, $root . '/')) {
            return substr($norm, strlen($root) + 1);
        }
        return basename($norm);
    }

    private function isStorageSecretPath(string $absPath): bool
    {
        $storage = rtrim(str_replace('\\', '/', $this->editPath), '/') . '/storage/';
        $norm = str_replace('\\', '/', $absPath);
        return str_starts_with($norm, $storage);
    }

    private function pruneEmptyParentDirs(string $dir): void
    {
        $rootReal = realpath($this->rootPath);
        $editReal = realpath($this->editPath);
        $draftsReal = realpath($this->editPath . '/storage/drafts');

        while (is_dir($dir)) {
            $curReal = realpath($dir);
            if ($curReal === false || $curReal === $rootReal || $curReal === $editReal || $curReal === $draftsReal) {
                break;
            }
            $entries = @scandir($dir);
            if (!is_array($entries) || count($entries) > 2) {
                break;
            }
            if (!@rmdir($dir)) {
                break;
            }
            $dir = dirname($dir);
        }
    }

    private function fail(string $message, string $absPath): never
    {
        error_log('[WYSite] ' . $message . ': ' . $absPath);
        throw new RuntimeException($message . ': ' . $this->displayPath($absPath));
    }
}
