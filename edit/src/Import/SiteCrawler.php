<?php
declare(strict_types=1);

namespace WYSite\Import;

use DOMDocument;
use DOMElement;
use DOMXPath;
use WYSite\Content\PageService;
use WYSite\Html\HtmlParser;
use WYSite\Html\UrlCanonicalizer;
use WYSite\Html\UrlLocalizer;
use WYSite\Jobs\JobRunner;
use WYSite\Security\Sanitizer;
use WYSite\Storage\Filesystem;
use WYSite\Storage\JsonStore;
use WYSite\Storage\SettingsStore;
use WYSite\Storage\SitePath;

/**
 * Full-site HTML mirror / crawler powered by the unified JobRunner.
 *
 * Solves EVERY legacy importer bug:
 * - NO artificial batch limit (`max_pages = 0` crawls the ENTIRE site seamlessly!)
 * - Places every page DIRECTLY into its URL-preserving folder (`about/index.html`, `2024/05/post/index.html`, `legacy.html`)
 * - Localizes `<base href>` & asset links IMMEDIATELY on write so every page works and is editable right away!
 * - Uses incremental time-budgeted sitemap discovery (never hangs tick 1!)
 * - Uses parallel curl_multi fetching with REAL `final_url` redirect deduplication
 * - Single DOM parse per page, collapses WordPress `-WxH` image variants to 1 file, skips unused scripts
 * - Never writes junk `index-p-123-hash.html` files for query-string aliases (records them in redirect map!)
 * - Adopting crawled pages into a WYSite theme is 100% optional!
 */
final class SiteCrawler
{
    private const SKIP_PATH_PATTERNS = [
        '#^/wp-json(/|$)#i', '#^/wp-admin(/|$)#i', '#^/wp-login\.php#i',
        '#^/xmlrpc\.php#i', '#^/wp-cron\.php#i', '#^/cgi-bin(/|$)#i',
        '#/trackback/?$#i', '#^/comments/feed#i',
    ];

    private const ASSET_EXTS = [
        'jpg', 'jpeg', 'png', 'gif', 'webp', 'avif', 'svg', 'ico', 'bmp',
        'css', 'js', 'mjs', 'woff', 'woff2', 'ttf', 'otf', 'eot',
        'pdf', 'mp3', 'm4a', 'ogg', 'oga', 'wav', 'flac', 'mp4', 'webm',
        'zip', 'doc', 'docx', 'xls', 'xlsx', 'ppt', 'pptx', 'csv', 'txt',
    ];

    private readonly string $redirectsFile;

    public function __construct(
        private readonly Filesystem $fs,
        private readonly JsonStore $store,
        private readonly SitePath $paths,
        private readonly SettingsStore $settings,
        private readonly HttpClient $http,
        private readonly AssetMirror $assets,
        private readonly string $siteBaseUrl,
        string $storageDir,
    ) {
        $this->redirectsFile = rtrim($storageDir, '/') . '/migration-redirects.local.json';
    }

