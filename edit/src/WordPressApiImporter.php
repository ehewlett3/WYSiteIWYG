<?php
declare(strict_types=1);

namespace WYSiteIWYG;

use RuntimeException;

/** The site has no usable WordPress REST API (missing, blocked or empty): use the crawler instead. */
final class WordPressApiUnavailable extends RuntimeException
{
}

/**
 * IMP-5: import a WordPress site through its REST API (/wp-json/wp/v2/) instead of
 * crawling rendered pages. The API hands over titles, bodies, dates, excerpts, tags
 * and featured images directly, 100 items per request, so 50 items take a handful
 * of requests instead of one rendered page each (plus every stylesheet and image
 * on it).
 *
 * - detection: <link rel="https://api.w.org/">, the generator meta tag, or a
 *   200 from /wp-json/;
 * - pages and posts (and, when chosen, other public post types) are created as
 *   managed pages through SiteGenerator::createFromImport(), like WxrImporter;
 * - media is mirrored only when something references it (a body, or a featured
 *   image), through the crawler's mirror with the IMP-1 one-file-per-image rule;
 * - a handful of rendered pages (home, a page, a post, the blog index) are
 *   crawled into staging, because the Import map reads the theme and menu from
 *   rendered pages;
 * - the whole thing is a resumable job: run() works for a few seconds, saves its
 *   state and says whether it is done, so the browser can drive it in short
 *   slices exactly like the crawl job.
 *
 * Every request goes through ExternalSiteImporter (SSRF guard, test transport).
 */
final class WordPressApiImporter
{
    public const PER_PAGE = 100;
    public const JOB_PREFIX = 'wpapi-';

    /** Post types that are never offered: not site content, or handled separately. */
    private const CORE_TYPES = ['post', 'page', 'attachment', 'nav_menu_item', 'wp_block', 'wp_template', 'wp_template_part', 'wp_navigation', 'wp_global_styles', 'wp_font_family', 'wp_font_face', 'revision', 'customize_changeset', 'oembed_cache', 'user_request'];
    private const BLOG_SLUGS = ['blog', 'news', 'posts', 'journal', 'articles', 'latest-news', 'updates'];
    private const SAMPLE_PAGES = 4;
    private const MAX_PAGES_PER_COLLECTION = 200;

    private SiteGenerator $generator;
    private ExternalSiteImporter $importer;
    private string $editPath;

    public function __construct(SiteGenerator $generator, ExternalSiteImporter $importer, string $editPath)
    {
        $this->generator = $generator;
        $this->importer = $importer;
        $this->editPath = rtrim($editPath, '/');
    }

    public static function isApiJob(string $id): bool
    {
        return str_starts_with($id, self::JOB_PREFIX);
    }

    // ------------------------------------------------------------------ detection

