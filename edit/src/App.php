<?php
declare(strict_types=1);

namespace WYSite;

use WYSite\Ai\AiService;
use WYSite\Content\BlogService;
use WYSite\Content\ComponentService;
use WYSite\Content\MediaService;
use WYSite\Content\MemberAreas;
use WYSite\Content\NavigationService;
use WYSite\Content\PageIndex;
use WYSite\Content\PageService;
use WYSite\Content\PageVisibility;
use WYSite\Content\PreviewRenderer;
use WYSite\Content\SharedBlocks;
use WYSite\Content\TemplateRenderer;
use WYSite\Import\AdoptionService;
use WYSite\Import\AssetMirror;
use WYSite\Import\HttpClient;
use WYSite\Import\ImportRetirement;
use WYSite\Import\SiteCrawler;
use WYSite\Import\StructureAnalyzer;
use WYSite\Import\WordPressApiImporter;
use WYSite\Import\WordPressMirror;
use WYSite\Import\WxrImporter;
use WYSite\Jobs\CoreJobs;
use WYSite\Jobs\JobRunner;
use WYSite\Jobs\Ticker;
use WYSite\Plugins\EmbedEngine;
use WYSite\Plugins\PluginManager;
use WYSite\Security\AreaAccess;
use WYSite\Security\Auth;
use WYSite\Security\EditLocks;
use WYSite\Security\InstallGate;
use WYSite\Security\LockedException;
use WYSite\Security\PageLocks;
use WYSite\Storage\AuditLog;
use WYSite\Storage\Backups;
use WYSite\Storage\Filesystem;
use WYSite\Storage\JsonStore;
use WYSite\Storage\Revisions;
use WYSite\Storage\SettingsStore;
use WYSite\Storage\SitePath;
use WYSite\Themes\ThemeCopier;
use WYSite\Themes\ThemeImporter;
use WYSite\Themes\ThemeContext;
use WYSite\Themes\ThemeManager;
use WYSite\Themes\ThemePackage;
use WYSite\Tools\MovedPages;
use WYSite\Tools\RootHtaccess;
use WYSite\Tools\SearchReplace;
use WYSite\Tools\SecurityRescan;
use WYSite\Tools\SiteReport;
use WYSite\Tools\SystemCheck;
use WYSite\Tools\Updater;
use WYSite\View\View;

/**
 * Lightweight, zero-global lazy Dependency Injection container.
 * Instantiates ONLY the services touched by the current request (fast session-status probes, fast CLI, clean testing!).
 */
final class App
{
    /** @var array<string, mixed> */
    private array $config;

    /** @var array<string, object> */
    private array $services = [];

    private readonly string $rootPath;
    private readonly string $editPath;
    private readonly string $storageDir;
    private readonly string $appUrl;
    private readonly string $siteUrl;

    public function __construct(
        ?string $rootPath = null,
        ?string $editPath = null,
        ?string $appUrl = null,
        ?string $siteUrl = null,
    ) {
        $this->editPath = rtrim(str_replace('\\', '/', $editPath ?? dirname(__DIR__)), '/');
        $this->rootPath = rtrim(str_replace('\\', '/', $rootPath ?? dirname($this->editPath)), '/');
        $this->storageDir = $this->editPath . '/storage';

        $cfgPath = $this->storageDir . '/config.php';
        $this->config = is_file($cfgPath) ? (array) require $cfgPath : [];
        // The owner's overrides (never shipped, not editable in the dashboard); see also Tools\Updater.
        $localPath = $this->storageDir . '/config.local.php';
        $local = is_file($localPath) ? require $localPath : [];
        if (is_array($local)) {
            $this->config = array_merge($this->config, $local);
        }

        // Auto-detect subdirectory-aware appUrl & siteUrl (e.g. "/wysite/edit" and "/wysite")
        if ($appUrl !== null && $siteUrl !== null) {
            $this->appUrl = rtrim($appUrl, '/');
            $this->siteUrl = rtrim($siteUrl, '/');
        } else {
            $scriptDir = str_replace('\\', '/', dirname((string) ($_SERVER['SCRIPT_NAME'] ?? '/edit/index.php')));
            $scriptDir = rtrim($scriptDir, '/');
            if ($scriptDir === '' || $scriptDir === '.') {
                $scriptDir = '/edit';
            }
            $this->appUrl = $scriptDir;
            $parent = rtrim(dirname($scriptDir), '/');
            $this->siteUrl = ($parent === '.' || $parent === '/') ? '' : $parent;
        }
    }