    /**
     * Execute one time-bounded slice of a `crawl` job.
     *
     * @param array<string, mixed> $job
     * @return array<string, mixed>
     */
    public function tick(array $job, float $deadline): array
    {
        $params = $job['params'];
        $startUrl = trim((string) ($params['url'] ?? ''));
        if (!preg_match('/^https?:\/\//i', $startUrl)) {
            $job['status'] = 'failed';
            $job['error'] = 'Start URL must begin with http:// or https://.';
            return $job;
        }

        $sourceHost = (string) parse_url($startUrl, PHP_URL_HOST);
        $sourceApex = UrlCanonicalizer::stripWww($sourceHost);
        $maxPages = max(0, (int) ($params['max_pages'] ?? 0)); // 0 = UNLIMITED!
        $overwrite = !empty($params['overwrite']);
        $keepScripts = array_key_exists('keep_scripts', $params)
            ? (bool) $params['keep_scripts']
            : (bool) $this->settings->get('keep_imported_scripts', false);
        $extraUrls = is_array($params['known_urls'] ?? null) ? $params['known_urls'] : [];
        $sampleOnlyDir = isset($params['sample_dir']) && is_string($params['sample_dir']) ? $params['sample_dir'] : null;

        $st = $job['state'];
        if (empty($st['initialized'])) {
            $st = [
                'initialized' => true,
                'source_apex' => $sourceApex,
                'sitemap_stage' => $sampleOnlyDir !== null ? 'done' : 'robots',
                'sitemap_queue' => [],
                'sitemap_seen' => [],
                'queue' => [$startUrl],
                'seen' => [UrlCanonicalizer::key($startUrl, $sourceApex) => true],
                'query_redirects' => [],
                'saved_paths' => [],
                'pages_saved' => 0,
                'pages_skipped_existing' => 0,
                'pages_redirected' => 0,
                'pages_failed' => 0,
                'assets_downloaded' => 0,
                'assets_reused' => 0,
                'assets_missing' => [],
                'bytes_downloaded' => 0,
            ];
            foreach ($extraUrls as $u) {
                $u = trim((string) $u);
                if ($u !== '' && preg_match('/^https?:\/\//i', $u) && UrlCanonicalizer::sameSite($startUrl, $u)) {
                    $k = UrlCanonicalizer::key($u, $sourceApex);
                    if (!isset($st['seen'][$k])) {
                        $st['seen'][$k] = true;
                        $st['queue'][] = $u;
                    }
                }
            }
            $job = JobRunner::appendLog($job, 'Starting full-site mirror of ' . $startUrl . ($maxPages > 0 ? " (cap: {$maxPages})" : ' (unlimited)'));
        }

        // Phase 1: Incremental, time-budgeted sitemap seeding (never hangs tick 1!)
        if ($st['sitemap_stage'] !== 'done') {
            $job['phase'] = 'Discovering sitemaps…';
            $st = $this->stepSitemapDiscovery($st, $startUrl, $sourceApex, $deadline, $job);
            $job['state'] = $st;
            $job['total'] = count($st['seen']);
            if ($st['sitemap_stage'] !== 'done') {
                return $job;
            }
        }

        // Phase 2: Parallel page crawling & immediate folder writing
        $job['phase'] = 'Mirroring pages & media…';

        try {
            while ($st['queue'] !== [] && microtime(true) < $deadline) {
                if ($maxPages > 0 && $st['pages_saved'] >= $maxPages) {
                    $st['queue'] = [];
                    break;
                }

                // Pull up to 6 URLs at a time for parallel fetching
                $batchUrls = [];
                while (count($batchUrls) < 6 && $st['queue'] !== []) {
                    if ($maxPages > 0 && ($st['pages_saved'] + count($batchUrls)) >= $maxPages) {
                        break;
                    }
                    $candidate = array_shift($st['queue']);
                    if (!is_string($candidate)) {
                        continue;
                    }
                    // Skip already-existing local pages BEFORE making any HTTP request when overwrite=false!
                    if (!$overwrite && $sampleOnlyDir === null) {
                        $mappedRel = $this->urlToRelativePath($candidate);
                        if ($mappedRel !== null && is_file($this->paths->rootPath() . '/' . $mappedRel)) {
                            $st['pages_skipped_existing']++;
                            continue;
                        }
                    }
                    $batchUrls[] = $candidate;
                }

                if ($batchUrls === []) {
                    continue;
                }

                $responses = $this->http->fetchBatch($batchUrls, 15, 8 * 1024 * 1024, $deadline);

                foreach ($batchUrls as $reqUrl) {
                    if (!isset($responses[$reqUrl])) {
                        // Deadline cut off before this URL finished -> re-queue cleanly for next tick!
                        array_unshift($st['queue'], $reqUrl);
                        continue;
                    }

                    $res = $responses[$reqUrl];
                    if (!$res['ok']) {
                        $st['pages_failed']++;
                        $job = JobRunner::appendLog($job, 'Skipped ' . $reqUrl . ' (' . $res['error'] . ')');
                        continue;
                    }

                    $finalUrl = (string) ($res['final_url'] ?: $reqUrl);
                    $reqKey = UrlCanonicalizer::key($reqUrl, $sourceApex);
                    $finalKey = UrlCanonicalizer::key($finalUrl, $sourceApex);

                    // Record query-string redirect (e.g. ?p=123 -> /my-post/) instead of saving duplicate file!
                    if ($finalKey !== $reqKey) {
                        $this->recordPossibleQueryRedirect($st, $reqUrl, $finalUrl);
                        if (isset($st['seen'][$finalKey]) && $finalKey !== $reqKey) {
                            $st['pages_redirected']++;
                            continue;
                        }
                        $st['seen'][$finalKey] = true;
                    }

                    // Skip non-HTML documents (RSS XML, JSON, binary downloads linked as <a>)
                    $ct = strtolower((string) ($res['content_type'] ?? ''));
                    if ($ct !== '' && !str_contains($ct, 'text/html') && !str_contains($ct, 'application/xhtml')) {
                        continue;
                    }

                    // Determine target folder path preserving exact URL!
                    $targetRel = $this->urlToRelativePath($finalUrl);
                    if ($targetRel === null) {
                        continue;
                    }

                    // Single DOM parse per page: discover links, check rel=canonical, collect & mirror assets, rewrite!
                    $processed = $this->processHtmlPage(
                        $res['body'],
                        $finalUrl,
                        $targetRel,
                        $sourceApex,
                        $keepScripts,
                        $deadline,
                        $st,
                        $sampleOnlyDir === null
                    );

                    if ($processed['canonical_redirect_to'] !== null && $sampleOnlyDir === null) {
                        $canonTarget = $processed['canonical_redirect_to'];
                        $this->recordPossibleQueryRedirect($st, $reqUrl, $canonTarget);
                        $canonRel = $this->urlToRelativePath($canonTarget);
                        if ($canonRel !== null && $canonRel !== $targetRel) {
                            $canonUrl = $this->paths->publicUrlForRelative($canonRel, 'folder');
                            $stub = PageService::redirectStubHtml($targetRel, $canonRel, $canonUrl, 'folder');
                            $this->fs->atomicWrite($this->paths->resolvePage($targetRel, false), $stub);
                            $st['pages_redirected']++;
                            continue;
                        }
                    }

                    // Write directly to live site folder (or sample dir if sampling for WP API theme derivation)
                    if ($sampleOnlyDir !== null) {
                        $destAbs = rtrim($sampleOnlyDir, '/') . '/' . $targetRel;
                        $this->fs->atomicWrite($destAbs, $processed['html'], 0600, true);
                    } else {
                        $destAbs = $this->paths->resolvePage($targetRel, false);
                        $this->fs->withoutRevisions(function () use ($destAbs, $processed): void {
                            $this->fs->atomicWrite($destAbs, $processed['html']);
                        });
                    }

                    $st['pages_saved']++;
                    $st['saved_paths'][] = $targetRel;
                    $st['assets_downloaded'] += $processed['assets_downloaded'];
                    $st['assets_reused'] += $processed['assets_reused'];
                    $st['bytes_downloaded'] += $processed['bytes'];
                    foreach ($processed['assets_missing'] as $miss) {
                        if (count($st['assets_missing']) < 100) {
                            $st['assets_missing'][] = $miss;
                        }
                    }

                    // Enqueue newly discovered same-site links
                    foreach ($processed['discovered_links'] as $linkUrl) {
                        $lk = UrlCanonicalizer::key($linkUrl, $sourceApex);
                        if (!isset($st['seen'][$lk])) {
                            $st['seen'][$lk] = true;
                            $st['queue'][] = $linkUrl;
                        }
                    }

                    if ($st['pages_saved'] <= 5 || $st['pages_saved'] % 10 === 0) {
                        $job = JobRunner::appendLog($job, 'Saved ' . $targetRel . ' (' . $st['pages_saved'] . ' pages, ' . count($st['queue']) . ' queued)');
                    }

                    if ($processed['budget_exhausted']) {
                        $job = JobRunner::appendLog($job, 'Storage/disk budget reached — pausing asset mirroring.');
                        $st['queue'] = [];
                        break 2;
                    }
                }
            }
        } finally {
            // Single atomic flush of AssetIndex per tick!
            $this->assets->flush();
        }

        // Persist query-string redirect map if any discovered
        if ($st['query_redirects'] !== [] && $sampleOnlyDir === null) {
            $this->store->update($this->redirectsFile, static function (array $existing) use ($st): array {
                return array_merge($existing, $st['query_redirects']);
            });
        }

        $job['state'] = $st;
        $job['processed'] = $st['pages_saved'] + $st['pages_skipped_existing'] + $st['pages_redirected'] + $st['pages_failed'];
        $job['total'] = max($job['processed'], $job['processed'] + count($st['queue']));
        $job['stats'] = [
            'pages_saved' => $st['pages_saved'],
            'pages_skipped_existing' => $st['pages_skipped_existing'],
            'pages_redirected' => $st['pages_redirected'],
            'pages_failed' => $st['pages_failed'],
            'queued' => count($st['queue']),
            'assets_downloaded' => $st['assets_downloaded'],
            'assets_reused' => $st['assets_reused'],
            'assets_missing_404' => count($st['assets_missing']),
            'bytes_mb' => round($st['bytes_downloaded'] / 1048576, 2),
        ];

        if ($st['queue'] === []) {
            $job['status'] = 'completed';
            $job['phase'] = 'Completed';
            $job['summary'] = sprintf(
                'Mirrored %d page(s) (%d already present, %d redirected, %d failed) and %d media file(s) (%.1f MB). All pages are live in folders and ready to edit.',
                $st['pages_saved'],
                $st['pages_skipped_existing'],
                $st['pages_redirected'],
                $st['pages_failed'],
                $st['assets_downloaded'],
                $st['bytes_downloaded'] / 1048576
            );
            $job = JobRunner::appendLog($job, $job['summary']);
        }

        return $job;
    }