    /**
     * @return array{wordpress:bool, api:bool, base:string, api_root:string, name:string, types:array<int, array{slug:string, name:string, rest_base:string}>, message:string}
     */
    public function detect(string $url): array
    {
        $start = $this->importer->normalizeSourceUrl($url);
        $hosts = $this->importer->sourceHostsFor($start);
        $result = ['wordpress' => false, 'api' => false, 'base' => $this->origin($start) . '/', 'api_root' => '', 'name' => '', 'types' => [], 'message' => ''];

        $candidates = [];
        try {
            $html = $this->importer->fetchHtmlPage($start);
            if (preg_match('~<meta[^>]+name=["\']generator["\'][^>]+content=["\']WordPress~i', $html) === 1
                || preg_match('~<meta[^>]+content=["\']WordPress[^"\']*["\'][^>]+name=["\']generator["\']~i', $html) === 1) {
                $result['wordpress'] = true;
            }
            foreach ($this->apiLinks($html) as $href) {
                $absolute = $this->resolve($href, $start);
                if ($absolute !== null && in_array(strtolower((string) parse_url($absolute, PHP_URL_HOST)), $hosts, true)) {
                    $result['wordpress'] = true;
                    $candidates[] = $this->normalizeApiRoot($absolute);
                }
            }
        } catch (RuntimeException) {
            // The start page may be unreachable or not HTML; the API can still answer.
        }
        $candidates[] = $this->origin($start) . '/wp-json/';
        $path = trim((string) parse_url($start, PHP_URL_PATH), '/');
        if ($path !== '' && !str_contains($path, '.')) {
            $candidates[] = $this->origin($start) . '/' . $path . '/wp-json/';
        }

        foreach (array_unique($candidates) as $root) {
            try {
                $response = $this->importer->fetchJson($root);
            } catch (RuntimeException) {
                continue;
            }
            $data = $response['data'];
            if ($response['status'] === 200 && is_array($data) && in_array('wp/v2', (array) ($data['namespaces'] ?? []), true)) {
                $result['wordpress'] = true;
                $result['api'] = true;
                $result['api_root'] = $root;
                $result['name'] = trim(html_entity_decode((string) ($data['name'] ?? ''), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
                $home = (string) ($data['home'] ?? $data['url'] ?? '');
                $result['base'] = $home !== '' && in_array(strtolower((string) parse_url($home, PHP_URL_HOST)), $hosts, true)
                    ? rtrim($home, '/') . '/'
                    : $result['base'];
                break;
            }
            if ($response['status'] === 200 && is_array($data)) {
                $result['wordpress'] = true; // some JSON API answered at /wp-json/ but not WordPress's
            }
        }

        if (!$result['api']) {
            $result['message'] = $result['wordpress']
                ? 'This looks like a WordPress site, but its REST API is switched off or blocked.'
                : 'No WordPress REST API was found.';
            return $result;
        }

        $types = $this->importer->fetchJson($this->endpoint($result['api_root'], 'wp/v2/types', []));
        if ($types['status'] === 200 && is_array($types['data'])) {
            foreach ($types['data'] as $key => $type) {
                $slug = (string) (is_array($type) ? ($type['slug'] ?? $key) : $key);
                $restBase = (string) (is_array($type) ? ($type['rest_base'] ?? $slug) : $slug);
                if (!is_array($type) || in_array($slug, self::CORE_TYPES, true) || preg_match('/^[a-z0-9_-]{1,60}$/', $restBase) !== 1) {
                    continue;
                }
                $result['types'][] = ['slug' => $slug, 'name' => trim(strip_tags((string) ($type['name'] ?? $slug))), 'rest_base' => $restBase];
            }
        }

        return $result;
    }

    // ------------------------------------------------------------------ the job

    /**
     * Create a resumable job. Options: overwrite (bool), mirror_media (bool, default
     * true), post_types (list of rest_base values from detect()['types'], default none).
     *
     * @param array<string, mixed> $options
     * @throws WordPressApiUnavailable when the site has no usable REST API
     */
    public function start(string $url, array $options = []): string
    {
        $detected = $this->detect($url);
        if (!$detected['api']) {
            throw new WordPressApiUnavailable($detected['message']);
        }

        $start = $this->importer->normalizeSourceUrl($url);
        $hosts = $this->importer->sourceHostsFor($start);
        $this->importer->recordImportSource($hosts);

        $collections = [['rest_base' => 'pages', 'kind' => 'page', 'type' => 'page'], ['rest_base' => 'posts', 'kind' => 'blog-post', 'type' => 'post']];
        $chosen = array_map('strval', (array) ($options['post_types'] ?? []));
        foreach ($detected['types'] as $type) {
            if (in_array($type['rest_base'], $chosen, true)) {
                $collections[] = ['rest_base' => $type['rest_base'], 'kind' => 'page', 'type' => $type['slug']];
            }
        }

        $id = self::JOB_PREFIX . gmdate('Ymd-His') . '-' . bin2hex(random_bytes(4));
        $this->save($id, [
            'id' => $id,
            'start_url' => $start,
            'base' => $detected['base'],
            'api_root' => $detected['api_root'],
            'source_hosts' => $hosts,
            'overwrite' => !empty($options['overwrite']),
            'mirror_media' => !isset($options['mirror_media']) || !empty($options['mirror_media']),
            'collections' => $collections,
            'phase' => 'prep',
            'prep_done' => [],
            'terms' => ['categories' => [], 'tags' => []],
            'users' => [],
            'cursor' => ['c' => 0, 'page' => 1],
            'pending' => [],
            'media' => [],
            'expected' => 0,
            'items_seen' => 0,
            'created' => [],
            'drafts' => [],
            'skipped' => [],
            'failed' => [],
            'assets_saved' => [],
            'assets_failed' => [],
            'query_redirects' => [],
            'sample' => ['page' => '', 'post' => '', 'blog' => ''],
            'sub_job' => '',
            'requests' => 0,
            'notes' => [],
            'created_at' => gmdate('c'),
            'updated_at' => gmdate('c'),
            'done' => false,
            'result' => null,
        ]);

        return $id;
    }

    /**
     * Work on a job for up to $maxSeconds (0 = until finished).
     *
     * @return array{done:bool, job:string, result:array|null}
     */
    public function run(string $id, int|float $maxSeconds = 25, ?callable $progress = null): array
    {
        $state = $this->load($id);
        if (!empty($state['done'])) {
            return ['done' => true, 'job' => $id, 'result' => $state['result']];
        }

        $deadline = $maxSeconds > 0 ? microtime(true) + $maxSeconds : INF;
        $emit = function (string $type, array $extra = []) use (&$state, $id, $progress): void {
            if ($progress === null) {
                return;
            }
            $progress(array_merge([
                'type' => $type,
                'job' => $id,
                'visited' => count($state['created']) + count($state['drafts']) + count($state['skipped']) + count($state['failed']),
                'max_pages' => (int) $state['expected'],
                'queued' => count($state['pending']),
                'saved' => count($state['created']),
                'skipped_existing' => count($state['skipped']),
                'assets_saved' => count($state['assets_saved']),
                'assets_failed' => count($state['assets_failed']),
                'failed' => count($state['failed']),
            ], $extra));
        };

        try {
            $this->generator->bulk(function () use (&$state, $deadline, $emit, $id): void {
                $emit($state['phase'] === 'prep' && $state['requests'] === 0 ? 'start' : 'resume', ['url' => $state['start_url']]);
                while (empty($state['done']) && microtime(true) < $deadline) {
                    $this->step($state, $deadline, $emit);
                    $this->save($id, $state);
                }
            });
        } finally {
            $this->importer->assetIndex()->save();
            $state['updated_at'] = gmdate('c');
            $this->save($id, $state);
        }

        if (!empty($state['done'])) {
            $emit('complete', ['result' => $state['result']]);
            return ['done' => true, 'job' => $id, 'result' => $state['result']];
        }

        $emit('batch_done', ['message' => 'Pausing; ' . count($state['pending']) . ' item(s) in this batch.']);
        return ['done' => false, 'job' => $id, 'result' => null];
    }

    /** One unit of work: a phase transition, a REST request, or a few items. */
    private function step(array &$state, float $deadline, callable $emit): void
    {
        switch ($state['phase']) {
            case 'prep':
                $this->stepPrep($state);
                return;
            case 'content':
                $this->stepContent($state, $deadline, $emit);
                return;
            case 'sample':
                $this->stepSubJob($state, $deadline, $emit, false);
                return;
            case 'crawl':
                $this->stepSubJob($state, $deadline, $emit, true);
                return;
            default:
                $this->finish($state);
        }
    }

    private function stepPrep(array &$state): void
    {
        $lookups = [
            'categories' => ['terms', 'categories', 'id,name,slug'],
            'tags' => ['terms', 'tags', 'id,name,slug'],
            'users' => ['users', 'users', 'id,name'],
        ];
        foreach ($lookups as $name => [$bucket, $restBase, $fields]) {
            if (isset($state['prep_done'][$name])) {
                continue;
            }
            $map = [];
            for ($page = 1; $page <= self::MAX_PAGES_PER_COLLECTION; $page++) {
                $response = $this->get($state, $restBase, ['per_page' => self::PER_PAGE, 'page' => $page, '_fields' => $fields]);
                if ($response['status'] !== 200 || !is_array($response['data'])) {
                    break; // users are often hidden: authors are then simply not named
                }
                foreach ($response['data'] as $row) {
                    if (is_array($row) && isset($row['id'])) {
                        $map[(int) $row['id']] = $bucket === 'users'
                            ? trim(html_entity_decode((string) ($row['name'] ?? ''), ENT_QUOTES | ENT_HTML5, 'UTF-8'))
                            : ($this->tagToken((string) ($row['slug'] ?? '')) ?: $this->tagToken((string) ($row['name'] ?? '')));
                    }
                }
                if ($page >= $this->totalPages($response, count($response['data']))) {
                    break;
                }
            }
            if ($bucket === 'users') {
                $state['users'] = $map;
            } else {
                $state['terms'][$name] = $map;
            }
            $state['prep_done'][$name] = true;
            return;
        }
        $state['phase'] = 'content';
    }

    private function stepContent(array &$state, float $deadline, callable $emit): void
    {
        if ($state['pending'] !== []) {
            $processed = 0;
            while ($state['pending'] !== [] && microtime(true) < $deadline && $processed < 10) {
                $item = array_shift($state['pending']);
                $this->processItem($state, (array) $item, $emit);
                $processed++;
            }
            return;
        }

        $cursor = $state['cursor'];
        $collection = $state['collections'][$cursor['c']] ?? null;
        if ($collection === null) {
            $state['phase'] = $state['items_seen'] === 0 ? 'crawl' : 'sample';
            if ($state['phase'] === 'crawl') {
                $state['notes'][] = 'The REST API returned no pages or posts, so the site was crawled instead.';
                $emit('fallback', ['message' => 'The WordPress API returned no content; crawling the site instead.']);
            }
            return;
        }

        $fields = 'id,date,date_gmt,link,slug,status,type,title,content,excerpt,author,featured_media,categories,tags';
        $response = $this->get($state, $collection['rest_base'], ['per_page' => self::PER_PAGE, 'page' => $cursor['page'], '_fields' => $fields]);
        $items = $response['status'] === 200 && is_array($response['data']) ? array_values(array_filter($response['data'], 'is_array')) : [];
        if ($response['status'] !== 200 && $cursor['page'] === 1) {
            $state['notes'][] = 'The ' . $collection['rest_base'] . ' endpoint answered HTTP ' . $response['status'] . '.';
        }
        if ($cursor['page'] === 1) {
            $state['expected'] += (int) ($response['headers']['x-wp-total'] ?? count($items));
        }

        $state['items_seen'] += count($items);
        $featured = [];
        foreach ($items as &$item) {
            $item['_kind'] = $collection['kind'];
            $item['_type'] = $collection['type'];
            if ((int) ($item['featured_media'] ?? 0) > 0 && $collection['kind'] === 'blog-post') {
                $featured[(int) $item['featured_media']] = true;
            }
        }
        unset($item);
        $state['media'] = $featured !== [] ? $this->featuredMedia($state, array_keys($featured)) : [];
        $state['pending'] = $items;

        if ($items === [] || $response['status'] !== 200 || $cursor['page'] >= $this->totalPages($response, count($items)) || $cursor['page'] >= self::MAX_PAGES_PER_COLLECTION) {
            $state['cursor'] = ['c' => $cursor['c'] + 1, 'page' => 1];
        } else {
            $state['cursor']['page'] = $cursor['page'] + 1;
        }
    }

    /**
     * Source URLs of the featured images these posts use: one request per 100 ids.
     *
     * @param int[] $ids
     * @return array<int, string>
     */
    private function featuredMedia(array &$state, array $ids): array
    {
        $urls = [];
        foreach (array_chunk($ids, self::PER_PAGE) as $chunk) {
            $response = $this->get($state, 'media', ['include' => implode(',', $chunk), 'per_page' => self::PER_PAGE, '_fields' => 'id,source_url']);
            foreach ($response['status'] === 200 && is_array($response['data']) ? $response['data'] : [] as $row) {
                if (is_array($row) && isset($row['id'], $row['source_url'])) {
                    $urls[(int) $row['id']] = (string) $row['source_url'];
                }
            }
        }

        return $urls;
    }

    private function processItem(array &$state, array $item, callable $emit): void
    {
        $title = trim(html_entity_decode(strip_tags((string) ($item['title']['rendered'] ?? '')), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        $link = (string) ($item['link'] ?? '');
        try {
            if ($link === '') {
                throw new RuntimeException('The item has no link.');
            }
            $isPost = ($item['_kind'] ?? '') === 'blog-post';
            $path = WxrImporter::pathForPermalink($link, (string) ($item['slug'] ?? ''), $title);
            if (!$isPost && trim((string) parse_url($link, PHP_URL_PATH), '/') === '' && (string) parse_url($link, PHP_URL_QUERY) === '') {
                $path = 'index.html';
            }

            $this->rememberSample($state, $item, $link, $isPost);
            if ($path === 'blog/index.html') {
                $state['skipped'][] = $path; // the blog index is generated from the posts
                return;
            }

            $content = (string) ($item['content']['rendered'] ?? '');
            if ($state['mirror_media'] && $content !== '') {
                $local = $this->importer->localizeContent($content, $link, (array) $state['source_hosts']);
                $content = $local['html'];
                foreach ($local['assets_saved'] as $saved) {
                    $state['assets_saved'][$saved] = $saved;
                }
                foreach ($local['assets_failed'] as $failed) {
                    $state['assets_failed'][] = $failed;
                }
            }

            $image = '';
            $source = $state['media'][(int) ($item['featured_media'] ?? 0)] ?? '';
            if ($isPost && $source !== '') {
                $image = $state['mirror_media'] ? ($this->importer->mirrorImage($source, (array) $state['source_hosts']) ?? $source) : $source;
                if ($image !== $source) {
                    $state['assets_saved'][$image] = $image;
                }
            }

            $tags = [];
            foreach ([['categories', (array) ($item['categories'] ?? [])], ['tags', (array) ($item['tags'] ?? [])]] as [$bucket, $ids]) {
                foreach ($ids as $termId) {
                    $token = (string) ($state['terms'][$bucket][(int) $termId] ?? '');
                    if ($token !== '' && $token !== 'uncategorized' && !in_array($token, $tags, true)) {
                        $tags[] = $token;
                    }
                }
            }

            $draft = ($item['status'] ?? 'publish') !== 'publish';
            $date = preg_match('/^\d{4}-\d{2}-\d{2}/', (string) ($item['date'] ?? ''), $m) === 1 ? $m[0] : '';
            $created = $this->generator->createFromImport(
                $path,
                $isPost ? 'blog-post' : 'page',
                [
                    'title' => $title,
                    'date' => $date,
                    'tags' => $tags,
                    'excerpt' => trim(html_entity_decode(strip_tags((string) ($item['excerpt']['rendered'] ?? '')), ENT_QUOTES | ENT_HTML5, 'UTF-8')),
                    'author' => (string) ($state['users'][(int) ($item['author'] ?? 0)] ?? ''),
                    'content' => $content,
                    'image' => $image,
                ],
                $draft,
                (bool) $state['overwrite']
            );

            if ($created === null) {
                $state['skipped'][] = $path;
                return;
            }
            if ($draft) {
                $state['drafts'][] = $created;
            } else {
                $state['created'][] = $created;
            }
            $emit('page_saved', ['url' => $link, 'path' => $created]);

            $query = (string) parse_url($link, PHP_URL_QUERY);
            if ($query !== '' && !$draft) {
                $state['query_redirects'][] = ['path' => (string) (parse_url($link, PHP_URL_PATH) ?: '/'), 'query' => $query, 'target' => $created];
            }
        } catch (\Throwable $error) {
            $state['failed'][] = ($title !== '' ? $title : $link) . ' - ' . $error->getMessage();
            $emit('page_failed', ['url' => $link, 'message' => $error->getMessage()]);
        }
    }

    /** Pick the pages to crawl for the Import map: a page, a post, the blog index. */
    private function rememberSample(array &$state, array $item, string $link, bool $isPost): void
    {
        $path = trim((string) parse_url($link, PHP_URL_PATH), '/');
        if ($path === '' || (string) parse_url($link, PHP_URL_QUERY) !== '' || ($item['status'] ?? 'publish') !== 'publish') {
            return;
        }
        if ($isPost) {
            $state['sample']['post'] = $state['sample']['post'] ?: $link;
        } elseif (in_array((string) ($item['slug'] ?? ''), self::BLOG_SLUGS, true) && ($item['_type'] ?? '') === 'page') {
            $state['sample']['blog'] = $state['sample']['blog'] ?: $link;
        } elseif (($item['_type'] ?? '') === 'page') {
            $state['sample']['page'] = $state['sample']['page'] ?: $link;
        }
    }

    /**
     * Drive the staging sample crawl (or, with $fallback, a full crawl) as a
     * sub-job of this one.
     */
    private function stepSubJob(array &$state, float $deadline, callable $emit, bool $fallback): void
    {
        if ($state['sub_job'] === '') {
            if ($fallback) {
                $state['sub_job'] = $this->importer->startImportJob((string) $state['start_url'], 0, (bool) $state['overwrite'], null, []);
            } else {
                $urls = array_values(array_filter([$state['sample']['page'], $state['sample']['post'], $state['sample']['blog']]));
                if ($urls === []) {
                    $state['phase'] = 'finish';
                    return;
                }
                // Staged, and overwriting the staged copy: the pages already exist as managed
                // pages on the live site, which would otherwise make the crawler skip them.
                $state['sub_job'] = $this->importer->startImportJob((string) $state['base'], min(self::SAMPLE_PAGES, count($urls) + 1), true, false, ['known_urls' => $urls, 'seed_sitemaps' => false, 'staged' => true]);
            }
            return;
        }

        $filter = static function (array $event) use ($emit): void {
            if (in_array($event['type'] ?? '', ['complete', 'batch_done', 'start', 'resume'], true)) {
                return; // the browser must only ever see this job's own batch_done / complete
            }
            $emit((string) $event['type'], array_intersect_key($event, array_flip(['url', 'path', 'message', 'bytes', 'total_bytes'])));
        };
        $remaining = (int) max(1, ceil($deadline - microtime(true)));
        $step = $this->importer->runImportJob((string) $state['sub_job'], is_infinite($deadline) ? 0 : $remaining, $filter);
        if (!$step['done']) {
            return;
        }
        $state['sub_result'] = $step['result'];
        if ($fallback) {
            $state['fallback_result'] = $step['result'];
        }
        $state['phase'] = 'finish';
    }

    private function finish(array &$state): void
    {
        $this->generator->rebuildTagPages();
        $this->importer->recordQueryRedirects($state['query_redirects']);
        $this->importer->assetIndex()->save();

        $crawl = $state['fallback_result'] ?? null;
        $sample = $state['sub_result'] ?? null;
        $state['result'] = [
            'api' => $crawl === null,
            'fallback' => $crawl !== null,
            'saved' => $crawl['saved'] ?? array_values($state['created']),
            'created' => array_values($state['created']),
            'drafts' => array_values($state['drafts']),
            'skipped' => array_values(array_merge($state['skipped'], $crawl['skipped'] ?? [])),
            'duplicates' => $crawl['duplicates'] ?? [],
            'limit_skipped' => $crawl['limit_skipped'] ?? [],
            'resources_saved' => $crawl['resources_saved'] ?? [],
            'nonessential_skipped' => $crawl['nonessential_skipped'] ?? [],
            'failed' => array_values(array_merge($state['failed'], $crawl['failed'] ?? [])),
            'assets_saved' => array_values(array_unique(array_merge(array_values($state['assets_saved']), $crawl['assets_saved'] ?? []))),
            'assets_failed' => array_values(array_merge($state['assets_failed'], $crawl['assets_failed'] ?? [])),
            'wp_content_assets_saved' => $crawl['wp_content_assets_saved'] ?? 0,
            'scripts_removed' => 0,
            'staged_pages' => is_array($sample) ? count($sample['saved'] ?? []) : 0,
            'requests' => (int) $state['requests'],
            'notes' => $state['notes'],
        ];
        $state['pending'] = [];
        $state['media'] = [];
        $state['done'] = true;
    }

    // ------------------------------------------------------------------ plumbing

    /**
     * One REST GET. Counts toward the job's request total.
     *
     * @param array<string, scalar> $params
     * @return array{status:int, headers:array<string,string>, data:mixed}
     */
    private function get(array &$state, string $restBase, array $params): array
    {
        $state['requests']++;
        try {
            return $this->importer->fetchJson($this->endpoint((string) $state['api_root'], 'wp/v2/' . $restBase, $params));
        } catch (RuntimeException $error) {
            return ['status' => 0, 'headers' => [], 'data' => null];
        }
    }

    /** @param array<string, scalar> $params */
    private function endpoint(string $apiRoot, string $route, array $params): string
    {
        $query = http_build_query($params, '', '&', PHP_QUERY_RFC3986);
        $url = $apiRoot . $route;

        return $query === '' ? $url : $url . (str_contains($url, '?') ? '&' : '?') . $query;
    }

    private function normalizeApiRoot(string $href): string
    {
        if (preg_match('~[?&]rest_route=~', $href) === 1) {
            return $this->origin($href) . '/?rest_route=/'; // plain permalinks
        }
        $href = (string) preg_replace('~[?#].*$~', '', $href);

        return rtrim($href, '/') . '/';
    }

    /** @param array{status:int, headers:array<string,string>, data:mixed} $response */
    private function totalPages(array $response, int $count): int
    {
        if (isset($response['headers']['x-wp-totalpages'])) {
            return max(1, (int) $response['headers']['x-wp-totalpages']);
        }

        return $count >= self::PER_PAGE ? PHP_INT_MAX : 1;
    }

    private function tagToken(string $name): string
    {
        return strtolower(trim((string) preg_replace('/[^a-z0-9-]+/i', '-', $name), '-'));
    }

    /** @return string[] */
    private function apiLinks(string $html): array
    {
        $links = [];
        if (preg_match_all('~<link\b[^>]*>~i', $html, $tags) > 0) {
            foreach ($tags[0] as $tag) {
                if (preg_match('~\brel=["\']https://api\.w\.org/?["\']~i', $tag) === 1 && preg_match('~\bhref=["\']([^"\']+)["\']~i', $tag, $m) === 1) {
                    $links[] = html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5, 'UTF-8');
                }
            }
        }

        return $links;
    }

    private function origin(string $url): string
    {
        $parts = parse_url($url);

        return ($parts['scheme'] ?? 'https') . '://' . ($parts['host'] ?? '') . (isset($parts['port']) ? ':' . $parts['port'] : '');
    }

    private function resolve(string $href, string $base): ?string
    {
        if (preg_match('~^https?://~i', $href) === 1) {
            return $href;
        }
        if (str_starts_with($href, '//')) {
            return (string) parse_url($base, PHP_URL_SCHEME) . ':' . $href;
        }

        return str_starts_with($href, '/') ? $this->origin($base) . $href : null;
    }

    private function jobsPath(): string
    {
        return $this->editPath . '/storage/wp-api-jobs';
    }

    private function assertId(string $id): void
    {
        if (preg_match('/^' . self::JOB_PREFIX . '[a-z0-9-]+$/', $id) !== 1) {
            throw new RuntimeException('Invalid import id.');
        }
    }

    private function load(string $id): array
    {
        $this->assertId($id);
        $file = $this->jobsPath() . '/' . $id . '.json';
        $job = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
        if (!is_array($job)) {
            throw new RuntimeException('That import job no longer exists.');
        }

        return $job;
    }

    private function save(string $id, array $state): void
    {
        $this->assertId($id);
        Filesystem::atomicWrite($this->jobsPath() . '/' . $id . '.json', (string) json_encode($state, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE), 0600);
    }

    /** Unfinished API jobs, newest first (for a Resume list). */
    public function unfinishedJobs(): array
    {
        $jobs = [];
        foreach (glob($this->jobsPath() . '/' . self::JOB_PREFIX . '*.json') ?: [] as $file) {
            $job = json_decode((string) file_get_contents($file), true);
            if (is_array($job) && empty($job['done'])) {
                $jobs[] = ['id' => (string) $job['id'], 'start_url' => (string) $job['start_url'], 'updated_at' => (string) ($job['updated_at'] ?? ''), 'saved' => count((array) ($job['created'] ?? [])), 'queued' => count((array) ($job['pending'] ?? []))];
            }
        }
        usort($jobs, static fn(array $a, array $b): int => strcmp($b['id'], $a['id']));

        return $jobs;
    }

    public function discard(string $id): void
    {
        $this->assertId($id);
        @unlink($this->jobsPath() . '/' . $id . '.json');
    }
}
