<?php
declare(strict_types=1);

namespace WYSite\Import;

use WYSite\Content\BlogService;
use WYSite\Content\NavigationService;
use WYSite\Content\PageIndex;
use WYSite\Content\PageService;
use WYSite\Html\HtmlParser;
use WYSite\Html\RegionSelector;
use WYSite\Jobs\JobRunner;
use WYSite\Storage\Backups;
use WYSite\Storage\Filesystem;
use WYSite\Storage\JsonStore;
use WYSite\Storage\SettingsStore;
use WYSite\Storage\SitePath;
use WYSite\Themes\ThemeImporter;
use WYSite\Themes\ThemeManager;

/**
 * 100% OPTIONAL Page Adoption & Layout Map service.
 * Standalone pages (whether hand-written or freshly imported) work and edit immediately with ZERO adoption.
 * Whenever the owner CHOOSES to adopt pages into a theme (or derive a theme from their site),
 * this service analyzes standalone pages, stores optional selector overrides, and converts only chosen pages!
 */
final class AdoptionService
{
    private readonly string $mapFile;

    public function __construct(
        private readonly Filesystem $fs,
        private readonly JsonStore $store,
        private readonly SitePath $paths,
        private readonly SettingsStore $settings,
        private readonly PageIndex $index,
        private readonly PageService $pages,
        private readonly NavigationService $navigation,
        private readonly BlogService $blog,
        private readonly Backups $backups,
        private readonly StructureAnalyzer $analyzer,
        private readonly ThemeManager $themes,
        private readonly ThemeImporter $themeImporter,
        string $storageDir,
        private readonly ?\WYSite\Content\SharedBlocks $shared = null,
    ) {
        $this->mapFile = rtrim($storageDir, '/') . '/adoption-map.local.json';
    }

    /** @return array<string, mixed> */
    public function currentMap(): array
    {
        return $this->store->read($this->mapFile, []);
    }

    /**
     * Analyze all standalone pages in the site root (streaming two-pass!) and save the adoption map.
     *
     * @return array<string, mixed>
     */
    public function analyzeStandalonePages(): array
    {
        $standalone = $this->index->standalonePages();
        $files = [];
        foreach ($standalone as $p) {
            $files[] = ['path' => (string) $p['path'], 'abs_path' => (string) $p['abs_path']];
        }
        $analysis = $this->analyzer->analyzeFiles($files);
        $existing = $this->currentMap();
        $analysis['overrides'] = is_array($existing['overrides'] ?? null) ? $existing['overrides'] : [];
        $analysis['analyzed_at'] = gmdate('Y-m-d\TH:i:s\Z');

        $this->store->write($this->mapFile, $analysis);
        return $analysis;
    }

    /**
     * Update a cluster's menu or content selector override.
     */
    public function updateClusterSelector(string $clusterId, string $role, string $selector): array
    {
        $key = $role === 'menu' ? 'menu_selector' : 'content_selector';
        return $this->store->update($this->mapFile, static function (array $map) use ($clusterId, $key, $selector): array {
            foreach ($map['clusters'] ?? [] as &$c) {
                if (($c['id'] ?? '') === $clusterId) {
                    $c[$key] = trim($selector);
                    break;
                }
            }
            unset($c);
            return $map;
        });
    }

    /**
     * Save a per-page content selector override (from the visual click-to-pick region picker).
     */
    public function setPageOverride(string $relativePath, string $contentSelector): array
    {
        $norm = $this->paths->normalizeRelative($relativePath);
        return $this->store->update($this->mapFile, static function (array $map) use ($norm, $contentSelector): array {
            $overrides = is_array($map['overrides'] ?? null) ? $map['overrides'] : [];
            $overrides[$norm] = trim($contentSelector);
            $map['overrides'] = $overrides;
            return $map;
        });
    }

