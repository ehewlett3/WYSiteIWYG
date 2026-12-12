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
use WYSite\Html\RegionSelector;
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
 * - Maps categories and tags to hashtags, copies the theme's main menu, and gives the site a home page
 *   (the latest posts, when WordPress showed them on its front page)
 * - Resumable per item: media cut off by a tick's deadline is fetched in the next tick, not left remote
 * - Never clobbers cleanly API-imported pages with sample crawls
 */
final class WordPressApiImporter
{
    private const PER_PAGE = 100;
    /** Ticks in a row an item may start with nothing downloaded before it is written with remote media. */
    private const MAX_ITEM_STRIKES = 2;
    /** Same-site links to these keep pointing at a (mirrored) file rather than a page folder. */
    private const FILE_LINK_EXTS = ['pdf', 'mp3', 'm4a', 'jpg', 'jpeg', 'png', 'webp', 'zip'];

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
     * @return array{is_wordpress: bool, api_base: string, site_name: string, tagline: string, posts_count: int, pages_count: int, post_types: list<array{slug: string, name: string, rest_base: string}>, show_on_front: string, page_on_front: int, page_for_posts: int}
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
            'show_on_front' => '',
            'page_on_front' => 0,
            'page_for_posts' => 0,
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
            // "Reading settings" (WordPress 5.9+ lists them in the REST index): what the front page shows.
            'show_on_front' => (string) ($json['show_on_front'] ?? ''),
            'page_on_front' => (int) ($json['page_on_front'] ?? 0),
            'page_for_posts' => (int) ($json['page_for_posts'] ?? 0),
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
                'stage' => 'taxonomies', // taxonomies -> enclosures -> menu -> items -> finalize
                'terms' => [], // "category:<id>" / "tag:<id>" => slug
                'page_for_posts' => $probe['page_for_posts'],
                'users' => [],
                'enclosures' => [], // normalizedLinkKey => ['url' => ..., 'duration' => ...]
                'enclosure_feeds' => $importEnclosures ? [$startUrl . '/feed/podcast/', $startUrl . '/feed/'] : [],
                'enclosure_feed_idx' => 0,
                'enclosure_feed_page' => 1,
                'collections' => $collections,
                'collection_idx' => 0,
                'collection_page' => 1,
                'collection_total_pages' => 1,
                'items_cache_key' => '', // "<collection>#<page>" held in the items cache file
                'item_offset' => 0, // next item of the current page
                'item_strikes' => 0, // ticks in a row the current item started and downloaded nothing
                'posts_total' => $probe['posts_count'],
                'pages_total' => $probe['pages_count'],
                'posts_imported' => 0,
                'pages_imported' => 0,
                'skipped_existing' => 0,
                'assets_downloaded' => 0,
                'assets_missing_404' => 0,
                'enclosures_mirrored' => 0,
                'bytes_downloaded' => 0,
                'media_kept_remote' => 0,
                'remote_media_pages' => [],
                'placeholders_skipped' => [],
            ];
            $job = JobRunner::appendLog($job, sprintf(
                'Detected WordPress REST API: %d posts, %d pages.',
                $probe['posts_count'],
                $probe['pages_count']
            ));
        }

        $apiBase = (string) $st['api_base'];
        $sourceApex = (string) $st['source_apex'];
        $cacheFile = $this->itemsCachePath((string) ($job['id'] ?? ''));
        $st += [
            'collection_total_pages' => 1,
            'items_cache_key' => '',
            'item_offset' => 0,
            'item_strikes' => 0,
            'media_kept_remote' => 0,
            'remote_media_pages' => [],
            'placeholders_skipped' => [],
            'page_for_posts' => 0,
        ];

        // Stage 1: Fetch categories, tags, and authors (fast paginated JSON)
        if ($st['stage'] === 'taxonomies') {
            $job['phase'] = 'Reading categories, tags, and authors…';
            // Keys carry the taxonomy: term ids are numeric strings, which PHP turns into integer keys (so
            // array_merge() would renumber them, giving posts the wrong tags).
            $st['terms'] = $this->fetchTermMap($apiBase . '/categories', 'category')
                + $this->fetchTermMap($apiBase . '/tags', 'tag');
            $st['users'] = $this->fetchUserMap($apiBase . '/users');
            $st['stage'] = $st['enclosure_feeds'] !== [] ? 'enclosures' : 'menu';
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
                $st['stage'] = 'menu';
            }
            $job['state'] = $st;
            if ($st['stage'] !== 'menu') {
                return $job;
            }
        }

        // Stage 3: Copy the theme's main menu (before any page is rendered with the shared menu)
        if ($st['stage'] === 'menu') {
            $job['phase'] = 'Reading the main menu…';
            $job = $this->importMenu($job, $startUrl);
            $st['stage'] = 'items';
            $job['state'] = $st;
            if (microtime(true) >= $deadline) {
                return $job;
            }
        }

        // Stage 4: Page through WordPress REST collections (100/request) and write each item into its folder.
        // Resumable per item: the current page of items is cached on disk, and an item whose media downloads
        // were cut off by the tick's deadline is retried next tick instead of keeping the remote URLs.
        if ($st['stage'] === 'items') {
            $job['phase'] = 'Importing posts & pages…';
            $menuHtml = $this->navigation->currentMenuHtml();
            $pageTpl = $this->pages->loadActiveTemplate('page');
            $postTpl = $this->pages->loadActiveTemplate('blog-post');
            $firstInTick = true;

            try {
                while ($st['collection_idx'] < count($st['collections']) && microtime(true) < $deadline) {
                    $collection = (string) $st['collections'][$st['collection_idx']];
                    $pageNum = (int) $st['collection_page'];
                    [$fetch, $items] = $this->loadItemsPage($cacheFile, $apiBase, $collection, $pageNum, $st);
                    if ($fetch === 'retry') {
                        break; // transient failure: try this page again next tick
                    }
                    if ($fetch === 'failed') {
                        $job['status'] = 'failed';
                        $job['error'] = sprintf('Could not read %s page %d from the WordPress REST API after several tries. Re-run the import to continue (pages already written are skipped unless "overwrite" is on).', $collection, $pageNum);
                        $job['state'] = $st;
                        return $job;
                    }
                    if ($fetch === 'end') {
                        self::nextCollection($st, $cacheFile);
                        continue;
                    }

                    $stopped = false;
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
                        &$firstInTick,
                        &$stopped,
                        &$st
                    ): void {
                        while ($st['item_offset'] < count($items)) {
                            if (microtime(true) >= $deadline) {
                                $stopped = true;
                                return;
                            }
                            $item = $items[$st['item_offset']];
                            if (is_array($item)) {
                                $result = $this->importSingleItem(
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
                                    $st['item_strikes'] >= self::MAX_ITEM_STRIKES,
                                    $st
                                );
                                if ($result['status'] === 'deferred') {
                                    // Downloads that finished are kept and reused. Only a tick that began with
                                    // this item and got nothing counts against it: an item started just before
                                    // the deadline gets a fresh tick.
                                    if ($result['progress']) {
                                        $st['item_strikes'] = 0;
                                    } elseif ($firstInTick) {
                                        $st['item_strikes']++;
                                    }
                                    $stopped = true;
                                    return;
                                }
                            }
                            $firstInTick = false;
                            $st['item_offset']++;
                            $st['item_strikes'] = 0;
                        }
                    });
                    if ($stopped) {
                        break;
                    }

                    $totalPages = max(1, (int) $st['collection_total_pages']);
                    $job = JobRunner::appendLog($job, sprintf(
                        'Imported %s page %d/%d (%d posts, %d pages total).',
                        $collection,
                        $pageNum,
                        $totalPages,
                        $st['posts_imported'],
                        $st['pages_imported']
                    ));

                    if ($pageNum >= $totalPages || count($items) < self::PER_PAGE) {
                        self::nextCollection($st, $cacheFile);
                    } else {
                        $st['collection_page'] = $pageNum + 1;
                        $st['item_offset'] = 0;
                        $st['item_strikes'] = 0;
                    }
                }
            } finally {
                $this->assets->flush();
            }

            if ($st['collection_idx'] >= count($st['collections'])) {
                $st['stage'] = 'finalize';
            }
        }

        // Stage 5: Home page, blog index, tag pages, RSS feeds (with WP /feed/ mirrors!), sitemap
        if ($st['stage'] === 'finalize') {
            $job['phase'] = 'Building blog archive, RSS feeds & sitemap…';
            if (is_file($cacheFile)) {
                @unlink($cacheFile);
            }
            $this->settings->stateSave(['has_migrated_wp' => true]);
            foreach ((array) $st['placeholders_skipped'] as $rel) {
                $job = JobRunner::appendLog($job, 'Skipped WordPress\'s posts page "' . $rel . '": it has no content of its own, and WYSite lists the posts at /blog/.');
            }
            // WordPress showed its latest posts on the front page (or no page became the home page): the home
            // page lists the latest posts too, instead of the site having no index.html at all.
            if (!is_file($this->paths->rootPath() . '/index.html') && !$this->settings->get('home_shows_posts', false)) {
                $this->settings->save(['home_shows_posts' => true], false);
                $job = JobRunner::appendLog($job, 'No page became the home page (WordPress showed its latest posts on the front page), so the home page now lists the latest posts. Change this in Settings, or create a Home page to replace the list.');
            }
            if ((int) $st['media_kept_remote'] > 0) {
                $job = JobRunner::appendLog($job, sprintf(
                    '%d media file(s) could not be downloaded and still point at the old site, e.g. on %s. Re-run the import with "overwrite" to try them again.',
                    $st['media_kept_remote'],
                    implode(', ', array_map(static fn(string $r): string => '/' . $r, array_slice((array) $st['remote_media_pages'], 0, 5)))
                ));
            }
            $rebuilt = $this->blog->rebuildAll();
            foreach ($rebuilt['conflicts'] as $conflict) {
                $job = JobRunner::appendLog($job, $conflict);
            }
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
            'media_kept_remote' => $st['media_kept_remote'] ?? 0,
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
     * Write one post or page. Returns "deferred", without writing, when some media downloads were cut off by
     * the deadline (unless $finalAttempt: then the page is written and those files keep their remote URLs).
     *
     * @param array<string, mixed> $item
     * @param array<string, mixed> $st
     * @return array{status: 'written'|'skipped'|'deferred', progress: bool}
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
        bool $finalAttempt,
        array &$st
    ): array {
        $link = (string) ($item['link'] ?? '');
        $slug = (string) ($item['slug'] ?? '');
        $relPath = $this->permalinkToRelativePath($link, $slug);
        $absPath = $this->paths->resolvePage($relPath, false);
        $isPost = $collection === 'posts' || ($item['type'] ?? '') === 'post';

        // WordPress's "posts page" only stands in for the post listing, and an empty page where WYSite
        // generates a listing (e.g. a "Blog" page at /blog/) would block it: skip both.
        if (!$isPost && $this->isListingPlaceholder($item, $relPath, $st)) {
            $st['placeholders_skipped'][] = $relPath;
            if ($relPath !== 'blog/index.html' && $relPath !== 'index.html' && ($overwrite || !is_file($absPath)) && $this->fs->permitsImportWrite($absPath)) {
                $this->fs->writeSitePage($absPath, PageService::redirectStubHtml($relPath, 'blog/index.html', 'blog/', 'folder'), false);
            }
            return ['status' => 'skipped', 'progress' => false];
        }

        if (!$overwrite && is_file($absPath)) {
            $st['skipped_existing']++;
            return ['status' => 'skipped', 'progress' => false];
        }
        if (!$this->fs->permitsImportWrite($absPath)) {
            $st['skipped_existing']++;
            return ['status' => 'skipped', 'progress' => false];
        }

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
                    if (in_array($ext, self::FILE_LINK_EXTS, true)) {
                        $mediaUrls[] = $abs;
                    } else {
                        $localRel = $this->permalinkToRelativePath($abs, '');
                        $a->setAttribute('href', '/' . ltrim($this->paths->publicUrlForRelative($localRel, 'folder'), '/'));
                    }
                }
            }
        }

        $mediaUrls = array_values(array_unique($mediaUrls));
        $mirror = $this->assets->mirrorBatch($mediaUrls, $sourceApex, $aliasGroups, $deadline, false);
        $mapped = $mirror['mapped'];
        $st['assets_downloaded'] += $mirror['downloaded'];
        $st['bytes_downloaded'] += $mirror['bytes'];
        if (($mirror['deferred'] ?? []) !== [] && !$finalAttempt) {
            return ['status' => 'deferred', 'progress' => $mirror['downloaded'] > 0];
        }
        $st['assets_missing_404'] += count($mirror['missing_permanent']);
        $missing = array_flip($mirror['missing_permanent']);
        $keptRemote = count(array_filter($mediaUrls, static fn(string $u): bool => !isset($mapped[$u]) && !isset($missing[$u])));
        if ($keptRemote > 0) {
            $st['media_kept_remote'] = (int) ($st['media_kept_remote'] ?? 0) + $keptRemote;
            if (count((array) ($st['remote_media_pages'] ?? [])) < 20) {
                $st['remote_media_pages'][] = $relPath;
            }
        }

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
        foreach (['category' => $item['categories'] ?? [], 'tag' => $item['tags'] ?? []] as $taxonomy => $ids) {
            foreach ((array) $ids as $tid) {
                $name = (string) ($st['terms'][$taxonomy . ':' . $tid] ?? '');
                $norm = MarkerCodec::normalizeTag($name);
                if ($norm !== '' && $norm !== 'uncategorized') {
                    $tags[$norm] = true;
                }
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
        return ['status' => 'written', 'progress' => true];
    }

    /**
     * WordPress's posts page (Settings → Reading), or a page with no content at a path where WYSite generates
     * a post listing (/blog/, or a category's /<slug>/).
     *
     * @param array<string, mixed> $item
     * @param array<string, mixed> $st
     */
    private function isListingPlaceholder(array $item, string $relPath, array $st): bool
    {
        $id = (int) ($item['id'] ?? 0);
        if ($id > 0 && $id === (int) ($st['page_for_posts'] ?? 0)) {
            return true;
        }
        $listingPaths = ['blog/index.html' => true];
        foreach ((array) ($st['terms'] ?? []) as $slug) {
            $norm = MarkerCodec::normalizeTag((string) $slug);
            if ($norm !== '' && $norm !== 'uncategorized') {
                $listingPaths[$this->blog->tagIndexRelativePath($norm)] = true;
            }
        }
        if (!isset($listingPaths[$relPath])) {
            return false;
        }
        $body = is_array($item['content'] ?? null) ? (string) ($item['content']['rendered'] ?? '') : '';
        if (preg_match('/<(?:img|iframe|audio|video|object|embed|form|table|svg)\b/i', $body) === 1) {
            return false;
        }
        $text = html_entity_decode(strip_tags($body), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        return trim(str_replace("\u{00A0}", ' ', $text)) === '';
    }

    /**
     * Copy the WordPress theme's main menu into the shared menu (templates and adopted pages), unless the
     * site's menu was already changed from the default.
     *
     * @param array<string, mixed> $job
     * @return array<string, mixed>
     */
    public function importMenu(array $job, string $startUrl): array
    {
        $default = $this->navigation->parseMenuItems(NavigationService::DEFAULT_MENU_HTML);
        if ($this->navigation->parseMenuItems($this->navigation->currentMenuHtml()) != $default) {
            return JobRunner::appendLog($job, 'Kept this site\'s main menu (it was already changed from the default).');
        }
        $res = $this->http->request($startUrl . '/', ['timeout' => 10, 'max_bytes' => 4 * 1024 * 1024]);
        $items = $res['ok'] ? $this->extractMenuItems((string) $res['body'], $startUrl) : [];
        if (count($items) < 2) {
            return JobRunner::appendLog($job, 'Found no main menu on the WordPress home page; kept the default menu.');
        }
        $this->navigation->syncMenu(NavigationService::buildMenuHtml($items));
        return JobRunner::appendLog($job, sprintf('Copied the main menu (%d items) from the WordPress home page.', count($items)));
    }

    /**
     * Top-level items (with one level of sub-items) of the theme's main navigation, links to this site made
     * site-relative (e.g. "our-parish/", "./" for the home page).
     *
     * @return list<array{label: string, href: string, children: list<array{label: string, href: string}>}>
     */
    private function extractMenuItems(string $html, string $startUrl): array
    {
        $dom = HtmlParser::parseDocument($html);
        $list = null;
        $selectors = ['nav.main-navigation ul', '#site-navigation ul', '.main-navigation ul', 'header nav ul', 'nav[role="navigation"] ul', 'nav ul'];
        foreach ($selectors as $sel) {
            $el = RegionSelector::queryOne($dom, $sel);
            if ($el instanceof DOMElement && $el->getElementsByTagName('a')->length >= 2) {
                $list = $el;
                break;
            }
        }
        if (!$list instanceof DOMElement) {
            return [];
        }
        $entry = function (DOMElement $li) use ($startUrl): ?array {
            foreach ($li->childNodes as $c) {
                if ($c instanceof DOMElement && strtolower($c->tagName) === 'a') {
                    $label = trim(preg_replace('/\s+/u', ' ', $c->textContent) ?? '');
                    $href = $this->menuHref($c->getAttribute('href'), $startUrl);
                    return $label === '' || $href === null ? null : ['label' => $label, 'href' => $href];
                }
            }
            return null;
        };
        $items = [];
        foreach ($list->childNodes as $li) {
            if (!$li instanceof DOMElement || strtolower($li->tagName) !== 'li') {
                continue;
            }
            $top = $entry($li);
            if ($top === null) {
                continue;
            }
            $children = [];
            foreach ($li->childNodes as $sub) {
                if ($sub instanceof DOMElement && in_array(strtolower($sub->tagName), ['ul', 'ol'], true)) {
                    foreach ($sub->childNodes as $subLi) {
                        if ($subLi instanceof DOMElement && strtolower($subLi->tagName) === 'li' && ($child = $entry($subLi)) !== null) {
                            $children[] = $child;
                        }
                    }
                }
            }
            $items[] = $top + ['children' => $children];
        }
        return $items;
    }

    private function menuHref(string $href, string $startUrl): ?string
    {
        $href = trim($href);
        if ($href === '' || $href === '#') {
            return $href === '#' ? '#' : null;
        }
        $abs = UrlLocalizer::resolveUrl($startUrl . '/', $href);
        if ($abs === null || !preg_match('/^https?:\/\//i', $abs)) {
            return preg_match('/^(?:mailto|tel):/i', $href) === 1 ? $href : null;
        }
        if (!UrlCanonicalizer::sameSite($startUrl, $abs)) {
            return $abs;
        }
        $ext = strtolower(pathinfo((string) parse_url($abs, PHP_URL_PATH), PATHINFO_EXTENSION));
        if (in_array($ext, self::FILE_LINK_EXTS, true)) {
            return $abs;
        }
        $rel = $this->permalinkToRelativePath($abs, '');
        if ($rel === 'index.html') {
            return './';
        }
        return ltrim($this->paths->publicUrlForRelative($rel, 'folder'), '/');
    }

    private function itemsCachePath(string $jobId): string
    {
        $safe = preg_replace('/[^A-Za-z0-9_-]+/', '', $jobId) ?: 'job';
        return $this->paths->editPath() . '/storage/tmp-dl/wp-api-' . $safe . '-items.json';
    }

    /**
     * The current page of a collection: from the cache file when this tick resumes it, otherwise fetched.
     * "end" when the collection has no such page (WordPress answers 400 past the last page), "retry" after a
     * transient failure, "failed" once it has failed three times in a row.
     *
     * @param array<string, mixed> $st
     * @return array{0: 'ok'|'end'|'retry'|'failed', 1: list<mixed>}
     */
    private function loadItemsPage(string $cacheFile, string $apiBase, string $collection, int $pageNum, array &$st): array
    {
        $key = $collection . '#' . $pageNum;
        if (($st['items_cache_key'] ?? '') === $key && is_file($cacheFile)) {
            $cached = json_decode((string) @file_get_contents($cacheFile), true);
            if (is_array($cached) && $cached !== []) {
                return ['ok', array_values($cached)];
            }
        }
        $url = $apiBase . '/' . $collection . '?per_page=' . self::PER_PAGE . '&page=' . $pageNum . '&status=publish&_embed=wp:featuredmedia';
        $res = $this->http->request($url, ['timeout' => 20, 'max_bytes' => 16 * 1024 * 1024]);
        $items = $res['ok'] ? json_decode((string) $res['body'], true) : null;
        if (!$res['ok'] || !is_array($items)) {
            $status = (int) ($res['status'] ?? 0);
            if (in_array($status, [400, 404], true)) {
                return ['end', []];
            }
            $st['fetch_failures'] = (int) ($st['fetch_failures'] ?? 0) + 1;
            return [$st['fetch_failures'] >= 3 ? 'failed' : 'retry', []];
        }
        $st['fetch_failures'] = 0;
        if ($items === []) {
            return ['end', []];
        }
        $items = array_values($items);
        if (($st['items_cache_key'] ?? '') !== $key) {
            $st['item_offset'] = 0;
            $st['item_strikes'] = 0;
        }
        $st['items_cache_key'] = $key;
        $st['collection_total_pages'] = max(1, (int) ($res['headers']['x-wp-totalpages'] ?? 1));
        $this->fs->ensureDirectory(dirname($cacheFile), true);
        $this->fs->atomicWrite($cacheFile, (string) json_encode($items, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE), null, true);
        return ['ok', $items];
    }

    /** @param array<string, mixed> $st */
    private static function nextCollection(array &$st, string $cacheFile): void
    {
        $st['collection_idx']++;
        $st['collection_page'] = 1;
        $st['items_cache_key'] = '';
        $st['item_offset'] = 0;
        $st['item_strikes'] = 0;
        if (is_file($cacheFile)) {
            @unlink($cacheFile);
        }
    }

    /** @return array<string, string> "<taxonomy>:<id>" => slug/name */
    private function fetchTermMap(string $endpoint, string $taxonomy): array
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
                    $map[$taxonomy . ':' . $row['id']] = (string) ($row['slug'] ?? $row['name'] ?? '');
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