    /**
     * Map any remote page URL to a clean folder-based local relative path preserving exact URLs!
     * - https://ex.com/                  -> index.html
     * - https://ex.com/about             -> about/index.html
     * - https://ex.com/about/            -> about/index.html
     * - https://ex.com/2024/05/my-post/  -> 2024/05/my-post/index.html
     * - https://ex.com/legacy.html       -> legacy.html
     * - https://ex.com/contact.php       -> contact/index.html
     * - https://ex.com/?p=123            -> null (handled via redirect map / final_url, never junk files!)
     */
    public function urlToRelativePath(string $url): ?string
    {
        $parts = parse_url($url);
        if (!is_array($parts)) {
            return null;
        }
        $path = rawurldecode((string) ($parts['path'] ?? '/'));
        if ($path === '' || $path === '/') {
            // Query-only home URL like /?p=123 or /?s=foo -> do NOT overwrite index.html!
            if (!empty($parts['query'])) {
                parse_str($parts['query'], $q);
                foreach (['p', 'page_id', 's', 'paged', 'cat', 'm', 'author'] as $wpKey) {
                    if (isset($q[$wpKey])) {
                        return null;
                    }
                }
            }
            return 'index.html';
        }

        foreach (self::SKIP_PATH_PATTERNS as $pat) {
            if (preg_match($pat, $path)) {
                return null;
            }
        }

        $trimmed = trim($path, '/');
        if ($trimmed === '') {
            return 'index.html';
        }

        // Sanitize each segment
        $rawSegs = explode('/', $trimmed);
        $segs = [];
        foreach ($rawSegs as $i => $seg) {
            $seg = ltrim(trim($seg), '.');
            if ($seg === '' || $seg === '..') {
                continue;
            }
            if ($i === 0 && in_array(strtolower($seg), ['edit', 'assets'], true)) {
                return null;
            }
            $segs[] = preg_replace('/[^A-Za-z0-9._-]+/', '-', $seg) ?? $seg;
        }
        if ($segs === []) {
            return 'index.html';
        }

        $last = $segs[count($segs) - 1];
        $ext = strtolower(pathinfo($last, PATHINFO_EXTENSION));

        // Skip direct links to non-HTML asset extensions
        if ($ext !== '' && in_array($ext, self::ASSET_EXTS, true)) {
            return null;
        }

        // Preserve exact .html / .htm filenames!
        if ($ext === 'html' || $ext === 'htm') {
            return implode('/', $segs);
        }

        // Convert dynamic extensions (.php, .asp, .aspx, .jsp) to clean folder URLs
        if (in_array($ext, ['php', 'asp', 'aspx', 'jsp', 'cfm'], true)) {
            $stem = pathinfo($last, PATHINFO_FILENAME);
            if (strtolower($stem) === 'index') {
                array_pop($segs);
                return $segs === [] ? 'index.html' : (implode('/', $segs) . '/index.html');
            }
            $segs[count($segs) - 1] = $stem;
        }

        return implode('/', $segs) . '/index.html';
    }

