<?php
declare(strict_types=1);

namespace WYSite\Tools;

use Closure;
use WYSite\Content\PageIndex;
use WYSite\Html\MarkerCodec;
use WYSite\Storage\Filesystem;
use WYSite\Storage\JsonStore;

/**
 * Keeps the `moved-pages` .htaccess block (real 301s) in step with the WYSITE:REDIRECT stubs on disk.
 *
 * The stubs are the single source of truth: nothing else records a move. The block is therefore always
 * recomputed from them, never edited incrementally, so it cannot drift. A stub whose final destination is
 * gone, or that sits in a loop, gets no rule and keeps working through its meta-refresh.
 *
 * Safety property: a rule may never shadow a real page. Every write or delete of a page file that touches a
 * known stub/destination path (or that creates a stub) re-syncs the block, so a new page created at an old
 * moved address drops that address's rule immediately.
 */
final class MovedPages
{
    private int $batchDepth = 0;
    private bool $pending = false;

    /** @var array<string, string>|null raw stub path => `to` as of the last sync (lazy-loaded) */
    private ?array $known = null;

    /** @param Closure(): ?string $probeUrl homepage URL for RootHtaccess's 500 probe; null/'' skips probing */
    public function __construct(
        private readonly Filesystem $fs,
        private readonly PageIndex $index,
        private readonly RootHtaccess $htaccess,
        private readonly JsonStore $store,
        private readonly string $stateFile,
        private readonly Closure $probeUrl,
    ) {}

    /**
     * Resolve stubs to their final real destination. Chains collapse (A->B->C gives A->C), loops and
     * stubs ending at a missing page are dropped.
     *
     * @param array<string, string> $stubs stub path => `to`
     * @param array<string, true> $realPages set of existing non-stub page paths
     * @return array<string, string> stub path => final destination path
     */
    public static function resolve(array $stubs, array $realPages): array
    {
        $map = [];
        foreach ($stubs as $from => $to) {
            $seen = [(string) $from => true];
            $cursor = $to;
            while (!isset($realPages[$cursor])) {
                if (!isset($stubs[$cursor]) || isset($seen[$cursor])) {
                    continue 2; // destination missing, or we walked into a loop
                }
                $seen[$cursor] = true;
                $cursor = $stubs[$cursor];
            }
            $map[(string) $from] = $cursor;
        }
        return $map;
    }

    /** Recompute the block from the stubs on disk. */
    public function sync(): bool
    {
        $this->pending = false;
        $stubs = [];
        $real = [];
        foreach ($this->index->allPublicPages(true) as $page) {
            $path = (string) $page['path'];
            if (!empty($page['is_redirect'])) {
                $stubs[$path] = ltrim(str_replace('\\', '/', (string) $page['redirect_to']), '/');
            } else {
                $real[$path] = true;
            }
        }
        $this->remember($stubs);

        $probe = ($this->probeUrl)();
        $ok = $this->htaccess->syncMovedPages(self::resolve($stubs, $real), $probe !== null && $probe !== '' ? $probe . '/' : null);
        if (!$ok) {
            error_log('[WYSite] Could not write the moved-pages 301 block to .htaccess (rolled back).');
        }
        return $ok;
    }

    /**
     * Run a bulk operation without a sync per page. With $flush a single sync happens afterwards (only if
     * something relevant changed); jobs spanning several requests pass false and call sync() once at the end.
     *
     * @template T
     * @param callable(): T $fn
     * @return T
     */
    public function batch(callable $fn, bool $flush = true): mixed
    {
        $this->batchDepth++;
        try {
            return $fn();
        } finally {
            $this->batchDepth--;
            if ($flush && $this->batchDepth === 0 && $this->pending) {
                $this->sync();
            }
        }
    }

    /**
     * Filesystem after-change hook (page written or deleted through writeSitePage()/deleteSitePage()).
     * Only paths that matter trigger work: a new stub, or a path an existing rule/destination depends on.
     */
    public function onPageChange(string $absPath): void
    {
        $rel = $this->fs->displayPath($absPath);
        if (!preg_match('/\.html?$/i', $rel) || str_starts_with($rel, 'edit/')) {
            return; // not a public page (drafts and app files live under edit/)
        }
        if (!$this->isRelevant($rel, $absPath)) {
            return;
        }
        if ($this->batchDepth > 0) {
            $this->pending = true;
            return;
        }
        $this->sync();
    }

    private function isRelevant(string $rel, string $absPath): bool
    {
        $known = $this->known();
        if (isset($known[$rel]) || in_array($rel, $known, true)) {
            return true;
        }
        // Cheap stub check: the marker lives in the first 600 bytes.
        $head = is_file($absPath) ? @file_get_contents($absPath, false, null, 0, 600) : false;
        return is_string($head) && MarkerCodec::redirectTarget($head) !== null;
    }

    /** @return array<string, string> */
    private function known(): array
    {
        return $this->known ??= array_map('strval', (array) $this->store->read($this->stateFile, []));
    }

    /** @param array<string, string> $stubs */
    private function remember(array $stubs): void
    {
        if ($stubs !== $this->known()) {
            $this->store->write($this->stateFile, $stubs);
        }
        $this->known = $stubs;
    }
}