    public function rootPath(): string { return $this->rootPath; }
    public function editPath(): string { return $this->editPath; }
    public function storageDir(): string { return $this->storageDir; }
    public function appUrl(): string { return $this->appUrl; }
    public function siteUrl(): string { return $this->siteUrl; }
    public function version(): string { return (string) ($this->config['version'] ?? '2.0.0'); }

    /** @return array<string, mixed> */
    public function config(): array { return $this->config; }

    public function absoluteAppUrl(): string
    {
        $host = (string) ($_SERVER['HTTP_HOST'] ?? '');
        if ($host === '') {
            return '';
        }
        $https = (!empty($_SERVER['HTTPS']) && strtolower((string) $_SERVER['HTTPS']) !== 'off')
            || (isset($_SERVER['HTTP_X_FORWARDED_PROTO']) && strtolower((string) $_SERVER['HTTP_X_FORWARDED_PROTO']) === 'https');
        return ($https ? 'https://' : 'http://') . $host . $this->appUrl;
    }

    public function absoluteSiteUrl(): string
    {
        $host = (string) ($_SERVER['HTTP_HOST'] ?? '');
        if ($host === '') {
            return '';
        }
        $https = (!empty($_SERVER['HTTPS']) && strtolower((string) $_SERVER['HTTPS']) !== 'off')
            || (isset($_SERVER['HTTP_X_FORWARDED_PROTO']) && strtolower((string) $_SERVER['HTTP_X_FORWARDED_PROTO']) === 'https');
        return ($https ? 'https://' : 'http://') . $host . ($this->siteUrl !== '' ? $this->siteUrl : '');
    }

    public function fs(): Filesystem
    {
        return $this->get('fs', function (): Filesystem {
            $fs = new Filesystem($this->rootPath, $this->editPath);
            // Wire page write filters & revision snapshots cleanly on the instance (no static globals!)
            $fs->addPageWriteFilter(function (string $absPath, string $html): string {
                // Plugin embeds are for site pages; member-area pages are written as they are.
                if (!MemberAreas::isAreaKey((string) $this->pageKeyForAbs($absPath))) {
                    $html = $this->embeds()->processPageHtml($absPath, $html);
                }
                return PageVisibility::applyRobotsMeta($html);
            });
            $fs->addBeforePageChangeHook(function (string $absPath, string $previous): void {
                $this->revisions()->snapshot($absPath, $previous);
            });
            // Page locks (LCK-2): services ask before each operation; the guard is the backstop, so nothing
            // writes or deletes a fully locked page whatever the caller.
            $fs->setPageLockPolicy(
                function (string $absPath, string $op): void {
                    $key = $this->pageKeyForAbs($absPath);
                    if ($key !== null) {
                        $this->pageLocks()->check($key, $op);
                    }
                },
                function (string $absPath, string $op): bool {
                    $key = $this->pageKeyForAbs($absPath);
                    return $key === null || $this->pageLocks()->permitOrSkip($key, $op);
                }
            );
            $fs->addPageWriteGuard(function (string $absPath): void {
                $key = $this->pageKeyForAbs($absPath);
                if ($key !== null) {
                    $this->pageLocks()->check($key, 'edit');
                    // Member-area pages (PA-3): the membership provider is asked again before every write.
                    if (MemberAreas::isAreaKey($key)) {
                        $this->areaAccess()->assertCanEdit($this->actingUser(), $key);
                    }
                }
            });
            // Edit attribution: who changed each block, recorded in the page (setting edit_attribution).
            $fs->setAttribution(function (string $absPath): ?string {
                $mode = (string) $this->settings()->get('edit_attribution', 'member-areas');
                $user = $this->actingUser();
                if ($mode === 'off' || $user === null) {
                    return null;
                }
                $inArea = $this->memberAreas()->raw() !== [] && $this->memberAreas()->areaForAbs($absPath) !== null;
                return $inArea || $mode === 'all' ? $this->attributionName($user, $inArea) : null;
            });
            // A page written over (or deleted from) a moved address must drop that address's 301 rule.
            $fs->addAfterPageChangeHook(function (string $absPath): void {
                if (!MemberAreas::isAreaKey((string) $this->pageKeyForAbs($absPath))) {
                    $this->movedPages()->onPageChange($absPath);
                }
            });
            return $fs;
        });
    }