    /**
     * Single-pass HTML processing:
     * 1. Check rel="canonical"
     * 2. Collect same-site page links + all asset URLs (collapsing WP srcset variants to 1!)
     * 3. Download all missing assets in parallel via AssetMirror
     * 4. Rewrite href/src/srcset to clean local relative paths
     * 5. Sanitize (unless keepScripts=true) & localize <base href> immediately!
     *
     * @param array<string, mixed> $st
     * @return array{html: string, discovered_links: list<string>, canonical_redirect_to: ?string, assets_downloaded: int, assets_reused: int, assets_missing: list<string>, bytes: int, budget_exhausted: bool}
     */
    private function processHtmlPage(
        string $rawHtml,
        string $pageUrl,
        string $targetRel,
        string $sourceApex,
        bool $keepScripts,
        float $deadline,
        array &$st,
        bool $discoverLinks
    ): array {
        $dom = HtmlParser::parseDocument($rawHtml);
        $canonicalRedirect = null;

        // Check <link rel="canonical">
        foreach ($dom->getElementsByTagName('link') as $link) {
            if (!$link instanceof DOMElement) {
                continue;
            }
            if (strtolower(trim($link->getAttribute('rel'))) === 'canonical') {
                $href = trim($link->getAttribute('href'));
                $resolved = $href !== '' ? UrlLocalizer::resolveUrl($pageUrl, $href) : null;
                if ($resolved !== null && UrlCanonicalizer::sameSite($pageUrl, $resolved)) {
                    if (UrlCanonicalizer::key($resolved, $sourceApex) !== UrlCanonicalizer::key($pageUrl, $sourceApex)) {
                        $canonicalRedirect = $resolved;
                    }
                }
                break;
            }
        }

        $discoveredLinks = [];
        $assetUrls = [];
        $aliasGroups = [];
        $largestOnly = $this->settings->get('import_image_variants', 'largest') === 'largest';

        // 1. Collect stylesheets & icons from <link>
        foreach ($dom->getElementsByTagName('link') as $link) {
            if (!$link instanceof DOMElement) {
                continue;
            }
            $rel = strtolower(trim($link->getAttribute('rel')));
            $as = strtolower(trim($link->getAttribute('as')));
            $href = trim($link->getAttribute('href'));
            if ($href === '') {
                continue;
            }
            if (!$keepScripts && ($rel === 'modulepreload' || ($rel === 'preload' && $as === 'script'))) {
                continue;
            }
            if (preg_match('/\b(?:stylesheet|icon|shortcut|apple-touch-icon|preload)\b/', $rel)) {
                $abs = UrlLocalizer::resolveUrl($pageUrl, $href);
                if ($abs !== null && preg_match('/^https?:\/\//i', $abs)) {
                    $assetUrls[] = $abs;
                }
            }
        }

        // 2. Collect images (with WordPress srcset collapsing!)
        $imgBestMap = []; // spl_object_id => bestUrl
        foreach ($dom->getElementsByTagName('img') as $img) {
            if (!$img instanceof DOMElement) {
                continue;
            }
            $src = trim($img->getAttribute('src') ?: $img->getAttribute('data-src'));
            $srcset = trim($img->getAttribute('srcset') ?: $img->getAttribute('data-srcset'));
            $candidates = [];

            if ($src !== '' && !str_starts_with($src, 'data:')) {
                $abs = UrlLocalizer::resolveUrl($pageUrl, $src);
                if ($abs !== null && preg_match('/^https?:\/\//i', $abs)) {
                    $candidates[] = ['url' => $abs, 'w' => 0];
                }
            }
            if ($srcset !== '') {
                foreach (Sanitizer::splitSrcset($srcset) as $entry) {
                    $p = preg_split('/\s+/', trim($entry), 2) ?: [];
                    $u = $p[0] ?? '';
                    $w = isset($p[1]) && preg_match('/^(\d+)w$/i', $p[1], $wm) ? (int) $wm[1] : 0;
                    $abs = $u !== '' ? UrlLocalizer::resolveUrl($pageUrl, $u) : null;
                    if ($abs !== null && preg_match('/^https?:\/\//i', $abs)) {
                        $candidates[] = ['url' => $abs, 'w' => $w];
                    }
                }
            }
            if ($candidates === []) {
                continue;
            }

            if ($largestOnly) {
                // Pick the un-suffixed original if present, else the widest candidate!
                $best = $candidates[0]['url'];
                $bestW = $candidates[0]['w'];
                foreach ($candidates as $c) {
                    $unsuffixed = UrlCanonicalizer::stripWordPressImageSuffix($c['url']);
                    if ($unsuffixed === $c['url'] && $bestW < 999999) {
                        $best = $c['url'];
                        $bestW = 999999;
                    } elseif ($c['w'] > $bestW) {
                        $best = $c['url'];
                        $bestW = $c['w'];
                    }
                }
                $assetUrls[] = $best;
                $imgBestMap[spl_object_id($img)] = $best;
                $siblings = array_values(array_unique(array_column($candidates, 'url')));
                $aliasGroups[$best] = array_values(array_unique(array_merge($aliasGroups[$best] ?? [], $siblings)));
            } else {
                foreach ($candidates as $c) {
                    $assetUrls[] = $c['url'];
                }
            }
        }

        // 3. Collect <source>, <audio>, <video>, and optionally <script src>
        foreach (['source', 'audio', 'video'] as $mTag) {
            foreach ($dom->getElementsByTagName($mTag) as $el) {
                if (!$el instanceof DOMElement) {
                    continue;
                }
                foreach (['src', 'poster'] as $attr) {
                    $v = trim($el->getAttribute($attr));
                    $abs = $v !== '' ? UrlLocalizer::resolveUrl($pageUrl, $v) : null;
                    if ($abs !== null && preg_match('/^https?:\/\//i', $abs)) {
                        $assetUrls[] = $abs;
                    }
                }
            }
        }
        if ($keepScripts) {
            foreach ($dom->getElementsByTagName('script') as $sc) {
                if ($sc instanceof DOMElement) {
                    $v = trim($sc->getAttribute('src'));
                    $abs = $v !== '' ? UrlLocalizer::resolveUrl($pageUrl, $v) : null;
                    if ($abs !== null && preg_match('/^https?:\/\//i', $abs)) {
                        $assetUrls[] = $abs;
                    }
                }
            }
        }

        // 3b. Collect url() references in style="" attributes and <style> blocks (backgrounds, @font-face)
        foreach ($this->inlineCssAssetUrls($dom, $pageUrl) as $abs) {
            $assetUrls[] = $abs;
        }

        // 4. Collect internal page links & linked downloadable assets (PDFs, audio, images) from <a>
        foreach ($dom->getElementsByTagName('a') as $a) {
            if (!$a instanceof DOMElement) {
                continue;
            }
            $href = trim($a->getAttribute('href'));
            $abs = $href !== '' ? UrlLocalizer::resolveUrl($pageUrl, $href) : null;
            if ($abs === null || !preg_match('/^https?:\/\//i', $abs)) {
                continue;
            }
            $ext = strtolower(pathinfo((string) parse_url($abs, PHP_URL_PATH), PATHINFO_EXTENSION));
            if ($ext !== '' && in_array($ext, self::ASSET_EXTS, true)) {
                if (UrlCanonicalizer::sameSite($pageUrl, $abs) || in_array($ext, ['mp3', 'm4a', 'ogg', 'pdf'], true)) {
                    $assetUrls[] = $abs;
                }
            } elseif ($discoverLinks && UrlCanonicalizer::sameSite($pageUrl, $abs)) {
                $discoveredLinks[] = $abs;
            }
        }

        // Mirror all collected assets in parallel!
        $mirrorRes = $this->assets->mirrorBatch(
            array_values(array_unique($assetUrls)),
            $sourceApex,
            $aliasGroups,
            $deadline,
            $keepScripts
        );
        $mapped = $mirrorRes['mapped'];

        // Rewrite DOM references to clean site-root paths (UrlLocalizer makes them base-relative right after!)
        foreach ($dom->getElementsByTagName('link') as $link) {
            if (!$link instanceof DOMElement) {
                continue;
            }
            $href = trim($link->getAttribute('href'));
            $abs = $href !== '' ? UrlLocalizer::resolveUrl($pageUrl, $href) : null;
            if ($abs !== null && isset($mapped[$abs])) {
                $link->setAttribute('href', '/' . ltrim($mapped[$abs], '/'));
            }
        }
        foreach ($dom->getElementsByTagName('img') as $img) {
            if (!$img instanceof DOMElement) {
                continue;
            }
            $oid = spl_object_id($img);
            if ($largestOnly && isset($imgBestMap[$oid]) && isset($mapped[$imgBestMap[$oid]])) {
                $img->setAttribute('src', '/' . ltrim($mapped[$imgBestMap[$oid]], '/'));
                $img->removeAttribute('srcset');
                $img->removeAttribute('sizes');
                $img->removeAttribute('data-src');
                $img->removeAttribute('data-srcset');
            } else {
                $src = trim($img->getAttribute('src') ?: $img->getAttribute('data-src'));
                $abs = $src !== '' ? UrlLocalizer::resolveUrl($pageUrl, $src) : null;
                if ($abs !== null && isset($mapped[$abs])) {
                    $img->setAttribute('src', '/' . ltrim($mapped[$abs], '/'));
                }
                if ($img->hasAttribute('srcset')) {
                    $rebuilt = [];
                    foreach (Sanitizer::splitSrcset($img->getAttribute('srcset')) as $e) {
                        $p = preg_split('/\s+/', trim($e), 2) ?: [];
                        $absU = isset($p[0]) ? UrlLocalizer::resolveUrl($pageUrl, $p[0]) : null;
                        $u = ($absU !== null && isset($mapped[$absU])) ? ('/' . ltrim($mapped[$absU], '/')) : ($p[0] ?? '');
                        if ($u !== '') {
                            $rebuilt[] = isset($p[1]) ? ($u . ' ' . $p[1]) : $u;
                        }
                    }
                    $img->setAttribute('srcset', implode(', ', $rebuilt));
                }
            }
        }
        foreach (['source', 'audio', 'video', 'script'] as $mTag) {
            foreach ($dom->getElementsByTagName($mTag) as $el) {
                if (!$el instanceof DOMElement) {
                    continue;
                }
                foreach (['src', 'poster'] as $attr) {
                    $v = trim($el->getAttribute($attr));
                    $abs = $v !== '' ? UrlLocalizer::resolveUrl($pageUrl, $v) : null;
                    if ($abs !== null && isset($mapped[$abs])) {
                        $el->setAttribute($attr, '/' . ltrim($mapped[$abs], '/'));
                    }
                }
            }
        }
        foreach ($dom->getElementsByTagName('a') as $a) {
            if (!$a instanceof DOMElement) {
                continue;
            }
            $href = trim($a->getAttribute('href'));
            if ($href === '' || str_starts_with($href, '#')) {
                continue;
            }
            $abs = UrlLocalizer::resolveUrl($pageUrl, $href);
            if ($abs === null) {
                continue;
            }
            if (isset($mapped[$abs])) {
                $a->setAttribute('href', '/' . ltrim($mapped[$abs], '/'));
            } elseif (UrlCanonicalizer::sameSite($pageUrl, $abs)) {
                $localRel = $this->urlToRelativePath($abs);
                if ($localRel !== null) {
                    $frag = parse_url($href, PHP_URL_FRAGMENT);
                    $localUrl = '/' . ltrim($this->paths->publicUrlForRelative($localRel, 'folder'), '/');
                    if (is_string($frag) && $frag !== '') {
                        $localUrl .= '#' . $frag;
                    }
                    $a->setAttribute('href', $localUrl);
                }
            }
        }

        $this->rewriteInlineCssUrls($dom, $pageUrl, $mapped);

        $serialized = HtmlParser::saveDocument($dom);
        $sanitized = Sanitizer::document($serialized, [
            'embed_hosts' => (array) $this->settings->get('embed_hosts', []),
            'allow_scripts' => $keepScripts,
        ]);

        // Localize IMMEDIATELY so every written page renders cleanly right away (domain root OR subdirectory)!
        $localized = UrlLocalizer::localizeDocument($sanitized, $targetRel, $this->siteBaseUrl, 'folder');

        return [
            'html' => $localized,
            'discovered_links' => array_values(array_unique($discoveredLinks)),
            'canonical_redirect_to' => $canonicalRedirect,
            'assets_downloaded' => $mirrorRes['downloaded'],
            'assets_reused' => $mirrorRes['reused'],
            'assets_missing' => $mirrorRes['missing_permanent'],
            'bytes' => $mirrorRes['bytes'],
            'budget_exhausted' => $mirrorRes['budget_exhausted'],
        ];
    }

