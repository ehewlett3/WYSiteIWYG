<?php
declare(strict_types=1);

namespace WYSite\Import;

use WYSite\Content\BlogService;
use WYSite\Content\NavigationService;
use WYSite\Content\PageService;
use WYSite\Content\TemplateRenderer;
use WYSite\Html\ContentCleaner;
use WYSite\Html\HtmlParser;
use WYSite\Html\MarkerCodec;
use WYSite\Html\UrlCanonicalizer;
use WYSite\Html\UrlLocalizer;
use WYSite\Jobs\JobRunner;
use WYSite\Security\Sanitizer;
use WYSite\Storage\Filesystem;
use WYSite\Storage\SettingsStore;
use WYSite\Storage\SitePath;
use DOMElement;

/**
 * Fast, unlimited WordPress REST API importer (/wp-json/wp/v2/) on the unified JobRunner.
 * - Auto-detects WordPress REST endpoints and reports total posts/pages cleanly
 * - Fetches 100 items per request with parallel media mirroring (collapsing WP -WxH sizes to 1 file!)
 * - Reads RSS podcast feeds (/feed/podcast/ & /feed/) for <enclosure> + <itunes:duration> -> clean <audio> blocks
 * - Strips PowerPress boilerplate from body AND excerpts
 * - Places every post/page directly at its WordPress permalink folder (`<path>/index.html`)
 * - Never clobbers cleanly API-imported pages with sample crawls
 */
final class WordPressApiImporter
{
    private const PER_PAGE = 100;

    public function __construct(
        private readonly Filesystem $fs,
        private readonly SitePath $paths,
        private readonly SettingsStore $settings,
        private readonly HttpClient $http,
        private readonly AssetMirror $assets,
        private readonly TemplateRenderer $renderer,
        private readonly NavigationService $navigation,
        private readonly PageService $pages,
        private readonly BlogService $blog,
    ) {}

    /**
     * Probe a URL to detect whether WordPress REST API is available and count published posts & pages.
     *
     * @return array{is_wordpress: bool, api_base: string, site_name: string, tagline: string, posts_count: int, pages_count: int, post_types: list<array{slug: string, name: string, rest_base: string}>}
     */
    public function detect(string $url): array
    {
        $url = rtrim(trim($url), '/');
        $empty = [
            'is_wordpress' => false,
            'api_base' => '',
            'site_name' => '',
            'tagline' => '',
            'posts_count' => 0,
            'pages_count' => 0,
            'post_types' => [],
        ];
        if (!preg_match('/^https?:\/\//i', $url)) {
            return $empty;
        }

        // Try direct /wp-json/ first
        $apiRoot = $url . '/wp-json/';
        $res = $this->http->request($apiRoot, ['timeout' => 8, 'max_bytes' => 2 * 1024 * 1024]);
        $json = $res['ok'] ? json_decode($res['body'], true) : null;

        // Fall back to <link rel="https://api.w.org/"> on the start page
        if (!is_array($json) || !in_array('wp/v2', (array) ($json['namespaces'] ?? []), true)) {
            $home = $this->http->request($url . '/', ['timeout' => 8, 'max_bytes' => 2 * 1024 * 1024]);
            if ($home['ok'] && preg_match('/<link[^>]+rel=["\']https:\/\/api\.w\.org\/["\'][^>]+href=["\']([^"\']+)["\']/i', $home['body'], $m)) {
                $apiRoot = rtrim(html_entity_decode($m[1], ENT_QUOTES, 'UTF-8'), '/') . '/';
                $res = $this->http->request($apiRoot, ['timeout' => 8, 'max_bytes' => 2 * 1024 * 1024]);
                $json = $res['ok'] ? json_decode($res['body'], true) : null;
            }
        }

        if (!is_array($json) || !in_array('wp/v2', (array) ($json['namespaces'] ?? []), true)) {
            return $empty;
        }

        $apiV2 = rtrim($apiRoot, '/') . '/wp/v2';
        $postsProbe = $this->http->request($apiV2 . '/posts?per_page=1&_fields=id', ['timeout' => 6]);
        $pagesProbe = $this->http->request($apiV2 . '/pages?per_page=1&_fields=id', ['timeout' => 6]);

        $postsCount = (int) ($postsProbe['headers']['x-wp-total'] ?? 0);
        $pagesCount = (int) ($pagesProbe['headers']['x-wp-total'] ?? 0);

        $extraTypes = [];
        $typesProbe = $this->http->request($apiV2 . '/types', ['timeout' => 6]);
        if ($typesProbe['ok']) {
            $types = json_decode($typesProbe['body'], true);
            if (is_array($types)) {
                foreach ($types as $slug => $info) {
                    if (!is_array($info) || in_array($slug, ['post', 'page', 'attachment', 'wp_block', 'wp_template', 'wp_template_part', 'wp_navigation', 'nav_menu_item'], true)) {
                        continue;
                    }
                    $rb = (string) ($info['rest_base'] ?? '');
                    if ($rb !== '') {
                        $extraTypes[] = ['slug' => (string) $slug, 'name' => (string) ($info['name'] ?? $slug), 'rest_base' => $rb];
                    }
                }
            }
        }

        return [
            'is_wordpress' => true,
            'api_base' => $apiV2,
            'site_name' => html_entity_decode((string) ($json['name'] ?? ''), ENT_QUOTES | ENT_HTML5, 'UTF-8'),
            'tagline' => html_entity_decode((string) ($json['description'] ?? ''), ENT_QUOTES | ENT_HTML5, 'UTF-8'),
            'posts_count' => $postsCount,
            'pages_count' => $pagesCount,
            'post_types' => $extraTypes,
        ];
    }