    public function jsonStore(): JsonStore
    {
        return $this->get('jsonStore', fn(): JsonStore => new JsonStore($this->fs()));
    }

    public function paths(): SitePath
    {
        return $this->get('paths', function (): SitePath {
            $paths = new SitePath($this->rootPath, $this->editPath);
            $paths->setMemberAreas(fn(): MemberAreas => $this->memberAreas());
            return $paths;
        });
    }

    /** Member areas (PA-1): members-only folders outside the web root, edited in place. */
    public function memberAreas(): MemberAreas
    {
        return $this->get('memberAreas', fn(): MemberAreas => new MemberAreas(
            $this->settings(),
            $this->rootPath,
            $this->editPath,
            is_array($this->config['membership_provider'] ?? null) ? $this->config['membership_provider'] : null,
            is_array($this->config['member_areas'] ?? null) ? $this->config['member_areas'] : null
        ));
    }

    /** Who may edit member-area pages, asked of the membership provider (PA-2, PA-3). */
    public function areaAccess(): AreaAccess
    {
        return $this->get('areaAccess', fn(): AreaAccess => new AreaAccess(
            $this->memberAreas(),
            $this->http(),
            $this->auth(),
            static fn(): ?string => isset($_SERVER['HTTP_COOKIE']) ? (string) $_SERVER['HTTP_COOKIE'] : null
        ));
    }

    /** @var array<string, mixed>|null */
    private ?array $actingUser = null;

    /**
     * The WYSite user this request acts for, for checks below the controllers (member-area saves). Controllers
     * receive the user from the router; the CLI and tests can name one here.
     *
     * @param array<string, mixed>|null $user
     */
    public function actAs(?array $user): void
    {
        $this->actingUser = $user;
    }

    /** @return array<string, mixed>|null */
    public function actingUser(): ?array
    {
        return $this->actingUser ?? $this->auth()->currentUser();
    }

    /**
     * The name recorded for a user's edits: in member areas, the name the membership provider knows them by (who is
     * signed in there now, else their linked account); elsewhere their WYSite username.
     *
     * @param array<string, mixed> $user
     */
    public function attributionName(array $user, bool $inArea): string
    {
        if ($inArea) {
            $me = $this->areaAccess()->me();
            $name = $me['signed_in'] ? (string) ($me['user']['name'] ?? '') : '';
            if ($name === '') {
                $name = (string) ($this->auth()->providerLink((string) ($user['username'] ?? ''))['name'] ?? '');
            }
            if (trim($name) !== '') {
                return $name;
            }
        }
        return (string) ($user['username'] ?? '');
    }

    public function settings(): SettingsStore
    {
        return $this->get('settings', function (): SettingsStore {
            $store = new SettingsStore($this->jsonStore(), $this->storageDir, $this->config);
            // Absolute URLs to this site count as same-origin for the sanitizer's frame/object checks.
            \WYSite\Security\Sanitizer::setSiteHosts([
                (string) parse_url($store->canonicalBaseUrl(), PHP_URL_HOST),
                (string) ($_SERVER['HTTP_HOST'] ?? ''),
            ]);
            return $store;
        });
    }

    public function audit(): AuditLog
    {
        return $this->get('audit', fn(): AuditLog => new AuditLog($this->fs(), $this->storageDir));
    }

    public function revisions(): Revisions
    {
        return $this->get('revisions', function (): Revisions {
            $revisions = new Revisions(
                $this->fs(),
                $this->paths(),
                $this->storageDir,
                (int) ($this->config['max_revisions_per_page'] ?? 20)
            );
            $revisions->setAreaKeys(fn(string $abs): ?string => $this->memberAreas()->keyForAbs($abs));
            return $revisions;
        });
    }