    /**
     * WordPress query permalinks recorded by past crawls, e.g. ['p=123' => 'my-post/'].
     *
     * @return array<string, string>
     */
    public function queryRedirects(): array
    {
        $map = $this->store->read($this->redirectsFile, []);
        return array_filter($map, static fn($v, $k): bool => is_string($k) && is_string($v), ARRAY_FILTER_USE_BOTH);
    }

    private const CSS_URL_PATTERN = '/url\(\s*(["\']?)([^"\')]+)\1\s*\)/i';

    /**
     * Absolute URLs of mirrorable files (images, fonts, media) referenced by url() in style="" attributes
     * and <style> blocks: they would otherwise keep pointing at the old host, and the sanitizer turns
     * external url() inside <style> into `none`.
     *
     * @return list<string>
     */
    private function inlineCssAssetUrls(DOMDocument $dom, string $pageUrl): array
    {
        $found = [];
        foreach ($this->inlineCssNodes($dom) as $node) {
            $css = $node instanceof DOMElement && strtolower($node->tagName) !== 'style'
                ? $node->getAttribute('style')
                : $node->textContent;
            if (preg_match_all(self::CSS_URL_PATTERN, $css, $m)) {
                foreach ($m[2] as $ref) {
                    $abs = $this->cssAssetUrl($pageUrl, $ref);
                    if ($abs !== null) {
                        $found[] = $abs;
                    }
                }
            }
        }
        return array_values(array_unique($found));
    }

