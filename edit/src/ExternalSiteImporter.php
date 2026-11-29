<?php
declare(strict_types=1);

namespace WYSiteIWYG;

use DOMDocument;
use DOMElement;
use DOMNode;
use DOMXPath;
use RuntimeException;

final class ExternalSiteImporter
{
    private const IMPORT_EXECUTION_SECONDS = 900;
    private const MAX_INTERRUPTED_ATTEMPTS = 2;
    private const HTML_FETCH_TIMEOUT_SECONDS = 10;
    private const MAX_SITEMAP_FILES = 60;
    private const MAX_SITEMAP_URLS = 50000;
    private const ASSET_FETCH_TIMEOUT_SECONDS = 8;
    private const LARGE_ASSET_FETCH_TIMEOUT_SECONDS = 180;
    private const MAX_HTML_BYTES = 8_388_608;
    private const MAX_REWRITABLE_ASSET_BYTES = 12_582_912;
    private const MAX_STREAMED_ASSET_BYTES = 1_073_741_824;
    private const ASSET_PROGRESS_BYTES = 2_097_152;
    private const ASSET_PROGRESS_SECONDS = 2.0;
    private const MAX_FETCH_REDIRECTS = 5;
    private const BATCH_CONNECTIONS = 6;
    /** Default total bytes one import may write (configurable via setByteBudget). */
    private const DEFAULT_IMPORT_BYTE_BUDGET = 2_147_483_648;
    /** Stop mirroring when the disk would drop below this much free space. */
    private const MIN_FREE_DISK_BYTES = 268_435_456;

    private const TEMPLATE_FILES = [
        'home' => 'home.html',
        'page' => 'page.html',
        'blog-post' => 'blog-post.html',
        'blog' => 'blog-index.html',
    ];

    private const TEMPLATE_ROLES = [
        'home' => [
            ['id' => 'main-menu', 'label' => 'Main menu list', 'required' => true],
            ['id' => 'page-content', 'label' => 'Editable front-page content', 'required' => true],
        ],
        'page' => [
            ['id' => 'main-menu', 'label' => 'Main menu list', 'required' => true],
            ['id' => 'page-content', 'label' => 'Editable page content', 'required' => true],
        ],
        'blog-post' => [
            ['id' => 'main-menu', 'label' => 'Main menu list', 'required' => true],
            ['id' => 'blog-post-content', 'label' => 'Editable post body', 'required' => true],
        ],
        'blog' => [
            ['id' => 'main-menu', 'label' => 'Main menu list', 'required' => true],
            ['id' => 'blog-index-content', 'label' => 'Editable archive intro', 'required' => true],
            ['id' => 'blog-items', 'label' => 'Generated post list', 'required' => true],
        ],
    ];

    private string $rootPath;
    private string $editPath;
    private $progressCallback = null;
    private int $byteBudget = self::DEFAULT_IMPORT_BYTE_BUDGET;
    private int $bytesUsed = 0;
    // Set while re-checking an already-imported page: assets already on disk
    // aren't downloaded again and missing ones (failed earlier) are retried.
    // Every asset the page resolves locally is collected so references the
    // earlier import couldn't rewrite can be pointed at the local copies.
    private bool $linksOnly = false;
    /** IMP-8: a dry rewrite pass that only gathers the asset URLs that need a download. */
    private bool $collecting = false;
    /** @var array<string, true> fetch URLs gathered by the collect pass */
    private array $collected = [];
    /** @var array<string, array{asset?:array<string,mixed>, error?:string}> downloads finished ahead of the rewrite */
    private array $prefetched = [];
    private bool $parallelDownloads = true;
    /** @var string[] hosts that are this site itself (IMP-9) */
    private array $localHosts = [];
    /** @var array<string, array<string, mixed>> pages fetched ahead of the crawl, by URL */
    private array $pageCache = [];
    /** @var array<string, string> source URL => local path */
    private array $pageAssets = [];

    private bool $keepScripts = false;
    /** Set while a job runs: null outside a job (scripts are mirrored as before). */
    private ?bool $jobKeepsScripts = null;
    /** IMP-1: 'largest' (one file per image) or 'all' (every srcset size). */
    private string $imageVariants = 'largest';
    private ?string $jobImageVariants = null;

    /** @var (callable(string $url, array $headers): array{status:int, headers:array<string,string>, body:string})|null */
    private $transport = null;
    private ?UrlCanonicalizer $canon = null;
    private ?AssetIndex $index = null;
    /** @var string[] */
    private array $ignoredParams = [];
    private bool $preferOriginals = true;
    /** Re-validate already-mirrored assets (overwrite runs) instead of reusing them. */
    private bool $refreshAssets = false;
    /** SEC-3b: new crawls write HTML to the private staging folder (Settings). */
    private bool $stageImports = true;
    /** Where the running job writes pages: the site root or the staging folder. */
    private ?string $pageRoot = null;

    public function setStageImports(bool $stage): void
    {
        $this->stageImports = $stage;
    }

    /** @see SiteGenerator::cleanFlatUrls() (null: read it from the site settings) */
    private ?bool $cleanFlatUrls = null;

    /** Is a flat page (about.html) served at /about/ (the older "Flat files" URL style)? */
    public function setCleanFlatUrls(bool $clean): void
    {
        $this->cleanFlatUrls = $clean;
    }

    private function cleanFlatUrls(): bool
    {
        return $this->cleanFlatUrls ??= (new SiteSettings($this->editPath . '/storage/site.local.php'))->get('url_style') === 'flat';
    }

    /** Folder holding crawled pages that are not published yet. */
    public function stagingPath(): string
    {
        return $this->editPath . '/storage/import-staging';
    }

    private function pageRoot(): string
    {
        return $this->pageRoot ?? $this->rootPath;
    }

    /**
     * Crawled pages waiting in staging (root-relative path => HTML).
     *
     * @return array<string, string>
     */
    public function stagedPages(): array
    {
        $pages = [];
        foreach ($this->stagedPagePaths() as $relative) {
            $pages[$relative] = $this->importedPageHtml($relative);
        }

        return $pages;
    }

    /**
     * Root-relative paths of staged pages, sorted, without reading any file.
     * Use this (and importedPageHtml() one page at a time) instead of
     * stagedPages() whenever a list or count is enough.
     *
     * @return string[]
     */
    public function stagedPagePaths(): array
    {
        $base = $this->stagingPath();
        if (!is_dir($base)) {
            return [];
        }
        $paths = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($base, \FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file->isFile() && preg_match('/\.html?$/i', $file->getFilename()) === 1) {
                $paths[] = ltrim(substr(str_replace('\\', '/', $file->getPathname()), strlen($base)), '/');
            }
        }
        sort($paths, SORT_STRING);