    public function backups(): Backups
    {
        return $this->get('backups', function (): Backups {
            $backups = new Backups(
                $this->fs(),
                $this->paths(),
                $this->storageDir,
                (int) ($this->config['max_backups'] ?? 10)
            );
            $backups->setAreaPages(function (): array {
                $out = [];
                foreach ($this->memberAreas()->areas() as $area) {
                    foreach ($this->memberAreas()->pages($area['id']) as $rel) {
                        $out[MemberAreas::KEY_PREFIX . $area['id'] . '/' . $rel] = $area['dir'] . '/' . $rel;
                    }
                }
                return $out;
            });
            return $backups;
        });
    }

    public function auth(): Auth
    {
        return $this->get('auth', fn(): Auth => new Auth(
            $this->jsonStore(),
            $this->storageDir,
            $this->config,
            $this->appUrl,
            $this->siteUrl
        ));
    }

    public function installGate(): InstallGate
    {
        return $this->get('installGate', fn(): InstallGate => new InstallGate(
            $this->jsonStore(),
            $this->storageDir,
            $this->editPath . '/index.php',
            (int) ($this->config['install_window_seconds'] ?? 1800)
        ));
    }

    public function locks(): EditLocks
    {
        return $this->get('locks', fn(): EditLocks => new EditLocks($this->jsonStore(), $this->storageDir));
    }

    public function pageLocks(): PageLocks
    {
        return $this->get('pageLocks', function (): PageLocks {
            $locks = new PageLocks($this->jsonStore(), $this->storageDir);
            // Each member area starts from its own default (layout unless set): the site rule never covers areas.
            foreach ($this->memberAreas()->areas() as $area) {
                $locks->setAreaDefault($area['id'], $area['default_lock']);
            }
            return $locks;
        });
    }

    /**
     * The page key of a file the site serves (e.g. "about/index.html"), or null for files that are not
     * site pages (drafts and everything else under edit/).
     */
    public function pageKeyForAbs(string $absPath): ?string
    {
        $norm = str_replace('\\', '/', $absPath);
        $edit = $this->editPath . '/';
        if (str_starts_with($norm, $edit)) {
            return null;
        }
        $root = $this->rootPath . '/';
        if (str_starts_with($norm, $root)) {
            return substr($norm, strlen($root));
        }
        if ($this->memberAreas()->raw() !== []) {
            $areaKey = $this->memberAreas()->keyForAbs($norm);
            if ($areaKey !== null) {
                return $areaKey;
            }
        }
        $rootReal = realpath($this->rootPath);
        $dirReal = realpath(dirname($norm));
        if ($rootReal !== false && $dirReal !== false) {
            $editReal = realpath($this->editPath);
            $full = str_replace('\\', '/', $dirReal) . '/' . basename($norm);
            if ($editReal !== false && str_starts_with($full, str_replace('\\', '/', $editReal) . '/')) {
                return null;
            }
            $rootNorm = str_replace('\\', '/', $rootReal) . '/';
            if (str_starts_with($full, $rootNorm)) {
                return substr($full, strlen($rootNorm));
            }
        }
        return null;
    }

    /** Scheduled work (due drafts, plugin schedules), triggered by page views, cron or the dashboard (TICK-1). */
    public function ticker(): Ticker
    {
        return $this->get('ticker', fn(): Ticker => new Ticker(
            $this->storageDir,
            function (): array {
                $drafts = $this->pages()->publishDueDrafts();
                $tasks = $this->plugins()->runDueSchedules();
                $next = array_filter([$this->plugins()->nextScheduleDue(), $this->pages()->nextDraftDue()], static fn(?int $t): bool => $t !== null);
                return ['drafts' => $drafts, 'tasks' => $tasks, 'next_due' => $next !== [] ? min($next) : null];
            },
            fn(string $path, array $state) => $this->jsonStore()->write($path, $state)
        ));
    }