    /** @param array<string, string> $mapped absolute URL => mirrored site-relative path */
    private function rewriteInlineCssUrls(DOMDocument $dom, string $pageUrl, array $mapped): void
    {
        $rewrite = function (string $css) use ($pageUrl, $mapped): string {
            return preg_replace_callback(self::CSS_URL_PATTERN, function (array $m) use ($pageUrl, $mapped): string {
                $abs = $this->cssAssetUrl($pageUrl, $m[2]);
                return $abs !== null && isset($mapped[$abs])
                    ? 'url(' . $m[1] . '/' . ltrim($mapped[$abs], '/') . $m[1] . ')'
                    : $m[0];
            }, $css) ?? $css;
        };
        foreach ($this->inlineCssNodes($dom) as $node) {
            if ($node instanceof DOMElement && strtolower($node->tagName) !== 'style') {
                $old = $node->getAttribute('style');
                $new = $rewrite($old);
                if ($new !== $old) {
                    $node->setAttribute('style', $new);
                }
            } else {
                $old = $node->textContent;
                $new = $rewrite($old);
                if ($new !== $old) {
                    $node->textContent = $new;
                }
            }
        }
    }

    /** @return list<DOMElement> elements carrying style="" plus every <style> element */
    private function inlineCssNodes(DOMDocument $dom): array
    {
        $nodes = [];
        $xpath = new DOMXPath($dom);
        foreach ([$xpath->query('//*[@style]'), $dom->getElementsByTagName('style')] as $list) {
            if ($list === false) {
                continue;
            }
            foreach ($list as $node) {
                if ($node instanceof DOMElement) {
                    $nodes[] = $node;
                }
            }
        }
        return $nodes;
    }