    /**
     * Execute one time-bounded slice of an `adopt` job on the unified JobRunner.
     * Supports:
     * - Adopting selected pages into the active theme (or a newly derived theme from the site!)
     * - Adopting selected pages IN PLACE (preserving their exact standalone HTML/CSS with exclude_template="1")
     * - Automatically skips/replaces blog archive pages instead of throwing tag collision errors!
     *
     * @param array<string, mixed> $job
     * @return array<string, mixed>
     */
    public function tickAdoptJob(array $job, float $deadline): array
    {
        $params = $job['params'];
        $selectedPaths = is_array($params['paths'] ?? null) ? array_values($params['paths']) : [];
        $mode = (string) ($params['mode'] ?? 'theme'); // 'theme' | 'in_place'
        $deriveThemeName = trim((string) ($params['derive_theme_name'] ?? ''));
        $targetThemeId = trim((string) ($params['theme_id'] ?? ''));
        $cleanMarkup = !empty($params['clean_markup']);
        $applyIdentity = !empty($params['apply_identity']);

        $map = $this->currentMap();
        if (empty($job['state']['initialized'])) {
            if ($selectedPaths === [] && empty($params['all'])) {
                // ADP-0: an empty selection never means "every page". Adopting a whole imported site is a
                // deliberate choice (`all` / CLI --all), not a default.
                throw new \RuntimeException('No pages were chosen. Choose the pages to adopt, or choose all standalone pages explicitly.');
            }
            if ($selectedPaths === []) {
                foreach ($this->index->standalonePages() as $p) {
                    $selectedPaths[] = (string) $p['path'];
                }
            }
        }

        $st = $job['state'];
        if (empty($st['initialized'])) {
            $backupId = $this->backups->create('adopt-pages');
            $job = JobRunner::appendLog($job, 'Created pre-adoption backup ' . $backupId);

            if ($applyIdentity && is_array($map['identity'] ?? null)) {
                $this->settings->applyDiscoveredIdentity($map['identity']);
                // A discovered footer seeds the shared footer block, unless someone has already edited it.
                $found = trim((string) ($map['identity']['footer_html'] ?? ''));
                $current = $this->shared?->current(\WYSite\Content\SharedBlocks::FOOTER);
                if ($found !== '' && $current !== null && \WYSite\Content\SharedBlocks::isDefaultFooter($current)) {
                    $this->shared->sync(\WYSite\Content\SharedBlocks::FOOTER, \WYSite\Security\Sanitizer::html($found), false);
                }
            }

            // Optionally derive a self-contained theme from the analyzed pages first!
            if ($mode === 'theme' && $deriveThemeName !== '') {
                $derivedId = $this->themeImporter->buildThemeFromMap($deriveThemeName, $map);
                $this->themes->publishScaffold($derivedId);
                $this->settings->stateSave(['theme' => $derivedId]);
                $job = JobRunner::appendLog($job, 'Derived and activated self-contained theme "' . $derivedId . '".');
            } elseif ($mode === 'theme' && $targetThemeId !== '') {
                $this->themes->publishScaffold($targetThemeId);
                $this->settings->stateSave(['theme' => $targetThemeId]);
            }

            // Extract shared menu from first cluster sample if adopting into a derived/new theme
            if ($mode === 'theme' && !empty($map['clusters'][0]['sample_path'])) {
                $sampleRel = (string) $map['clusters'][0]['sample_path'];
                $menuSel = (string) ($map['clusters'][0]['menu_selector'] ?? 'nav');
                $sampleAbs = $this->paths->rootPath() . '/' . $sampleRel;
                if (is_file($sampleAbs)) {
                    $dom = HtmlParser::parseDocument((string) @file_get_contents($sampleAbs));
                    $menuEl = RegionSelector::queryOne($dom, $menuSel);
                    if ($menuEl !== null) {
                        $this->navigation->syncMenu(HtmlParser::outerHtml($menuEl));
                    }
                }
            }

            // Build lookup map: relPath -> cluster info
            $pathMeta = [];
            foreach ($map['clusters'] ?? [] as $c) {
                foreach ((array) ($c['pages'] ?? []) as $p) {
                    $pathMeta[(string) $p] = [
                        'kind' => (string) ($c['kind'] ?? 'page'),
                        'content_selector' => (string) ($c['content_selector'] ?? 'main'),
                    ];
                }
            }
            $overrides = is_array($map['overrides'] ?? null) ? $map['overrides'] : [];
            foreach ($overrides as $p => $sel) {
                $pathMeta[(string) $p]['content_selector'] = (string) $sel;
            }

            $st = [
                'initialized' => true,
                'backup_id' => $backupId,
                'paths' => $selectedPaths,
                'path_meta' => $pathMeta,
                'cursor' => 0,
                'converted' => 0,
                'skipped_archives' => 0,
                'failed' => 0,
            ];
        }

        $job['phase'] = $mode === 'in_place' ? 'Adding editable markers in place…' : 'Adopting selected pages into theme…';
        $pathsList = (array) $st['paths'];
        $total = count($pathsList);

        $this->fs->withoutRevisions(function () use (&$st, $pathsList, $total, $mode, $cleanMarkup, $deadline, &$job): void {
            while ($st['cursor'] < $total && microtime(true) < $deadline) {
                $rel = (string) $pathsList[$st['cursor']];
                $st['cursor']++;
                $info = $st['path_meta'][$rel] ?? [];
                $selector = (string) ($info['content_selector'] ?? '');
                $kind = (string) ($info['kind'] ?? '');

                // Locked pages are skipped; the job log and summary list them (LCK-2).
                $absRel = $this->paths->rootPath() . '/' . $rel;
                if (!$this->fs->permitsPage($absRel, $mode === 'in_place' ? 'adopt-in-place' : 'adopt-theme')) {
                    $st['locked'] = (int) ($st['locked'] ?? 0) + 1;
                    continue;
                }

                // Prevent /blog/ or /category/* archive pages from colliding with generated blog/tag pages!
                if ($mode === 'theme' && ($rel === 'blog/index.html' || $kind === 'blog')) {
                    if ($rel === 'blog/index.html') {
                        // Let BlogService regenerate /blog/ cleanly
                        $abs = $this->paths->rootPath() . '/' . $rel;
                        if (is_file($abs)) {
                            $this->fs->deleteSitePage($abs);
                        }
                    }
                    $st['skipped_archives']++;
                    continue;
                }

                try {
                    if ($mode === 'in_place') {
                        $this->pages->adoptPageInPlace($rel, $selector !== '' ? $selector : null);
                    } else {
                        $forceKind = in_array($kind, ['home', 'page', 'blog-post'], true) ? $kind : null;
                        $this->pages->adoptPageIntoTheme($rel, $selector !== '' ? $selector : null, $forceKind, $cleanMarkup);
                    }
                    $st['converted']++;
                } catch (\Throwable $e) {
                    $st['failed']++;
                    $job = JobRunner::appendLog($job, 'Failed on ' . $rel . ': ' . $e->getMessage());
                }
            }
        });

        $job['state'] = $st;
        $job['processed'] = (int) $st['cursor'];
        $job['total'] = $total;
        $job['stats'] = [
            'converted' => $st['converted'],
            'skipped_archives' => $st['skipped_archives'],
            'failed' => $st['failed'],
            'locked' => (int) ($st['locked'] ?? 0),
            'backup_id' => $st['backup_id'],
        ];

        if ($st['cursor'] >= $total) {
            if ($mode === 'theme') {
                $this->blog->rebuildAll();
            }
            $job['status'] = 'completed';
            $job['phase'] = 'Completed';
            $job['summary'] = sprintf(
                'Adopted %d page(s) (%d archive(s) handed to blog generator, %d failed). Backup: %s.',
                $st['converted'],
                $st['skipped_archives'],
                $st['failed'],
                $st['backup_id']
            );
            $job = JobRunner::appendLog($job, $job['summary']);
        }

        return $job;
    }
}