    /**
     * Execute one time-bounded slice of a `wp-api` import job.
     *
     * @param array<string, mixed> $job
     * @return array<string, mixed>
     */
    public function tick(array $job, float $deadline): array
    {
        $params = $job['params'];
        $startUrl = rtrim(trim((string) ($params['url'] ?? '')), '/');
        $overwrite = !empty($params['overwrite']);
        $importEnclosures = array_key_exists('import_enclosures', $params) ? (bool) $params['import_enclosures'] : true;
        $enclosureCutoff = trim((string) ($params['enclosure_before'] ?? '')); // Optional YYYY-MM-DD cutoff (e.g. Substack handoff!)
        $extraRestBases = is_array($params['extra_types'] ?? null) ? $params['extra_types'] : [];

        $st = $job['state'];
        if (empty($st['initialized'])) {
            $probe = $this->detect($startUrl);
            if (!$probe['is_wordpress']) {
                $job['status'] = 'failed';
                $job['error'] = 'WordPress REST API (/wp-json/wp/v2/) was not reachable at ' . $startUrl . '. Try Full HTML Mirror instead.';
                return $job;
            }
            $sourceApex = UrlCanonicalizer::stripWww((string) parse_url($startUrl, PHP_URL_HOST));

            // Apply discovered site name/tagline if owner hasn't customized yet
            $this->settings->applyDiscoveredIdentity([
                'site_name' => $probe['site_name'],
                'tagline' => $probe['tagline'],
            ]);

            $collections = ['pages', 'posts'];
            foreach ($extraRestBases as $rb) {
                if (is_string($rb) && preg_match('/^[a-z0-9_-]+$/i', $rb)) {
                    $collections[] = $rb;
                }
            }

            $st = [
                'initialized' => true,
                'api_base' => $probe['api_base'],
                'source_apex' => $sourceApex,
                'stage' => 'taxonomies', // taxonomies -> enclosures -> fetch_items -> finalize
                'terms' => [],
                'users' => [],
                'enclosures' => [], // normalizedLinkKey => ['url' => ..., 'duration' => ...]
                'enclosure_feeds' => $importEnclosures ? [$startUrl . '/feed/podcast/', $startUrl . '/feed/'] : [],
                'enclosure_feed_idx' => 0,
                'enclosure_feed_page' => 1,
                'collections' => $collections,
                'collection_idx' => 0,
                'collection_page' => 1,
                'posts_total' => $probe['posts_count'],
                'pages_total' => $probe['pages_count'],
                'posts_imported' => 0,
                'pages_imported' => 0,
                'skipped_existing' => 0,
                'assets_downloaded' => 0,
                'assets_missing_404' => 0,
                'enclosures_mirrored' => 0,
                'bytes_downloaded' => 0,
            ];
            $job = JobRunner::appendLog($job, sprintf(
                'Detected WordPress REST API: %d posts, %d pages.',
                $probe['posts_count'],
                $probe['pages_count']
            ));
        }

        $apiBase = (string) $st['api_base'];
        $sourceApex = (string) $st['source_apex'];

        // Stage 1: Fetch categories, tags, and authors (fast paginated JSON)
        if ($st['stage'] === 'taxonomies') {
            $job['phase'] = 'Reading categories, tags, and authors…';
            $st['terms'] = array_merge(
                $this->fetchTermMap($apiBase . '/categories'),
                $this->fetchTermMap($apiBase . '/tags')
            );
            $st['users'] = $this->fetchUserMap($apiBase . '/users');
            $st['stage'] = $st['enclosure_feeds'] !== [] ? 'enclosures' : 'items';
            $job = JobRunner::appendLog($job, sprintf('Loaded %d terms and %d authors.', count($st['terms']), count($st['users'])));
            $job['state'] = $st;
            if (microtime(true) >= $deadline) {
                return $job;
            }
        }

        // Stage 2: Scan RSS feeds for podcast enclosures & itunes:duration (incremental!)
        if ($st['stage'] === 'enclosures') {
            $job['phase'] = 'Reading podcast enclosures from RSS feeds…';
            while ($st['enclosure_feed_idx'] < count($st['enclosure_feeds']) && microtime(true) < $deadline) {
                $feedBase = $st['enclosure_feeds'][$st['enclosure_feed_idx']];
                $pageNum = (int) $st['enclosure_feed_page'];
                $feedUrl = $pageNum === 1 ? $feedBase : ($feedBase . (str_contains($feedBase, '?') ? '&' : '?') . 'paged=' . $pageNum);
                $res = $this->http->request($feedUrl, ['timeout' => 8, 'max_bytes' => 4 * 1024 * 1024]);
                if (!$res['ok'] || !str_contains($res['body'], '<item>')) {
                    $st['enclosure_feed_idx']++;
                    $st['enclosure_feed_page'] = 1;
                    continue;
                }
                $found = $this->parseFeedEnclosures($res['body'], $sourceApex);
                foreach ($found as $linkKey => $enc) {
                    if (!isset($st['enclosures'][$linkKey])) {
                        $st['enclosures'][$linkKey] = $enc;
                    }
                }
                if ($found === [] || $pageNum >= 50) {
                    $st['enclosure_feed_idx']++;
                    $st['enclosure_feed_page'] = 1;
                } else {
                    $st['enclosure_feed_page'] = $pageNum + 1;
                }
            }
            if ($st['enclosure_feed_idx'] >= count($st['enclosure_feeds'])) {
                if ($st['enclosures'] !== []) {
                    $job = JobRunner::appendLog($job, 'Discovered ' . count($st['enclosures']) . ' podcast enclosures from RSS feeds.');
                }
                $st['stage'] = 'items';
            }
            $job['state'] = $st;
            if ($st['stage'] !== 'items') {
                return $job;
            }
        }

        // Stage 3: Page through WordPress REST collections (100/request!) and write directly into folders
        if ($st['stage'] === 'items') {
            $job['phase'] = 'Importing posts & pages…';
            $menuHtml = $this->navigation->currentMenuHtml();
            $pageTpl = $this->pages->loadActiveTemplate('page');
            $postTpl = $this->pages->loadActiveTemplate('blog-post');

            try {
                while ($st['collection_idx'] < count($st['collections']) && microtime(true) < $deadline) {
                    $collection = (string) $st['collections'][$st['collection_idx']];
                    $pageNum = (int) $st['collection_page'];
                    $url = $apiBase . '/' . $collection . '?per_page=' . self::PER_PAGE . '&page=' . $pageNum . '&status=publish&_embed=wp:featuredmedia';
                    $res = $this->http->request($url, ['timeout' => 20, 'max_bytes' => 16 * 1024 * 1024]);

                    if (!$res['ok']) {
                        // 400 rest_post_invalid_page_number signals end of collection
                        $st['collection_idx']++;
                        $st['collection_page'] = 1;
                        continue;
                    }

                    $items = json_decode($res['body'], true);
                    if (!is_array($items) || $items === []) {
                        $st['collection_idx']++;
                        $st['collection_page'] = 1;
                        continue;
                    }

                    $totalPages = max(1, (int) ($res['headers']['x-wp-totalpages'] ?? 1));

                    $this->fs->withoutRevisions(function () use (
                        $items,
                        $collection,
                        $startUrl,
                        $sourceApex,
                        $overwrite,
                        $enclosureCutoff,
                        $menuHtml,
                        $pageTpl,
                        $postTpl,
                        $deadline,
                        &$st
                    ): void {
                        foreach ($items as $item) {
                            if (!is_array($item)) {
                                continue;
                            }
                            $this->importSingleItem(
                                $item,
                                $collection,
                                $startUrl,
                                $sourceApex,
                                $overwrite,
                                $enclosureCutoff,
                                $menuHtml,
                                $pageTpl,
                                $postTpl,
                                $deadline,
                                $st
                            );
                        }
                    });

                    $job = JobRunner::appendLog($job, sprintf(
                        'Imported %s page %d/%d (%d posts, %d pages total).',
                        $collection,
                        $pageNum,
                        $totalPages,
                        $st['posts_imported'],
                        $st['pages_imported']
                    ));

                    if ($pageNum >= $totalPages || count($items) < self::PER_PAGE) {
                        $st['collection_idx']++;
                        $st['collection_page'] = 1;
                    } else {
                        $st['collection_page'] = $pageNum + 1;
                    }
                }
            } finally {
                $this->assets->flush();
            }

            if ($st['collection_idx'] >= count($st['collections'])) {
                $st['stage'] = 'finalize';
            }
        }

        // Stage 4: Rebuild blog index, tag pages, RSS feeds (with WP /feed/ mirrors!), sitemap
        if ($st['stage'] === 'finalize') {
            $job['phase'] = 'Building blog archive, RSS feeds & sitemap…';
            $this->settings->stateSave(['has_migrated_wp' => true]);
            $this->blog->rebuildAll();
            $st['stage'] = 'done';
        }

        $job['state'] = $st;
        $totalExpected = max(1, (int) $st['posts_total'] + (int) $st['pages_total']);
        $doneCount = (int) $st['posts_imported'] + (int) $st['pages_imported'] + (int) $st['skipped_existing'];
        $job['processed'] = $doneCount;
        $job['total'] = max($doneCount, $totalExpected);
        $job['stats'] = [
            'posts_imported' => $st['posts_imported'],
            'posts_total' => $st['posts_total'],
            'pages_imported' => $st['pages_imported'],
            'pages_total' => $st['pages_total'],
            'skipped_existing' => $st['skipped_existing'],
            'enclosures_mirrored' => $st['enclosures_mirrored'],
            'assets_downloaded' => $st['assets_downloaded'],
            'assets_missing_404' => $st['assets_missing_404'],
            'bytes_mb' => round($st['bytes_downloaded'] / 1048576, 2),
        ];

        if ($st['stage'] === 'done') {
            $job['status'] = 'completed';
            $job['phase'] = 'Completed';
            $job['summary'] = sprintf(
                'Imported %d of %d posts and %d of %d pages (%d skipped existing, %d media files, %d podcast enclosures).',
                $st['posts_imported'],
                $st['posts_total'],
                $st['pages_imported'],
                $st['pages_total'],
                $st['skipped_existing'],
                $st['assets_downloaded'],
                $st['enclosures_mirrored']
            );
            $job = JobRunner::appendLog($job, $job['summary']);
        }

        return $job;
    }