        return $paths;
    }

    public function stagedPageCount(): int
    {
        return count($this->stagedPagePaths());
    }

    /** HTML of a crawled page, staged or published. */
    public function importedPageHtml(string $relative): string
    {
        $relative = ltrim($relative, '/');
        if (str_contains($relative, '..')) {
            return '';
        }
        foreach ([$this->stagingPath(), $this->rootPath] as $base) {
            if (is_file($base . '/' . $relative)) {
                return (string) file_get_contents($base . '/' . $relative);
            }
        }

        return '';
    }

    /**
     * Move staged files into the site root (all, or only $paths). Existing
     * pages are replaced only when $overwrite is set.
     *
     * @param string[]|null $paths
     * @return array{published:string[], skipped:string[]}
     */
    public function publishStaged(?array $paths = null, bool $overwrite = true): array
    {
        // IMP-4: callers take a full backup first; per-page revisions of raw crawled pages are noise.
        return Filesystem::withoutRevisions(fn(): array => $this->publishStagedPages($paths, $overwrite));
    }

    /** @param string[]|null $paths */
    private function publishStagedPages(?array $paths, bool $overwrite): array
    {
        $base = $this->stagingPath();
        $result = ['published' => [], 'skipped' => []];
        if (!is_dir($base)) {
            return $result;
        }
        $files = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($base, \FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file->isFile()) {
                $files[] = ltrim(substr(str_replace('\\', '/', $file->getPathname()), strlen($base)), '/');
            }
        }
        foreach ($files as $relative) {
            if ($paths !== null && !in_array($relative, $paths, true)) {
                continue;
            }
            if ($relative === '' || str_contains($relative, '..') || str_starts_with($relative, 'edit/')) {
                continue;
            }
            $target = $this->rootPath . '/' . $relative;
            if (!$overwrite && is_file($target)) {
                $result['skipped'][] = $relative;
                continue;
            }
            Filesystem::ensureDirectory(dirname($target));
            Filesystem::writeSitePage($target, (string) file_get_contents($base . '/' . $relative));
            @unlink($base . '/' . $relative);
            $result['published'][] = $relative;
        }
        $this->recordImportedFiles($result['published']);

        return $result;
    }

    /**
     * Replace HTTP with a function (tests only): it receives the URL and request
     * headers (lowercase names) and returns status, lowercase headers and body.
     * One hop per call; redirects are followed by the importer.
     */
    public function setTransport(?callable $transport): void
    {
        $this->transport = $transport;
    }

    /** The test transport, if set (PLG-1: PluginContext::http() honours it too). */
    public function transport(): ?callable
    {
        return $this->transport;
    }

    /**
     * IMP-1 options from Site settings: extra query parameters to ignore, and
     * whether image CDN proxy URLs are replaced by the original image.
     *
     * @param string[] $ignoredParams
     */
    public function setImportOptions(array $ignoredParams, bool $preferOriginals): void
    {
        $this->ignoredParams = $ignoredParams;
        $this->preferOriginals = $preferOriginals;
        $this->canon = null;
    }

    private function canon(): UrlCanonicalizer
    {
        return $this->canon ??= new UrlCanonicalizer($this->importedSourceHosts(), $this->ignoredParams, $this->preferOriginals);
    }

    public function assetIndex(): AssetIndex
    {
        return $this->index ??= new AssetIndex($this->editPath . '/storage/import-assets.local.json', $this->rootPath);
    }

    /**
     * WP-5: crawled pages are published under the site root before anyone imports
     * them, so by default their scripts, event handlers and javascript: URLs are
     * removed (they would run with the editor's privileges). Styling is kept.
     */
    public function setKeepScripts(bool $keep): void
    {
        $this->keepScripts = $keep;
    }

    /** The site-wide default, used when an import doesn't choose for itself. */
    /** IMP-1: how many sizes of each image an import keeps ('largest' | 'all'). */
    public function setImageVariants(string $mode): void
    {
        $this->imageVariants = $mode === 'all' ? 'all' : 'largest';
    }

    public function imageVariants(): string
    {
        return $this->jobImageVariants ?? $this->imageVariants;
    }

    public function keepsScripts(): bool
    {
        return $this->keepScripts;
    }

    /** Total bytes a single import run may write to disk (0 keeps the default). */
    public function setByteBudget(int $bytes): void
    {
        $this->byteBudget = $bytes > 0 ? $bytes : self::DEFAULT_IMPORT_BYTE_BUDGET;
    }

    /** Refuse further downloads once the run's byte budget or the disk is exhausted. */
    private function assertStorageAvailable(): void
    {
        if ($this->bytesUsed >= $this->byteBudget) {
            throw new RuntimeException('Skipped: this import reached its storage budget of ' . $this->bytesLabel($this->byteBudget) . '.');
        }

        $free = @disk_free_space($this->rootPath);
        if (is_float($free) && $free < self::MIN_FREE_DISK_BYTES) {
            throw new RuntimeException('Skipped: less than ' . $this->bytesLabel(self::MIN_FREE_DISK_BYTES) . ' of disk space is free.');
        }
    }

    public function __construct(string $rootPath, string $editPath)
    {
        $this->rootPath = rtrim($rootPath, '/');
        $this->editPath = rtrim($editPath, '/');
    }

    public function templateRoles(string $kind): array
    {
        return self::TEMPLATE_ROLES[$kind] ?? throw new RuntimeException('Unknown template kind: ' . $kind);
    }

    public function cacheTemplateSource(string $url, string $kind): array
    {
        $this->templateFilename($kind);
        $fetched = $this->fetchHtml($url);
        $id = gmdate('Ymd-His') . '-' . bin2hex(random_bytes(4));
        $dir = $this->importsPath();

        Filesystem::ensureDirectory($dir);
        Filesystem::atomicWrite($dir . '/' . $id . '.html', $fetched['html']);

        $meta = [
            'id' => $id,
            'kind' => $kind,
            'url' => $fetched['url'],
            'title' => $this->titleFromHtml($fetched['html']) ?: $fetched['url'],
            'created_at' => gmdate('c'),
        ];

        Filesystem::atomicWrite($dir . '/' . $id . '.json', json_encode($meta, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

        return $meta;
    }

    /**
     * Cache an already-imported local page as a template source, so the same
     * template designer can be driven from a page on disk (not just a fresh fetch).
     * $baseUrl is the deployment base (e.g. "/WYtest/") used as the designer <base>
     * so the page's base-relative assets resolve while you select regions.
     */
    public function cacheLocalTemplateSource(string $relativePath, string $kind, string $baseUrl = '/'): array
    {
        $this->templateFilename($kind);

        $sitePath = new SitePath($this->rootPath, $this->editPath);
        $relativePath = $sitePath->normalize($relativePath);
        $full = $sitePath->resolvePage($relativePath, true);

        $html = (string) file_get_contents($full);
        $id = gmdate('Ymd-His') . '-' . bin2hex(random_bytes(4));
        $dir = $this->importsPath();

        Filesystem::ensureDirectory($dir);
        Filesystem::atomicWrite($dir . '/' . $id . '.html', $html);

        $meta = [
            'id' => $id,
            'kind' => $kind,
            'url' => $baseUrl,
            'source' => 'local',
            'rel' => $relativePath,
            'title' => $this->titleFromHtml($html) ?: $relativePath,
            'created_at' => gmdate('c'),
        ];

        Filesystem::atomicWrite($dir . '/' . $id . '.json', json_encode($meta, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

        return $meta;
    }

    /**
     * Attach AI-proposed role => DOM-path selections to a cached template source, so
     * the designer can pre-fill them for the human to review. Best-effort: a missing
     * or unreadable cache entry is silently ignored (the designer just opens empty).
     */
    /**
     * Fetch a page to use as a design reference for AI theme design: its HTML and
     * the CSS it uses (inline <style> plus up to six linked stylesheets). Nothing
     * is saved to the site. Every request goes through the SSRF-guarded fetch.
     *
     * @return array{url:string,html:string,css:string}
     */
    public function fetchDesignSample(string $url): array
    {
        $page = $this->fetchHtml($url);
        $dom = $this->loadHtmlDocument($page['html'], $page['url']);
        $baseUrl = $this->documentBaseUrl($dom, $page['url']);

        $css = [];
        $sheets = [];
        foreach ($dom->getElementsByTagName('link') as $link) {
            $rel = strtolower(' ' . $link->getAttribute('rel') . ' ');
            $href = trim($link->getAttribute('href'));
            if ($href !== '' && str_contains($rel, ' stylesheet ') && count($sheets) < 6) {
                $absolute = $this->absolutizeUrl($href, $baseUrl);
                if ($absolute !== null && !in_array($absolute, $sheets, true)) {
                    $sheets[] = $absolute;
                }
            }
        }
        foreach ($dom->getElementsByTagName('style') as $style) {
            $css[] = $style->textContent;
        }

        $budget = 800000;
        foreach ($sheets as $sheetUrl) {
            if ($budget <= 0) {
                break;
            }
            try {
                $body = $this->fetchUrlBody($sheetUrl, 20, min($budget, 400000), "Accept: text/css,*/*;q=0.1\r\n")['body'];
            } catch (RuntimeException) {
                continue; // A missing stylesheet only makes the reference less complete.
            }
            $budget -= strlen($body);
            $css[] = '/* ' . str_replace('*/', '', $sheetUrl) . " */\n" . $body;
        }

        return ['url' => $page['url'], 'html' => $page['html'], 'css' => implode("\n", $css)];
    }

    public function attachTemplateSuggestions(string $id, array $suggestions): void
    {
        $this->assertImportId($id);
        $metaPath = $this->importsPath() . '/' . $id . '.json';
        if (!is_file($metaPath)) {
            return;
        }

        $meta = json_decode((string) file_get_contents($metaPath), true);
        if (!is_array($meta)) {
            return;
        }

        $meta['suggestions'] = $suggestions;
        Filesystem::atomicWrite($metaPath, json_encode($meta, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
    }

    public function getCachedTemplateSource(string $id): array
    {
        $this->assertImportId($id);
        $dir = $this->importsPath();
        $metaPath = $dir . '/' . $id . '.json';
        $htmlPath = $dir . '/' . $id . '.html';

        if (!is_file($metaPath) || !is_file($htmlPath)) {
            throw new RuntimeException('Imported template source not found.');
        }

        $meta = json_decode((string) file_get_contents($metaPath), true);
        if (!is_array($meta)) {
            throw new RuntimeException('Imported template metadata could not be read.');
        }

        $meta['html'] = (string) file_get_contents($htmlPath);
        return $meta;
    }

    public function renderTemplateDesignerHtml(array $source, string $appUrl, string $csrfToken, string $username, string $nonce = ''): string
    {
        $kind = (string) ($source['kind'] ?? 'page');
        $suggestions = (isset($source['suggestions']) && is_array($source['suggestions']) && $source['suggestions'] !== [])
            ? $source['suggestions']
            : new \stdClass();
        $context = [
            'appUrl' => $appUrl,
            'csrfToken' => $csrfToken,
            'importId' => (string) $source['id'],
            'kind' => $kind,
            'sourceUrl' => (string) $source['url'],
            'roles' => $this->templateRoles($kind),
            'suggestions' => $suggestions,
            'preselect' => in_array((string) ($source['preselect'] ?? ''), array_column($this->templateRoles($kind), 'id'), true) ? (string) $source['preselect'] : '',
        ];

        $isLocal = ($source['source'] ?? '') === 'local';
        $nonceAttr = $nonce !== '' ? ' nonce="' . h($nonce) . '"' : '';

        $headInjection = ($isLocal ? '' : '<base href="' . h((string) $source['url']) . '">') .
            '<link rel="stylesheet" href="' . h($appUrl) . '/assets/editor.css">' .
            '<script' . $nonceAttr . '>window.WYSITE_TEMPLATE_IMPORT_CONTEXT = ' . json_encode($context, JSON_UNESCAPED_SLASHES) . ';</script>' .
            '<script type="module"' . $nonceAttr . ' src="' . h($appUrl) . '/assets/template-import-builder.js"></script>';

        $bar = '<div class="wysite-template-import-bar">' .
            '<div class="wysite-admin-bar__meta">' .
            '<strong>Template Import</strong>' .
            '<span>' . h((string) $source['title']) . '</span>' .
            '<span>' . h($kind) . '</span>' .
            '<span>Signed in as ' . h($username) . '</span>' .
            '</div>' .
            '<div class="wysite-admin-bar__actions">' .
            '<select id="wysite-template-role" class="wysite-template-role-select"></select>' .
            '<button id="wysite-template-save" class="wysite-admin-link wysite-admin-link--button" type="button">Save template</button>' .
            '<a class="wysite-admin-link" href="' . h($appUrl) . '/index.php">Dashboard</a>' .
            '</div>' .
            '</div>' .
            '<div id="wysite-template-selection-list" class="wysite-template-selection-list"></div>';

        // Strip active content from the imported source so nothing in a hostile page
        // executes in the admin origin while regions are being selected (the strict
        // preview CSP is the second layer). Script elements are not tags you select as
        // template roles, so this does not affect region indexing.
        $html = strip_active_content((string) $source['html']);

        // A localized local page carries its own relative <base>; drop it and set the
        // designer base to the deployment root so its base-relative assets resolve.
        if ($isLocal) {
            $html = preg_replace('#\s*<base\b[^>]*>#i', '', $html) ?? $html;
            $baseTag = '<base href="' . h((string) $source['url']) . '">';
            if (preg_match('#<head\b[^>]*>#i', $html) === 1) {
                $html = preg_replace('#(<head\b[^>]*>)#i', '$1' . $baseTag, $html, 1) ?? $html;
            } else {
                $html = $baseTag . $html;
            }
        }

        if (stripos($html, '</head>') !== false) {
            $html = preg_replace('/<\/head>/i', $headInjection . '</head>', $html, 1) ?? ($headInjection . $html);
        } else {
            $html = $headInjection . $html;
        }

        if (stripos($html, '<body') !== false) {
            $html = preg_replace('/(<body\b[^>]*>)/i', '$1' . $bar, $html, 1) ?? ($bar . $html);
        } else {
            $html = $bar . $html;
        }

        return $html;
    }

    /** One SSRF-guarded GET with redirects followed (theme import). */
    public function fetchResource(string $url, int $maxBytes = 8_388_608): array
    {
        $url = $this->normalizeHttpUrl($url);
        return $this->fetchUrlBody($url, 20, $maxBytes, "Accept: */*\r\n");
    }

    /**
     * Turn a parsed page into a template of $kind. $elements maps template roles
     * (main-menu, page-content, ...) to elements of $dom.
     *
     * @param array<string, \DOMElement> $elements
     */
    public function buildTemplateFromDom(DOMDocument $dom, string $kind, array $elements): string
    {
        $this->templateFilename($kind);
        $this->assertRequiredSelections($kind, array_map(static fn(): array => [1], $elements));
        $this->prepareTemplateDocument($dom, $kind);
        foreach ($elements as $role => $element) {
            if ($this->isKnownRole($kind, (string) $role)) {
                $this->applyTemplateRole($dom, $element, (string) $role);
            }
        }

        $html = Sanitizer::document($this->restorePlaceholderTokens(HtmlDocument::serialize($dom)));
        $this->assertTemplateHasRequiredTokens($kind, $html);

        return $html;
    }

    public function promoteCachedTemplate(string $id, string $kind, array $selections, ?string $themeId = null): string
    {
        $source = $this->getCachedTemplateSource($id);
        $this->assertRequiredSelections($kind, $selections);

        $dom = $this->loadHtmlDocument((string) $source['html'], 'imported template source');
        $selected = [];
        foreach ($selections as $role => $path) {
            if (!is_string($role) || !$this->isKnownRole($kind, $role) || !is_array($path)) {
                continue;
            }

            $selected[$role] = $this->elementFromDomPath($dom, $path);
        }

        $this->prepareTemplateDocument($dom, $kind);
        foreach ($selected as $role => $element) {
            $this->applyTemplateRole($dom, $element, $role);
        }

        // Promoted templates become the chrome of every public page: drop scripts,
        // handlers and unsafe URLs from the imported markup, keep markers/tokens.
        $html = Sanitizer::document($this->restorePlaceholderTokens($this->stripDomEncodingHack($dom->saveHTML() ?: '')));
        $this->assertTemplateHasRequiredTokens($kind, $html);

        $filename = $this->templateFilename($kind);

        if ($themeId !== null && $themeId !== '') {
            if (preg_match('/^[a-z0-9-]+$/', $themeId) !== 1 || !is_dir($this->editPath . '/themes/' . $themeId)) {
                throw new RuntimeException('Unknown build-target theme: ' . $themeId);
            }
            $relative = 'edit/themes/' . $themeId . '/' . $filename;
            $path = $this->editPath . '/themes/' . $themeId . '/' . $filename;
        } else {
            $relative = 'edit/templates/' . $filename;
            $path = $this->editPath . '/templates/' . $filename;
        }

        Filesystem::ensureDirectory(dirname($path));
        Filesystem::writeSitePage($path, $html);

        return $relative;
    }

    /**
     * Crawl a site in one call (runs the resumable job below to completion).
     */
    public function importSite(string $startUrl, int $maxPages = 50, bool $overwrite = false, ?callable $progressCallback = null, ?bool $keepScripts = null, array $options = []): array
    {
        $jobId = $this->startImportJob($startUrl, $maxPages, $overwrite, $keepScripts, $options);
        do {
            $step = $this->runImportJob($jobId, 0, $progressCallback);
        } while (!$step['done']);

        return $step['result'];
    }

    /**
     * WP-7: create a resumable crawl job. Its queue and results live in
     * edit/storage/import-jobs/<id>.json so the browser can drive the import in
     * short batches (no single request has to outlive proxy/FPM timeouts) and an
     * interrupted import can be resumed.
     *
     * $maxPages: 0 (or less) means no limit. $options: 'known_urls' (string with
     * one URL per line, or a list; queued first), 'seed_sitemaps' (default true),
     * 'staged' (default: the site setting).
     */
    public function startImportJob(string $startUrl, int $maxPages = 50, bool $overwrite = false, ?bool $keepScripts = null, array $options = []): string
    {
        $startUrl = $this->normalizeHttpUrl($startUrl);
        $startHost = strtolower((string) parse_url($startUrl, PHP_URL_HOST));
        $sourceHosts = $this->equivalentHosts($startHost);
        $this->recordImportSource($sourceHosts);

        $id = gmdate('Ymd-His') . '-' . bin2hex(random_bytes(4));
        $this->saveJob($id, [
            'id' => $id,
            'start_url' => $startUrl,
            // 0 = no limit (the byte budget and free-disk guard still apply).
            'max_pages' => max(0, $maxPages),
            'known_urls' => $this->knownUrlLines($options['known_urls'] ?? ''),
            'seed_sitemaps' => (bool) ($options['seed_sitemaps'] ?? true),
            'seeded' => false,
            'inventory' => [],
            'sitemaps' => [],
            'overwrite' => $overwrite,
            // Fixed at start so every batch of a resumed job treats scripts alike.
            'keep_scripts' => $keepScripts ?? $this->keepScripts,
            'image_variants' => $this->imageVariants,
            'staged' => (bool) ($options['staged'] ?? $this->stageImports),
            'source_hosts' => $sourceHosts,
            'created_at' => gmdate('c'),
            'updated_at' => gmdate('c'),
            'done' => false,
            'started' => false,
            'bytes_used' => 0,
            'queue' => [$startUrl],
            'seen' => [],
            'pages_visited' => 0,
            'saved' => [],
            'skipped' => [],
            'failed' => [],
            'duplicates' => [],
            'limit_skipped' => [],
            'resources_saved' => [],
            'nonessential_skipped' => [],
            'visited_local_paths' => [],
            'asset_map' => [],
            'assets_saved' => [],
            'assets_failed' => [],
            'query_redirects' => [],
            'scripts_removed' => 0,
            'result' => null,
        ]);

        return $id;
    }

    /**
     * Process a job for up to $maxSeconds (0 = until finished).
     *
     * @return array{done:bool, job:string, result:array|null, queued:int, saved:int}
     */
    public function runImportJob(string $id, int $maxSeconds = 25, ?callable $progressCallback = null): array
    {
        $state = $this->loadJob($id);
        if (!empty($state['done'])) {
            return ['done' => true, 'job' => $id, 'result' => $state['result'], 'queued' => 0, 'saved' => count($state['saved'])];
        }

        $previousProgressCallback = $this->progressCallback;
        $this->progressCallback = $progressCallback;
        $this->bytesUsed = (int) $state['bytes_used'];
        $this->refreshExecutionBudget();
        $started = microtime(true);

        try {
            $startUrl = (string) $state['start_url'];
            $maxPages = (int) $state['max_pages'];
            $overwrite = (bool) $state['overwrite'];
            $keepScripts = (bool) ($state['keep_scripts'] ?? $this->keepScripts);
            $this->jobKeepsScripts = $keepScripts;
            $this->jobImageVariants = ($state['image_variants'] ?? $this->imageVariants) === 'all' ? 'all' : 'largest';
            $sourceHosts = (array) $state['source_hosts'];
            $canon = $this->canon = new UrlCanonicalizer($sourceHosts, $this->ignoredParams, $this->preferOriginals);
            $staged = !empty($state['staged']);
            $this->pageRoot = $staged ? $this->stagingPath() : null;
            $this->refreshAssets = $overwrite;
            // The asset index replaces the per-job asset map; this map only
            // remembers what this batch already resolved (and failures).
            $assetMap = [];
            unset($state['asset_map']);
            if (!isset($state['queued']) || !is_array($state['queued'])) {
                $state['queued'] = [];
                foreach ((array) $state['queue'] as $queuedUrl) {
                    $state['queued'][$canon->page((string) $queuedUrl)] = true;
                }
            }
            $queued = &$state['queued'];
            $queue = &$state['queue'];
            $seen = &$state['seen'];
            $pagesVisited = &$state['pages_visited'];
            $saved = &$state['saved'];
            $skipped = &$state['skipped'];
            $failed = &$state['failed'];
            $duplicates = &$state['duplicates'];
            $limitSkipped = &$state['limit_skipped'];
            $resourcesSaved = &$state['resources_saved'];
            $nonEssentialSkipped = &$state['nonessential_skipped'];
            $visitedLocalPaths = &$state['visited_local_paths'];
            $assetsSaved = &$state['assets_saved'];
            $assetsFailed = &$state['assets_failed'];
            $queryRedirects = &$state['query_redirects'];

            $progress = function (string $type, array $extra = []) use (&$queue, &$seen, &$pagesVisited, &$saved, &$skipped, &$failed, &$duplicates, &$limitSkipped, &$resourcesSaved, &$nonEssentialSkipped, &$assetsSaved, &$assetsFailed, $maxPages, $id): void {
                $this->emitProgress(array_merge([
                    'type' => $type,
                    'job' => $id,
                    'visited' => $pagesVisited,
                    'visited_urls' => count($seen),
                    'queued' => count($queue),
                    'max_pages' => $maxPages,
                    'saved' => count($saved),
                    'resources_saved' => count($resourcesSaved),
                    'skipped_existing' => count($skipped),
                    'skipped_duplicates' => count($duplicates),
                    'skipped_limit' => count($limitSkipped),
                    'skipped_nonessential' => count($nonEssentialSkipped),
                    'failed' => count($failed),
                    'assets_saved' => count($assetsSaved),
                    'wp_content_assets_saved' => $this->countWordPressContentAssetPaths($assetsSaved),
                    'assets_failed' => count($assetsFailed),
                ], $extra));
            };

            $enqueue = function (string $link) use (&$queue, &$queued, &$seen, $canon): void {
                $linkKey = $canon->page($link);
                if (!isset($seen[$linkKey]) && !isset($queued[$linkKey])) {
                    $queue[] = $link;
                    $queued[$linkKey] = true;
                }
            };
            $track = function (string $url, string $status, string $reason = '') use (&$state, $canon): void {
                $key = $canon->page($url);
                if (isset($state['inventory'][$key])) {
                    $state['inventory'][$key]['status'] = $status;
                    $state['inventory'][$key]['reason'] = $reason;
                }
            };
            $lastCheckpoint = 0.0;

            if (empty($state['started'])) {
                $state['started'] = true;
                $progress('start', ['url' => $startUrl]);
            } else {
                $progress('resume', ['url' => $startUrl]);
            }

            if (empty($state['seeded'])) {
                $this->seedImportQueue($state, $canon, $sourceHosts);
                $state['seeded'] = true;
                $this->saveJob($id, $state);
            }

            // A previous batch was cut off (host/proxy time limit, dropped
            // connection) while working on this URL: retry it once, then give up
            // on it so one slow page can't stall the whole import.
            $interrupted = $this->loadJobProgress($id) ?? (string) ($state['in_progress'] ?? '');
            $state['in_progress'] = '';
            if ($interrupted !== '') {
                $attempts = (int) ($state['interrupted'][$interrupted] ?? 0) + 1;
                $state['interrupted'][$interrupted] = $attempts;
                if ($attempts >= self::MAX_INTERRUPTED_ATTEMPTS) {
                    $failed[] = $interrupted . ' - The server stopped twice while importing this URL (likely a host time limit).';
                    $track($interrupted, 'failed', 'The server stopped twice while importing this URL (likely a host time limit).');
                    $progress('page_failed', ['url' => $interrupted, 'message' => 'Gave up after the server stopped twice while importing it.']);
                } else {
                    unset($seen[$canon->page($interrupted)]);
                    array_unshift($queue, $interrupted);
                }
            }

            while ($queue !== [] && ($maxSeconds <= 0 || (microtime(true) - $started) < $maxSeconds)) {
                $this->refreshExecutionBudget();

                $url = array_shift($queue);
                if (!is_string($url)) {
                    continue;
                }
                $urlKey = $canon->page($url);
                unset($queued[$urlKey]);
                if (isset($seen[$urlKey])) {
                    continue;
                }

                if ($maxPages > 0 && $pagesVisited >= $maxPages && !$this->isQueuedResourceCandidate($url)) {
                    $seen[$urlKey] = true;
                    $limitSkipped[] = $url;
                    $track($url, 'skipped', 'The HTML page limit was reached.');
                    $progress('page_skipped_limit', ['url' => $url, 'message' => 'Skipped because the HTML page limit was reached.']);
                    continue;
                }

                $seen[$urlKey] = true;
                // Record the URL being worked on (a tiny file) before each URL so an
                // interrupted batch resumes here; the full state is checkpointed at
                // most every few seconds (IMP-7).
                $this->saveJobProgress($id, $url);
                if (microtime(true) - $lastCheckpoint >= 3.0) {
                    $state['in_progress'] = $url;
                    $state['bytes_used'] = $this->bytesUsed;
                    $state['updated_at'] = gmdate('c');
                    $this->saveJob($id, $state);
                    $this->assetIndex()->save();
                    $lastCheckpoint = microtime(true);
                }
                $progress('page_start', ['url' => $url]);
                $outcome = ['fetched', ''];

                try {
                    if ($this->isNonEssentialWordPressUrl($url)) {
                        $message = 'Skipped WordPress-specific endpoint.';
                        $this->recordSkippedUrl($nonEssentialSkipped, $url, $message);
                        $progress('page_skipped_nonessential', ['url' => $url, 'message' => $message]);
                        $outcome = ['skipped', $message];
                        continue;
                    }

                    if ($this->parallelDownloads) {
                        // IMP-8: fetch this page and the next few queued ones together,
                        // along with the assets they need.
                        try {
                            $cacheKey = $this->normalizeHttpUrl($url);
                        } catch (RuntimeException) {
                            $cacheKey = $url;
                        }
                        if (!isset($this->pageCache[$cacheKey])) {
                            $room = $maxPages > 0 ? max(0, $maxPages - $pagesVisited) : self::BATCH_CONNECTIONS;
                            $batch = [$url];
                            $batchKeys = [$urlKey => true];
                            foreach ($queue as $next) {
                                if (count($batch) >= min(self::BATCH_CONNECTIONS, max(1, $room))) {
                                    break;
                                }
                                $nextKey = is_string($next) ? $canon->page($next) : '';
                                if ($nextKey === '' || isset($seen[$nextKey]) || isset($batchKeys[$nextKey]) || $this->isNonEssentialWordPressUrl($next)) {
                                    continue;
                                }
                                $batch[] = $next;
                                $batchKeys[$nextKey] = true;
                            }
                            $this->prefetchPages($batch, $sourceHosts, $assetMap);
                        }
                    }

                    $fetched = $this->fetchImportableDocument($url);
                    $relativePath = $this->localDocumentPathForUrl((string) $fetched['url'], (string) $fetched['content_type']);
                    $aliasPath = '';
                    $urlQuery = (string) parse_url($url, PHP_URL_QUERY);
                    // FIX-4: key "seen" on the final URL after redirects too, so a
                    // WordPress 301 from ?p=N to the permalink costs one request.
                    $finalKey = $canon->page((string) $fetched['url']);
                    if ($finalKey !== $urlKey) {
                        if (isset($seen[$finalKey]) || isset($visitedLocalPaths[$this->localPathForUrl((string) $fetched['url'])])) {
                            $this->recordAliasRedirect($queryRedirects, $url, $this->localPathForUrl((string) $fetched['url']));
                            $outcome = ['skipped', 'Redirects to a page already saved.'];
                            $duplicates[] = $this->localPathForUrl((string) $fetched['url']);
                            $progress('page_duplicate', ['url' => $url, 'path' => $this->localPathForUrl((string) $fetched['url'])]);
                            continue;
                        }
                        $seen[$finalKey] = true;
                    }
                    // IMP-3: a page that names another URL as canonical (?p=123,
                    // ?replytocom=…, an old slug) is the same page: store it once
                    // under the canonical address and redirect the alias there.
                    $canonicalHref = $this->isHtmlDocumentUrl($url, (string) $fetched['content_type'])
                        ? $this->canonicalHrefFor((string) $fetched['body'], (string) $fetched['url'], $sourceHosts)
                        : null;
                    if ($canonicalHref !== null && $canon->page($canonicalHref) !== $urlKey) {
                        $canonicalKey = $canon->page($canonicalHref);
                        $canonicalPath = $this->localPathForUrl($canonicalHref);
                        if ($canonicalPath !== $relativePath) {
                            if (isset($seen[$canonicalKey]) || isset($visitedLocalPaths[$canonicalPath]) || isset($queued[$canonicalKey])) {
                                // FIX-4: a query-string alias gets only a server redirect,
                                // never a stub file a static server cannot route to.
                                if ($urlQuery === '' && $this->writePageRedirectStub($relativePath, $canonicalPath, $overwrite)) {
                                    $resourcesSaved[] = $relativePath;
                                }
                                $this->recordAliasRedirect($queryRedirects, $url, $canonicalPath);
                                $duplicates[] = $relativePath;
                                $outcome = ['skipped', 'Same page as ' . $canonicalPath . '.'];
                                $progress('page_duplicate', ['url' => $url, 'path' => $relativePath, 'canonical' => $canonicalPath]);
                                continue;
                            }
                            $seen[$canonicalKey] = true;
                            $aliasPath = $relativePath;
                            $relativePath = $canonicalPath;
                        }
                    }
                    if (isset($visitedLocalPaths[$relativePath])) {
                        $duplicates[] = $relativePath;
                        $outcome = ['skipped', 'Same page as ' . $relativePath . ', already saved.'];
                        $progress('page_duplicate', ['url' => $url, 'path' => $relativePath]);
                        continue;
                    }
                    $visitedLocalPaths[$relativePath] = true;

                    $target = $this->pageRoot() . '/' . $relativePath;
                    $isHtml = $this->isHtmlDocumentUrl($url, (string) $fetched['content_type']);
                    $body = (string) $fetched['body'];
                    if (!$overwrite && (is_file($target) || is_file($this->rootPath . '/' . $relativePath))) {
                        $target = is_file($target) ? $target : $this->rootPath . '/' . $relativePath;
                        // Already imported by an earlier run: keep the local copy
                        // and don't count it toward the page limit, but still follow
                        // its links so re-running continues past where the last run
                        // stopped and picks up pages that failed or were never reached.
                        // Its images and files that are missing locally are retried.
                        $skipped[] = $relativePath;
                        $foundLinks = 0;
                        if ($isHtml) {
                            $this->linksOnly = true;
                            $this->pageAssets = [];
                            try {
                                $discovered = $this->rewriteImportedHtmlReferences($body, $fetched['url'], $sourceHosts, $assetMap, $assetsSaved, $assetsFailed, $nonEssentialSkipped);
                            } finally {
                                $this->linksOnly = false;
                            }
                            $repointed = $this->pointPageAtLocalAssets($target, $this->pageAssets, $sourceHosts);
                            if ($repointed > 0) {
                                $progress('page_assets_repaired', ['url' => $url, 'path' => $relativePath, 'assets' => $repointed]);
                            }
                            $this->pageAssets = [];
                            $foundLinks = count($discovered['links']);
                            foreach ($discovered['links'] as $link) {
                                $enqueue($link);
                            }
                            unset($discovered);
                        }
                        $progress('page_skipped_existing', ['url' => $url, 'path' => $relativePath, 'found_links' => $foundLinks]);
                        unset($fetched, $body);
                        continue;
                    }

                    if ($isHtml) {
                        $pagesVisited++;
                    }

                    if ($isHtml) {
                        $rewritten = $this->rewriteImportedHtmlReferences(
                            $body,
                            $fetched['url'],
                            $sourceHosts,
                            $assetMap,
                            $assetsSaved,
                            $assetsFailed,
                            $nonEssentialSkipped
                        );
                        if (!$keepScripts) {
                            $state['scripts_removed'] = (int) ($state['scripts_removed'] ?? 0) + (int) preg_match_all('/<script\b/i', $rewritten['html']);
                        }
                        Filesystem::writeSitePage($target, $keepScripts ? $rewritten['html'] : Sanitizer::document($rewritten['html']));
                        $saved[] = $relativePath;
                        if ($aliasPath !== '' && $urlQuery === '' && $this->writePageRedirectStub($aliasPath, $relativePath, $overwrite)) {
                            $resourcesSaved[] = $aliasPath;
                        }
                        $sourceQuery = (string) parse_url($url, PHP_URL_QUERY);
                        if ($sourceQuery !== '') {
                            $queryRedirects[] = ['path' => (string) (parse_url($url, PHP_URL_PATH) ?: '/'), 'query' => $sourceQuery, 'target' => $relativePath];
                        }
                        $progress('page_saved', ['url' => $url, 'path' => $relativePath, 'found_links' => count($rewritten['links'])]);

                        foreach ($rewritten['links'] as $link) {
                            $enqueue($link);
                        }
                    } else {
                        $rewrittenResource = $this->rewriteStaticResourceReferences(
                            $body,
                            $fetched['url'],
                            (string) $fetched['content_type'],
                            $sourceHosts,
                            $assetMap,
                            $assetsSaved,
                            $assetsFailed,
                            $nonEssentialSkipped
                        );
                        $resourceBody = $rewrittenResource['body'];
                        if ($this->isXmlLikeStaticDocument($url, (string) $fetched['content_type'])) {
                            // SEC-2a: an XML document in the site root renders in the
                            // browser and could run XHTML/SVG script; keep feeds and
                            // sitemaps (made inert) and store anything else as text.
                            $inert = AssetPolicy::sanitizeXmlDocument($resourceBody);
                            if ($inert === null) {
                                $relativePath .= '.txt';
                                $target .= '.txt';
                            } else {
                                $resourceBody = $inert;
                            }
                        }
                        Filesystem::atomicWrite($target, $resourceBody);
                        $resourcesSaved[] = $relativePath;
                        $progress('resource_saved', [
                            'url' => $url,
                            'path' => $relativePath,
                            'content_type' => (string) $fetched['content_type'],
                            'bytes' => strlen($rewrittenResource['body']),
                            'found_links' => count($rewrittenResource['links']),
                        ]);

                        foreach ($rewrittenResource['links'] as $link) {
                            $enqueue($link);
                        }
                    }

                    unset($fetched, $rewritten, $rewrittenResource, $body);
                    if (function_exists('gc_collect_cycles')) {
                        gc_collect_cycles();
                    }
                } catch (RuntimeException $error) {
                    $message = $error->getMessage();
                    if (str_starts_with($message, 'Skipping non-essential response')) {
                        $this->recordSkippedUrl($nonEssentialSkipped, $url, $message);
                        $outcome = ['skipped', $message];
                        $progress('page_skipped_nonessential', ['url' => $url, 'message' => $message]);
                    } elseif ($this->shouldMirrorDocumentFetchFailure($url, $message)) {
                        $assetPath = $this->mirrorAsset($url, $sourceHosts, $assetMap, $assetsSaved, $assetsFailed);
                        if ($assetPath !== null) {
                            $redirectPath = $this->writeQueuedAssetRedirect($url, $assetPath, $overwrite);
                            if ($redirectPath !== null) {
                                $resourcesSaved[] = $redirectPath;
                            }
                            $progress('queued_asset_saved', ['url' => $url, 'path' => $assetPath]);
                        }
                    } else {
                        $failed[] = $url . ' - ' . $message;
                        $outcome = ['failed', $message];
                        $progress('page_failed', ['url' => $url, 'message' => $message]);
                    }
                } finally {
                    $track($url, $outcome[0], $outcome[1]);
                }
            }

            $state['in_progress'] = '';
            $this->assetIndex()->save();
            $this->saveJobProgress($id, null);
            if ($queue !== []) {
                $state['bytes_used'] = $this->bytesUsed;
                $state['updated_at'] = gmdate('c');
                $this->saveJob($id, $state);
                $progress('batch_done', ['message' => 'Pausing; ' . count($queue) . ' URL(s) left.']);
                return ['done' => false, 'job' => $id, 'result' => null, 'queued' => count($queue), 'saved' => count($saved)];
            }

            $permissionReport = $this->normalizeImportedAssetPermissions();
            if (($permissionReport['files'] + $permissionReport['directories']) > 0) {
                $progress('asset_permissions_repaired', $permissionReport);
            }

            // Only what this job wrote (plus mirrored CSS it saved) needs localizing.
            $jobCss = array_values(array_filter(array_keys($assetsSaved), static fn($path): bool => is_string($path) && str_ends_with(strtolower($path), '.css')));
            $localizeReport = $this->relocalizeImportedOutput($staged ? $jobCss : array_merge($saved, $resourcesSaved, $skipped, $jobCss));
            if ($staged) {
                $stagedReport = $this->relocalizePages($this->stagingPath(), array_merge($saved, $resourcesSaved));
                $localizeReport['pages'] += $stagedReport;
            }
            if (($localizeReport['pages'] + $localizeReport['stylesheets']) > 0) {
                $progress('localized', $localizeReport);
            }

            $saved = array_values(array_unique($saved));
            if (!$staged) {
                $this->recordImportedFiles(array_merge($saved, $resourcesSaved));
            }
            $this->recordQueryRedirects($queryRedirects);

            $result = [
                'saved' => $saved,
                'localized' => $localizeReport,
                'resources_saved' => $resourcesSaved,
                'skipped' => $skipped,
                'duplicates' => $duplicates,
                'limit_skipped' => $limitSkipped,
                'nonessential_skipped' => array_values($nonEssentialSkipped),
                'non_html_skipped' => array_values($nonEssentialSkipped),
                'failed' => $failed,
                'visited' => $pagesVisited,
                'visited_urls' => count($seen),
                'assets_saved' => array_keys($assetsSaved),
                'wp_content_assets_saved' => $this->countWordPressContentAssetPaths($assetsSaved),
                'asset_permissions_fixed' => $permissionReport,
                'assets_failed' => array_values($assetsFailed),
                // Menus, tabs, toggles and sliders built by the source theme's
                // JavaScript stop working when these are stripped.
                'scripts_removed' => (int) ($state['scripts_removed'] ?? 0),
                'staged' => $staged,
            ];
            $state['done'] = true;
            $state['result'] = $result;
            $state['bytes_used'] = $this->bytesUsed;
            $state['updated_at'] = gmdate('c');
            // Keep only the summary once finished; the queue/maps can be large.
            $this->saveJob($id, array_intersect_key($state, array_flip(['id', 'start_url', 'max_pages', 'created_at', 'updated_at', 'done', 'result', 'saved', 'keep_scripts', 'source_hosts', 'inventory', 'sitemaps'])));
            $progress('complete', ['result' => $result]);

            return ['done' => true, 'job' => $id, 'result' => $result, 'queued' => 0, 'saved' => count($saved)];
        } finally {
            $this->discardPrefetchedPages();
            $this->progressCallback = $previousProgressCallback;
            $this->jobKeepsScripts = null;
            $this->jobImageVariants = null;
            $this->pageRoot = null;
        }
    }

    /** Split a "known pages" textarea (one URL per line) into trimmed, non-empty lines. */
    private function knownUrlLines(string|array $known): array
    {
        $lines = is_array($known) ? $known : preg_split('/\R/', $known);
        $out = [];
        foreach ($lines ?: [] as $line) {
            $line = trim((string) $line);
            if ($line !== '' && !str_starts_with($line, '#')) {
                $out[$line] = $line;
            }
        }

        return array_slice(array_values($out), 0, 5000);
    }

    /**
     * IMP-7: put the explicit "known pages" first, then every same-site page
     * listed by the site's sitemaps (robots.txt, /wp-sitemap.xml,
     * /sitemap_index.xml, /sitemap.xml, nested indexes), into the queue, and
     * start an inventory entry for each so the outcome can be shown later.
     */
    private function seedImportQueue(array &$state, UrlCanonicalizer $canon, array $sourceHosts): void
    {
        $state['inventory'] ??= [];
        $state['sitemaps'] ??= [];
        $startUrl = (string) $state['start_url'];
        $origin = (string) parse_url($startUrl, PHP_URL_SCHEME) . '://' . (string) parse_url($startUrl, PHP_URL_HOST)
            . (parse_url($startUrl, PHP_URL_PORT) ? ':' . parse_url($startUrl, PHP_URL_PORT) : '');

        $known = [];
        foreach ((array) ($state['known_urls'] ?? []) as $line) {
            $line = (string) $line;
            $url = preg_match('~^(https?://|/(?!/))\S+$~i', $line) === 1 ? $this->absolutizeUrl($line, $startUrl) : null;
            $key = $url !== null ? $canon->page($url) : $line;
            if ($url === null || !in_array(strtolower((string) parse_url($url, PHP_URL_SCHEME)), ['http', 'https'], true)) {
                $state['inventory'][$key] = ['url' => $line, 'origin' => 'known', 'status' => 'skipped', 'reason' => 'Not a valid web address.'];
            } elseif (!$this->hostMatches($sourceHosts, strtolower((string) parse_url($url, PHP_URL_HOST)))) {
                $state['inventory'][$key] = ['url' => $url, 'origin' => 'known', 'status' => 'skipped', 'reason' => 'Not on the source site.'];
            } else {
                $state['inventory'][$key] = ['url' => $url, 'origin' => 'known', 'status' => 'queued', 'reason' => ''];
                $known[$key] = $url;
            }
        }
        $fresh = [];
        foreach ($known as $key => $url) {
            if (!isset($state['queued'][$key]) && !isset($state['seen'][$key])) {
                $fresh[] = $url;
                $state['queued'][$key] = true;
            }
        }
        array_splice($state['queue'], min(1, count($state['queue'])), 0, $fresh);

        if (array_key_exists('seed_sitemaps', $state) && !$state['seed_sitemaps']) {
            return;
        }

        $sitemapUrls = [];
        try {
            $robots = $this->fetchUrlBody($origin . '/robots.txt', self::HTML_FETCH_TIMEOUT_SECONDS, 524_288, "Accept: text/plain,*/*;q=0.1\r\n");
            if (preg_match_all('/^\s*sitemap\s*:\s*(\S+)/im', (string) $robots['body'], $m) > 0) {
                foreach ($m[1] as $sitemapUrl) {
                    $sitemapUrls[] = $sitemapUrl;
                }
            }
        } catch (RuntimeException) {
            // No robots.txt (or unreachable): fall through to the well-known locations.
        }
        foreach (['/wp-sitemap.xml', '/sitemap_index.xml', '/sitemap.xml'] as $path) {
            $sitemapUrls[] = $origin . $path;
        }

        $pending = [];
        foreach ($sitemapUrls as $sitemapUrl) {
            $abs = $this->absolutizeUrl($sitemapUrl, $origin . '/');
            if ($abs !== null) {
                $pending[$this->withoutFragment($abs)] = 0;
            }
        }
        $found = 0;
        while ($pending !== [] && count($state['sitemaps']) < self::MAX_SITEMAP_FILES && $found < self::MAX_SITEMAP_URLS) {
            $sitemapUrl = (string) array_key_first($pending);
            $depth = $pending[$sitemapUrl];
            unset($pending[$sitemapUrl]);
            if (isset($state['sitemaps'][$sitemapUrl])) {
                continue;
            }
            if (!$this->hostMatches($sourceHosts, strtolower((string) parse_url($sitemapUrl, PHP_URL_HOST)))) {
                $state['sitemaps'][$sitemapUrl] = ['status' => 'skipped', 'reason' => 'Not on the source site.', 'urls' => 0];
                continue;
            }
            $this->refreshExecutionBudget();
            try {
                $response = $this->fetchUrlBody($sitemapUrl, 20, 16_777_216, "Accept: application/xml,text/xml,text/plain;q=0.9,*/*;q=0.1\r\n");
            } catch (RuntimeException $error) {
                $notFound = str_contains($error->getMessage(), 'HTTP 404') || str_contains($error->getMessage(), 'HTTP 410');
                $state['sitemaps'][$sitemapUrl] = ['status' => $notFound ? 'skipped' : 'failed', 'reason' => $notFound ? 'No sitemap at this address.' : $error->getMessage(), 'urls' => 0];
                continue;
            }
            $body = (string) $response['body'];
            if (str_starts_with($body, "\x1f\x8b")) {
                $body = (string) @gzdecode($body, 33_554_432);
            }
            [$pages, $nested] = $this->parseSitemap($body);
            if ($pages === null) {
                $state['sitemaps'][$sitemapUrl] = ['status' => 'skipped', 'reason' => 'Not a sitemap.', 'urls' => 0];
                continue;
            }
            $count = 0;
            foreach ($pages as $pageUrl) {
                $abs = $this->absolutizeUrl($pageUrl, $sitemapUrl);
                if ($abs === null || !in_array(strtolower((string) parse_url($abs, PHP_URL_SCHEME)), ['http', 'https'], true)
                    || !$this->hostMatches($sourceHosts, strtolower((string) parse_url($abs, PHP_URL_HOST)))) {
                    continue;
                }
                $abs = $this->withoutFragment($abs);
                $key = $canon->page($abs);
                $count++;
                if (!isset($state['inventory'][$key])) {
                    $state['inventory'][$key] = ['url' => $abs, 'origin' => 'sitemap', 'status' => 'queued', 'reason' => ''];
                }
                if (!isset($state['queued'][$key]) && !isset($state['seen'][$key])) {
                    $state['queue'][] = $abs;
                    $state['queued'][$key] = true;
                }
                if (++$found >= self::MAX_SITEMAP_URLS) {
                    break;
                }
            }
            $state['sitemaps'][$sitemapUrl] = ['status' => 'fetched', 'reason' => '', 'urls' => $count];
            if ($depth < 3) {
                foreach ($nested as $child) {
                    $abs = $this->absolutizeUrl($child, $sitemapUrl);
                    if ($abs !== null) {
                        $pending[$this->withoutFragment($abs)] ??= $depth + 1;
                    }
                }
            }
        }
    }

    /**
     * Page URLs and child-sitemap URLs of a sitemap or sitemap index.
     *
     * @return array{0: string[]|null, 1: string[]} [null, []] when the body is not a sitemap
     */
    private function parseSitemap(string $body): array
    {
        if ($body === '' || stripos($body, '<!ENTITY') !== false) {
            return [null, []];
        }
        $previous = libxml_use_internal_errors(true);
        try {
            $xml = simplexml_load_string($body, \SimpleXMLElement::class, LIBXML_NONET | LIBXML_NOCDATA);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
        if (!$xml instanceof \SimpleXMLElement || !in_array($xml->getName(), ['urlset', 'sitemapindex'], true)) {
            return [null, []];
        }
        $locs = static function (string $parent) use ($xml): array {
            $out = [];
            foreach ($xml->xpath('/*/*[local-name()="' . $parent . '"]/*[local-name()="loc"]') ?: [] as $loc) {
                $value = trim((string) $loc);
                if ($value !== '') {
                    $out[] = $value;
                }
            }
            return $out;
        };

        return [$locs('url'), $locs('sitemap')];
    }

    /**
     * IMP-7: every seeded or explicit URL of a job with what happened to it:
     * fetched, failed (with the reason), skipped (with the reason) or still queued.
     *
     * @return array{pages: array<int, array{url:string, origin:string, status:string, reason:string}>, sitemaps: array<string, array>, counts: array<string,int>}
     */
    public function importJobInventory(string $id): array
    {
        $job = $this->loadJob($id);
        $pages = array_values((array) ($job['inventory'] ?? []));
        $counts = ['fetched' => 0, 'failed' => 0, 'skipped' => 0, 'queued' => 0];
        foreach ($pages as $row) {
            $counts[$row['status']] = ($counts[$row['status']] ?? 0) + 1;
        }

        return ['pages' => $pages, 'sitemaps' => (array) ($job['sitemaps'] ?? []), 'counts' => $counts];
    }

    /** Unfinished crawl jobs, newest first (for the Manager's Resume list). */
    public function unfinishedImportJobs(): array
    {
        $jobs = [];
        foreach (glob($this->importJobsPath() . '/*.json') ?: [] as $file) {
            $job = json_decode((string) file_get_contents($file), true);
            if (is_array($job) && empty($job['done'])) {
                $jobs[] = [
                    'id' => (string) $job['id'],
                    'start_url' => (string) $job['start_url'],
                    'updated_at' => (string) ($job['updated_at'] ?? ''),
                    'saved' => count((array) ($job['saved'] ?? [])),
                    'queued' => count((array) ($job['queue'] ?? [])),
                ];
            }
        }
        usort($jobs, static fn(array $a, array $b): int => strcmp($b['id'], $a['id']));
        return $jobs;
    }

    public function discardImportJob(string $id): void
    {
        $this->assertImportId($id);
        @unlink($this->importJobsPath() . '/' . $id . '.json');
    }

    private function saveJobProgress(string $id, ?string $url): void
    {
        $this->assertImportId($id);
        $file = $this->importJobsPath() . '/' . $id . '.progress';
        if ($url === null) {
            @unlink($file);
            return;
        }
        Filesystem::ensureDirectory($this->importJobsPath());
        @file_put_contents($file, $url, LOCK_EX);
    }

    private function loadJobProgress(string $id): ?string
    {
        $file = $this->importJobsPath() . '/' . $id . '.progress';
        $url = is_file($file) ? trim((string) file_get_contents($file)) : '';
        return $url !== '' ? $url : null;
    }

    /**
     * The page's declared canonical URL (rel=canonical, else og:url) when it is on
     * the source site. A canonical that sends every page to the homepage (a
     * common SEO-plugin misconfiguration) is ignored.
     */
    private function canonicalHrefFor(string $html, string $pageUrl, array $sourceHosts): ?string
    {
        $href = null;
        if (preg_match_all('/<link\b[^>]*>/i', $html, $links) > 0) {
            foreach ($links[0] as $tag) {
                if (preg_match('/\brel\s*=\s*["\']?[^"\'>]*\bcanonical\b/i', $tag) === 1 && preg_match('/\bhref\s*=\s*(["\'])(.*?)\1/i', $tag, $m) === 1) {
                    $href = $m[2];
                    break;
                }
            }
        }
        if ($href === null && preg_match('/<meta\b[^>]*\bproperty\s*=\s*["\']og:url["\'][^>]*>/i', $html, $meta) === 1
            && preg_match('/\bcontent\s*=\s*(["\'])(.*?)\1/i', $meta[0], $m) === 1) {
            $href = $m[2];
        }
        if ($href === null) {
            return null;
        }

        $absolute = $this->absolutizeUrl($href, $pageUrl);
        if ($absolute === null || !$this->hostMatches($sourceHosts, strtolower((string) parse_url($absolute, PHP_URL_HOST)))) {
            return null;
        }
        $canonicalPath = (string) (parse_url($absolute, PHP_URL_PATH) ?: '/');
        $pagePath = (string) (parse_url($pageUrl, PHP_URL_PATH) ?: '/');
        if (trim($canonicalPath, '/') === '' && trim($pagePath, '/') !== '') {
            return null;
        }

        return $absolute;
    }

    /** A static redirect page at $fromPath pointing at the page saved at $toPath. */
    private function writePageRedirectStub(string $fromPath, string $toPath, bool $overwrite): bool
    {
        $target = $this->pageRoot() . '/' . $fromPath;
        if ($fromPath === $toPath || (!$overwrite && is_file($target))) {
            return false;
        }

        $toUrl = $toPath === 'index.html' ? '/' : '/' . (str_ends_with($toPath, '/index.html') ? substr($toPath, 0, -strlen('index.html')) : $toPath);
        $html = '<!doctype html><html><head><meta charset="utf-8">'
            . '<!-- WYSITE:REDIRECT to="' . h($toPath) . '" -->'
            . '<link rel="canonical" href="' . h($toUrl) . '">'
            . '<meta http-equiv="refresh" content="0; url=' . h($toUrl) . '">'
            . '<title>Redirecting</title></head><body>'
            . '<p><a href="' . h($toUrl) . '">This page moved</a></p>'
            . '</body></html>';
        Filesystem::writeSitePage($target, $html);

        return true;
    }

    /** Server-level redirect for an alias URL with a query string (?p=123). */
    private function recordAliasRedirect(array &$queryRedirects, string $aliasUrl, string $targetPath): void
    {
        $query = (string) parse_url($aliasUrl, PHP_URL_QUERY);
        if ($query !== '') {
            $queryRedirects[] = ['path' => (string) (parse_url($aliasUrl, PHP_URL_PATH) ?: '/'), 'query' => $query, 'target' => $targetPath];
        }
    }

    private function importJobsPath(): string
    {
        return $this->editPath . '/storage/import-jobs';
    }

    private function loadJob(string $id): array
    {
        $this->assertImportId($id);
        $file = $this->importJobsPath() . '/' . $id . '.json';
        $job = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
        if (!is_array($job)) {
            throw new RuntimeException('That import job no longer exists.');
        }

        return $job;
    }

    private function saveJob(string $id, array $state): void
    {
        $this->assertImportId($id);
        Filesystem::atomicWrite(
            $this->importJobsPath() . '/' . $id . '.json',
            (string) json_encode($state, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE),
            0600
        );
    }

    /**
     * WP-6: remember query-string source URLs (?p=123, ?page_id=45) and the files
     * they were saved to, so a redirect map can send old links to the new pages.
     */
    public function recordQueryRedirects(array $redirects): void
    {
        if ($redirects === []) {
            return;
        }

        $file = $this->editPath . '/storage/import-redirects.local.json';
        Filesystem::withLock($file, function () use ($file, $redirects): void {
            $current = is_file($file) ? json_decode((string) file_get_contents($file), true) : [];
            $current = is_array($current) ? $current : [];
            foreach ($redirects as $redirect) {
                if (is_array($redirect) && isset($redirect['query'], $redirect['target'])) {
                    $current[(string) ($redirect['path'] ?? '/') . '?' . $redirect['query']] = $redirect;
                }
            }
            Filesystem::atomicWrite($file, (string) json_encode($current, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), 0600);
        });
    }

    /** @return array<int, array{path:string, query:string, target:string}> */
    public function queryRedirects(): array
    {
        $file = $this->editPath . '/storage/import-redirects.local.json';
        $data = is_file($file) ? json_decode((string) file_get_contents($file), true) : [];
        return array_values(is_array($data) ? $data : []);
    }

    /**
     * Localize imported output (base-relative URLs, relative <base>). Only files
     * the importer created are touched: $paths (root-relative) when given, else
     * every file in the import manifest plus mirrored CSS. Managed pages are left
     * to SiteGenerator, and other applications' files in the web root are never
     * read or rewritten (SEC-5).
     *
     * @param string[]|null $paths
     */
    public function relocalizeImportedOutput(?array $paths = null): array
    {
        $pages = 0;
        $stylesheets = 0;

        if ($paths === null) {
            $paths = array_merge($this->importedFiles(), $this->mirroredFiles(['css']));
        }

        foreach (array_unique($paths) as $rel) {
            $rel = ltrim(str_replace('\\', '/', (string) $rel), '/');
            $full = $this->rootPath . '/' . $rel;
            if ($rel === '' || str_starts_with($rel, 'edit/') || str_contains($rel, '..') || !is_file($full)) {
                continue;
            }

            $ext = strtolower((string) pathinfo($rel, PATHINFO_EXTENSION));

            if (in_array($ext, ['html', 'htm'], true)) {
                $html = (string) file_get_contents($full);
                if (str_contains($html, 'WYSITE:BEGIN')) {
                    continue; // managed page — SiteGenerator owns its localization
                }
                $localized = UrlLocalizer::localizeHtml($html, $rel, '/', $this->cleanFlatUrls());
                if ($localized !== $html) {
                    Filesystem::writeSitePage($full, $localized);
                    $pages++;
                }
                continue;
            }

            if ($ext === 'css' && str_starts_with($rel, 'assets/imported/')) {
                $css = (string) file_get_contents($full);
                $localized = UrlLocalizer::localizeCssUrls($css, dirname($rel));
                if ($localized !== $css) {
                    Filesystem::writeSitePage($full, $localized);
                    $stylesheets++;
                }
            }
        }

        return ['pages' => $pages, 'stylesheets' => $stylesheets];
    }

    /** Localize HTML pages stored under $base (staging), by their site path. */
    private function relocalizePages(string $base, array $paths): int
    {
        $count = 0;
        foreach (array_unique($paths) as $rel) {
            $rel = ltrim((string) $rel, '/');
            $full = $base . '/' . $rel;
            if ($rel === '' || str_contains($rel, '..') || preg_match('/\.html?$/i', $rel) !== 1 || !is_file($full)) {
                continue;
            }
            $html = (string) file_get_contents($full);
            $localized = UrlLocalizer::localizeHtml($html, $rel, '/', $this->cleanFlatUrls());
            if ($localized !== $html) {
                Filesystem::atomicWrite($full, $localized);
                $count++;
            }
        }

        return $count;
    }

    /**
     * Root-relative paths of mirrored files under assets/imported/ with one of
     * $extensions.
     *
     * @param string[] $extensions
     * @return string[]
     */
    private function mirroredFiles(array $extensions): array
    {
        $base = $this->rootPath . '/assets/imported';
        if (!is_dir($base)) {
            return [];
        }

        $files = [];
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($base, \FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            if ($file->isFile() && in_array(strtolower((string) pathinfo($file->getFilename(), PATHINFO_EXTENSION)), $extensions, true)) {
                $files[] = ltrim(substr(str_replace('\\', '/', $file->getPathname()), strlen($this->rootPath)), '/');
            }
        }

        return $files;
    }

    /**
     * Managed pages (they carry WYSITE markers), found by scanning HTML files
     * under the root. Only read here; callers decide what to write.
     *
     * @return string[]
     */
    private function managedPageFiles(): array
    {
        $files = [];
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveCallbackFilterIterator(
                new \RecursiveDirectoryIterator($this->rootPath, \FilesystemIterator::SKIP_DOTS),
                function (\SplFileInfo $file): bool {
                    $rel = ltrim(substr(str_replace('\\', '/', $file->getPathname()), strlen($this->rootPath)), '/');
                    return !str_starts_with($file->getFilename(), '.') && $rel !== 'edit' && $rel !== 'assets';
                }
            )
        );
        foreach ($iterator as $file) {
            if (!$file->isFile() || !in_array(strtolower((string) pathinfo($file->getFilename(), PATHINFO_EXTENSION)), ['html', 'htm'], true)) {
                continue;
            }
            $head = (string) @file_get_contents($file->getPathname(), false, null, 0, 4096);
            if (str_contains($head, 'WYSITE:')) {
                $files[] = ltrim(substr(str_replace('\\', '/', $file->getPathname()), strlen($this->rootPath)), '/');
            }
        }

        return $files;
    }

    public function importAssetUrls(array $urls): array
    {
        $this->bytesUsed = 0;
        $this->refreshExecutionBudget();

        $assetMap = [];
        $assetsSaved = [];
        $assetsFailed = [];
        $urlToLocalPath = [];

        foreach ($this->normalizeAssetUrlList($urls) as $url) {
            try {
                $host = strtolower((string) parse_url($url, PHP_URL_HOST));
                $localPath = $this->mirrorAsset($url, $this->equivalentHosts($host), $assetMap, $assetsSaved, $assetsFailed);
                if ($localPath !== null) {
                    $urlToLocalPath[$this->withoutFragment($url)] = $localPath;
                }
            } catch (RuntimeException $error) {
                $assetsFailed[$url] = $url . ' - ' . $error->getMessage();
            }
        }

        return [
            'assets_saved' => array_keys($assetsSaved),
            'assets_failed' => array_values($assetsFailed),
            'asset_permissions_fixed' => $this->normalizeImportedAssetPermissions(),
            'updated_files' => $this->rewriteImportedAssetReferences($urlToLocalPath),
        ];
    }

    /**
     * Remember which root files the crawler created (import-manifest.local.json),
     * so "Delete all pages" can remove them without touching other apps' HTML.
     */
    private function recordImportedFiles(array $paths): void
    {
        $manifest = $this->editPath . '/storage/import-manifest.local.json';
        Filesystem::withLock($manifest, function () use ($manifest, $paths): void {
            $current = is_file($manifest) ? json_decode((string) file_get_contents($manifest), true) : [];
            $current = is_array($current) ? $current : [];
            foreach ($paths as $path) {
                if (is_string($path) && $path !== '') {
                    $current[$path] = gmdate('c');
                }
            }
            ksort($current);
            Filesystem::atomicWrite($manifest, (string) json_encode($current, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), 0600);
        });
    }

    /** Remember the crawled site's hostnames for the migration report (WP-4). */
    public function recordImportSource(array $hosts): void
    {
        $path = $this->editPath . '/storage/import-sources.local.json';
        $current = is_file($path) ? json_decode((string) file_get_contents($path), true) : [];
        $current = is_array($current) ? $current : [];
        $merged = array_values(array_unique(array_merge($current, array_map('strtolower', $hosts))));
        Filesystem::atomicWrite($path, (string) json_encode($merged, JSON_PRETTY_PRINT), 0600);
    }

    /** @return string[] hostnames of sites imported so far */
    public function importedSourceHosts(): array
    {
        $path = $this->editPath . '/storage/import-sources.local.json';
        $data = is_file($path) ? json_decode((string) file_get_contents($path), true) : [];
        return is_array($data) ? array_values(array_filter($data, 'is_string')) : [];
    }

    /** @return string[] root-relative paths the crawler created that still exist */
    public function importedFiles(): array
    {
        $manifest = $this->editPath . '/storage/import-manifest.local.json';
        $data = is_file($manifest) ? json_decode((string) file_get_contents($manifest), true) : [];
        return array_values(array_filter(
            array_keys(is_array($data) ? $data : []),
            fn(string $path): bool => is_file($this->rootPath . '/' . $path)
        ));
    }

    private function countWordPressContentAssetPaths(array $assetsSaved): int
    {
        $count = 0;
        foreach (array_keys($assetsSaved) as $path) {
            if (is_string($path) && str_contains($path, '/wp-content/')) {
                $count++;
            }
        }

        return $count;
    }

    private function makePublicFile(string $path): void
    {
        @chmod($path, 0644);
    }

    private function normalizeImportedAssetPermissions(): array
    {
        $base = $this->rootPath . '/assets/imported';
        $fixedFiles = 0;
        $fixedDirectories = 0;

        if (!is_dir($base)) {
            return ['files' => 0, 'directories' => 0];
        }

        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($base, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::SELF_FIRST
        );

        foreach ($iterator as $item) {
            $path = $item->getPathname();
            $mode = @fileperms($path);
            if (!is_int($mode)) {
                continue;
            }

            if ($item->isDir()) {
                if (($mode & 0755) !== 0755 && @chmod($path, 0755)) {
                    $fixedDirectories++;
                }
                continue;
            }

            if ($item->isFile() && ($mode & 0644) !== 0644 && @chmod($path, 0644)) {
                $fixedFiles++;
            }
        }

        return ['files' => $fixedFiles, 'directories' => $fixedDirectories];
    }

    private function applyTemplateRole(DOMDocument $dom, DOMElement $element, string $role): void
    {
        match ($role) {
            'main-menu' => $this->replaceOuterHtml($dom, $element, $this->markerHtml('main-menu', 'menu', 'Main Menu', '{{MAIN_MENU}}')),
            'page-content' => $this->replaceInnerHtml($dom, $element, $this->markerHtml('page-content', 'page', 'Page Content', '{{PAGE_CONTENT_BLOCK}}')),
            'blog-post-content' => $this->replaceInnerHtml($dom, $element, $this->markerHtml('blog-post-content', 'blog-post', 'Blog Post Content', '{{BLOG_POST_CONTENT}}') . "\n{{TAG_LINKS}}"),
            'blog-index-content' => $this->replaceInnerHtml($dom, $element, $this->markerHtml('blog-index-content', 'blog', 'Blog Index Intro', '{{BLOG_INDEX_CONTENT}}')),
            'blog-items' => $this->replaceInnerHtml($dom, $element, '{{BLOG_ITEMS}}'),
            default => null,
        };
    }

    private function markerHtml(string $name, string $type, string $label, string $token): string
    {
        return '<!-- WYSITE:BEGIN name="' . h($name) . '" type="' . h($type) . '" label="' . h($label) . "\" -->\n" .
            $token . "\n" .
            '<!-- WYSITE:END name="' . h($name) . '" -->';
    }

    private function prepareTemplateDocument(DOMDocument $dom, string $kind): void
    {
        $html = $dom->documentElement;
        if (!$html instanceof DOMElement) {
            throw new RuntimeException('Imported template source has no document element.');
        }

        $head = $dom->getElementsByTagName('head')->item(0);
        if (!$head instanceof DOMElement) {
            $head = $dom->createElement('head');
            $html->insertBefore($head, $html->firstChild);
        }

        $body = $dom->getElementsByTagName('body')->item(0);
        if ($body instanceof DOMElement) {
            $existingClass = trim($body->getAttribute('class'));
            $body->setAttribute('class', trim('{{BODY_CLASS}} ' . $existingClass));
        }

        $this->removeExistingWysiteMeta($head);
        $head->insertBefore($dom->createComment($this->metaCommentText($kind)), $head->firstChild);
        $this->upsertTitle($dom, $head);
        $this->upsertDescription($dom, $head);

        if (!str_contains($dom->saveHTML() ?: '', '{{THEME_CSS_HREF}}')) {
            $link = $dom->createElement('link');
            $link->setAttribute('rel', 'stylesheet');
            $link->setAttribute('href', '{{THEME_CSS_HREF}}');
            $head->appendChild($link);
        }

        if ($body instanceof DOMElement && !str_contains($dom->saveHTML($body) ?: '', '{{WYSITE_PUBLIC_BRIDGE}}')) {
            $body->appendChild($dom->createTextNode("\n{{WYSITE_PUBLIC_BRIDGE}}\n"));
        }
    }

    private function removeExistingWysiteMeta(DOMElement $head): void
    {
        $remove = [];
        foreach ($head->childNodes as $child) {
            if ($child->nodeType === XML_COMMENT_NODE && str_contains((string) $child->nodeValue, 'WYSITE:META')) {
                $remove[] = $child;
            }
        }

        foreach ($remove as $child) {
            $head->removeChild($child);
        }
    }

    private function metaCommentText(string $kind): string
    {
        return match ($kind) {
            'blog-post' => ' WYSITE:META title="{{TITLE}}" kind="blog-post" date="{{DATE}}" excerpt="{{EXCERPT}}" hashtags="{{HASHTAGS}}" ',
            'blog' => ' WYSITE:META title="{{TITLE}}" kind="blog" excerpt="{{EXCERPT}}" tag="{{TAG}}" ',
            'home' => ' WYSITE:META title="{{TITLE}}" kind="home" excerpt="{{EXCERPT}}" ',
            default => ' WYSITE:META title="{{TITLE}}" kind="page" excerpt="{{EXCERPT}}" ',
        };
    }

    private function upsertTitle(DOMDocument $dom, DOMElement $head): void
    {
        $title = $head->getElementsByTagName('title')->item(0);
        if (!$title instanceof DOMElement) {
            $title = $dom->createElement('title');
            $head->appendChild($title);
        }

        while ($title->firstChild) {
            $title->removeChild($title->firstChild);
        }
        $title->appendChild($dom->createTextNode('{{TITLE}} | {{SITE_NAME}}'));
    }

    private function upsertDescription(DOMDocument $dom, DOMElement $head): void
    {
        $description = null;
        foreach ($head->getElementsByTagName('meta') as $meta) {
            if ($meta instanceof DOMElement && strtolower($meta->getAttribute('name')) === 'description') {
                $description = $meta;
                break;
            }
        }

        if (!$description instanceof DOMElement) {
            $description = $dom->createElement('meta');
            $description->setAttribute('name', 'description');
            $head->appendChild($description);
        }

        $description->setAttribute('content', '{{EXCERPT}}');
    }

    private function assertTemplateHasRequiredTokens(string $kind, string $html): void
    {
        $required = match ($kind) {
            'blog-post' => ['{{TITLE}}', '{{EXCERPT}}', '{{DATE}}', '{{HASHTAGS}}', '{{THEME_CSS_HREF}}', '{{WYSITE_PUBLIC_BRIDGE}}', '{{MAIN_MENU}}', '{{BLOG_POST_CONTENT}}', '{{TAG_LINKS}}'],
            'blog' => ['{{TITLE}}', '{{EXCERPT}}', '{{TAG}}', '{{THEME_CSS_HREF}}', '{{WYSITE_PUBLIC_BRIDGE}}', '{{MAIN_MENU}}', '{{BLOG_INDEX_CONTENT}}', '{{BLOG_ITEMS}}'],
            default => ['{{TITLE}}', '{{EXCERPT}}', '{{THEME_CSS_HREF}}', '{{WYSITE_PUBLIC_BRIDGE}}', '{{MAIN_MENU}}', '{{PAGE_CONTENT_BLOCK}}'],
        };

        foreach ($required as $token) {
            if (!str_contains($html, $token)) {
                throw new RuntimeException('The generated template is missing ' . $token . '. Select the required sections again.');
            }
        }
    }

    private function assertRequiredSelections(string $kind, array $selections): void
    {
        foreach ($this->templateRoles($kind) as $role) {
            if (!empty($role['required']) && empty($selections[$role['id']])) {
                throw new RuntimeException('Select a section for "' . $role['label'] . '" before saving the template.');
            }
        }
    }

    private function isKnownRole(string $kind, string $role): bool
    {
        foreach ($this->templateRoles($kind) as $definition) {
            if ($definition['id'] === $role) {
                return true;
            }
        }

        return false;
    }

    private function fetchHtml(string $url): array
    {
        $this->refreshExecutionBudget();

        $url = $this->normalizeHttpUrl($url);
        $response = $this->fetchUrlBody(
            $url,
            self::HTML_FETCH_TIMEOUT_SECONDS,
            self::MAX_HTML_BYTES,
            "Accept: text/html,application/xhtml+xml\r\n"
        );

        $contentType = strtolower(trim(explode(';', $response['content_type'])[0] ?? ''));
        if ($contentType !== '' && !in_array($contentType, ['text/html', 'application/xhtml+xml'], true)) {
            throw new RuntimeException('Skipping non-HTML response from ' . $url . ' (' . $contentType . ').');
        }

        $html = $response['body'];
        if ($html === '') {
            throw new RuntimeException('Unable to fetch ' . $url . '.');
        }

        return [
            'url' => $url,
            'html' => $html,
        ];
    }

    private function fetchImportableDocument(string $url): array
    {
        $this->refreshExecutionBudget();

        $url = $this->normalizeHttpUrl($url);
        if (isset($this->pageCache[$url])) {
            $cached = $this->pageCache[$url];
            unset($this->pageCache[$url]);
            if (isset($cached['error'])) {
                throw new RuntimeException((string) $cached['error']);
            }
            $response = $cached['response'];
        } else {
            $response = $this->fetchUrlBody(
                $url,
                self::HTML_FETCH_TIMEOUT_SECONDS,
                self::MAX_HTML_BYTES,
                "Accept: text/html,application/xhtml+xml,application/rss+xml,application/atom+xml,application/xml,text/xml,application/json,text/plain;q=0.9,*/*;q=0.1\r\n"
            );
        }

        $body = (string) $response['body'];
        if ($body === '') {
            throw new RuntimeException('Unable to fetch ' . $url . '.');
        }

        $contentType = (string) $response['content_type'];
        if (!$this->isHtmlDocumentUrl($url, $contentType) && !$this->isImportableStaticDocument($url, $contentType)) {
            throw new RuntimeException('Non-document response should be mirrored as an asset from ' . $url . ' (' . ($this->normalizedContentType($contentType) ?: 'unknown content type') . ').');
        }

        return [
            'url' => $url,
            'body' => $body,
            'content_type' => $contentType,
        ];
    }

    private function normalizeHttpUrl(string $url): string
    {
        $url = trim($url);
        if ($url === '') {
            throw new RuntimeException('Enter a URL to import.');
        }

        if (!preg_match('/^https?:\/\//i', $url)) {
            $url = 'https://' . ltrim($url, '/');
        }

        $parts = parse_url($url);
        if (!is_array($parts) || empty($parts['scheme']) || empty($parts['host']) || !in_array(strtolower((string) $parts['scheme']), ['http', 'https'], true)) {
            throw new RuntimeException('Only http and https URLs can be imported.');
        }

        return $url;
    }

    /**
     * IMP-8: collect the page's asset URLs (a dry rewrite), download the unknown
     * ones as one batch, then rewrite for real; the rewrite finds each download
     * waiting instead of fetching it.
     */
    private function rewriteImportedHtmlReferences(
        string $html,
        string $pageUrl,
        array $sourceHosts,
        array &$assetMap,
        array &$assetsSaved,
        array &$assetsFailed,
        array &$nonEssentialSkipped
    ): array {
        $own = [];
        if (!$this->collecting && $this->parallelDownloads) {
            $this->collecting = true;
            $this->collected = [];
            try {
                $map = $assetMap;
                $saved = $assetsSaved;
                $failed = $assetsFailed;
                $skipped = $nonEssentialSkipped;
                $this->rewriteHtmlReferencesPass($html, $pageUrl, $sourceHosts, $map, $saved, $failed, $skipped);
            } catch (\Throwable) {
                // the real pass reports whatever is wrong
            } finally {
                $this->collecting = false;
            }
            $urls = array_keys($this->collected);
            $this->collected = [];
            if (count($urls) >= 2) {
                $own = $this->downloadAssetBatch($urls);
                $this->prefetched = $own + $this->prefetched;
            }
        }
        try {
            return $this->rewriteHtmlReferencesPass($html, $pageUrl, $sourceHosts, $assetMap, $assetsSaved, $assetsFailed, $nonEssentialSkipped);
        } finally {
            foreach (array_keys($own) as $key) {
                if (isset($this->prefetched[$key])) {
                    if (isset($this->prefetched[$key]['asset']['path'])) {
                        @unlink((string) $this->prefetched[$key]['asset']['path']);
                    }
                    unset($this->prefetched[$key]);
                }
            }
        }
    }

    public function setParallelDownloads(bool $enabled): void
    {
        $this->parallelDownloads = $enabled;
    }

    private function discardPrefetched(): void
    {
        foreach ($this->prefetched as $entry) {
            if (isset($entry['asset']['path'])) {
                @unlink((string) $entry['asset']['path']);
            }
        }
        $this->prefetched = [];
    }

    private function rewriteHtmlReferencesPass(
        string $html,
        string $pageUrl,
        array $sourceHosts,
        array &$assetMap,
        array &$assetsSaved,
        array &$assetsFailed,
        array &$nonEssentialSkipped
    ): array {
        $dom = $this->loadHtmlDocument($html, $pageUrl);
        $baseUrl = $this->documentBaseUrl($dom, $pageUrl);
        $pageLinks = [];

        foreach (['a' => 'href', 'area' => 'href', 'form' => 'action'] as $tag => $attribute) {
            foreach ($dom->getElementsByTagName($tag) as $element) {
                if ($element instanceof DOMElement) {
                    $this->rewriteUrlAttribute($element, $attribute, 'page', $baseUrl, $sourceHosts, $assetMap, $assetsSaved, $assetsFailed, $pageLinks, $nonEssentialSkipped);
                }
            }
        }

        // IMP-1: one file per image; elements handled here skip the per-URL pass.
        $collapsed = new \SplObjectStorage();
        if ($this->imageVariants() === 'largest') {
            foreach (['img', 'source'] as $tag) {
                foreach ($dom->getElementsByTagName($tag) as $element) {
                    if ($element instanceof DOMElement && $this->collapseImageVariants($element, $baseUrl, $sourceHosts, $assetMap, $assetsSaved, $assetsFailed)) {
                        $collapsed->attach($element);
                    }
                }
            }
        }

        foreach ([
            ['script', 'src'],
            ['img', 'src'],
            ['source', 'src'],
            ['video', 'src'],
            ['audio', 'src'],
            ['track', 'src'],
            ['embed', 'src'],
            ['input', 'src'],
            ['video', 'poster'],
            ['object', 'data'],
        ] as [$tag, $attribute]) {
            if ($tag === 'script' && $this->jobKeepsScripts === false) {
                continue; // IMP-2: the sanitizer removes these tags, so don't download them
            }
            foreach ($dom->getElementsByTagName($tag) as $element) {
                if ($element instanceof DOMElement && !$collapsed->contains($element)) {
                    $this->rewriteUrlAttribute($element, $attribute, 'asset', $baseUrl, $sourceHosts, $assetMap, $assetsSaved, $assetsFailed, $pageLinks, $nonEssentialSkipped);
                }
            }
        }

        foreach ($dom->getElementsByTagName('iframe') as $element) {
            if ($element instanceof DOMElement) {
                $this->rewriteUrlAttribute($element, 'src', 'page', $baseUrl, $sourceHosts, $assetMap, $assetsSaved, $assetsFailed, $pageLinks, $nonEssentialSkipped);
            }
        }

        $wordPressOnlyLinks = [];
        foreach ($dom->getElementsByTagName('link') as $element) {
            if (!$element instanceof DOMElement || !$element->hasAttribute('href')) {
                continue;
            }

            $absoluteHref = $this->absolutizeUrl($element->getAttribute('href'), $baseUrl, false);
            $absoluteHost = is_string($absoluteHref) ? strtolower((string) parse_url($absoluteHref, PHP_URL_HOST)) : '';
            $rel = strtolower($element->getAttribute('rel'));
            if ($this->isWordPressOnlyHeadLink($element, $rel, $absoluteHref, $absoluteHost, $sourceHosts)) {
                // REST/RSD/oEmbed/shortlink discovery links only work against the
                // WordPress server; on the static copy they just point back at it.
                $wordPressOnlyLinks[] = $element;
                continue;
            }
            if ($this->jobKeepsScripts === false
                && (str_contains($rel, 'modulepreload') || (str_contains($rel, 'preload') && strtolower($element->getAttribute('as')) === 'script'))) {
                continue; // IMP-2
            }
            if (preg_match('/\b(canonical|alternate|archives|index)\b/', $rel) === 1) {
                $mode = 'page';
            } elseif (preg_match('/\b(stylesheet|icon|apple-touch-icon|manifest|preload|modulepreload)\b/', $rel) === 1) {
                $mode = 'asset';
            } elseif (is_string($absoluteHref) && $this->hostMatches($sourceHosts, $absoluteHost) && $this->isNonEssentialWordPressUrl($absoluteHref)) {
                $mode = 'page';
            } else {
                continue;
            }

            $this->rewriteUrlAttribute($element, 'href', $mode, $baseUrl, $sourceHosts, $assetMap, $assetsSaved, $assetsFailed, $pageLinks, $nonEssentialSkipped);
        }
        foreach ($wordPressOnlyLinks as $element) {
            $element->parentNode?->removeChild($element);
        }

        foreach (['img', 'source'] as $tag) {
            foreach ($dom->getElementsByTagName($tag) as $element) {
                if ($element instanceof DOMElement && $element->hasAttribute('srcset') && !$collapsed->contains($element)) {
                    $element->setAttribute(
                        'srcset',
                        $this->rewriteSrcset($element->getAttribute('srcset'), $baseUrl, $sourceHosts, $assetMap, $assetsSaved, $assetsFailed)
                    );
                }
            }
        }

        foreach ($dom->getElementsByTagName('*') as $element) {
            if ($element instanceof DOMElement && $element->hasAttribute('style')) {
                $element->setAttribute(
                    'style',
                    $this->rewriteCssReferences($element->getAttribute('style'), $baseUrl, $sourceHosts, $assetMap, $assetsSaved, $assetsFailed)
                );
            }
        }

        foreach ($dom->getElementsByTagName('style') as $element) {
            if (!$element instanceof DOMElement) {
                continue;
            }

            $css = $element->textContent;
            while ($element->firstChild) {
                $element->removeChild($element->firstChild);
            }
            $element->appendChild($dom->createTextNode($this->rewriteCssReferences($css, $baseUrl, $sourceHosts, $assetMap, $assetsSaved, $assetsFailed)));
        }

        $this->rewriteGenericElementUrlAttributes($dom, $baseUrl, $sourceHosts, $assetMap, $assetsSaved, $assetsFailed, $nonEssentialSkipped, $pageLinks);
        if ($this->jobKeepsScripts !== false) {
            $this->rewriteInlineScriptUrlReferences($dom, $baseUrl, $sourceHosts, $assetMap, $assetsSaved, $assetsFailed, $nonEssentialSkipped, $pageLinks);
        }
        $this->removeBaseElements($dom);
        $outputHtml = $this->stripDomEncodingHack($dom->saveHTML() ?: $html);
        $links = array_keys($pageLinks);
        unset($dom);

        return [
            'html' => $outputHtml,
            'links' => $links,
        ];
    }

    private function rewriteUrlAttribute(
        DOMElement $element,
        string $attribute,
        string $mode,
        string $baseUrl,
        array $sourceHosts,
        array &$assetMap,
        array &$assetsSaved,
        array &$assetsFailed,
        array &$pageLinks,
        array &$nonEssentialSkipped
    ): void {
        if (!$element->hasAttribute($attribute)) {
            return;
        }

        $rawUrl = $element->getAttribute($attribute);
        $effectiveMode = $mode;
        if ($mode === 'page' && ($element->hasAttribute('download') || $this->isLikelyDownloadUrl($rawUrl))) {
            $effectiveMode = 'asset';
        }

        $rewritten = $this->rewriteReferencedUrl(
            $rawUrl,
            $baseUrl,
            $effectiveMode,
            $sourceHosts,
            $assetMap,
            $assetsSaved,
            $assetsFailed,
            $pageLinks,
            $nonEssentialSkipped
        );

        if ($rewritten !== null) {
            $element->setAttribute($attribute, $rewritten);
        }
    }

    private function rewriteReferencedUrl(
        string $rawUrl,
        string $baseUrl,
        string $mode,
        array $sourceHosts,
        array &$assetMap,
        array &$assetsSaved,
        array &$assetsFailed,
        array &$pageLinks,
        array &$nonEssentialSkipped
    ): ?string {
        $absoluteUrl = $this->absolutizeUrl($rawUrl, $baseUrl, false);
        if ($absoluteUrl === null) {
            return null;
        }

        $parts = parse_url($absoluteUrl);
        if (!is_array($parts) || empty($parts['host'])) {
            return null;
        }

        $host = strtolower((string) $parts['host']);
        $path = (string) ($parts['path'] ?? '/');

        if ($mode === 'page' && $this->isLikelyDownloadUrl($absoluteUrl)) {
            $assetPath = $this->mirrorAsset($absoluteUrl, $sourceHosts, $assetMap, $assetsSaved, $assetsFailed);
            return $assetPath !== null ? '/' . $assetPath . $this->fragmentSuffix($absoluteUrl) : null;
        }

        if ($mode === 'page') {
            if (!$this->hostMatches($sourceHosts, $host)) {
                return null;
            }

            if ($this->isNonEssentialWordPressUrl($absoluteUrl)) {
                $this->recordSkippedUrl($nonEssentialSkipped, $absoluteUrl, 'Skipped WordPress-specific endpoint.');
                return null;
            }

            if ($this->isWordPressContentUrl($absoluteUrl)) {
                $assetPath = $this->mirrorAsset($absoluteUrl, $sourceHosts, $assetMap, $assetsSaved, $assetsFailed);
                return $assetPath !== null ? '/' . $assetPath . $this->fragmentSuffix($absoluteUrl) : null;
            }

            if ($this->isImportableStaticDocument($absoluteUrl, '')) {
                $pageLinks[$this->withoutFragment($absoluteUrl)] = true;
                return $this->localUrlForDocumentUrl($absoluteUrl);
            }

            if ($this->looksLikeHtmlPage($path)) {
                $pageLinks[$this->withoutFragment($absoluteUrl)] = true;
                return $this->localUrlForPageUrl($absoluteUrl);
            }

            $assetPath = $this->mirrorAsset($absoluteUrl, $sourceHosts, $assetMap, $assetsSaved, $assetsFailed);
            return $assetPath !== null ? '/' . $assetPath . $this->fragmentSuffix($absoluteUrl) : null;
        }

        $assetPath = $this->mirrorAsset($absoluteUrl, $sourceHosts, $assetMap, $assetsSaved, $assetsFailed);
        return $assetPath !== null ? '/' . $assetPath . $this->fragmentSuffix($absoluteUrl) : null;
    }

    /** The un-suffixed original of a WordPress sized image URL (name-300x200.jpg, name-scaled.jpg), or null. */
    private function wordPressOriginalUrl(string $url): ?string
    {
        $parts = parse_url($url);
        $path = is_array($parts) ? (string) ($parts['path'] ?? '') : '';
        if (!is_array($parts) || empty($parts['host']) || preg_match('~^(.*)-(?:\d{1,5}x\d{1,5}|scaled)(\.[A-Za-z0-9]{2,5})$~', $path, $m) !== 1) {
            return null;
        }

        return ($parts['scheme'] ?? 'https') . '://' . $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '')
            . $m[1] . $m[2] . (isset($parts['query']) ? '?' . $parts['query'] : '');
    }

    private function imageCandidateWidth(string $url, string $descriptor): int
    {
        if (preg_match('/^(\d+)w$/i', $descriptor, $m) === 1) {
            return (int) $m[1];
        }
        if (preg_match('/^(\d+(?:\.\d+)?)x$/i', $descriptor, $m) === 1) {
            return (int) round((float) $m[1] * 1000);
        }
        $path = (string) parse_url($url, PHP_URL_PATH);
        if (preg_match('~-(\d{1,5})x\d{1,5}\.[A-Za-z0-9]{2,5}$~', $path, $m) === 1) {
            return (int) $m[1];
        }

        return preg_match('~-scaled\.[A-Za-z0-9]{2,5}$~', $path) === 1 ? 2560 : 0;
    }

    /**
     * IMP-1: keep one file for a group of URLs that are sizes of the same image
     * (an element's src and srcset). Prefers the un-suffixed original, else the
     * widest candidate; every sibling URL becomes an alias of the kept file in
     * the AssetIndex, so later references resolve without a download.
     *
     * @param array<int, array{raw:string, descriptor:string, src:bool}> $items
     * @return string|null local path of the kept file; null when the ordinary per-URL path should handle it
     */
    private function resolveImageGroup(array $items, string $baseUrl, array $sourceHosts, array &$assetMap, array &$assetsSaved, array &$assetsFailed): ?string
    {
        $canon = $this->canon();
        $index = $this->assetIndex();
        $cands = [];
        foreach ($items as $item) {
            if ($item['raw'] === '' || str_starts_with(strtolower($item['raw']), 'data:')) {
                return null;
            }
            $abs = $this->absolutizeUrl($item['raw'], $baseUrl, false);
            if ($abs === null || !in_array(strtolower((string) parse_url($abs, PHP_URL_SCHEME)), ['http', 'https'], true)) {
                return null;
            }
            $abs = $this->withoutFragment($abs);
            $cands[$abs] = ['abs' => $abs, 'width' => $this->imageCandidateWidth($abs, $item['descriptor']), 'src' => $item['src'], 'probe' => false];
        }
        if ($cands === []) {
            return null;
        }

        $original = null;
        foreach ($cands as $c) {
            $derived = $this->wordPressOriginalUrl($c['abs']);
            if ($derived === null) {
                continue;
            }
            if (isset($cands[$derived])) {
                $original = $derived;
                break;
            }
            $original ??= $derived;
        }
        if (count($cands) < 2 && $original === null) {
            return null; // a lone, unsized image: the ordinary path handles it
        }
        if ($original !== null && !isset($cands[$original])) {
            $cands[$original] = ['abs' => $original, 'width' => PHP_INT_MAX, 'src' => false, 'probe' => true];
        }

        $order = array_values($cands);
        usort($order, static function (array $a, array $b) use ($original): int {
            return [(int) ($b['abs'] === $original), $b['width'], (int) $b['src']] <=> [(int) ($a['abs'] === $original), $a['width'], (int) $a['src']];
        });

        $winner = null;
        $path = null;
        if (!$this->refreshAssets) {
            foreach ($order as $c) {
                if (($entry = $index->lookup($canon->asset($c['abs']))) !== null) {
                    $winner = $c['abs'];
                    $path = (string) $entry['path'];
                    break;
                }
            }
        }
        if ($winner === null) {
            foreach ($order as $c) {
                $before = $assetsFailed;
                $got = $this->mirrorAsset($c['abs'], $sourceHosts, $assetMap, $assetsSaved, $assetsFailed);
                if ($got === null && $this->collecting) {
                    return 'pending'; // collect pass: only the preferred candidate is wanted
                }
                if ($got !== null) {
                    $winner = $c['abs'];
                    $path = $got;
                    break;
                }
                if ($c['probe']) {
                    $assetsFailed = $before; // the original may simply not exist: not an error
                }
            }
        }
        if ($winner === null || $path === null) {
            return null;
        }

        $winnerKey = $canon->asset($winner);
        foreach ($cands as $c) {
            if ($c['probe'] && $c['abs'] !== $winner) {
                continue;
            }
            $key = $canon->asset($c['abs']);
            if ($key !== $winnerKey) {
                $index->link($key, $winnerKey);
                $index->addAlias($winnerKey, $c['abs']);
            }
            $assetMap[$key] = $path;
            if ($this->linksOnly) {
                $this->pageAssets[$c['abs']] = $path;
            }
        }

        return $path;
    }

    /** @return array<int, array{raw:string, descriptor:string, src:bool}> */
    private function parseSrcsetItems(string $srcset): array
    {
        $items = [];
        foreach (array_map('trim', explode(',', $srcset)) as $item) {
            if ($item === '') {
                continue;
            }
            $parts = preg_split('/\s+/', $item, 2) ?: [];
            $items[] = ['raw' => (string) ($parts[0] ?? ''), 'descriptor' => trim((string) ($parts[1] ?? '')), 'src' => false];
        }

        return $items;
    }

    /** Replace an img/source's src+srcset with the one kept file. True when the element was handled. */
    private function collapseImageVariants(DOMElement $element, string $baseUrl, array $sourceHosts, array &$assetMap, array &$assetsSaved, array &$assetsFailed): bool
    {
        $isImg = strtolower($element->tagName) === 'img';
        $items = $element->hasAttribute('srcset') ? $this->parseSrcsetItems($element->getAttribute('srcset')) : [];
        if ($isImg && trim($element->getAttribute('src')) !== '') {
            array_unshift($items, ['raw' => trim($element->getAttribute('src')), 'descriptor' => '', 'src' => true]);
        }
        if ($items === []) {
            return false;
        }
        $path = $this->resolveImageGroup($items, $baseUrl, $sourceHosts, $assetMap, $assetsSaved, $assetsFailed);
        if ($path === null) {
            return false;
        }

        $local = '/' . $path;
        if ($isImg) {
            $element->setAttribute('src', $local);
            $element->removeAttribute('srcset');
        } else {
            $element->setAttribute('srcset', $local);
        }
        $element->removeAttribute('sizes');

        return true;
    }

    /** A data-srcset style attribute reduced to its one kept file, or null to use the ordinary rewrite. */
    private function largestOfSrcset(string $value, string $baseUrl, array $sourceHosts, array &$assetMap, array &$assetsSaved, array &$assetsFailed): ?string
    {
        $path = $this->resolveImageGroup($this->parseSrcsetItems($value), $baseUrl, $sourceHosts, $assetMap, $assetsSaved, $assetsFailed);

        return $path !== null ? '/' . $path : null;
    }

    private function rewriteSrcset(
        string $srcset,
        string $baseUrl,
        array $sourceHosts,
        array &$assetMap,
        array &$assetsSaved,
        array &$assetsFailed
    ): string {
        $items = array_map('trim', explode(',', $srcset));
        $rewritten = [];
        $pageLinks = [];
        $nonEssentialSkipped = [];

        foreach ($items as $item) {
            if ($item === '' || str_starts_with(strtolower($item), 'data:')) {
                $rewritten[] = $item;
                continue;
            }

            $parts = preg_split('/\s+/', $item, 2);
            $url = $parts[0] ?? '';
            $descriptor = $parts[1] ?? '';
            $next = $this->rewriteReferencedUrl($url, $baseUrl, 'asset', $sourceHosts, $assetMap, $assetsSaved, $assetsFailed, $pageLinks, $nonEssentialSkipped);
            $rewritten[] = trim(($next ?? $url) . ($descriptor !== '' ? ' ' . $descriptor : ''));
        }

        return implode(', ', $rewritten);
    }

    private function rewriteCssReferences(
        string $css,
        string $baseUrl,
        array $sourceHosts,
        array &$assetMap,
        array &$assetsSaved,
        array &$assetsFailed
    ): string {
        $pageLinks = [];
        $nonEssentialSkipped = [];
        $css = preg_replace_callback(
            '/url\(\s*([\'"]?)(.*?)\1\s*\)/i',
            function (array $match) use ($baseUrl, $sourceHosts, &$assetMap, &$assetsSaved, &$assetsFailed, &$pageLinks, &$nonEssentialSkipped): string {
                $quote = $match[1] !== '' ? $match[1] : '"';
                $url = trim((string) $match[2]);
                $rewritten = $this->rewriteReferencedUrl($url, $baseUrl, 'asset', $sourceHosts, $assetMap, $assetsSaved, $assetsFailed, $pageLinks, $nonEssentialSkipped);
                return 'url(' . $quote . ($rewritten ?? $url) . $quote . ')';
            },
            $css
        ) ?? $css;

        return preg_replace_callback(
            '/@import\s+([\'"])([^\'"]+)\1/i',
            function (array $match) use ($baseUrl, $sourceHosts, &$assetMap, &$assetsSaved, &$assetsFailed, &$pageLinks, &$nonEssentialSkipped): string {
                $rewritten = $this->rewriteReferencedUrl($match[2], $baseUrl, 'asset', $sourceHosts, $assetMap, $assetsSaved, $assetsFailed, $pageLinks, $nonEssentialSkipped);
                return '@import ' . $match[1] . ($rewritten ?? $match[2]) . $match[1];
            },
            $css
        ) ?? $css;
    }

    private function rewriteGenericElementUrlAttributes(
        DOMDocument $dom,
        string $baseUrl,
        array $sourceHosts,
        array &$assetMap,
        array &$assetsSaved,
        array &$assetsFailed,
        array &$nonEssentialSkipped,
        array &$pageLinks
    ): void {
        foreach ($dom->getElementsByTagName('*') as $element) {
            if (!$element instanceof DOMElement || !$element->hasAttributes()) {
                continue;
            }

            $attributes = [];
            foreach ($element->attributes ?? [] as $attribute) {
                $attributes[] = [$attribute->nodeName, (string) $attribute->nodeValue];
            }

            foreach ($attributes as [$name, $value]) {
                $lowerName = strtolower($name);
                if (in_array($lowerName, ['href', 'src', 'action', 'poster', 'data', 'style'], true)) {
                    continue;
                }
                // Already localized above; a second pass would resolve the new
                // local paths against the source host and fetch 404s.
                if ($lowerName === 'srcset' && in_array(strtolower($element->tagName), ['img', 'source'], true)) {
                    continue;
                }

                if (($lowerName === 'srcset' || str_ends_with($lowerName, 'srcset')) && $this->imageVariants() === 'largest'
                    && ($single = $this->largestOfSrcset($value, $baseUrl, $sourceHosts, $assetMap, $assetsSaved, $assetsFailed)) !== null) {
                    $next = $single;
                } elseif ($lowerName === 'srcset' || str_ends_with($lowerName, 'srcset')) {
                    $next = $this->rewriteSrcset($value, $baseUrl, $sourceHosts, $assetMap, $assetsSaved, $assetsFailed);
                } elseif ($this->attributeMayContainUrl($lowerName, $value)) {
                    $next = $this->rewriteEmbeddedUrlReferences(
                        $value,
                        $baseUrl,
                        $lowerName,
                        $sourceHosts,
                        $assetMap,
                        $assetsSaved,
                        $assetsFailed,
                        $nonEssentialSkipped,
                        $pageLinks
                    );
                } else {
                    continue;
                }

                if ($next !== $value) {
                    $element->setAttribute($name, $next);
                }
            }
        }
    }

    private function rewriteInlineScriptUrlReferences(
        DOMDocument $dom,
        string $baseUrl,
        array $sourceHosts,
        array &$assetMap,
        array &$assetsSaved,
        array &$assetsFailed,
        array &$nonEssentialSkipped,
        array &$pageLinks
    ): void {
        foreach ($dom->getElementsByTagName('script') as $element) {
            if (!$element instanceof DOMElement || $element->hasAttribute('src')) {
                continue;
            }

            $contents = $element->textContent;
            $next = $this->rewriteEmbeddedUrlReferences(
                $contents,
                $baseUrl,
                'script',
                $sourceHosts,
                $assetMap,
                $assetsSaved,
                $assetsFailed,
                $nonEssentialSkipped,
                $pageLinks
            );

            if ($next === $contents) {
                continue;
            }

            while ($element->firstChild) {
                $element->removeChild($element->firstChild);
            }
            $element->appendChild($dom->createTextNode($next));
        }
    }

    private function attributeMayContainUrl(string $name, string $value): bool
    {
        if ($value === '') {
            return false;
        }

        if (str_contains($value, '://') || str_contains($value, '&lt;') || str_contains($value, '<')) {
            return true;
        }

        if (!preg_match('/(?:^|[-_:])(?:src|href|url|uri|link|file|image|img|audio|video|media|poster|cover|thumb|thumbnail|background|bg|feed|rss|embed|download)(?:$|[-_:])/', $name)) {
            return false;
        }

        return preg_match('~^(?:/|\.{0,2}/|https?://|//)[^\s<>"\']+$~i', trim($value)) === 1;
    }

    private function rewriteEmbeddedUrlReferences(
        string $value,
        string $baseUrl,
        string $hint,
        array $sourceHosts,
        array &$assetMap,
        array &$assetsSaved,
        array &$assetsFailed,
        array &$nonEssentialSkipped,
        array &$pageLinks
    ): string {
        $rewritten = preg_replace_callback(
            '~https?:\\\\+/\\\\+/[^\\s<>"\']+~i',
            function (array $match) use ($baseUrl, $hint, $sourceHosts, &$assetMap, &$assetsSaved, &$assetsFailed, &$nonEssentialSkipped, &$pageLinks): string {
                $rawUrl = preg_replace('~\\\\+/~', '/', (string) $match[0]) ?? (string) $match[0];
                $suffix = '';
                while ($rawUrl !== '' && preg_match('/[\\\\.,;:!?]+$/', $rawUrl) === 1) {
                    $suffix = substr($rawUrl, -1) . $suffix;
                    $rawUrl = substr($rawUrl, 0, -1);
                }

                $next = $this->rewriteStaticResourceUrl(
                    $rawUrl,
                    $baseUrl,
                    $hint,
                    $sourceHosts,
                    $assetMap,
                    $assetsSaved,
                    $assetsFailed,
                    $nonEssentialSkipped,
                    $pageLinks
                );

                return $next !== null ? str_replace('/', '\\/', $next . $suffix) : $match[0];
            },
            $value
        ) ?? $value;

        $rewritten = preg_replace_callback(
            '~(?<![A-Za-z0-9/+.-])(?:https?:)?//[^\s<>"\'\]\)\\\\]+~i',
            function (array $match) use ($baseUrl, $hint, $sourceHosts, &$assetMap, &$assetsSaved, &$assetsFailed, &$nonEssentialSkipped, &$pageLinks): string {
                $rawUrl = html_entity_decode((string) $match[0], ENT_QUOTES | ENT_HTML5, 'UTF-8');
                $suffix = '';
                while ($rawUrl !== '' && preg_match('/[.,;:!?]+$/', $rawUrl) === 1) {
                    $suffix = substr($rawUrl, -1) . $suffix;
                    $rawUrl = substr($rawUrl, 0, -1);
                }

                $next = $this->rewriteStaticResourceUrl(
                    $rawUrl,
                    $baseUrl,
                    $hint,
                    $sourceHosts,
                    $assetMap,
                    $assetsSaved,
                    $assetsFailed,
                    $nonEssentialSkipped,
                    $pageLinks
                );

                return ($next ?? $match[0]) . $suffix;
            },
            $rewritten
        ) ?? $rewritten;

        if ($rewritten !== $value || !preg_match('~^(?:/|\.{0,2}/)[^\s<>"\']+$~', trim($value))) {
            return $rewritten;
        }

        $next = $this->rewriteStaticResourceUrl(
            trim($value),
            $baseUrl,
            $hint,
            $sourceHosts,
            $assetMap,
            $assetsSaved,
            $assetsFailed,
            $nonEssentialSkipped,
            $pageLinks
        );

        return $next ?? $value;
    }

    private function rewriteStaticResourceReferences(
        string $body,
        string $resourceUrl,
        string $contentType,
        array $sourceHosts,
        array &$assetMap,
        array &$assetsSaved,
        array &$assetsFailed,
        array &$nonEssentialSkipped
    ): array {
        $pageLinks = [];
        $rewritten = $body;

        $rewritten = preg_replace_callback(
            '/\b(href|src|url|poster|data|action)=([\'"])([^\'"]+)\2/i',
            function (array $match) use ($resourceUrl, $sourceHosts, &$assetMap, &$assetsSaved, &$assetsFailed, &$nonEssentialSkipped, &$pageLinks): string {
                $next = $this->rewriteStaticResourceUrl(
                    (string) $match[3],
                    $resourceUrl,
                    strtolower((string) $match[1]),
                    $sourceHosts,
                    $assetMap,
                    $assetsSaved,
                    $assetsFailed,
                    $nonEssentialSkipped,
                    $pageLinks
                );

                return $match[1] . '=' . $match[2] . ($next ?? $match[3]) . $match[2];
            },
            $rewritten
        ) ?? $rewritten;

        if ($this->isXmlLikeStaticDocument($resourceUrl, $contentType)) {
            $rewritten = preg_replace_callback(
                '~(<link\b[^>]*>\s*)(https?://[^<\s]+)(\s*</link>)~i',
                function (array $match) use ($resourceUrl, $sourceHosts, &$assetMap, &$assetsSaved, &$assetsFailed, &$nonEssentialSkipped, &$pageLinks): string {
                    $next = $this->rewriteStaticResourceUrl(
                        (string) $match[2],
                        $resourceUrl,
                        'link-text',
                        $sourceHosts,
                        $assetMap,
                        $assetsSaved,
                        $assetsFailed,
                        $nonEssentialSkipped,
                        $pageLinks
                    );

                    return $match[1] . ($next ?? $match[2]) . $match[3];
                },
                $rewritten
            ) ?? $rewritten;
        } elseif ($this->isJsonLikeStaticDocument($resourceUrl, $contentType)) {
            $rewritten = preg_replace_callback(
                '/("(?:url|href|src|poster|data|contentUrl|embedUrl)"\s*:\s*")([^"]+)(")/i',
                function (array $match) use ($resourceUrl, $sourceHosts, &$assetMap, &$assetsSaved, &$assetsFailed, &$nonEssentialSkipped, &$pageLinks): string {
                    $next = $this->rewriteStaticResourceUrl(
                        (string) $match[2],
                        $resourceUrl,
                        'json-url',
                        $sourceHosts,
                        $assetMap,
                        $assetsSaved,
                        $assetsFailed,
                        $nonEssentialSkipped,
                        $pageLinks
                    );

                    return $match[1] . ($next ?? $match[2]) . $match[3];
                },
                $rewritten
            ) ?? $rewritten;
        }

        $rewritten = $this->rewriteEmbeddedUrlReferences(
            $rewritten,
            $resourceUrl,
            'resource',
            $sourceHosts,
            $assetMap,
            $assetsSaved,
            $assetsFailed,
            $nonEssentialSkipped,
            $pageLinks
        );

        return [
            'body' => $rewritten,
            'links' => array_keys($pageLinks),
        ];
    }

    private function rewriteStaticResourceUrl(
        string $rawUrl,
        string $baseUrl,
        string $hint,
        array $sourceHosts,
        array &$assetMap,
        array &$assetsSaved,
        array &$assetsFailed,
        array &$nonEssentialSkipped,
        array &$pageLinks
    ): ?string {
        $absoluteUrl = $this->absolutizeUrl($rawUrl, $baseUrl, false);
        if ($absoluteUrl === null) {
            return null;
        }

        $parts = parse_url($absoluteUrl);
        if (!is_array($parts) || empty($parts['host'])) {
            return null;
        }

        if ($this->isNonEssentialWordPressUrl($absoluteUrl)) {
            $this->recordSkippedUrl($nonEssentialSkipped, $absoluteUrl, 'Skipped WordPress-specific endpoint.');
            return null;
        }

        $host = strtolower((string) $parts['host']);
        $sameSourceHost = $this->hostMatches($sourceHosts, $host);
        $path = (string) ($parts['path'] ?? '/');

        if ($sameSourceHost) {
            if ($this->isWordPressContentUrl($absoluteUrl)) {
                $assetPath = $this->mirrorAsset($absoluteUrl, $sourceHosts, $assetMap, $assetsSaved, $assetsFailed);
                return $assetPath !== null ? '/' . $assetPath . $this->fragmentSuffix($absoluteUrl) : null;
            }

            if ($this->isImportableStaticDocument($absoluteUrl, '')) {
                $pageLinks[$this->withoutFragment($absoluteUrl)] = true;
                return $this->localUrlForDocumentUrl($absoluteUrl);
            }

            if ($this->isLikelyDownloadUrl($absoluteUrl) || $this->looksLikeAssetUrl($absoluteUrl) || !$this->looksLikeHtmlPage($path)) {
                $assetPath = $this->mirrorAsset($absoluteUrl, $sourceHosts, $assetMap, $assetsSaved, $assetsFailed);
                return $assetPath !== null ? '/' . $assetPath . $this->fragmentSuffix($absoluteUrl) : null;
            }

            $pageLinks[$this->withoutFragment($absoluteUrl)] = true;
            return $this->localUrlForPageUrl($absoluteUrl);
        }

        if ($this->looksLikeAssetUrl($absoluteUrl) || in_array($hint, ['src', 'url', 'poster', 'data', 'json-url'], true)) {
            $assetPath = $this->mirrorAsset($absoluteUrl, $sourceHosts, $assetMap, $assetsSaved, $assetsFailed);
            return $assetPath !== null ? '/' . $assetPath . $this->fragmentSuffix($absoluteUrl) : null;
        }

        return null;
    }

    /**
     * Mirror one asset and return its root-relative local path (null on failure).
     *
     * IMP-1/IMP-2: every URL is reduced to a canonical key first. A key the asset
     * index already knows is reused without downloading (or revalidated with a
     * conditional request on overwrite runs); a download whose redirect target or
     * bytes match a known file reuses that file; and a path already holding a
     * different file gets a hash suffix instead of being overwritten.
     */
    private function mirrorAsset(
        string $url,
        array $sourceHosts,
        array &$assetMap,
        array &$assetsSaved,
        array &$assetsFailed
    ): ?string {
        $canon = $this->canon();
        $index = $this->assetIndex();
        $rawUrl = $this->withoutFragment($url);
        $key = $canon->asset($rawUrl);

        if (array_key_exists($key, $assetMap)) {
            if ($this->linksOnly && $assetMap[$key] !== '') {
                $this->pageAssets[$rawUrl] = $assetMap[$key];
            }
            return $assetMap[$key] !== '' ? $assetMap[$key] : null;
        }

        $known = $index->lookup($key);
        if ($known === null && ($legacy = $this->legacyLocalAssetPath($rawUrl)) !== null) {
            $known = ['path' => $legacy];
        }
        if ($known !== null && !$this->refreshAssets) {
            $assetMap[$key] = (string) $known['path'];
            $index->addAlias($key, $rawUrl);
            if ($this->linksOnly) {
                $this->pageAssets[$rawUrl] = $assetMap[$key];
            }
            return $assetMap[$key];
        }

        // IMP-9: an upload that already sits in this site's wp-content/uploads/ is
        // referenced where it is: no download, no copy, nothing there is ever changed.
        if (($inPlace = $this->localUploadPath($rawUrl, $sourceHosts)) !== null) {
            $assetMap[$key] = $inPlace;
            $index->record($key, [
                'path' => $inPlace,
                'sha256' => (string) hash_file('sha256', $this->rootPath . '/' . $inPlace),
                'bytes' => (int) filesize($this->rootPath . '/' . $inPlace),
                'content_type' => $this->inPlaceContentType($inPlace),
                'etag' => '',
                'last_modified' => '',
                'final_url' => $rawUrl,
                'in_place' => true,
                'aliases' => [$rawUrl],
            ]);
            if ($this->linksOnly) {
                $this->pageAssets[$rawUrl] = $inPlace;
            }
            if (!$this->collecting) {
                $this->emitProgress(['type' => 'asset_in_place', 'url' => $rawUrl, 'path' => $inPlace]);
            }

            return $inPlace;
        }

        if ($this->collecting) {
            if ($known === null) {
                $this->collected[$canon->fetchUrl($rawUrl)] = true;
            }
            return null;
        }

        $assetMap[$key] = '';

        try {
            $this->emitProgress([
                'type' => 'asset_start',
                'url' => $rawUrl,
                'assets_saved' => count($assetsSaved),
                'assets_failed' => count($assetsFailed),
            ]);

            $this->assertStorageAvailable();
            $conditional = $known !== null ? ['etag' => (string) ($known['etag'] ?? ''), 'last_modified' => (string) ($known['last_modified'] ?? '')] : [];
            $fetchUrl = $canon->fetchUrl($rawUrl);
            try {
                $asset = $this->downloadAssetToTemp($fetchUrl, $conditional);
            } catch (RuntimeException $error) {
                // Preferring the original behind an image CDN: fall back to the copy
                // the page referenced if the origin doesn't have it.
                if ($fetchUrl === $rawUrl) {
                    throw $error;
                }
                $asset = $this->downloadAssetToTemp($rawUrl, $conditional);
            }

            $reuse = function (array $entry, string $entryKey) use (&$assetMap, $key, $rawUrl, $index, $asset): string {
                @unlink($asset['path']);
                $path = (string) $entry['path'];
                if ($entryKey !== $key) {
                    $index->link($key, $entryKey);
                }
                $index->addAlias($entryKey, $rawUrl);
                $assetMap[$key] = $path;
                if ($this->linksOnly) {
                    $this->pageAssets[$rawUrl] = $path;
                }
                return $path;
            };

            if ($asset['not_modified'] && $known !== null) {
                return $reuse($known, $key);
            }

            $finalKey = $canon->asset($asset['final_url']);
            if ($finalKey !== $key && ($final = $index->lookup($finalKey)) !== null) {
                return $reuse($final, $finalKey);
            }

            $sha = (string) hash_file('sha256', $asset['path']);
            $same = $index->lookupHash($sha);
            if ($same !== null && ($known === null || $same['path'] !== $known['path'])) {
                return $reuse($same, (string) $same['key']);
            }

            $this->bytesUsed += (int) ($asset['bytes'] ?? (is_file($asset['path']) ? filesize($asset['path']) : 0));
            if ($this->bytesUsed > $this->byteBudget) {
                @unlink($asset['path']);
                throw new RuntimeException('Skipped: this import reached its storage budget of ' . $this->bytesLabel($this->byteBudget) . '.');
            }

            $relativePath = $known !== null ? (string) $known['path'] : $this->localAssetPathForUrl($rawUrl, $asset['content_type']);
            $isCss = $this->assetLooksLikeCss($rawUrl, $asset['content_type']);
            if (!$isCss) {
                $this->neutralizeActiveAsset($asset['path'], $relativePath, $asset['content_type']);
            }
            $target = $this->rootPath . '/' . $relativePath;

            // D8: never overwrite a different file that happens to map to this path.
            if (is_file($target) && ($known === null || $known['path'] !== $relativePath)) {
                $existingSha = $index->hashForPath($relativePath) ?? (string) hash_file('sha256', $target);
                if ($existingSha !== $sha) {
                    $relativePath = $this->appendSlugBeforeExtension($relativePath, substr($sha, 0, 8));
                    $target = $this->rootPath . '/' . $relativePath;
                }
            }

            $assetMap[$key] = $relativePath;
            AssetPolicy::ensureAssetsHtaccess($this->rootPath);

            if ($isCss) {
                $contents = (string) file_get_contents($asset['path']);
                $contents = $this->rewriteCssReferences($contents, $asset['final_url'], $sourceHosts, $assetMap, $assetsSaved, $assetsFailed);
                @unlink($asset['path']);
                Filesystem::atomicWrite($target, $contents);
                $this->makePublicFile($target);
            } else {
                Filesystem::ensureDirectory(dirname($target));
                if (is_file($target)) {
                    @unlink($target);
                }
                if (!@rename($asset['path'], $target)) {
                    @unlink($asset['path']);
                    throw new RuntimeException('Unable to move mirrored asset into place.');
                }
                $this->makePublicFile($target);
            }

            $index->record($key, [
                'path' => $relativePath,
                'sha256' => $sha,
                'bytes' => (int) $asset['bytes'],
                'content_type' => (string) $asset['content_type'],
                'etag' => (string) $asset['etag'],
                'last_modified' => (string) $asset['last_modified'],
                'final_url' => (string) $asset['final_url'],
                'aliases' => [$rawUrl],
            ]);
            if ($finalKey !== $key) {
                $index->link($finalKey, $key);
            }

            $assetsSaved[$relativePath] = $rawUrl;
            $this->emitProgress([
                'type' => 'asset_saved',
                'url' => $rawUrl,
                'path' => $relativePath,
                'bytes' => (int) ($asset['bytes'] ?? 0),
                'assets_saved' => count($assetsSaved),
                'assets_failed' => count($assetsFailed),
            ]);
            if ($this->linksOnly) {
                $this->pageAssets[$rawUrl] = $relativePath;
            }

            return $relativePath;
        } catch (RuntimeException $error) {
            $assetMap[$key] = '';
            $assetsFailed[$rawUrl] = $rawUrl . ' - ' . $error->getMessage();
            $this->emitProgress([
                'type' => 'asset_failed',
                'url' => $rawUrl,
                'message' => $error->getMessage(),
                'assets_saved' => count($assetsSaved),
                'assets_failed' => count($assetsFailed),
            ]);
            return null;
        }
    }

    /**
     * SEC-2a: rewrite a downloaded SVG or XML asset in place so it can't run
     * script in this origin. Unparseable SVG is stored as text by renaming the
     * caller's target (handled through the returned path suffix check).
     */
    private function neutralizeActiveAsset(string $tmpPath, string &$relativePath, string $contentType): void
    {
        $type = $this->normalizedContentType($contentType);
        $extension = strtolower((string) pathinfo($relativePath, PATHINFO_EXTENSION));
        $isSvg = $extension === 'svg' || $type === 'image/svg+xml';
        $isXml = in_array($extension, ['xml', 'rss', 'atom', 'xsl', 'xslt'], true) || str_ends_with($type, '+xml') || in_array($type, ['application/xml', 'text/xml'], true);
        if (!$isSvg && !$isXml) {
            return;
        }

        $contents = (string) file_get_contents($tmpPath);
        $inert = $isSvg ? AssetPolicy::sanitizeSvg($contents) : AssetPolicy::sanitizeXmlDocument($contents, false);
        if ($inert === null || in_array($extension, ['xsl', 'xslt'], true)) {
            $relativePath .= '.txt';
            return;
        }

        file_put_contents($tmpPath, $inert);
    }

    private function documentBaseUrl(DOMDocument $dom, string $pageUrl): string
    {
        foreach ($dom->getElementsByTagName('base') as $base) {
            if (!$base instanceof DOMElement || !$base->hasAttribute('href')) {
                continue;
            }

            $baseUrl = $this->absolutizeUrl($base->getAttribute('href'), $pageUrl, false);
            if ($baseUrl !== null) {
                return $baseUrl;
            }
        }

        return $pageUrl;
    }

    private function removeBaseElements(DOMDocument $dom): void
    {
        $remove = [];
        foreach ($dom->getElementsByTagName('base') as $base) {
            if ($base instanceof DOMElement) {
                $remove[] = $base;
            }
        }

        foreach ($remove as $base) {
            if ($base->parentNode instanceof DOMNode) {
                $base->parentNode->removeChild($base);
            }
        }
    }

    private function fetchUrlBody(string $url, int $timeoutSeconds, int $maxBytes, string $acceptHeader): array
    {
        // Follow redirects manually so every hop's target is SSRF-validated. The
        // stream wrapper's own follow_location would happily chase a public URL's
        // 3xx into an internal address, so it is disabled here.
        $current = $this->normalizeHttpUrl($url);
        for ($hop = 0; $hop <= self::MAX_FETCH_REDIRECTS; $hop++) {
            $this->assertPublicUrl($current);
            $response = $this->streamRequestOnce($current, $timeoutSeconds, $maxBytes, $acceptHeader);

            if ($this->isRedirectStatus($response['status']) && (string) $response['location'] !== '') {
                $next = $this->absolutizeUrl((string) $response['location'], $current, false);
                if ($next === null) {
                    throw new RuntimeException('Unable to follow redirect to ' . $response['location'] . '.');
                }
                $current = $this->normalizeHttpUrl($next);
                continue;
            }

            if ($response['status'] >= 400) {
                throw new RuntimeException('Request returned HTTP ' . $response['status'] . '.');
            }

            return [
                'body' => $response['body'],
                'content_type' => $response['content_type'],
            ];
        }

        throw new RuntimeException('Too many redirects while fetching ' . $url . '.');
    }

    /**
     * Perform one HTTP GET with no automatic redirect following, returning the
     * status line, any Location header, the body, and the content type. 3xx/4xx
     * responses do not throw (ignore_errors) so the caller can inspect the status.
     */
    private function streamRequestOnce(string $url, int $timeoutSeconds, int $maxBytes, string $acceptHeader): array
    {
        if ($this->transport !== null) {
            $response = $this->transportRequest($url, ['accept' => trim((string) preg_replace('/^Accept:\s*/i', '', trim($acceptHeader)))]);
            if (strlen($response['body']) > $maxBytes) {
                throw new RuntimeException('Resource is larger than the import limit of ' . $this->bytesLabel($maxBytes) . '.');
            }
            return [
                'status' => $response['status'],
                'location' => (string) ($response['headers']['location'] ?? ''),
                'body' => $response['body'],
                'content_type' => (string) ($response['headers']['content-type'] ?? ''),
                'headers' => $response['headers'],
            ];
        }

        // Connect to the IP the SSRF check validated (no DNS rebinding window).
        $pin = pin_url($url);
        $context = stream_context_create([
            'http' => [
                'timeout' => $timeoutSeconds,
                'follow_location' => 0,
                'max_redirects' => 1,
                'ignore_errors' => true,
                'user_agent' => 'WYSiteIWYG Migration Importer',
                'header' => $pin['host_header'] . "\r\n" . $acceptHeader,
            ],
            'ssl' => $pin['ssl'],
        ]);

        $handle = @fopen($pin['url'], 'rb', false, $context);
        if (!is_resource($handle)) {
            throw new RuntimeException('Unable to fetch resource.');
        }

        $metadata = stream_get_meta_data($handle);
        $headers = $metadata['wrapper_data'] ?? [];
        $headers = is_array($headers) ? $headers : [];

        $declaredLength = $this->responseContentLength($headers);
        if ($declaredLength !== null && $declaredLength > $maxBytes) {
            fclose($handle);
            throw new RuntimeException('Resource is larger than the import limit of ' . $this->bytesLabel($maxBytes) . '.');
        }

        $body = '';
        while (!feof($handle)) {
            $chunk = fread($handle, 65536);
            if ($chunk === false) {
                fclose($handle);
                throw new RuntimeException('Unable to read resource.');
            }

            $body .= $chunk;
            if (strlen($body) > $maxBytes) {
                fclose($handle);
                throw new RuntimeException('Resource is larger than the import limit of ' . $this->bytesLabel($maxBytes) . '.');
            }
        }
        fclose($handle);

        return [
            'status' => $this->responseStatusCode($headers),
            'location' => $this->responseHeaderValue($headers, 'location'),
            'body' => $body,
            'content_type' => $this->responseContentType($headers),
            'headers' => $this->lowercaseHeaderMap($headers),
        ];
    }

    /** @param array<int|string, mixed> $lines raw response header lines @return array<string, string> */
    private function lowercaseHeaderMap(array $lines): array
    {
        $map = [];
        foreach ($lines as $line) {
            if (is_string($line) && str_contains($line, ':')) {
                [$name, $value] = explode(':', $line, 2);
                $map[strtolower(trim($name))] = trim($value);
            }
        }

        return $map;
    }

    private function isRedirectStatus(int $status): bool
    {
        return $status >= 300 && $status < 400;
    }

    /**
     * SSRF guard (delegates to the shared Support helper): refuse to fetch a URL
     * whose host resolves to a private/reserved/loopback/link-local address. Called
     * for the initial URL and re-checked on every redirect hop, so a public URL
     * cannot bounce a fetch to an internal target.
     */
    private function assertPublicUrl(string $url): void
    {
        if ($this->transport !== null) {
            return; // tests: no DNS, no network
        }
        assert_public_url($url);
    }

    private function responseStatusCode(array $headers): int
    {
        $status = 0;
        foreach ($headers as $header) {
            if (preg_match('#^HTTP/\S+\s+(\d{3})#', (string) $header, $match) === 1) {
                $status = (int) $match[1];
            }
        }

        return $status;
    }

    private function responseHeaderValue(array $headers, string $name): ?string
    {
        $value = null;
        foreach ($headers as $header) {
            if (stripos((string) $header, $name . ':') === 0) {
                $value = trim((string) substr((string) $header, strlen($name) + 1));
            }
        }

        return $value;
    }

    /**
     * @param array{etag?:string, last_modified?:string} $conditional validators of the copy we have
     * @return array{path:string, content_type:string, bytes:int, final_url:string, etag:string, last_modified:string, not_modified:bool}
     */
    private function downloadAssetToTemp(string $url, array $conditional = []): array
    {
        $this->refreshExecutionBudget();

        $url = $this->normalizeHttpUrl($url);
        if ($conditional === [] && isset($this->prefetched[$url])) {
            $entry = $this->prefetched[$url];
            unset($this->prefetched[$url]);
            if (isset($entry['error'])) {
                throw new RuntimeException($entry['error']);
            }

            return $entry['asset'];
        }

        return $this->downloadAssetToTempDirect($url, $conditional);
    }

    private function downloadAssetToTempDirect(string $url, array $conditional = []): array
    {
        if ($this->transport !== null) {
            return $this->downloadAssetToTempWithTransport($url, $conditional);
        }
        if (function_exists('curl_init')) {
            return $this->downloadAssetToTempWithCurl($url, $conditional);
        }

        return $this->downloadAssetToTempWithStream($url, $conditional);
    }

    /** @return array{status:int, headers:array<string,string>, body:string} */
    private function transportRequest(string $url, array $headers): array
    {
        $response = ($this->transport)($url, $headers);
        $lower = [];
        foreach ((array) ($response['headers'] ?? []) as $name => $value) {
            $lower[strtolower((string) $name)] = (string) $value;
        }

        return ['status' => (int) ($response['status'] ?? 0), 'headers' => $lower, 'body' => (string) ($response['body'] ?? '')];
    }

    private function downloadAssetToTempWithTransport(string $url, array $conditional): array
    {
        $tmpDir = $this->importsPath() . '/tmp';
        Filesystem::ensureDirectory($tmpDir);
        $tmpPath = (string) tempnam($tmpDir, 'asset-');
        $current = $url;
        for ($hop = 0; $hop <= self::MAX_FETCH_REDIRECTS; $hop++) {
            $headers = ['accept' => '*/*'];
            if (($conditional['etag'] ?? '') !== '') {
                $headers['if-none-match'] = (string) $conditional['etag'];
            }
            if (($conditional['last_modified'] ?? '') !== '') {
                $headers['if-modified-since'] = (string) $conditional['last_modified'];
            }
            $response = $this->transportRequest($current, $headers);
            if ($this->isRedirectStatus($response['status']) && $response['status'] !== 304 && ($response['headers']['location'] ?? '') !== '') {
                $next = $this->absolutizeUrl($response['headers']['location'], $current, false);
                if ($next === null) {
                    @unlink($tmpPath);
                    throw new RuntimeException('Unable to follow asset redirect.');
                }
                $current = $this->normalizeHttpUrl($next);
                continue;
            }
            if ($response['status'] >= 400) {
                @unlink($tmpPath);
                throw new RuntimeException('Asset request returned HTTP ' . $response['status'] . '.');
            }
            file_put_contents($tmpPath, $response['body']);
            return [
                'path' => $tmpPath,
                'content_type' => (string) ($response['headers']['content-type'] ?? ''),
                'bytes' => strlen($response['body']),
                'final_url' => $current,
                'etag' => (string) ($response['headers']['etag'] ?? ''),
                'last_modified' => (string) ($response['headers']['last-modified'] ?? ''),
                'not_modified' => $response['status'] === 304,
            ];
        }

        @unlink($tmpPath);
        throw new RuntimeException('Too many redirects while fetching asset ' . $url . '.');
    }

    /**
     * IMP-8: download several asset URLs at once. Each result is
     * ['asset' => the downloadAssetToTemp() array] or ['error' => message], keyed by
     * the normalised URL. With cURL available (and no test transport) the downloads
     * run on a curl_multi pool of six connections, each pinned to the address the
     * SSRF check passed, with redirects followed by hand and re-checked per hop and
     * the same size caps and timeouts as a single download. With a transport (tests)
     * or without cURL they run one after another through the ordinary path.
     *
     * @param string[] $urls
     * @return array<string, array{asset?:array<string,mixed>, error?:string}>
     */
    public function downloadAssetBatch(array $urls, ?callable $transport = null): array
    {
        $previous = $this->transport;
        if ($transport !== null) {
            $this->transport = $transport;
        }
        try {
            $todo = [];
            foreach ($urls as $url) {
                try {
                    $todo[$this->normalizeHttpUrl((string) $url)] = 'asset';
                } catch (RuntimeException) {
                    continue;
                }
            }
            $todo = array_slice($todo, 0, 60, true);
            try {
                $this->assertStorageAvailable();
            } catch (RuntimeException) {
                return [];
            }
            if ($this->transport === null && function_exists('curl_multi_init')) {
                return $this->curlMultiFetch($todo);
            }
            $out = [];
            foreach (array_keys($todo) as $url) {
                try {
                    $out[$url] = ['asset' => $this->downloadAssetToTempDirect($url)];
                } catch (RuntimeException $error) {
                    $out[$url] = ['error' => $error->getMessage()];
                }
            }

            return $out;
        } finally {
            $this->transport = $previous;
        }
    }

    /**
     * Fetch the next few queued HTML pages into the page cache, then run a dry
     * collect pass over each to gather the assets they need and download those as
     * one batch.
     *
     * @param string[] $urls
     * @param string[] $sourceHosts
     */
    private function prefetchPages(array $urls, array $sourceHosts, array $assetMap): void
    {
        $accept = "Accept: text/html,application/xhtml+xml,application/rss+xml,application/atom+xml,application/xml,text/xml,application/json,text/plain;q=0.9,*/*;q=0.1\r\n";
        $todo = [];
        foreach ($urls as $url) {
            try {
                $todo[$this->normalizeHttpUrl($url)] = 'page';
            } catch (RuntimeException) {
                continue;
            }
        }
        if (count($todo) < 2) {
            return;
        }
        if ($this->transport === null && function_exists('curl_multi_init')) {
            $results = $this->curlMultiFetch($todo);
        } else {
            $results = [];
            foreach (array_keys($todo) as $url) {
                try {
                    $results[$url] = ['response' => $this->fetchUrlBody($url, self::HTML_FETCH_TIMEOUT_SECONDS, self::MAX_HTML_BYTES, $accept)];
                } catch (RuntimeException $error) {
                    $results[$url] = ['error' => $error->getMessage()];
                }
            }
        }
        foreach ($results as $url => $entry) {
            $this->pageCache[$url] = $entry;
        }

        $this->collected = [];
        $this->collecting = true;
        try {
            foreach ($results as $url => $entry) {
                if (!isset($entry['response'])) {
                    continue;
                }
                if (!$this->isHtmlDocumentUrl($url, (string) $entry['response']['content_type'])) {
                    continue;
                }
                try {
                    $map = $assetMap;
                    $saved = [];
                    $failed = [];
                    $skipped = [];
                    $this->rewriteHtmlReferencesPass((string) $entry['response']['body'], $url, $sourceHosts, $map, $saved, $failed, $skipped);
                } catch (\Throwable) {
                    continue; // the real pass reports whatever is wrong
                }
            }
        } finally {
            $this->collecting = false;
        }
        $assetUrls = array_keys($this->collected);
        $this->collected = [];
        if ($assetUrls !== []) {
            foreach ($this->downloadAssetBatch($assetUrls) as $url => $entry) {
                $this->prefetched[$url] = $entry;
            }
        }
    }

    private function discardPrefetchedPages(): void
    {
        $this->pageCache = [];
        $this->discardPrefetched();
    }

    /**
     * The curl_multi engine behind downloadAssetBatch() and prefetchPages().
     *
     * @param array<string, string> $requests url => 'asset'|'page'
     * @return array<string, array<string, mixed>>
     */
    private function curlMultiFetch(array $requests): array
    {
        $tmpDir = $this->importsPath() . '/tmp';
        Filesystem::ensureDirectory($tmpDir);
        $mh = curl_multi_init();
        $results = [];
        $pending = array_keys($requests);
        $active = [];

        $fail = function (\stdClass $job, string $message) use (&$results): void {
            if (is_resource($job->fh)) {
                fclose($job->fh);
            }
            @unlink($job->tmp);
            $results[$job->origin] = ['error' => $message];
        };
        $launch = function (\stdClass $job) use ($mh, &$active, $fail): void {
            try {
                $pin = pin_url($job->current);
            } catch (RuntimeException $error) {
                $fail($job, $error->getMessage());
                return;
            }
            $job->fh = @fopen($job->tmp, 'wb');
            $ch = is_resource($job->fh) ? curl_init($job->current) : false;
            if ($ch === false) {
                $fail($job, 'Unable to start the download.');
                return;
            }
            $job->bytes = 0;
            $job->contentType = '';
            $job->etag = '';
            $job->lastModified = '';
            $job->abort = null;
            $job->ch = $ch;
            $isPage = $job->kind === 'page';
            $baseMax = $isPage ? self::MAX_HTML_BYTES : ($this->assetLooksLikeCss($job->origin, '') ? self::MAX_REWRITABLE_ASSET_BYTES : self::MAX_STREAMED_ASSET_BYTES);
            $job->max = $baseMax;
            curl_setopt_array($ch, [
                // Connect to the IP the SSRF check validated (no DNS rebinding window).
                CURLOPT_RESOLVE => [$pin['resolve']],
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
                CURLOPT_TIMEOUT => $isPage ? self::HTML_FETCH_TIMEOUT_SECONDS : 1800,
                CURLOPT_LOW_SPEED_LIMIT => 1024,
                CURLOPT_LOW_SPEED_TIME => 120,
                CURLOPT_CONNECTTIMEOUT => $isPage ? self::HTML_FETCH_TIMEOUT_SECONDS : 30,
                CURLOPT_USERAGENT => 'WYSiteIWYG Migration Importer',
                CURLOPT_HTTPHEADER => [$isPage ? 'Accept: text/html,application/xhtml+xml,application/rss+xml,application/atom+xml,application/xml,text/xml,application/json,text/plain;q=0.9,*/*;q=0.1' : 'Accept: */*'],
                CURLOPT_WRITEFUNCTION => function ($curl, string $data) use ($job): int {
                    $job->bytes += strlen($data);
                    if ($job->bytes > $job->max) {
                        $job->abort = 'Resource is larger than the import limit of ' . $this->bytesLabel($job->max) . '.';
                        return -1;
                    }

                    return (int) fwrite($job->fh, $data);
                },
                CURLOPT_HEADERFUNCTION => function ($curl, string $header) use ($job, $baseMax, $isPage): int {
                    $line = trim($header);
                    if (preg_match('/^HTTP\//i', $line) === 1) {
                        $job->contentType = '';
                        $job->max = $baseMax;
                    } elseif (stripos($line, 'etag:') === 0) {
                        $job->etag = trim(substr($line, 5));
                    } elseif (stripos($line, 'last-modified:') === 0) {
                        $job->lastModified = trim(substr($line, 14));
                    } elseif (stripos($line, 'content-type:') === 0) {
                        $job->contentType = trim(substr($line, 13));
                        if (!$isPage && $this->assetLooksLikeCss($job->origin, $job->contentType)) {
                            $job->max = self::MAX_REWRITABLE_ASSET_BYTES;
                        }
                    } elseif (stripos($line, 'content-length:') === 0) {
                        $length = trim(substr($line, 15));
                        if (ctype_digit($length) && (int) $length > $job->max) {
                            $job->abort = 'Resource is larger than the import limit of ' . $this->bytesLabel($job->max) . '.';
                            return -1;
                        }
                    }

                    return strlen($header);
                },
            ]);
            curl_multi_add_handle($mh, $ch);
            $active[spl_object_id($ch)] = $job;
        };

        try {
            while ($pending !== [] || $active !== []) {
                while ($pending !== [] && count($active) < self::BATCH_CONNECTIONS) {
                    $origin = (string) array_shift($pending);
                    $job = new \stdClass();
                    $job->origin = $origin;
                    $job->current = $origin;
                    $job->kind = $requests[$origin];
                    $job->hop = 0;
                    $job->fh = null;
                    $job->tmp = (string) tempnam($tmpDir, $job->kind === 'page' ? 'page-' : 'asset-');
                    $launch($job);
                }
                if ($active === []) {
                    continue;
                }

                curl_multi_exec($mh, $running);
                while (($done = curl_multi_info_read($mh)) !== false) {
                    $ch = $done['handle'];
                    $job = $active[spl_object_id($ch)] ?? null;
                    if ($job === null) {
                        continue;
                    }
                    unset($active[spl_object_id($ch)]);
                    curl_multi_remove_handle($mh, $ch);
                    $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
                    $redirectUrl = (string) curl_getinfo($ch, CURLINFO_REDIRECT_URL);
                    $finalType = (string) curl_getinfo($ch, CURLINFO_CONTENT_TYPE);
                    $curlError = curl_error($ch);
                    curl_close($ch);
                    fclose($job->fh);
                    $job->fh = null;
                    $isPage = $job->kind === 'page';

                    if ($job->abort !== null) {
                        $fail($job, $job->abort);
                    } elseif ((int) $done['result'] !== CURLE_OK) {
                        $fail($job, 'cURL error: ' . ($curlError !== '' ? $curlError : 'Unable to fetch ' . ($isPage ? 'page' : 'asset') . '.'));
                    } elseif ($this->isRedirectStatus($status) && $status !== 304 && $redirectUrl !== '') {
                        $next = $this->absolutizeUrl($redirectUrl, $job->current, false);
                        if ($next === null || ++$job->hop > self::MAX_FETCH_REDIRECTS) {
                            $fail($job, $next === null ? 'Unable to follow redirect to ' . $redirectUrl . '.' : 'Too many redirects while fetching ' . $job->origin . '.');
                        } else {
                            $job->current = $this->normalizeHttpUrl($next);
                            $launch($job); // re-checked by pin_url() before it connects
                        }
                    } elseif ($status >= 400 || $status === 304 || $status === 0) {
                        $fail($job, ($isPage ? 'Request' : 'Asset request') . ' returned HTTP ' . $status . '.');
                    } elseif ($isPage) {
                        $body = (string) file_get_contents($job->tmp);
                        @unlink($job->tmp);
                        $results[$job->origin] = ['response' => ['body' => $body, 'content_type' => $finalType !== '' ? $finalType : $job->contentType]];
                    } else {
                        $results[$job->origin] = ['asset' => [
                            'path' => $job->tmp,
                            'content_type' => $finalType !== '' ? $finalType : $job->contentType,
                            'bytes' => (int) filesize($job->tmp),
                            'final_url' => $job->current,
                            'etag' => $job->etag,
                            'last_modified' => $job->lastModified,
                            'not_modified' => false,
                        ]];
                    }
                }
                if ($active !== [] && curl_multi_select($mh, 0.2) === -1) {
                    usleep(2000);
                }
            }
        } finally {
            foreach ($active as $job) {
                curl_multi_remove_handle($mh, $job->ch);
                curl_close($job->ch);
                if (is_resource($job->fh)) {
                    fclose($job->fh);
                }
                @unlink($job->tmp);
            }
            curl_multi_close($mh);
        }

        return $results;
    }

    private function downloadAssetToTempWithCurl(string $url, array $conditional = []): array
    {
        $tmpDir = $this->importsPath() . '/tmp';
        Filesystem::ensureDirectory($tmpDir);
        $tmpPath = tempnam($tmpDir, 'asset-');
        if (!is_string($tmpPath)) {
            throw new RuntimeException('Unable to create a temporary asset file.');
        }

        // Follow redirects manually, SSRF-validating each hop, so a public asset URL
        // cannot 3xx-redirect the download into an internal address.
        $current = $url;
        try {
            for ($hop = 0; $hop <= self::MAX_FETCH_REDIRECTS; $hop++) {
                $this->assertPublicUrl($current);
                $result = $this->curlDownloadOnce($current, $tmpPath, $conditional);

                if ($this->isRedirectStatus($result['status']) && $result['status'] !== 304 && $result['redirect_url'] !== '') {
                    $next = $this->absolutizeUrl($result['redirect_url'], $current, false);
                    if ($next === null) {
                        throw new RuntimeException('Unable to follow asset redirect to ' . $result['redirect_url'] . '.');
                    }
                    $current = $this->normalizeHttpUrl($next);
                    continue;
                }

                if ($result['status'] >= 400) {
                    throw new RuntimeException('Asset request returned HTTP ' . $result['status'] . '.');
                }

                return [
                    'path' => $tmpPath,
                    'content_type' => $result['content_type'],
                    'bytes' => $result['bytes'],
                    'final_url' => $current,
                    'etag' => (string) ($result['etag'] ?? ''),
                    'last_modified' => (string) ($result['last_modified'] ?? ''),
                    'not_modified' => $result['status'] === 304,
                ];
            }

            throw new RuntimeException('Too many redirects while fetching asset ' . $url . '.');
        } catch (RuntimeException $error) {
            @unlink($tmpPath);
            throw $error;
        }
    }

    /**
     * One cURL GET to $tmpPath (truncating it) with automatic redirect following
     * disabled. Returns the status, resolved redirect target (if any), content type,
     * and byte count so the caller can validate and follow redirects itself.
     */
    private function curlDownloadOnce(string $url, string $tmpPath, array $conditional = []): array
    {
        $etag = '';
        $lastModified = '';
        $requestHeaders = ['Accept: */*'];
        if (($conditional['etag'] ?? '') !== '') {
            $requestHeaders[] = 'If-None-Match: ' . $conditional['etag'];
        }
        if (($conditional['last_modified'] ?? '') !== '') {
            $requestHeaders[] = 'If-Modified-Since: ' . $conditional['last_modified'];
        }
        $out = @fopen($tmpPath, 'wb');
        if (!is_resource($out)) {
            throw new RuntimeException('Unable to open a temporary asset file.');
        }

        $contentType = '';
        $maxBytes = $this->assetLooksLikeCss($url, '') ? self::MAX_REWRITABLE_ASSET_BYTES : self::MAX_STREAMED_ASSET_BYTES;
        $abortReason = null;

        $pin = pin_url($url);
        $ch = curl_init($url);
        if ($ch === false) {
            fclose($out);
            throw new RuntimeException('Unable to initialize cURL for asset download.');
        }

        curl_setopt_array($ch, [
            // Connect to the IP the SSRF check validated (no DNS rebinding window).
            CURLOPT_RESOLVE => [$pin['resolve']],
            CURLOPT_FILE => $out,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            // Bounded, but generous for large media; abort stalled transfers early.
            CURLOPT_TIMEOUT => 1800,
            CURLOPT_LOW_SPEED_LIMIT => 1024,
            CURLOPT_LOW_SPEED_TIME => 120,
            CURLOPT_CONNECTTIMEOUT => 30,
            CURLOPT_BUFFERSIZE => 1024 * 1024,
            CURLOPT_USERAGENT => 'WYSiteIWYG Migration Importer',
            CURLOPT_HTTPHEADER => $requestHeaders,
            CURLOPT_NOPROGRESS => false,
        ]);

        curl_setopt($ch, CURLOPT_HEADERFUNCTION, function ($curl, string $header) use (&$contentType, &$maxBytes, &$abortReason, &$etag, &$lastModified, $url): int {
            $line = trim($header);
            if ($line === '') {
                return strlen($header);
            }
            if (stripos($line, 'etag:') === 0) {
                $etag = trim(substr($line, 5));
            } elseif (stripos($line, 'last-modified:') === 0) {
                $lastModified = trim(substr($line, 14));
            }

            if (preg_match('/^HTTP\//i', $line) === 1) {
                $contentType = '';
                $maxBytes = $this->assetLooksLikeCss($url, '') ? self::MAX_REWRITABLE_ASSET_BYTES : self::MAX_STREAMED_ASSET_BYTES;
                return strlen($header);
            }

            if (stripos($line, 'content-type:') === 0) {
                $contentType = trim(substr($line, strlen('content-type:')));
                if ($this->assetLooksLikeCss($url, $contentType)) {
                    $maxBytes = self::MAX_REWRITABLE_ASSET_BYTES;
                }
                return strlen($header);
            }

            if (stripos($line, 'content-length:') === 0) {
                $value = trim(substr($line, strlen('content-length:')));
                if (ctype_digit($value) && (int) $value > $maxBytes) {
                    $abortReason = 'Resource is larger than the import limit of ' . $this->bytesLabel($maxBytes) . '.';
                    return -1;
                }
            }

            return strlen($header);
        });

        $lastProgressBytes = 0;
        $lastProgressAt = 0.0;
        $progressCallback = function (...$args) use (&$maxBytes, &$abortReason, &$lastProgressBytes, &$lastProgressAt, $url): int {
            if (count($args) >= 5) {
                $downloadTotal = (float) $args[1];
                $downloaded = (float) $args[2];
            } elseif (count($args) >= 4) {
                $downloadTotal = (float) $args[0];
                $downloaded = (float) $args[1];
            } else {
                return 0;
            }

            if (($downloadTotal > 0 && $downloadTotal > $maxBytes) || $downloaded > $maxBytes) {
                $abortReason = 'Resource is larger than the import limit of ' . $this->bytesLabel($maxBytes) . '.';
                return 1;
            }

            $this->emitThrottledAssetProgress($url, (int) $downloaded, (int) $downloadTotal, $lastProgressBytes, $lastProgressAt);

            return 0;
        };

        if (defined('CURLOPT_XFERINFOFUNCTION')) {
            curl_setopt($ch, constant('CURLOPT_XFERINFOFUNCTION'), $progressCallback);
        } elseif (defined('CURLOPT_PROGRESSFUNCTION')) {
            curl_setopt($ch, constant('CURLOPT_PROGRESSFUNCTION'), $progressCallback);
        }

        $result = curl_exec($ch);
        $error = curl_error($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $finalContentType = (string) curl_getinfo($ch, CURLINFO_CONTENT_TYPE);
        $redirectUrl = (string) curl_getinfo($ch, CURLINFO_REDIRECT_URL);
        curl_close($ch);
        fclose($out);

        if ($finalContentType !== '') {
            $contentType = $finalContentType;
        }

        if ($result === false || $abortReason !== null) {
            throw new RuntimeException($abortReason ?? ('cURL error: ' . ($error !== '' ? $error : 'Unable to fetch asset.')));
        }

        $bytes = filesize($tmpPath);
        $bytes = is_int($bytes) ? $bytes : 0;

        if (!$this->isRedirectStatus($status) && $status < 400) {
            $limit = $this->assetLooksLikeCss($url, $contentType)
                ? self::MAX_REWRITABLE_ASSET_BYTES
                : self::MAX_STREAMED_ASSET_BYTES;
            if ($bytes > $limit) {
                throw new RuntimeException('Resource is larger than the import limit of ' . $this->bytesLabel($limit) . '.');
            }
        }

        return [
            'status' => $status,
            'redirect_url' => $redirectUrl,
            'content_type' => $contentType,
            'bytes' => $bytes,
            'etag' => $etag,
            'last_modified' => $lastModified,
        ];
    }

    private function downloadAssetToTempWithStream(string $url, array $conditional = []): array
    {
        $tmpDir = $this->importsPath() . '/tmp';
        Filesystem::ensureDirectory($tmpDir);
        $tmpPath = tempnam($tmpDir, 'asset-');
        if (!is_string($tmpPath)) {
            throw new RuntimeException('Unable to create a temporary asset file.');
        }

        // Manual, SSRF-validated redirect following (see downloadAssetToTempWithCurl).
        $current = $url;
        try {
            for ($hop = 0; $hop <= self::MAX_FETCH_REDIRECTS; $hop++) {
                $this->assertPublicUrl($current);
                $result = $this->streamDownloadOnce($current, $tmpPath, $conditional);

                if ($this->isRedirectStatus($result['status']) && $result['status'] !== 304 && (string) $result['redirect_url'] !== '') {
                    $next = $this->absolutizeUrl((string) $result['redirect_url'], $current, false);
                    if ($next === null) {
                        throw new RuntimeException('Unable to follow asset redirect to ' . $result['redirect_url'] . '.');
                    }
                    $current = $this->normalizeHttpUrl($next);
                    continue;
                }

                if ($result['status'] >= 400) {
                    throw new RuntimeException('Asset request returned HTTP ' . $result['status'] . '.');
                }

                return [
                    'path' => $tmpPath,
                    'content_type' => $result['content_type'],
                    'bytes' => $result['bytes'],
                    'final_url' => $current,
                    'etag' => (string) ($result['etag'] ?? ''),
                    'last_modified' => (string) ($result['last_modified'] ?? ''),
                    'not_modified' => $result['status'] === 304,
                ];
            }

            throw new RuntimeException('Too many redirects while fetching asset ' . $url . '.');
        } catch (RuntimeException $error) {
            @unlink($tmpPath);
            throw $error;
        }
    }

    /**
     * One streaming GET to $tmpPath (truncating it) with no automatic redirect
     * following. Returns status, resolved redirect target, content type, and bytes.
     */
    private function streamDownloadOnce(string $url, string $tmpPath, array $conditional = []): array
    {
        $pin = pin_url($url);
        $conditionalHeaders = '';
        if (($conditional['etag'] ?? '') !== '') {
            $conditionalHeaders .= 'If-None-Match: ' . $conditional['etag'] . "\r\n";
        }
        if (($conditional['last_modified'] ?? '') !== '') {
            $conditionalHeaders .= 'If-Modified-Since: ' . $conditional['last_modified'] . "\r\n";
        }
        $context = stream_context_create([
            'http' => [
                'timeout' => self::LARGE_ASSET_FETCH_TIMEOUT_SECONDS,
                'follow_location' => 0,
                'max_redirects' => 1,
                'ignore_errors' => true,
                'user_agent' => 'WYSiteIWYG Migration Importer',
                'header' => $pin['host_header'] . "\r\nAccept: */*\r\n" . $conditionalHeaders,
            ],
            'ssl' => $pin['ssl'],
        ]);

        $handle = @fopen($pin['url'], 'rb', false, $context);
        if (!is_resource($handle)) {
            throw new RuntimeException('Unable to fetch asset.');
        }

        $metadata = stream_get_meta_data($handle);
        $headers = $metadata['wrapper_data'] ?? [];
        $headers = is_array($headers) ? $headers : [];
        $status = $this->responseStatusCode($headers);
        $location = $this->responseHeaderValue($headers, 'location');
        $contentType = $this->responseContentType($headers);
        $maxBytes = $this->assetLooksLikeCss($url, $contentType)
            ? self::MAX_REWRITABLE_ASSET_BYTES
            : self::MAX_STREAMED_ASSET_BYTES;

        // A redirect response body is discarded; don't enforce the asset size limit.
        $enforceLimit = !$this->isRedirectStatus($status) && $status < 400;

        $declaredLength = $this->responseContentLength($headers);
        if ($enforceLimit && $declaredLength !== null && $declaredLength > $maxBytes) {
            fclose($handle);
            throw new RuntimeException('Resource is larger than the import limit of ' . $this->bytesLabel($maxBytes) . '.');
        }

        $out = @fopen($tmpPath, 'wb');
        if (!is_resource($out)) {
            fclose($handle);
            throw new RuntimeException('Unable to open a temporary asset file.');
        }

        $bytes = 0;
        $lastProgressBytes = 0;
        $lastProgressAt = 0.0;
        while (!feof($handle)) {
            $chunk = fread($handle, 65536);
            if ($chunk === false) {
                fclose($handle);
                fclose($out);
                throw new RuntimeException('Unable to read asset.');
            }

            $bytes += strlen($chunk);
            if ($enforceLimit && $bytes > $maxBytes) {
                fclose($handle);
                fclose($out);
                throw new RuntimeException('Resource is larger than the import limit of ' . $this->bytesLabel($maxBytes) . '.');
            }

            if ($chunk !== '' && fwrite($out, $chunk) === false) {
                fclose($handle);
                fclose($out);
                throw new RuntimeException('Unable to write temporary asset file.');
            }

            if ($enforceLimit) {
                $this->emitThrottledAssetProgress($url, $bytes, $declaredLength ?? 0, $lastProgressBytes, $lastProgressAt);
            }
        }

        fclose($handle);
        fclose($out);

        return [
            'status' => $status,
            'redirect_url' => $location,
            'content_type' => $contentType,
            'bytes' => $bytes,
            'etag' => (string) ($this->responseHeaderValue($headers, 'etag') ?? ''),
            'last_modified' => (string) ($this->responseHeaderValue($headers, 'last-modified') ?? ''),
        ];
    }

    private function responseContentType(array $headers): string
    {
        foreach ($headers as $header) {
            if (stripos((string) $header, 'content-type:') === 0) {
                return trim((string) substr((string) $header, strlen('content-type:')));
            }
        }

        return '';
    }

    private function emitThrottledAssetProgress(
        string $url,
        int $downloaded,
        int $total,
        int &$lastProgressBytes,
        float &$lastProgressAt
    ): void {
        if ($downloaded <= 0) {
            return;
        }

        $now = microtime(true);
        $complete = $total > 0 && $downloaded >= $total;
        if (!$complete && ($downloaded - $lastProgressBytes) < self::ASSET_PROGRESS_BYTES && ($now - $lastProgressAt) < self::ASSET_PROGRESS_SECONDS) {
            return;
        }

        $lastProgressBytes = $downloaded;
        $lastProgressAt = $now;
        $this->emitProgress([
            'type' => 'asset_progress',
            'url' => $url,
            'bytes' => $downloaded,
            'total_bytes' => $total,
        ]);
    }

    private function responseContentLength(array $headers): ?int
    {
        foreach ($headers as $header) {
            if (stripos((string) $header, 'content-length:') === 0) {
                $value = trim((string) substr((string) $header, strlen('content-length:')));
                return ctype_digit($value) ? (int) $value : null;
            }
        }

        return null;
    }

    private function bytesLabel(int $bytes): string
    {
        return round($bytes / 1024 / 1024, 1) . ' MB';
    }

    private function normalizeAssetUrlList(array $urls): array
    {
        $normalized = [];
        foreach ($urls as $value) {
            foreach (preg_split('/[\r\n]+/', (string) $value) ?: [] as $line) {
                $url = trim($line);
                if ($url === '') {
                    continue;
                }

                $normalized[$this->withoutFragment($this->normalizeHttpUrl($url))] = true;
            }
        }

        return array_keys($normalized);
    }

    /**
     * The local copy of an asset an earlier run already mirrored, or null when
     * it is missing (its download failed, or it was never reached).
     */
    private function existingLocalAssetPath(string $url): ?string
    {
        $entry = $this->assetIndex()->lookup($this->canon()->asset($this->withoutFragment($url)));
        if ($entry !== null) {
            return (string) $entry['path'];
        }

        $canonicalPath = $this->localAssetPathForUrl($url);
        if (is_file($this->rootPath . '/' . $canonicalPath)) {
            return $canonicalPath;
        }

        return $this->legacyLocalAssetPath($url);
    }

    /**
     * Where imports before IMP-1 stored an asset (raw host folder, every query
     * parameter in the name), if that file exists.
     */
    private function legacyLocalAssetPath(string $url): ?string
    {
        $relativePath = $this->legacyAssetPathForUrl($url);
        // A path the index owns was saved by a current import for some other URL
        // (e.g. a name collision), so it is not this URL's old copy.
        if (is_file($this->rootPath . '/' . $relativePath) && $this->assetIndex()->hashForPath($relativePath) === null) {
            return $relativePath;
        }

        // No extension in the URL: the saved name's extension came from the
        // response's content type, which isn't known without downloading.
        $urlExtension = pathinfo((string) (parse_url($url, PHP_URL_PATH) ?: ''), PATHINFO_EXTENSION);
        if ($urlExtension === '' && str_ends_with($relativePath, '.asset')) {
            $stem = substr($relativePath, 0, -strlen('.asset'));
            foreach (glob($this->rootPath . '/' . $stem . '.*') ?: [] as $candidate) {
                if (is_file($candidate) && pathinfo($candidate, PATHINFO_FILENAME) === basename($stem)) {
                    return $stem . '.' . pathinfo($candidate, PATHINFO_EXTENSION);
                }
            }
        }

        return null;
    }

    /**
     * When a re-run re-checks an already-imported page, point that page's
     * leftover source references (absolute, protocol-relative,
     * root-relative or base-relative, as the failed import left them) at the
     * local copies. Returns how many assets had references re-pointed.
     */
    private function pointPageAtLocalAssets(string $pagePath, array $urlToLocalPath, array $sourceHosts): int
    {
        if ($urlToLocalPath === [] || !is_file($pagePath)) {
            return 0;
        }

        $contents = (string) file_get_contents($pagePath);
        $next = $contents;
        $repointed = 0;
        foreach ($urlToLocalPath as $url => $localPath) {
            $parts = parse_url((string) $url);
            if (!is_array($parts)) {
                continue;
            }
            $pathAndQuery = (string) ($parts['path'] ?? '/') . (isset($parts['query']) ? '?' . $parts['query'] : '');
            $forms = [];
            foreach ($sourceHosts as $host) {
                foreach (['https://', 'http://', '//'] as $prefix) {
                    $forms[] = $prefix . $host . $pathAndQuery;
                }
            }
            $forms[] = $pathAndQuery;
            // relocalizeImportedOutput() leaves root-relative references base-relative.
            if (ltrim($pathAndQuery, '/') !== '') {
                $forms[] = ltrim($pathAndQuery, '/');
            }

            $variants = [];
            foreach ($forms as $form) {
                $variants[$form] = true;
                $variants[htmlspecialchars($form, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')] = true;
            }
            $variants = array_keys($variants);
            usort($variants, static fn(string $a, string $b): int => strlen($b) <=> strlen($a));

            // Only whole references (bounded by quotes, parentheses, whitespace or
            // srcset commas), so already-local paths that merely end with the same
            // path, like /assets/imported/<host>/wp-content/..., are left alone.
            $replacement = '/' . ltrim((string) $localPath, '/');
            $before = $next;
            foreach ($variants as $variant) {
                if (!str_contains($next, $variant)) {
                    continue;
                }
                $next = preg_replace(
                    '~(?<=["\'(\s,=])' . preg_quote($variant, '~') . '(?=["\')\s,#]|$)~',
                    str_replace(['\\', '$'], ['\\\\', '\\$'], $replacement),
                    $next
                ) ?? $next;
            }
            if ($next !== $before) {
                $repointed++;
            }
        }

        if ($next !== $contents) {
            Filesystem::writeSitePage($pagePath, $next);
        }

        return $repointed;
    }

    /**
     * Point references to backfilled assets at their local copies. Only the
     * importer's own files (manifest pages, mirrored CSS/JS) and managed pages
     * are rewritten; nothing else in the web root is touched (SEC-5).
     */
    private function rewriteImportedAssetReferences(array $urlToLocalPath): int
    {
        if ($urlToLocalPath === []) {
            return 0;
        }

        $candidates = array_unique(array_merge(
            array_filter($this->importedFiles(), static fn(string $path): bool => preg_match('/\.(html?|css|js)$/i', $path) === 1),
            $this->mirroredFiles(['css', 'js']),
            $this->managedPageFiles()
        ));

        $updated = 0;
        foreach ($candidates as $relative) {
            $fullPath = $this->rootPath . '/' . $relative;
            if (str_contains($relative, '..') || str_starts_with($relative, 'edit/') || !is_file($fullPath)) {
                continue;
            }

            $contents = (string) file_get_contents($fullPath);
            $next = $contents;

            foreach ($urlToLocalPath as $url => $localPath) {
                $replacement = '/' . ltrim((string) $localPath, '/');
                $next = str_replace($this->referenceVariants((string) $url), $replacement, $next);
            }
            // IMP-6: sized copies (name-1024x683.jpg, name-scaled.jpg) resolve to the mirrored original.
            foreach ($this->sizedVariantReferences($next) as $variantUrl => $localPath) {
                $next = str_replace($variantUrl, '/' . ltrim($localPath, '/'), $next);
            }

            if ($next !== $contents) {
                Filesystem::writeSitePage($fullPath, $next);
                $updated++;
            }
        }

        return $updated;
    }

    /**
     * IMP-6: WordPress size siblings (name-WxH.ext, name-scaled.ext) found in
     * $contents whose un-suffixed original is already mirrored, as
     * reference text => local path. The siblings are recorded as aliases of the
     * kept file, so no download is needed.
     *
     * @return array<string, string>
     */
    private function sizedVariantReferences(string $contents): array
    {
        if (preg_match_all('~(?:https?:)?//[^\s"\'<>()\\\\,]+?-(?:\d{1,5}x\d{1,5}|scaled)\.[A-Za-z0-9]{2,5}(?=$|[\s"\'<>(),\\\\?#])~i', $contents, $matches) < 1) {
            return [];
        }

        $canon = $this->canon();
        $index = $this->assetIndex();
        $found = [];
        foreach (array_unique($matches[0]) as $reference) {
            $absolute = str_starts_with($reference, '//') ? 'https:' . $reference : $reference;
            $original = $this->wordPressOriginalUrl($absolute);
            if ($original === null) {
                continue;
            }
            $entry = $index->lookup($canon->asset($original));
            if ($entry === null) {
                continue;
            }
            $found[$reference] = (string) $entry['path'];
            $index->addAlias($canon->asset($original), $absolute);
        }
        if ($found !== []) {
            $index->save();
        }
        // Longest first so a reference that contains another is replaced whole.
        uksort($found, static fn(string $a, string $b): int => strlen($b) <=> strlen($a));

        return $found;
    }

    private function referenceVariants(string $url): array
    {
        $variants = [
            $url,
            htmlspecialchars($url, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'),
        ];

        $parts = parse_url($url);
        if (is_array($parts) && !empty($parts['scheme']) && !empty($parts['host'])) {
            $path = (string) ($parts['path'] ?? '/');
            $query = isset($parts['query']) ? '?' . (string) $parts['query'] : '';
            $protocolRelative = '//' . (string) $parts['host'] . $path . $query;
            $variants[] = $protocolRelative;
            $variants[] = htmlspecialchars($protocolRelative, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        }

        return array_values(array_unique($variants));
    }

    private function isLikelyDownloadUrl(string $url): bool
    {
        $parts = parse_url($url);
        $path = strtolower((string) ($parts['path'] ?? ''));
        $query = strtolower((string) ($parts['query'] ?? ''));
        $extension = strtolower((string) pathinfo($path, PATHINFO_EXTENSION));

        if (in_array($extension, ['mp3', 'm4a', 'mp4', 'mov', 'wav', 'ogg', 'webm', 'zip', 'gz', 'tar', 'pdf', 'epub'], true)) {
            return true;
        }

        if (preg_match('~/(?:download|podcast-download)(?:/|$)~', $path) === 1) {
            return true;
        }

        return preg_match('/(?:^|&)(?:download|attachment)=|(?:^|&)ref=(?:download|new_window)(?:&|$)/', $query) === 1;
    }

    private function looksLikeAssetUrl(string $url): bool
    {
        if ($this->isLikelyDownloadUrl($url)) {
            return true;
        }

        if ($this->isWordPressContentUrl($url)) {
            return true;
        }

        $path = strtolower((string) (parse_url($url, PHP_URL_PATH) ?: ''));
        $extension = strtolower((string) pathinfo($path, PATHINFO_EXTENSION));

        return in_array($extension, [
            'avif',
            'css',
            'doc',
            'docx',
            'eot',
            'epub',
            'gif',
            'ico',
            'jpeg',
            'jpg',
            'js',
            'm4a',
            'm4v',
            'mov',
            'mp3',
            'mp4',
            'oga',
            'ogg',
            'ogv',
            'otf',
            'pdf',
            'png',
            'svg',
            'tar',
            'ttf',
            'wav',
            'webm',
            'webp',
            'woff',
            'woff2',
            'zip',
        ], true);
    }

    private function shouldMirrorDocumentFetchFailure(string $url, string $message): bool
    {
        if ($this->isNonEssentialWordPressUrl($url)) {
            return false;
        }

        if (str_starts_with($message, 'Non-document response should be mirrored as an asset')) {
            return true;
        }

        if (!str_starts_with($message, 'Resource is larger than the import limit')) {
            return false;
        }

        return !$this->isImportableStaticDocument($url, '') || $this->looksLikeAssetUrl($url);
    }

    private function isQueuedResourceCandidate(string $url): bool
    {
        return $this->isWordPressContentUrl($url) || $this->isImportableStaticDocument($url, '') || $this->looksLikeAssetUrl($url);
    }

    private function absolutizeUrl(string $href, string $baseUrl, bool $stripFragment = true): ?string
    {
        $href = trim(html_entity_decode($href, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        if ($href === '' || preg_match('/^(mailto|tel|javascript|data|blob):/i', $href)) {
            return null;
        }

        if (str_starts_with($href, '#')) {
            return null;
        }

        $base = parse_url($baseUrl);
        if (!is_array($base) || empty($base['scheme']) || empty($base['host'])) {
            return null;
        }

        if (str_starts_with($href, '//')) {
            $url = (string) $base['scheme'] . ':' . $href;
            return $stripFragment ? $this->withoutFragment($url) : $url;
        }

        if (preg_match('/^https?:\/\//i', $href)) {
            return $stripFragment ? $this->withoutFragment($href) : $href;
        }

        $root = (string) $base['scheme'] . '://' . (string) $base['host'];
        if (!empty($base['port'])) {
            $root .= ':' . (string) $base['port'];
        }

        if (str_starts_with($href, '/')) {
            $url = $root . $href;
            return $stripFragment ? $this->withoutFragment($url) : $url;
        }

        $basePath = (string) ($base['path'] ?? '/');
        $dir = preg_replace('/\/[^\/]*$/', '/', $basePath) ?? '/';
        $url = $root . $this->normalizeUrlPath($dir . $href);
        return $stripFragment ? $this->withoutFragment($url) : $url;
    }

    private function withoutFragment(string $url): string
    {
        return preg_replace('/#.*$/', '', $url) ?? $url;
    }

    private function normalizeUrlPath(string $path): string
    {
        $parts = [];
        foreach (explode('/', $path) as $part) {
            if ($part === '' || $part === '.') {
                continue;
            }
            if ($part === '..') {
                array_pop($parts);
                continue;
            }
            $parts[] = $part;
        }

        return '/' . implode('/', $parts);
    }

    private function looksLikeHtmlPage(string $path): bool
    {
        $extension = strtolower((string) pathinfo($path, PATHINFO_EXTENSION));
        return $extension === '' || in_array($extension, ['html', 'htm', 'php', 'asp', 'aspx'], true);
    }

    private function isHtmlDocumentUrl(string $url, string $contentType): bool
    {
        $type = $this->normalizedContentType($contentType);
        if ($type !== '') {
            return in_array($type, ['text/html', 'application/xhtml+xml'], true);
        }

        $path = (string) (parse_url($url, PHP_URL_PATH) ?: '/');
        return !$this->isLikelyStaticDocumentUrl($url) && $this->looksLikeHtmlPage($path);
    }

    private function isImportableStaticDocument(string $url, string $contentType): bool
    {
        if ($this->isNonEssentialWordPressUrl($url)) {
            return false;
        }

        $type = $this->normalizedContentType($contentType);
        if ($type !== '') {
            if (in_array($type, [
                'application/rss+xml',
                'application/atom+xml',
                'application/rdf+xml',
                'application/xml',
                'text/xml',
                'application/json',
                'text/json',
                'text/plain',
            ], true)) {
                return true;
            }

            if (str_ends_with($type, '+xml') || str_ends_with($type, '+json')) {
                return true;
            }
        }

        return $this->isLikelyStaticDocumentUrl($url);
    }

    private function isXmlLikeStaticDocument(string $url, string $contentType): bool
    {
        $type = $this->normalizedContentType($contentType);
        if ($type !== '') {
            return in_array($type, [
                'application/rss+xml',
                'application/atom+xml',
                'application/rdf+xml',
                'application/xml',
                'text/xml',
            ], true) || str_ends_with($type, '+xml');
        }

        $extension = $this->extensionForStaticDocumentUrl($url);
        return $extension === 'xml' || $this->isLikelyFeedUrl($url);
    }

    private function isJsonLikeStaticDocument(string $url, string $contentType): bool
    {
        $type = $this->normalizedContentType($contentType);
        if ($type !== '') {
            return in_array($type, ['application/json', 'text/json'], true) || str_ends_with($type, '+json');
        }

        return $this->extensionForStaticDocumentUrl($url) === 'json';
    }

    private function isLikelyStaticDocumentUrl(string $url): bool
    {
        $path = strtolower((string) (parse_url($url, PHP_URL_PATH) ?: '/'));
        $extension = strtolower((string) pathinfo($path, PATHINFO_EXTENSION));

        if (in_array($extension, ['xml', 'rss', 'rdf', 'atom', 'json', 'txt'], true)) {
            return true;
        }

        return $this->isLikelyFeedUrl($url);
    }

    private function isLikelyFeedUrl(string $url): bool
    {
        $path = strtolower(trim((string) (parse_url($url, PHP_URL_PATH) ?: '/'), '/'));
        $segments = $path === '' ? [] : explode('/', $path);
        if (in_array('feed', $segments, true)) {
            return true;
        }

        $query = strtolower((string) (parse_url($url, PHP_URL_QUERY) ?: ''));
        return preg_match('/(?:^|&)(?:feed|format)=(?:rss|rss2|atom|rdf|podcast)(?:&|$)/', $query) === 1;
    }

    /** A <link> that only means something to the source WordPress server. */
    private function isWordPressOnlyHeadLink(DOMElement $element, string $rel, ?string $absoluteHref, string $absoluteHost, array $sourceHosts): bool
    {
        if (!is_string($absoluteHref) || !$this->hostMatches($sourceHosts, $absoluteHost)) {
            return false;
        }
        if (preg_match('/(^|\s)(https:\/\/api\.w\.org\/|edituri|wlwmanifest|pingback|shortlink)(\s|$)/', $rel) === 1) {
            return true;
        }
        if (str_contains(strtolower($element->getAttribute('type')), 'oembed')) {
            return true;
        }

        return $this->isNonEssentialWordPressUrl($absoluteHref);
    }

    private function isNonEssentialWordPressUrl(string $url): bool
    {
        $path = strtolower($this->normalizeUrlPath((string) (parse_url($url, PHP_URL_PATH) ?: '/')));
        $query = strtolower((string) (parse_url($url, PHP_URL_QUERY) ?: ''));

        if ($this->isWordPressContentPath($path)) {
            return false;
        }

        // Unfilled theme template placeholders, e.g. Thrive's /page/[thrive_page_number].
        if (preg_match('/\[[a-z_]+\]?/', rawurldecode($path)) === 1) {
            return true;
        }

        if ($path === '/wp-json' || str_starts_with($path, '/wp-json/')) {
            return true;
        }

        if ($path === '/wp-admin' || str_starts_with($path, '/wp-admin/')) {
            return true;
        }

        if (in_array($path, [
            '/xmlrpc.php',
            '/wp-login.php',
            '/wp-cron.php',
            '/wp-comments-post.php',
            '/wp-trackback.php',
            '/wp-includes/wlwmanifest.xml',
        ], true)) {
            return true;
        }

        return str_contains($query, 'rest_route=');
    }

    private function isWordPressContentUrl(string $url): bool
    {
        return $this->isWordPressContentPath(strtolower($this->normalizeUrlPath((string) (parse_url($url, PHP_URL_PATH) ?: '/'))));
    }

    private function isWordPressContentPath(string $path): bool
    {
        return $path === '/wp-content' || str_starts_with($path, '/wp-content/');
    }

    private function normalizedContentType(string $contentType): string
    {
        return strtolower(trim(explode(';', $contentType)[0] ?? ''));
    }

    private function localPathForUrl(string $url): string
    {
        $url = $this->canon()->page($url);
        $path = rawurldecode((string) (parse_url($url, PHP_URL_PATH) ?: '/'));
        $path = $this->normalizeUrlPath($path);
        $path = trim($path, '/');
        $querySlug = $this->querySlugForUrl($url);

        if ($path === '') {
            return $querySlug !== '' ? 'index-' . $querySlug . '.html' : 'index.html';
        }

        $segments = [];
        foreach (explode('/', $path) as $segment) {
            $clean = preg_replace('/[^A-Za-z0-9._-]+/', '-', $segment) ?? $segment;
            $clean = trim($clean, '.-');
            if ($clean === '' || $clean === '..') {
                continue;
            }
            $segments[] = $clean;
        }

        if ($segments === [] || in_array($segments[0], ['edit'], true)) {
            throw new RuntimeException('Refusing to import unsafe path: ' . $path);
        }

        $last = end($segments);
        if (!is_string($last)) {
            $segments[] = 'index.html';
        } elseif (preg_match('/\.html?$/i', $last) === 1) {
            // Already a local HTML filename.
        } elseif (preg_match('/\.(php|asp|aspx)$/i', $last) === 1) {
            $segments[count($segments) - 1] = preg_replace('/\.(php|asp|aspx)$/i', '.html', $last) ?? ($last . '.html');
        } else {
            $segments[] = 'index.html';
        }

        if ($querySlug !== '') {
            $lastIndex = count($segments) - 1;
            $segments[$lastIndex] = $this->appendSlugBeforeExtension($segments[$lastIndex], $querySlug);
        }

        return implode('/', $segments);
    }

    private function localDocumentPathForUrl(string $url, string $contentType = ''): string
    {
        if ($this->isHtmlDocumentUrl($url, $contentType)) {
            return $this->localPathForUrl($url);
        }

        return $this->localStaticDocumentPathForUrl($url, $contentType);
    }

    private function localStaticDocumentPathForUrl(string $url, string $contentType): string
    {
        $url = $this->canon()->asset($url);
        $path = rawurldecode((string) (parse_url($url, PHP_URL_PATH) ?: '/'));
        $isDirectory = str_ends_with($path, '/');
        $path = trim($this->normalizeUrlPath($path), '/');
        $querySlug = $this->querySlugForUrl($url);
        $extension = $this->extensionForContentType($contentType) ?: $this->extensionForStaticDocumentUrl($url) ?: 'txt';
        $segments = [];

        foreach ($path !== '' ? explode('/', $path) : [] as $segment) {
            $clean = $this->sanitizePathSegment($segment);
            if ($clean !== '') {
                $segments[] = $clean;
            }
        }

        if ($segments === [] || in_array($segments[0], ['edit'], true)) {
            if ($segments !== []) {
                throw new RuntimeException('Refusing to import unsafe path: ' . $path);
            }
            $segments[] = 'index.' . $extension;
        } elseif ($isDirectory) {
            $segments[] = 'index.' . $extension;
        } else {
            $lastIndex = count($segments) - 1;
            if (pathinfo($segments[$lastIndex], PATHINFO_EXTENSION) === '') {
                $segments[$lastIndex] .= '.' . $extension;
            }
        }

        if ($querySlug !== '') {
            $lastIndex = count($segments) - 1;
            $segments[$lastIndex] = $this->appendSlugBeforeExtension($segments[$lastIndex], $querySlug);
        }

        return AssetPolicy::safeRelativePath(implode('/', $segments));
    }

    private function localUrlForPageUrl(string $url): string
    {
        $path = $this->localPathForUrl($url);
        if ($path === 'index.html') {
            $localUrl = '/';
        } elseif (str_ends_with($path, '/index.html')) {
            $localUrl = '/' . substr($path, 0, -strlen('index.html'));
        } else {
            $localUrl = '/' . $path;
        }

        return $localUrl . $this->fragmentSuffix($url);
    }

    private function localUrlForDocumentUrl(string $url): string
    {
        if ($this->isHtmlDocumentUrl($url, '')) {
            return $this->localUrlForPageUrl($url);
        }

        return '/' . $this->localStaticDocumentPathForUrl($url, '') . $this->fragmentSuffix($url);
    }

    private function writeQueuedAssetRedirect(string $sourceUrl, string $assetPath, bool $overwrite): ?string
    {
        try {
            $relativePath = $this->localPathForUrl($sourceUrl);
        } catch (RuntimeException) {
            return null;
        }

        if ($relativePath === $assetPath) {
            return null;
        }

        $target = $this->pageRoot() . '/' . $relativePath;
        if (!$overwrite && is_file($target)) {
            return null;
        }

        $assetUrl = '/' . ltrim($assetPath, '/');
        $html = '<!doctype html><html><head><meta charset="utf-8">' .
            '<meta http-equiv="refresh" content="0; url=' . h($assetUrl) . '">' .
            '<title>Redirecting</title></head><body>' .
            '<p><a href="' . h($assetUrl) . '">Open mirrored resource</a></p>' .
            '</body></html>';
        Filesystem::writeSitePage($target, $html);

        return $relativePath;
    }

    /**
     * Local path for an asset, derived from its canonical key (IMP-1): one folder
     * per site (www and apex share it), and only query parameters that change the
     * content become part of the name.
     */
    private function localAssetPathForUrl(string $url, string $contentType = ''): string
    {
        $key = $this->canon()->asset($this->withoutFragment($url));
        $host = $this->canon()->hostFolder((string) parse_url($key, PHP_URL_HOST));

        $rawPath = rawurldecode((string) (parse_url($key, PHP_URL_PATH) ?: '/'));
        $isDirectory = str_ends_with($rawPath, '/');
        $path = trim($this->normalizeUrlPath($rawPath), '/');
        $segments = [];

        foreach ($path !== '' ? explode('/', $path) : [] as $segment) {
            $clean = $this->sanitizePathSegment($segment);
            if ($clean !== '') {
                $segments[] = $clean;
            }
        }

        if ($segments === [] || $isDirectory) {
            $segments[] = 'index';
        }

        $lastIndex = count($segments) - 1;
        $extension = strtolower((string) pathinfo($segments[$lastIndex], PATHINFO_EXTENSION));
        if ($extension === '') {
            $extension = $this->extensionForContentType($contentType) ?: 'asset';
            $segments[$lastIndex] .= '.' . $extension;
        }

        $querySlug = $this->querySlugForUrl($key);
        if ($querySlug !== '') {
            $segments[$lastIndex] = $this->appendSlugBeforeExtension($segments[$lastIndex], $querySlug);
        }

        // Keep the remote name only when its type is on the publish allowlist, so a
        // compromised source can't plant shell.php/.phtml/.phar under /assets/.
        return 'assets/imported/' . $host . '/' . AssetPolicy::safeRelativePath(implode('/', $segments));
    }

    /** Pre-IMP-1 naming, kept only to find files earlier imports saved. */
    private function legacyAssetPathForUrl(string $url, string $contentType = ''): string
    {
        $host = $this->sanitizePathSegment(strtolower((string) parse_url($url, PHP_URL_HOST)));
        if ($host === '') {
            $host = 'external';
        }

        $rawPath = rawurldecode((string) (parse_url($url, PHP_URL_PATH) ?: '/'));
        $isDirectory = str_ends_with($rawPath, '/');
        $path = trim($this->normalizeUrlPath($rawPath), '/');
        $segments = [];

        foreach ($path !== '' ? explode('/', $path) : [] as $segment) {
            $clean = $this->sanitizePathSegment($segment);
            if ($clean !== '') {
                $segments[] = $clean;
            }
        }

        if ($segments === [] || $isDirectory) {
            $segments[] = 'index';
        }

        $lastIndex = count($segments) - 1;
        $extension = strtolower((string) pathinfo($segments[$lastIndex], PATHINFO_EXTENSION));
        if ($extension === '') {
            $extension = $this->extensionForContentType($contentType) ?: 'asset';
            $segments[$lastIndex] .= '.' . $extension;
        }

        $querySlug = $this->querySlugForUrl($url);
        if ($querySlug !== '') {
            $segments[$lastIndex] = $this->appendSlugBeforeExtension($segments[$lastIndex], $querySlug);
        }

        // Keep the remote name only when its type is on the publish allowlist, so a
        // compromised source can't plant shell.php/.phtml/.phar under /assets/.
        return 'assets/imported/' . $host . '/' . AssetPolicy::safeRelativePath(implode('/', $segments));
    }

    private function equivalentHosts(string $host): array
    {
        $host = strtolower(trim($host));
        $hosts = [$host => true];

        if (str_starts_with($host, 'www.')) {
            $hosts[substr($host, 4)] = true;
        } elseif ($host !== '') {
            $hosts['www.' . $host] = true;
        }

        return array_keys($hosts);
    }

    /**
     * Hosts that are this very site (the dashboard passes the request host): URLs
     * on them that point into wp-content/uploads/ are read from disk (IMP-9).
     *
     * @param string[] $hosts
     */
    public function setLocalHosts(array $hosts): void
    {
        $this->localHosts = array_values(array_unique(array_map(static fn($host): string => strtolower(trim((string) $host)), $hosts)));
    }

    /**
     * IMP-9: the root-relative path of the existing upload $url names, or null.
     * Applies when the URL's host is this site's own or a source host while
     * wp-content/uploads/ exists under the site root. The file must be a regular
     * file that really lives inside that folder (no .. or symlink escape) and not
     * server-executable content.
     *
     * @param string[] $sourceHosts
     */
    private function localUploadPath(string $url, array $sourceHosts): ?string
    {
        $parts = parse_url($url);
        $host = strtolower((string) ($parts['host'] ?? ''));
        $path = rawurldecode((string) ($parts['path'] ?? ''));
        if ($host === '' || ($at = strpos($path, '/wp-content/uploads/')) === false) {
            return null;
        }
        $uploads = $this->rootPath . '/wp-content/uploads';
        if (!is_dir($uploads) || (!in_array($host, $this->localHosts, true) && !$this->hostMatches($sourceHosts, $host))) {
            return null;
        }
        $relative = ltrim(substr($path, $at), '/');
        if (str_contains($relative, "\0") || str_contains($relative, '\\') || preg_match('~(^|/)\.\.?(/|$)~', $relative) === 1
            || preg_match('~(^|/)\.[^/]*$|\.(?:php\d?|phtml|phar|pl|py|cgi|sh|htaccess|ini)$~i', $relative) === 1
            || pathinfo($relative, PATHINFO_EXTENSION) === '') {
            return null;
        }
        $real = realpath($this->rootPath . '/' . $relative);
        $base = realpath($uploads);
        if ($real === false || $base === false || !is_file($real) || !str_starts_with($real, $base . '/')) {
            return null;
        }

        return $relative;
    }

    private function inPlaceContentType(string $relative): string
    {
        $type = function_exists('mime_content_type') ? @mime_content_type($this->rootPath . '/' . $relative) : false;

        return is_string($type) ? $type : '';
    }

    private function hostMatches(array $sourceHosts, string $host): bool
    {
        return in_array(strtolower($host), $sourceHosts, true);
    }

    private function fragmentSuffix(string $url): string
    {
        $fragment = parse_url($url, PHP_URL_FRAGMENT);
        return is_string($fragment) && $fragment !== '' ? '#' . rawurlencode(rawurldecode($fragment)) : '';
    }

    private function querySlugForUrl(string $url): string
    {
        $query = parse_url($url, PHP_URL_QUERY);
        if (!is_string($query) || $query === '') {
            return '';
        }

        $clean = preg_replace('/[^A-Za-z0-9._-]+/', '-', rawurldecode($query)) ?? '';
        $clean = trim($clean, '.-');
        $clean = $clean !== '' ? substr($clean, 0, 48) : 'query';

        return $clean . '-' . substr(sha1($query), 0, 8);
    }

    private function appendSlugBeforeExtension(string $filename, string $slug): string
    {
        $extension = pathinfo($filename, PATHINFO_EXTENSION);
        if ($extension === '') {
            return $filename . '-' . $slug;
        }

        return substr($filename, 0, -strlen($extension) - 1) . '-' . $slug . '.' . $extension;
    }

    private function sanitizePathSegment(string $segment): string
    {
        $clean = preg_replace('/[^A-Za-z0-9._-]+/', '-', $segment) ?? $segment;
        $clean = trim($clean, '.-');
        return $clean === '..' ? '' : $clean;
    }

    private function extensionForContentType(string $contentType): string
    {
        $type = strtolower(trim(explode(';', $contentType)[0] ?? ''));

        return [
            'text/css' => 'css',
            'text/javascript' => 'js',
            'application/javascript' => 'js',
            'application/x-javascript' => 'js',
            'image/jpeg' => 'jpg',
            'image/png' => 'png',
            'image/gif' => 'gif',
            'image/webp' => 'webp',
            'image/avif' => 'avif',
            'image/svg+xml' => 'svg',
            'image/x-icon' => 'ico',
            'font/woff' => 'woff',
            'font/woff2' => 'woff2',
            'application/font-woff' => 'woff',
            'application/font-woff2' => 'woff2',
            'application/pdf' => 'pdf',
            'audio/aac' => 'aac',
            'audio/mp4' => 'm4a',
            'audio/mpeg' => 'mp3',
            'audio/ogg' => 'ogg',
            'audio/wav' => 'wav',
            'audio/x-m4a' => 'm4a',
            'audio/x-wav' => 'wav',
            'video/mp4' => 'mp4',
            'video/quicktime' => 'mov',
            'video/webm' => 'webm',
            'application/rss+xml' => 'xml',
            'application/atom+xml' => 'xml',
            'application/rdf+xml' => 'xml',
            'application/xml' => 'xml',
            'text/xml' => 'xml',
            'application/json' => 'json',
            'text/json' => 'json',
            'text/plain' => 'txt',
        ][$type] ?? '';
    }

    private function extensionForStaticDocumentUrl(string $url): string
    {
        $path = strtolower((string) (parse_url($url, PHP_URL_PATH) ?: ''));
        $extension = strtolower((string) pathinfo($path, PATHINFO_EXTENSION));
        if (in_array($extension, ['xml', 'rss', 'rdf', 'atom', 'json', 'txt'], true)) {
            return $extension === 'rss' || $extension === 'rdf' || $extension === 'atom' ? 'xml' : $extension;
        }

        return $this->isLikelyFeedUrl($url) ? 'xml' : '';
    }

    private function assetLooksLikeCss(string $url, string $contentType): bool
    {
        $type = strtolower(trim(explode(';', $contentType)[0] ?? ''));
        return $type === 'text/css' || preg_match('/\.css(?:$|\?)/i', $url) === 1;
    }

    private function loadHtmlDocument(string $html, string $label): DOMDocument
    {
        if (!class_exists(DOMDocument::class)) {
            throw new RuntimeException('The DOM extension is required for external imports.');
        }

        $dom = new DOMDocument('1.0', 'UTF-8');
        libxml_use_internal_errors(true);
        $loaded = $dom->loadHTML($this->htmlForDom($html));
        libxml_clear_errors();

        if (!$loaded) {
            throw new RuntimeException('Unable to parse ' . $label . '.');
        }

        return $dom;
    }

    private function elementFromDomPath(DOMDocument $dom, array $domPath): DOMElement
    {
        $segments = array_values($domPath);
        if ($segments === []) {
            throw new RuntimeException('The selected element path was empty.');
        }

        $current = $dom->documentElement;
        if (!$current instanceof DOMElement) {
            throw new RuntimeException('The selected element could not be resolved.');
        }

        $first = $this->normalizeDomPathSegment($segments[0]);
        if ($first['tag'] === strtolower($current->tagName) && $first['index'] === 1) {
            array_shift($segments);
        }

        foreach ($segments as $segment) {
            $part = $this->normalizeDomPathSegment($segment);
            $current = $this->nthElementChildByTag($current, $part['tag'], $part['index']);
            if (!$current instanceof DOMElement) {
                throw new RuntimeException('The selected element no longer matches the imported source.');
            }
        }

        return $current;
    }

    private function normalizeDomPathSegment(mixed $segment): array
    {
        if (!is_array($segment)) {
            throw new RuntimeException('The selected element path was not valid.');
        }

        $tag = strtolower(trim((string) ($segment['tag'] ?? '')));
        $index = (int) ($segment['index'] ?? 0);

        if ($tag === '' || preg_match('/^[a-z][a-z0-9:-]*$/', $tag) !== 1 || $index < 1) {
            throw new RuntimeException('The selected element path contained an invalid segment.');
        }

        return ['tag' => $tag, 'index' => $index];
    }

    private function nthElementChildByTag(DOMElement $parent, string $tag, int $index): ?DOMElement
    {
        $seen = 0;

        foreach ($parent->childNodes as $child) {
            if (!($child instanceof DOMElement) || strtolower($child->tagName) !== $tag) {
                continue;
            }

            $seen++;
            if ($seen === $index) {
                return $child;
            }
        }

        return null;
    }

    private function replaceOuterHtml(DOMDocument $owner, DOMElement $element, string $html): void
    {
        $parent = $element->parentNode;
        if (!$parent instanceof DOMNode) {
            throw new RuntimeException('Unable to replace selected element.');
        }

        foreach ($this->fragmentNodes($owner, $html) as $node) {
            $parent->insertBefore($node, $element);
        }
        $parent->removeChild($element);
    }

    private function replaceInnerHtml(DOMDocument $owner, DOMElement $element, string $html): void
    {
        while ($element->firstChild) {
            $element->removeChild($element->firstChild);
        }

        foreach ($this->fragmentNodes($owner, $html) as $node) {
            $element->appendChild($node);
        }
    }

    private function fragmentNodes(DOMDocument $owner, string $html): array
    {
        $fragment = $this->loadHtmlDocument('<!doctype html><html><body>' . $html . '</body></html>', 'template fragment');
        $body = $fragment->getElementsByTagName('body')->item(0);
        if (!$body instanceof DOMElement) {
            return [];
        }

        $nodes = [];
        foreach ($body->childNodes as $child) {
            $nodes[] = $owner->importNode($child, true);
        }

        return $nodes;
    }

    private function titleFromHtml(string $html): string
    {
        if (preg_match('/<title[^>]*>(.*?)<\/title>/is', $html, $match) === 1) {
            return trim(html_entity_decode(strip_tags($match[1]), ENT_QUOTES, 'UTF-8'));
        }

        return '';
    }

    private function templateFilename(string $kind): string
    {
        return self::TEMPLATE_FILES[$kind] ?? throw new RuntimeException('Unknown template kind: ' . $kind);
    }

    private function importsPath(): string
    {
        return $this->editPath . '/storage/external-imports';
    }

    private function assertImportId(string $id): void
    {
        if (preg_match('/^[a-z0-9-]+$/', $id) !== 1) {
            throw new RuntimeException('Invalid import id.');
        }
    }

    private function htmlForDom(string $html): string
    {
        return '<?xml encoding="UTF-8">' . $html;
    }

    private function stripDomEncodingHack(string $html): string
    {
        return preg_replace('/<\?xml\s+encoding=["\']UTF-8["\']\??>\s*/i', '', $html) ?? $html;
    }

    private function restorePlaceholderTokens(string $html): string
    {
        return restore_placeholder_tokens($html);
    }

    private function recordSkippedUrl(array &$skipped, string $url, string $message): void
    {
        $skipped[$this->withoutFragment($url)] = $this->withoutFragment($url) . ' - ' . $message;
    }

    private function emitProgress(array $event): void
    {
        if (is_callable($this->progressCallback)) {
            ($this->progressCallback)($event);
        }
    }

    // ---- IMP-5: what WordPressApiImporter needs from the importer ----------------------------

    /** The URL as the importer would fetch it (adds https://, validates the scheme). */
    public function normalizeSourceUrl(string $url): string
    {
        return $this->normalizeHttpUrl($url);
    }

    /** Fetch a page's HTML (SSRF-guarded, redirects followed by hand); throws on HTTP errors. */
    public function fetchHtmlPage(string $url): string
    {
        return (string) $this->fetchHtml($url)['html'];
    }

    /**
     * GET a JSON document. Redirects are followed by hand with the SSRF check on
     * every hop; HTTP error statuses do not throw (the caller decides what a 401
     * or 404 means). Headers are lower-cased (x-wp-totalpages, ...).
     *
     * @return array{status:int, headers:array<string,string>, data:mixed, url:string}
     */
    public function fetchJson(string $url): array
    {
        $current = $this->normalizeHttpUrl($url);
        for ($hop = 0; $hop <= self::MAX_FETCH_REDIRECTS; $hop++) {
            $this->assertPublicUrl($current);
            $this->refreshExecutionBudget();
            $response = $this->streamRequestOnce($current, self::HTML_FETCH_TIMEOUT_SECONDS, self::MAX_HTML_BYTES, "Accept: application/json\r\n");
            if ($this->isRedirectStatus($response['status']) && (string) $response['location'] !== '') {
                $next = $this->absolutizeUrl((string) $response['location'], $current, false);
                if ($next === null) {
                    throw new RuntimeException('Unable to follow redirect to ' . $response['location'] . '.');
                }
                $current = $this->normalizeHttpUrl($next);
                continue;
            }

            $body = trim((string) preg_replace('/^\xEF\xBB\xBF/', '', (string) $response['body']));
            $data = json_decode($body, true);
            if ($data === null && ($start = strcspn($body, '[{')) > 0 && $start < strlen($body)) {
                $data = json_decode(substr($body, $start), true); // PHP notices printed before the JSON
            }

            return ['status' => (int) $response['status'], 'headers' => (array) ($response['headers'] ?? []), 'data' => $data, 'url' => $current];
        }

        throw new RuntimeException('Too many redirects while fetching ' . $url . '.');
    }

    /**
     * Run $fn with the importer set up for content outside a crawl job: scripts
     * are never mirrored, the byte budget starts fresh, and the previous state is
     * restored afterwards. The asset index is saved at the end.
     *
     * @param string[] $sourceHosts
     */
    private function inContentSession(array $sourceHosts, ?callable $progress, callable $fn): mixed
    {
        $previous = [$this->canon, $this->jobKeepsScripts, $this->jobImageVariants, $this->refreshAssets, $this->progressCallback, $this->linksOnly];
        $this->canon = new UrlCanonicalizer($sourceHosts, $this->ignoredParams, $this->preferOriginals);
        $this->jobKeepsScripts = false;
        $this->jobImageVariants = null;
        $this->refreshAssets = false;
        $this->linksOnly = false;
        $this->progressCallback = $progress;
        $this->bytesUsed = 0;
        $this->refreshExecutionBudget();
        try {
            return $fn();
        } finally {
            [$this->canon, $this->jobKeepsScripts, $this->jobImageVariants, $this->refreshAssets, $this->progressCallback, $this->linksOnly] = $previous;
            $this->assetIndex()->save();
        }
    }

    /**
     * Mirror the media an HTML fragment references (one file per image, IMP-1) and
     * point the fragment at the local copies. Links to pages of the source site
     * become root-relative. A fragment with nothing to mirror is returned as is.
     *
     * @param string[] $sourceHosts
     * @return array{html:string, assets_saved:string[], assets_failed:string[]}
     */
    public function localizeContent(string $html, string $pageUrl, array $sourceHosts, ?callable $progress = null): array
    {
        if (preg_match('/<(?:img|source|video|audio|a|picture|embed|object|iframe)\b|url\(/i', $html) !== 1) {
            return ['html' => $html, 'assets_saved' => [], 'assets_failed' => []];
        }

        return $this->inContentSession($sourceHosts, $progress, function () use ($html, $pageUrl, $sourceHosts): array {
            $assetMap = [];
            $assetsSaved = [];
            $assetsFailed = [];
            $nonEssential = [];
            $rewritten = $this->rewriteImportedHtmlReferences('<!doctype html><html><head><meta charset="utf-8"></head><body>' . $html . '</body></html>', $pageUrl, $sourceHosts, $assetMap, $assetsSaved, $assetsFailed, $nonEssential);
            $out = $html;
            if (preg_match('~<body[^>]*>(.*)</body>~is', $rewritten['html'], $match) === 1) {
                $out = trim($match[1]);
            }

            return ['html' => $out, 'assets_saved' => array_keys($assetsSaved), 'assets_failed' => array_values($assetsFailed)];
        });
    }

    /**
     * Mirror one image (and, through IMP-1, its WordPress size siblings) and return
     * its root-relative local URL, or null when it could not be downloaded.
     *
     * @param string[] $sourceHosts
     */
    public function mirrorImage(string $url, array $sourceHosts, ?callable $progress = null): ?string
    {
        return $this->inContentSession($sourceHosts, $progress, function () use ($url, $sourceHosts): ?string {
            $url = $this->withoutFragment($this->normalizeHttpUrl($url));
            $assetMap = [];
            $assetsSaved = [];
            $assetsFailed = [];
            $path = $this->imageVariants === 'largest'
                ? $this->resolveImageGroup([['raw' => $url, 'descriptor' => '', 'src' => true]], $url, $sourceHosts, $assetMap, $assetsSaved, $assetsFailed)
                : null;
            $path ??= $this->mirrorAsset($url, $sourceHosts, $assetMap, $assetsSaved, $assetsFailed);

            return $path !== null ? '/' . ltrim($path, '/') : null;
        });
    }

    /**
     * The hosts that count as the same source as $url (www and bare).
     *
     * @return string[]
     */
    public function sourceHostsFor(string $url): array
    {
        $host = strtolower((string) parse_url($this->normalizeHttpUrl($url), PHP_URL_HOST));

        return $this->equivalentHosts($host);
    }


    private function refreshExecutionBudget(): void
    {
        if (function_exists('ignore_user_abort')) {
            @ignore_user_abort(true);
        }

        if (function_exists('set_time_limit')) {
            @set_time_limit(self::IMPORT_EXECUTION_SECONDS);
        }

        @ini_set('max_execution_time', (string) self::IMPORT_EXECUTION_SECONDS);
    }
}