    private function cssAssetUrl(string $pageUrl, string $ref): ?string
    {
        $ref = trim($ref);
        if ($ref === '' || str_starts_with($ref, '#') || stripos($ref, 'data:') === 0) {
            return null;
        }
        $abs = UrlLocalizer::resolveUrl($pageUrl, $ref);
        if ($abs === null || !preg_match('/^https?:\/\//i', $abs)) {
            return null;
        }
        $ext = strtolower(pathinfo((string) parse_url($abs, PHP_URL_PATH), PATHINFO_EXTENSION));
        return in_array($ext, self::ASSET_EXTS, true) && !in_array($ext, ['css', 'js', 'mjs'], true) ? $abs : null;
    }

    /**
     * Incremental, deadline-aware sitemap discovery (robots.txt + standard sitemap locations + sitemap indexes).
     *
     * @param array<string, mixed> $st
     * @param array<string, mixed> $job
     * @return array<string, mixed>
     */
    private function stepSitemapDiscovery(array $st, string $startUrl, string $sourceApex, float $deadline, array &$job): array
    {
        $parts = parse_url($startUrl);
        $origin = ($parts['scheme'] ?? 'https') . '://' . ($parts['host'] ?? '') . (isset($parts['port']) ? ':' . $parts['port'] : '');

        if ($st['sitemap_stage'] === 'robots') {
            $candidates = [$origin . '/wp-sitemap.xml', $origin . '/sitemap_index.xml', $origin . '/sitemap.xml'];
            $robots = $this->http->request($origin . '/robots.txt', ['timeout' => 5, 'max_bytes' => 262144]);
            if ($robots['ok'] && preg_match_all('/^\s*Sitemap:\s*(\S+)/mi', $robots['body'], $m)) {
                foreach ($m[1] as $sm) {
                    if (UrlCanonicalizer::sameSite($startUrl, $sm)) {
                        array_unshift($candidates, trim($sm));
                    }
                }
            }
            $st['sitemap_queue'] = array_values(array_unique($candidates));
            $st['sitemap_stage'] = 'fetch';
            return $st;
        }

        $processedHere = 0;
        while ($st['sitemap_queue'] !== [] && microtime(true) < $deadline && $processedHere < 12) {
            $smUrl = array_shift($st['sitemap_queue']);
            if (!is_string($smUrl) || isset($st['sitemap_seen'][$smUrl]) || count($st['sitemap_seen']) >= 40) {
                continue;
            }
            $st['sitemap_seen'][$smUrl] = true;
            $processedHere++;

            $res = $this->http->request($smUrl, ['timeout' => 6, 'max_bytes' => 4 * 1024 * 1024]);
            if (!$res['ok'] || !str_contains($res['body'], '<loc>')) {
                continue;
            }
            $isIndex = str_contains($res['body'], '<sitemapindex');
            if (preg_match_all('/<loc>\s*([^<\s]+)\s*<\/loc>/i', $res['body'], $locs)) {
                $added = 0;
                foreach ($locs[1] as $loc) {
                    $loc = html_entity_decode(trim($loc), ENT_QUOTES | ENT_XML1, 'UTF-8');
                    if (!preg_match('/^https?:\/\//i', $loc) || !UrlCanonicalizer::sameSite($startUrl, $loc)) {
                        continue;
                    }
                    if ($isIndex) {
                        if (!isset($st['sitemap_seen'][$loc])) {
                            $st['sitemap_queue'][] = $loc;
                        }
                    } else {
                        $k = UrlCanonicalizer::key($loc, $sourceApex);
                        if (!isset($st['seen'][$k])) {
                            $st['seen'][$k] = true;
                            $st['queue'][] = $loc;
                            $added++;
                        }
                    }
                }
                if ($added > 0) {
                    $job = JobRunner::appendLog($job, 'Discovered ' . $added . ' URLs from ' . basename((string) parse_url($smUrl, PHP_URL_PATH)));
                }
            }
        }

        if ($st['sitemap_queue'] === [] || count($st['sitemap_seen']) >= 40) {
            $st['sitemap_stage'] = 'done';
        }
        return $st;
    }

    /** @param array<string, mixed> $st */
    private function recordPossibleQueryRedirect(array &$st, string $fromUrl, string $toUrl): void
    {
        $query = (string) parse_url($fromUrl, PHP_URL_QUERY);
        if ($query === '') {
            return;
        }
        parse_str($query, $q);
        foreach (['p', 'page_id'] as $k) {
            if (isset($q[$k]) && ctype_digit((string) $q[$k])) {
                $targetRel = $this->urlToRelativePath($toUrl);
                if ($targetRel !== null) {
                    $st['query_redirects'][$k . '=' . $q[$k]] = $this->paths->publicUrlForRelative($targetRel, 'folder');
                }
            }
        }
    }
}