    public function importRetirement(): ImportRetirement
    {
        return $this->get('importRetirement', fn(): ImportRetirement => new ImportRetirement(
            $this->settings(),
            $this->pageIndex(),
            $this->pageLocks()
        ));
    }

    public function pageIndex(): PageIndex
    {
        return $this->get('pageIndex', function (): PageIndex {
            $index = new PageIndex($this->fs(), $this->paths(), $this->settings());
            $index->setMemberAreas($this->memberAreas());
            return $index;
        });
    }

    public function renderer(): TemplateRenderer
    {
        return $this->get('renderer', fn(): TemplateRenderer => new TemplateRenderer(
            $this->settings(),
            $this->paths(),
            $this->appUrl,
            $this->siteUrl,
            fn(): string => $this->sharedBlocks()->footerBlock()
        ));
    }

    public function sharedBlocks(): SharedBlocks
    {
        return $this->get('sharedBlocks', function (): SharedBlocks {
            $shared = new SharedBlocks(
                $this->fs(),
                $this->paths(),
                $this->pageIndex(),
                $this->settings(),
                $this->backups()
            );
            $shared->setScope($this->navigation());
            return $shared;
        });
    }

    /**
     * Run one-time content upgrades that need the whole site (FTR-2: footer as a shared block). Cheap once done.
     *
     * @return array<string, mixed>|null what the footer migration did, or null when nothing was needed
     */
    public function runUpgrades(bool $force = false): ?array
    {
        $shared = $this->sharedBlocks();
        if (!$force && $shared->footerMigrated()) {
            return null;
        }
        return $shared->migrateFooter(function (string $key): void {
            $page = $this->pages()->readPage($key);
            $html = $this->pages()->renderExistingPageFromTemplate($page, $page['meta'], (string) $page['kind'], (array) $page['tags']);
            $this->fs()->writeSitePage((string) $page['abs_path'], $html, false);
        });
    }

    public function navigation(): NavigationService
    {
        return $this->get('navigation', function (): NavigationService {
            $nav = new NavigationService(
                $this->fs(),
                $this->paths(),
                $this->pageIndex(),
                $this->settings(),
                $this->siteUrl
            );
            $nav->setThemeContext($this->themeContext());
            return $nav;
        });
    }

    /** Area themes (THM-A): which theme, templates and stylesheet each page uses (member areas too). */
    public function themeContext(): ThemeContext
    {
        return $this->get('themeContext', function (): ThemeContext {
            $context = new ThemeContext($this->paths(), $this->settings());
            $context->setMemberAreas($this->memberAreas());
            return $context;
        });
    }

    public function blog(): BlogService
    {
        return $this->get('blog', fn(): BlogService => new BlogService(
            $this->fs(),
            $this->paths(),
            $this->pageIndex(),
            $this->settings(),
            $this->renderer(),
            $this->navigation()
        ));
    }

    public function pages(): PageService
    {
        return $this->get('pages', function (): PageService {
            $pages = new PageService(
                $this->fs(),
                $this->paths(),
                $this->pageIndex(),
                $this->settings(),
                $this->renderer(),
                $this->navigation(),
                $this->blog(),
                $this->backups(),
                $this->siteUrl,
                $this->sharedBlocks()
            );
            $pages->setMemberAreas($this->memberAreas());
            // Opening a member-area page asks the provider first, as saving does (PA-3).
            $pages->setAreaOpenGuard(fn(string $key) => $this->areaAccess()->assertCanOpen($this->actingUser(), $key));
            $pages->setThemeContext($this->themeContext());
            return $pages;
        });
    }

    public function preview(): PreviewRenderer
    {
        return $this->get('preview', function (): PreviewRenderer {
            $preview = new PreviewRenderer(
                $this->pages(),
                $this->settings(),
                $this->locks(),
                $this->appUrl,
                $this->siteUrl,
                $this->pageLocks()
            );
            $preview->setAreaCheck(fn(string $key, array $user): array => $this->areaAccess()->editCheck($user, $key));
            return $preview;
        });
    }