    /**
     * @param array<string, mixed> $item
     * @param array<string, mixed> $st
     */
    private function importSingleItem(
        array $item,
        string $collection,
        string $startUrl,
        string $sourceApex,
        bool $overwrite,
        string $enclosureCutoff,
        string $menuHtml,
        string $pageTpl,
        string $postTpl,
        float $deadline,
        array &$st
    ): void {
        $link = (string) ($item['link'] ?? '');
        $slug = (string) ($item['slug'] ?? '');
        $relPath = $this->permalinkToRelativePath($link, $slug);
        $absPath = $this->paths->resolvePage($relPath, false);

        if (!$overwrite && is_file($absPath)) {
            $st['skipped_existing']++;
            return;
        }

        $isPost = $collection === 'posts' || ($item['type'] ?? '') === 'post';
        $kind = $relPath === 'index.html' ? 'home' : ($isPost ? 'blog-post' : 'page');

        $titleRaw = is_array($item['title'] ?? null) ? (string) ($item['title']['rendered'] ?? '') : (string) ($item['title'] ?? '');
        $title = trim(html_entity_decode(strip_tags($titleRaw), ENT_QUOTES | ENT_HTML5, 'UTF-8')) ?: ucwords(str_replace('-', ' ', $slug ?: 'Untitled'));

        $bodyRaw = is_array($item['content'] ?? null) ? (string) ($item['content']['rendered'] ?? '') : '';
        $bodyClean = ContentCleaner::stripPodcastPluginBloat($bodyRaw);

        $dateStr = '';
        $rawDate = (string) ($item['date_gmt'] ?? $item['date'] ?? '');
        if ($rawDate !== '' && preg_match('/^(\d{4}-\d{2}-\d{2})/', $rawDate, $dm)) {
            $dateStr = $dm[1];
        }

        // Handle podcast enclosure from RSS map
        $linkKey = UrlCanonicalizer::key($link, $sourceApex);
        $enclosure = $st['enclosures'][$linkKey] ?? null;

        // Collect all media URLs in body + featured image + enclosure
        $mediaUrls = [];
        $featuredUrl = '';
        if (!empty($item['_embedded']['wp:featuredmedia'][0]['source_url'])) {
            $featuredUrl = (string) $item['_embedded']['wp:featuredmedia'][0]['source_url'];
            $mediaUrls[] = $featuredUrl;
        }
        $mirrorEnclosure = false;
        if (is_array($enclosure) && !empty($enclosure['url'])) {
            if ($enclosureCutoff === '' || $dateStr === '' || $dateStr <= $enclosureCutoff) {
                $mediaUrls[] = (string) $enclosure['url'];
                $mirrorEnclosure = true;
            }
        }

        $dom = HtmlParser::parseFragment($bodyClean);
        $container = HtmlParser::fragmentContainer($dom);
        $aliasGroups = [];
        $largestOnly = $this->settings->get('import_image_variants', 'largest') === 'largest';

        if ($container instanceof DOMElement) {
            foreach ($container->getElementsByTagName('img') as $img) {
                if (!$img instanceof DOMElement) {
                    continue;
                }
                $src = trim($img->getAttribute('src'));
                $abs = $src !== '' ? UrlLocalizer::resolveUrl($startUrl . '/', $src) : null;
                if ($abs !== null && preg_match('/^https?:\/\//i', $abs)) {
                    $best = $largestOnly ? UrlCanonicalizer::stripWordPressImageSuffix($abs) : $abs;
                    $mediaUrls[] = $best;
                    if ($best !== $abs) {
                        $aliasGroups[$best][] = $abs;
                    }
                }
            }
            foreach (['source', 'audio', 'video'] as $tag) {
                foreach ($container->getElementsByTagName($tag) as $el) {
                    if ($el instanceof DOMElement) {
                        $src = trim($el->getAttribute('src'));
                        $abs = $src !== '' ? UrlLocalizer::resolveUrl($startUrl . '/', $src) : null;
                        if ($abs !== null && preg_match('/^https?:\/\//i', $abs)) {
                            $mediaUrls[] = $abs;
                        }
                    }
                }
            }
            // Rewrite internal same-site <a> links to local folder URLs
            foreach ($container->getElementsByTagName('a') as $a) {
                if (!$a instanceof DOMElement) {
                    continue;
                }
                $href = trim($a->getAttribute('href'));
                $abs = $href !== '' ? UrlLocalizer::resolveUrl($startUrl . '/', $href) : null;
                if ($abs !== null && UrlCanonicalizer::sameSite($startUrl, $abs)) {
                    $ext = strtolower(pathinfo((string) parse_url($abs, PHP_URL_PATH), PATHINFO_EXTENSION));
                    if (in_array($ext, ['pdf', 'mp3', 'm4a', 'jpg', 'jpeg', 'png', 'webp', 'zip'], true)) {
                        $mediaUrls[] = $abs;
                    } else {
                        $localRel = $this->permalinkToRelativePath($abs, '');
                        $a->setAttribute('href', '/' . ltrim($this->paths->publicUrlForRelative($localRel, 'folder'), '/'));
                    }
                }
            }
        }

        $mirror = $this->assets->mirrorBatch(array_values(array_unique($mediaUrls)), $sourceApex, $aliasGroups, $deadline, false);
        $mapped = $mirror['mapped'];
        $st['assets_downloaded'] += $mirror['downloaded'];
        $st['assets_missing_404'] += count($mirror['missing_permanent']);
        $st['bytes_downloaded'] += $mirror['bytes'];

        // Apply mirrored paths in DOM
        if ($container instanceof DOMElement) {
            foreach ($container->getElementsByTagName('img') as $img) {
                if (!$img instanceof DOMElement) {
                    continue;
                }
                $src = trim($img->getAttribute('src'));
                $abs = $src !== '' ? UrlLocalizer::resolveUrl($startUrl . '/', $src) : null;
                $best = $abs !== null ? ($largestOnly ? UrlCanonicalizer::stripWordPressImageSuffix($abs) : $abs) : null;
                $local = ($abs !== null && isset($mapped[$abs])) ? $mapped[$abs] : (($best !== null && isset($mapped[$best])) ? $mapped[$best] : null);
                if ($local !== null) {
                    $img->setAttribute('src', '/' . ltrim($local, '/'));
                    if ($largestOnly) {
                        $img->removeAttribute('srcset');
                        $img->removeAttribute('sizes');
                    }
                }
            }
            foreach (['source', 'audio', 'video'] as $tag) {
                foreach ($container->getElementsByTagName($tag) as $el) {
                    if ($el instanceof DOMElement) {
                        $src = trim($el->getAttribute('src'));
                        $abs = $src !== '' ? UrlLocalizer::resolveUrl($startUrl . '/', $src) : null;
                        if ($abs !== null && isset($mapped[$abs])) {
                            $el->setAttribute('src', '/' . ltrim($mapped[$abs], '/'));
                        }
                    }
                }
            }
            foreach ($container->getElementsByTagName('a') as $a) {
                if ($a instanceof DOMElement) {
                    $href = trim($a->getAttribute('href'));
                    $abs = $href !== '' ? UrlLocalizer::resolveUrl($startUrl . '/', $href) : null;
                    if ($abs !== null && isset($mapped[$abs])) {
                        $a->setAttribute('href', '/' . ltrim($mapped[$abs], '/'));
                    }
                }
            }
            $bodyClean = HtmlParser::innerHtml($container);
        }

        // Prepend clean native WYSite audio block for podcast enclosures!
        if (is_array($enclosure) && !empty($enclosure['url'])) {
            $encUrl = (string) $enclosure['url'];
            $audioHref = ($mirrorEnclosure && isset($mapped[$encUrl])) ? ('/' . ltrim($mapped[$encUrl], '/')) : $encUrl;
            if ($mirrorEnclosure && isset($mapped[$encUrl])) {
                $st['enclosures_mirrored']++;
            }
            $bodyClean = ContentCleaner::renderAudioBlock($audioHref, (string) ($enclosure['duration'] ?? '')) . "\n" . $bodyClean;
        }

        $bodySanitized = Sanitizer::html($bodyClean, ['embed_hosts' => (array) $this->settings->get('embed_hosts', [])]);

        // Clean excerpt: NEVER allow PowerPress URL/player boilerplate to leak into excerpts!
        $rawExcerpt = is_array($item['excerpt'] ?? null) ? (string) ($item['excerpt']['rendered'] ?? '') : '';
        $excerptCandidate = trim(html_entity_decode(strip_tags(ContentCleaner::stripPodcastPluginBloat($rawExcerpt)), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        if ($excerptCandidate === '' || preg_match('/^https?:\/\//i', $excerptCandidate) || stripos($excerptCandidate, 'play in new window') !== false) {
            $excerpt = ContentCleaner::excerptFromHtml($bodySanitized, 180);
        } else {
            $excerpt = mb_substr(preg_replace('/\s+/u', ' ', $excerptCandidate) ?? $excerptCandidate, 0, 220, 'UTF-8');
        }

        // Resolve tags from categories + post tags
        $tags = [];
        foreach (array_merge((array) ($item['categories'] ?? []), (array) ($item['tags'] ?? [])) as $tid) {
            $name = $st['terms'][(string) $tid] ?? '';
            $norm = MarkerCodec::normalizeTag($name);
            if ($norm !== '' && $norm !== 'uncategorized') {
                $tags[$norm] = true;
            }
        }

        $author = (string) ($st['users'][(string) ($item['author'] ?? '')] ?? '');
        $featuredLocal = ($featuredUrl !== '' && isset($mapped[$featuredUrl])) ? $mapped[$featuredUrl] : '';

        $tpl = $kind === 'blog-post' ? $postTpl : $pageTpl;
        $forPageMenu = $this->navigation->renderForPage($menuHtml, $relPath);

        $rendered = $this->renderer->render($tpl, [
            'relative_path' => $relPath,
            'kind' => $kind,
            'title' => $title,
            'excerpt' => $excerpt,
            'date' => $dateStr,
            'author' => $author,
            'image' => $featuredLocal,
            'tags' => array_keys($tags),
            'menu_html' => $forPageMenu,
            'content_blocks' => [
                ['name' => 'page-content', 'type' => 'page', 'label' => 'Page Content', 'content' => $bodySanitized],
            ],
            'blog_post_content' => $bodySanitized,
        ]);

        $this->fs->writeSitePage($absPath, $rendered);

        if ($isPost) {
            $st['posts_imported']++;
        } else {
            $st['pages_imported']++;
        }
    }

    /** @return array<string, string> id => slug/name */
    private function fetchTermMap(string $endpoint): array
    {
        $map = [];
        for ($p = 1; $p <= 10; $p++) {
            $res = $this->http->request($endpoint . '?per_page=100&page=' . $p . '&_fields=id,slug,name', ['timeout' => 8]);
            if (!$res['ok']) {
                break;
            }
            $rows = json_decode($res['body'], true);
            if (!is_array($rows) || $rows === []) {
                break;
            }
            foreach ($rows as $row) {
                if (isset($row['id'])) {
                    $map[(string) $row['id']] = (string) ($row['slug'] ?? $row['name'] ?? '');
                }
            }
            if (count($rows) < 100) {
                break;
            }
        }
        return $map;
    }

    /** @return array<string, string> id => displayName */
    private function fetchUserMap(string $endpoint): array
    {
        $map = [];
        $res = $this->http->request($endpoint . '?per_page=100&_fields=id,name', ['timeout' => 8]);
        if (!$res['ok']) {
            return $map;
        }
        $rows = json_decode($res['body'], true);
        if (is_array($rows)) {
            foreach ($rows as $row) {
                if (isset($row['id'], $row['name'])) {
                    $map[(string) $row['id']] = html_entity_decode((string) $row['name'], ENT_QUOTES | ENT_HTML5, 'UTF-8');
                }
            }
        }
        return $map;
    }

    /** @return array<string, array{url: string, duration: string}> */
    private function parseFeedEnclosures(string $xml, string $sourceApex): array
    {
        $prev = libxml_use_internal_errors(true);
        $sxml = @simplexml_load_string($xml, 'SimpleXMLElement', LIBXML_NONET | LIBXML_NOCDATA);
        libxml_clear_errors();
        libxml_use_internal_errors($prev);
        if ($sxml === false || !isset($sxml->channel->item)) {
            return [];
        }
        $out = [];
        foreach ($sxml->channel->item as $item) {
            $link = trim((string) $item->link);
            $encUrl = isset($item->enclosure['url']) ? trim((string) $item->enclosure['url']) : '';
            if ($link === '' || $encUrl === '') {
                continue;
            }
            $itunes = $item->children('http://www.itunes.com/dtds/podcast-1.0.dtd');
            $duration = isset($itunes->duration) ? trim((string) $itunes->duration) : '';
            $out[UrlCanonicalizer::key($link, $sourceApex)] = ['url' => $encUrl, 'duration' => $duration];
        }
        return $out;
    }

    private function permalinkToRelativePath(string $link, string $fallbackSlug): string
    {
        $path = trim((string) parse_url($link, PHP_URL_PATH), '/');
        if ($path === '') {
            if ($fallbackSlug !== '' && $fallbackSlug !== 'home' && $fallbackSlug !== 'index') {
                return $this->paths->relativeForSlug($fallbackSlug, 'folder');
            }
            return 'index.html';
        }
        if (preg_match('/\.html?$/i', $path)) {
            return $this->paths->normalizeRelative($path);
        }
        return $this->paths->relativeForSlug($path, 'folder');
    }
}