    public function components(): ComponentService
    {
        return $this->get('components', fn(): ComponentService => new ComponentService(
            $this->fs(),
            $this->jsonStore(),
            $this->paths(),
            $this->settings(),
            $this->storageDir
        ));
    }

    public function media(): MediaService
    {
        return $this->get('media', function (): MediaService {
            $m = new MediaService(
                $this->fs(),
                $this->paths(),
                $this->pageIndex(),
                $this->settings(),
                $this->storageDir,
                (int) ($this->config['max_upload_bytes'] ?? 16 * 1024 * 1024)
            );
            $m->addReferenceProvider(fn(): array => $this->plugins()->collectMediaReferences());
            $m->addHtmlSource('shared:footer', fn(): string => (string) $this->sharedBlocks()->current(SharedBlocks::FOOTER));
            return $m;
        });
    }

    public function themes(): ThemeManager
    {
        return $this->get('themes', fn(): ThemeManager => new ThemeManager(
            $this->fs(),
            $this->paths(),
            $this->settings(),
            $this->navigation(),
            $this->pageIndex(),
            $this->pages(),
            $this->blog(),
            $this->backups(),
            $this->sharedBlocks()
        ));
    }

    public function themePackage(): ThemePackage
    {
        return $this->get('themePackage', fn(): ThemePackage => new ThemePackage(
            $this->fs(),
            $this->paths(),
            $this->themes(),
            $this->pageIndex()
        ));
    }

    public function http(): HttpClient
    {
        return $this->get('http', static fn(): HttpClient => new HttpClient());
    }

    public function assetMirror(): AssetMirror
    {
        return $this->get('assetMirror', fn(): AssetMirror => new AssetMirror(
            $this->fs(),
            $this->jsonStore(),
            $this->paths(),
            $this->settings(),
            $this->http(),
            $this->storageDir
        ));
    }

    public function crawler(): SiteCrawler
    {
        return $this->get('crawler', fn(): SiteCrawler => new SiteCrawler(
            $this->fs(),
            $this->jsonStore(),
            $this->paths(),
            $this->settings(),
            $this->http(),
            $this->assetMirror(),
            $this->siteUrl,
            $this->storageDir,
            $this->wordpressMirror()
        ));
    }

    public function wordpressMirror(): WordPressMirror
    {
        return $this->get('wordpressMirror', fn(): WordPressMirror => new WordPressMirror(
            $this->http(),
            $this->jsonStore(),
            $this->wpApiImporter(),
            rtrim($this->storageDir, '/') . '/tmp-dl'
        ));
    }

    public function wpApiImporter(): WordPressApiImporter
    {
        return $this->get('wpApiImporter', fn(): WordPressApiImporter => new WordPressApiImporter(
            $this->fs(),
            $this->paths(),
            $this->settings(),
            $this->http(),
            $this->assetMirror(),
            $this->renderer(),
            $this->navigation(),
            $this->pages(),
            $this->blog()
        ));
    }

    public function wxrImporter(): WxrImporter
    {
        return $this->get('wxrImporter', fn(): WxrImporter => new WxrImporter(
            $this->fs(),
            $this->jsonStore(),
            $this->paths(),
            $this->settings(),
            $this->assetMirror(),
            $this->renderer(),
            $this->navigation(),
            $this->pages(),
            $this->blog(),
            $this->storageDir
        ));
    }

    public function analyzer(): StructureAnalyzer
    {
        return $this->get('analyzer', static fn(): StructureAnalyzer => new StructureAnalyzer());
    }

    public function themeImporter(): ThemeImporter
    {
        return $this->get('themeImporter', fn(): ThemeImporter => new ThemeImporter(
            $this->fs(),
            $this->paths(),
            $this->themes(),
            $this->http()
        ));
    }

    public function themeCopier(): ThemeCopier
    {
        return $this->get('themeCopier', fn(): ThemeCopier => new ThemeCopier(
            $this->fs(),
            $this->http(),
            $this->analyzer(),
            $this->themeImporter(),
            $this->storageDir
        ));
    }

    public function adoption(): AdoptionService
    {
        return $this->get('adoption', fn(): AdoptionService => new AdoptionService(
            $this->fs(),
            $this->jsonStore(),
            $this->paths(),
            $this->settings(),
            $this->pageIndex(),
            $this->pages(),
            $this->navigation(),
            $this->blog(),
            $this->backups(),
            $this->analyzer(),
            $this->themes(),
            $this->themeImporter(),
            $this->storageDir,
            $this->sharedBlocks()
        ));
    }

    public function jobs(): JobRunner
    {
        return $this->get('jobs', function (): JobRunner {
            $runner = new JobRunner($this->fs(), $this->jsonStore(), $this->storageDir);
            // Bulk jobs skip locked pages; record how many, and which, in the job (LCK-2).
            $runner->addTickObserver(function (?array $job): ?array {
                if ($job === null) {
                    $this->pageLocks()->takeSkipped();
                    return null;
                }
                $job = $this->pageLocks()->annotateJob($job);
                // The first finished import retires Import (IMP-R).
                $this->importRetirement()->onJobTick($job);
                return $job;
            });
            CoreJobs::registerAll($runner, $this);
            $this->plugins()->registerJobsInto($runner);
            return $runner;
        });
    }

    public function searchReplace(): SearchReplace
    {
        return $this->get('searchReplace', fn(): SearchReplace => new SearchReplace(
            $this->fs(),
            $this->pageIndex(),
            $this->navigation(),
            $this->backups(),
            $this->sharedBlocks()
        ));
    }

    public function siteReport(): SiteReport
    {
        return $this->get('siteReport', fn(): SiteReport => new SiteReport(
            $this->fs(),
            $this->paths(),
            $this->pageIndex(),
            $this->backups()
        ));
    }

    public function securityRescan(): SecurityRescan
    {
        return $this->get('securityRescan', fn(): SecurityRescan => new SecurityRescan(
            $this->fs(),
            $this->paths(),
            $this->pageIndex(),
            $this->settings(),
            $this->backups(),
            $this->sharedBlocks()
        ));
    }

    public function rootHtaccess(): RootHtaccess
    {
        return $this->get('rootHtaccess', fn(): RootHtaccess => new RootHtaccess($this->fs(), $this->paths()));
    }

    public function movedPages(): MovedPages
    {
        return $this->get('movedPages', function (): MovedPages {
            $siteUrl = fn(): ?string => $this->absoluteSiteUrl() ?: null;
            return new MovedPages(
                $this->fs(),
                $this->pageIndex(),
                $this->rootHtaccess(),
                $this->jsonStore(),
                $this->storageDir . '/moved-pages.local.json',
                $siteUrl
            );
        });
    }

    public function systemCheck(): SystemCheck
    {
        return $this->get('systemCheck', fn(): SystemCheck => new SystemCheck($this->fs(), $this->paths()));
    }

    public function updater(): Updater
    {
        return $this->get('updater', fn(): Updater => new Updater(
            $this->fs(),
            $this->paths(),
            $this->http(),
            $this->storageDir
        ));
    }

    public function ai(): AiService
    {
        return $this->get('ai', fn(): AiService => new AiService(
            $this->jsonStore(),
            $this->settings(),
            $this->http(),
            $this->themes(),
            $this->pageIndex(),
            $this->navigation(),
            $this->storageDir
        ));
    }

    public function plugins(): PluginManager
    {
        return $this->get('plugins', fn(): PluginManager => new PluginManager(
            $this,
            $this->fs(),
            $this->jsonStore(),
            $this->paths(),
            $this->storageDir
        ));
    }

    public function embeds(): EmbedEngine
    {
        return $this->get('embeds', fn(): EmbedEngine => new EmbedEngine(
            $this->fs(),
            $this->paths(),
            $this->pageIndex(),
            $this->settings(),
            $this->plugins()
        ));
    }

    public function view(): View
    {
        return $this->get('view', fn(): View => new View($this->editPath . '/views', $this));
    }

    /**
     * @template T of object
     * @param callable(): T $factory
     * @return T
     */
    private function get(string $key, callable $factory): object
    {
        if (!isset($this->services[$key])) {
            $this->services[$key] = $factory();
        }
        /** @var T */
        return $this->services[$key];
    }
}
