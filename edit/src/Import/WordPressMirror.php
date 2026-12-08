<?php
declare(strict_types=1);

namespace WYSite\Import;

use DOMDocument;
use DOMElement;
use WYSite\Html\ContentCleaner;
use WYSite\Html\HtmlParser;
use WYSite\Html\HtmlSplicer;
use WYSite\Html\MarkerCodec;
use WYSite\Html\RegionSelector;
use WYSite\Storage\JsonStore;

/**
 * WordPress profile of the full-site mirror (SiteCrawler). The crawl copies every page exactly as WordPress
 * serves it (theme, menus, widgets, audio players, every archive address); this class adds what only the
 * REST API knows:
 * - crawl seeds: every post and page, category, tag and author archive, month and year archive, and feed
 * - the old ?p= / ?page_id= addresses mapped to permalinks (never fetched one by one)
 * - per page, WYSITE:META (title, kind, date, hashtags, excerpt, author, source address) with
 *   exclude_template="1", and the post or page body marked as an editable region: each page keeps its
 *   WordPress look and markup, and can still be adopted into a WYSite theme later from its markers
 * - WordPress noise dropped (emoji loader, speculation rules, REST / oEmbed / RSD links), the theme's own
 *   scripts kept (menus, audio players)
 *
 * The REST stage is resumable: state lives in the crawl job's state under "wp"; item metadata, which can be
 * large, lives in a file under storage/tmp-dl until the crawl completes.
 */
final class WordPressMirror
{
    private const PER_PAGE = 100;
    private const ITEM_FIELDS = 'id,link,date,slug,title,excerpt,categories,tags,author,type';
    private const MAX_FAILURES = 3;

    /** Script ids / sources / bodies WordPress adds for itself, not for the theme's look. */
    private const NOISE_SCRIPT_PATTERN = '/wp-emoji|_wpemojiSettings|twemoji|concatemoji|comment-reply|wp-embed|admin-bar|googletagmanager|google-analytics|gtag\(|stats\.wp\.com|jetpack|wordfence|wfscr|wfls-/i';
    private const NOISE_LINK_RELS = ['edituri', 'pingback', 'wlwmanifest', 'https://api.w.org/'];

    /** @var array<string, array<string, mixed>>|null */
    private ?array $itemsCache = null;
    private string $itemsCacheFile = '';

    public function __construct(
        private readonly HttpClient $http,
        private readonly JsonStore $store,
        private readonly WordPressApiImporter $api,
        private readonly string $tmpDir,
    ) {}

    /** @return array<string, mixed> initial "wp" state of a crawl (detection runs in the first step) */
    public static function initialState(bool $enabled): array
    {
        return ['stage' => $enabled ? 'detect' : 'off'];
    }

    public static function isActive(array $wp): bool
    {
        return ($wp['stage'] ?? 'off') === 'done';
    }

    public static function isPending(array $wp): bool
    {
        return !in_array($wp['stage'] ?? 'off', ['done', 'off'], true);
    }

    /**
     * Run REST requests until the deadline or the end of the REST stage. On reaching "done", `seeds`,
     * `optional_seeds` and `query_redirects` (relative page paths) are ready for the crawler.
     *
     * @param array<string, mixed> $wp
     * @param callable(string): ?string $toRel page URL => relative page path (null when not a page)
     * @param list<string> $log lines to append to the job log
     * @return array<string, mixed>
     */
    public function step(array $wp, string $startUrl, string $jobId, float $deadline, callable $toRel, array &$log): array
    {
        $first = true;
        while (self::isPending($wp) && ($first || microtime(true) < $deadline)) {
            $first = false;
            $stage = (string) $wp['stage'];
            if ($stage === 'finish') {
                break;
            }
            if ($stage === 'detect') {
                $info = $this->api->detect($startUrl);
                if (!$info['is_wordpress']) {
                    $wp = ['stage' => 'off'];
                    break;
                }
                $wp = [
                    'stage' => 'terms',
                    'api' => $info['api_base'],
                    'site_name' => $info['site_name'],
                    'tagline' => $info['tagline'],
                    'show_on_front' => $info['show_on_front'],
                    'page_on_front' => $info['page_on_front'],
                    'origin' => self::origin($startUrl),
                    'items_file' => $this->itemsFile($jobId),
                    'cursor' => ['list' => 'categories', 'page' => 1],
                    'failures' => 0,
                    'terms' => [],
                    'users' => [],
                    'item_count' => 0,
                    'months' => [],
                    'seeds' => [],
                    'optional_seeds' => [],
                    'query_redirects' => [],
                    'warnings' => [],
                ];
                $this->store->write($wp['items_file'], []);
                $log[] = sprintf('WordPress detected (%s): %d posts, %d pages. Reading posts, dates, categories and authors from its REST API.', $info['site_name'] !== '' ? $info['site_name'] : $startUrl, $info['posts_count'], $info['pages_count']);
                continue;
            }

            $cursor = (array) $wp['cursor'];
            $list = (string) $cursor['list'];
            $page = (int) $cursor['page'];
            $res = $this->http->request($this->listUrl($wp, $list, $page), ['timeout' => 20, 'max_bytes' => 16 * 1024 * 1024]);
            $status = (int) ($res['status'] ?? 0);
            $rows = $res['ok'] ? json_decode((string) $res['body'], true) : null;

            if ((!$res['ok'] && in_array($status, [400, 404], true)) || ($res['ok'] && is_array($rows) && $rows === [])) {
                $wp = $this->nextList($wp); // past the last page (WordPress answers 400), or an empty list
                continue;
            }
            if (!$res['ok'] || !is_array($rows)) {
                if ($status === 401 || $status === 403) {
                    $wp['warnings'][] = $list === 'users'
                        ? 'The REST API does not list authors (HTTP ' . $status . '): author names come from each post\'s byline.'
                        : 'The REST API refused the ' . $list . ' list (HTTP ' . $status . ').';
                    $wp = $this->nextList($wp);
                    continue;
                }
                $wp['failures'] = (int) $wp['failures'] + 1;
                if ($wp['failures'] >= self::MAX_FAILURES) {
                    $wp['warnings'][] = 'Gave up reading the ' . $list . ' list after ' . self::MAX_FAILURES . ' failed requests (' . ($res['error'] ?? 'HTTP ' . $status) . ').';
                    $wp = $this->nextList($wp);
                }
                break; // retry in the next tick
            }
            $wp['failures'] = 0;

            match ($list) {
                'categories', 'tags' => $this->takeTerms($wp, $list, $rows),
                'users' => $this->takeUsers($wp, $rows),
                default => $this->takeItems($wp, $list, $rows, $toRel),
            };
            $wp = count($rows) < self::PER_PAGE ? $this->nextList($wp) : array_replace($wp, ['cursor' => ['list' => $list, 'page' => $page + 1]]);
        }

        if (($wp['stage'] ?? '') === 'finish') {
            $wp = $this->finish($wp);
            $log[] = sprintf('REST API read: %d posts and pages, %d categories and tags, %d authors, %d monthly archives.', $wp['item_count'], count($wp['terms']), count($wp['users']), count($wp['months']));
            foreach ($wp['warnings'] as $w) {
                $log[] = 'Note: ' . $w;
            }
        }
        return $wp;
    }

    /**
     * WYSITE markers for a mirrored WordPress page: META (always) and, on a post or page, its body wrapped as an
     * editable region. Runs on the final (sanitized, localized) HTML, so the markers are never stripped.
     *
     * @param array<string, mixed> $wp
     */
    public function markPage(array $wp, string $html, string $relPath, string $sourceUrl): string
    {
        $item = $this->item($wp, $relPath);
        $dom = HtmlParser::parseDocument($html);
        $body = $dom->getElementsByTagName('body')->item(0);
        $bodyClass = ' ' . strtolower($body instanceof DOMElement ? $body->getAttribute('class') : '') . ' ';

        $meta = [];
        if ($item !== null) {
            $isPost = ($item['type'] ?? '') === 'post';
            $meta = [
                'title' => (string) $item['title'],
                'kind' => $isPost ? 'blog-post' : ($relPath === 'index.html' ? 'home' : 'page'),
                'date' => $isPost ? (string) $item['date'] : '',
                'excerpt' => (string) ($item['excerpt'] ?? ''),
                'hashtags' => MarkerCodec::formatHashtags((array) ($item['tags'] ?? [])),
                'author' => (string) ($item['author'] ?? '') !== '' ? (string) $item['author'] : self::pageAuthor($dom),
            ];
            $target = null;
            foreach (['article .entry-content', '.entry-content', '.wp-block-post-content', 'article .post-content', '[itemprop="articleBody"]'] as $sel) {
                $target = RegionSelector::queryOne($dom, $sel);
                if ($target instanceof DOMElement) {
                    break;
                }
            }
            if ($target instanceof DOMElement) {
                [$name, $type, $label] = $isPost
                    ? ['blog-post-content', 'blog-post', 'Post Content']
                    : ['page-content', 'page', 'Page Content'];
                $wrapped = "\n" . MarkerCodec::wrapBlock($name, $type, $label, HtmlParser::innerHtml($target)) . "\n";
                $spliced = HtmlSplicer::spliceByDomPath($html, HtmlParser::domPath($target), $wrapped, false);
                if ($spliced !== null) {
                    $html = $spliced;
                }
            }
        } else {
            $archive = self::archiveKind($bodyClass, $relPath);
            $meta = [
                'title' => $relPath === 'index.html' ? 'Home' : self::documentTitle($dom, (string) ($wp['site_name'] ?? '')),
                'kind' => $relPath === 'index.html' ? 'home' : ($archive !== '' ? 'blog' : 'page'),
                'wp_archive' => $archive,
            ];
        }
        $meta['exclude_template'] = '1';
        $meta['source'] = $sourceUrl;

        return MarkerCodec::writeMeta($html, array_filter($meta, static fn($v): bool => $v !== ''));
    }

    /** Remove what WordPress adds for itself (emoji loader, speculation rules, API / oEmbed / RSD links). */
    public static function stripNoise(DOMDocument $dom): void
    {
        $remove = [];
        foreach ($dom->getElementsByTagName('script') as $s) {
            if (!$s instanceof DOMElement) {
                continue;
            }
            $type = strtolower(trim($s->getAttribute('type')));
            $sig = $s->getAttribute('id') . ' ' . $s->getAttribute('src') . ' ' . substr($s->textContent, 0, 4000);
            if (in_array($type, ['speculationrules', 'importmap'], true) || preg_match(self::NOISE_SCRIPT_PATTERN, $sig)) {
                $remove[] = $s;
            }
        }
        foreach ($dom->getElementsByTagName('link') as $l) {
            if (!$l instanceof DOMElement) {
                continue;
            }
            $rel = strtolower(trim($l->getAttribute('rel')));
            $type = strtolower(trim($l->getAttribute('type')));
            $href = $l->getAttribute('href');
            if (in_array($rel, self::NOISE_LINK_RELS, true)
                || ($rel === 'alternate' && str_contains($type, 'json'))
                || ($rel === 'alternate' && str_contains($type, 'oembed'))
                || ($rel === 'dns-prefetch' && str_contains($href, 's.w.org'))
                || str_contains($href, '/wp-json/')
            ) {
                $remove[] = $l;
            }
        }
        foreach ($remove as $node) {
            $node->parentNode?->removeChild($node);
        }
    }

    public function cleanup(array $wp): void
    {
        $file = (string) ($wp['items_file'] ?? '');
        if ($file !== '' && str_starts_with($file, $this->tmpDir . '/')) {
            foreach ([$file, $file . '.lock'] as $f) {
                if (is_file($f)) {
                    @unlink($f);
                }
            }
        }
        $this->itemsCache = null;
        $this->itemsCacheFile = '';
    }

    /**
     * "home", "category", "tag", "author", "date", "search" (with "-paged" from page 2 on), or "" for a page
     * that is not a WordPress listing.
     */
    public static function archiveKind(string $bodyClass, string $relPath): string
    {
        $bodyClass = ' ' . trim($bodyClass) . ' ';
        $kind = '';
        foreach (['category', 'tag', 'author', 'date', 'search', 'tax'] as $k) {
            if (str_contains($bodyClass, ' ' . $k . ' ') || ($k === 'tax' && str_contains($bodyClass, ' tax-'))) {
                $kind = $k;
                break;
            }
        }
        if ($kind === '' && (str_contains($bodyClass, ' blog ') || str_contains($bodyClass, ' home '))) {
            $kind = 'home';
        }
        if ($kind === '' && str_contains($bodyClass, ' archive ')) {
            $kind = 'archive';
        }
        if ($kind !== '' && (str_contains($bodyClass, ' paged ') || preg_match('#(^|/)page/\d+/index\.html$#', $relPath))) {
            $kind .= '-paged';
        }
        return $kind;
    }

    /** @param array<string, mixed> $wp */
    private function listUrl(array $wp, string $list, int $page): string
    {
        $base = rtrim((string) $wp['api'], '/') . '/' . $list . '?per_page=' . self::PER_PAGE . '&page=' . $page;
        return $base . match ($list) {
            'categories', 'tags' => '&_fields=id,slug,name,link,count&hide_empty=true',
            'users' => '&_fields=id,name,slug,link',
            default => '&_fields=' . self::ITEM_FIELDS . '&orderby=id&order=asc',
        };
    }

    /** @param array<string, mixed> $wp */
    private function nextList(array $wp): array
    {
        $order = ['categories', 'tags', 'users', 'posts', 'pages'];
        $i = array_search($wp['cursor']['list'] ?? '', $order, true);
        $wp['failures'] = 0;
        if ($i === false || $i + 1 >= count($order)) {
            $wp['stage'] = 'finish';
            return $wp;
        }
        $wp['stage'] = in_array($order[$i + 1], ['posts', 'pages'], true) ? 'items' : 'terms';
        $wp['cursor'] = ['list' => $order[$i + 1], 'page' => 1];
        return $wp;
    }

    /**
     * @param array<string, mixed> $wp
     * @param list<mixed> $rows
     */
    private function takeTerms(array &$wp, string $list, array $rows): void
    {
        $taxonomy = $list === 'categories' ? 'category' : 'tag';
        foreach ($rows as $row) {
            if (!is_array($row) || !isset($row['id'])) {
                continue;
            }
            $wp['terms'][$taxonomy . ':' . $row['id']] = (string) ($row['slug'] ?? $row['name'] ?? '');
            $link = (string) ($row['link'] ?? '');
            if ((int) ($row['count'] ?? 1) > 0 && $this->isSiteUrl($wp, $link)) {
                $wp['seeds'][] = $link;
                if ($taxonomy === 'category') {
                    $wp['optional_seeds'][] = rtrim($link, '/') . '/feed/';
                }
            }
        }
    }

    /**
     * @param array<string, mixed> $wp
     * @param list<mixed> $rows
     */
    private function takeUsers(array &$wp, array $rows): void
    {
        foreach ($rows as $row) {
            if (!is_array($row) || !isset($row['id'])) {
                continue;
            }
            $wp['users'][(string) $row['id']] = html_entity_decode((string) ($row['name'] ?? ''), ENT_QUOTES | ENT_HTML5, 'UTF-8');
            $link = (string) ($row['link'] ?? '');
            if ($this->isSiteUrl($wp, $link)) {
                $wp['optional_seeds'][] = $link;
            }
        }
    }

    /**
     * @param array<string, mixed> $wp
     * @param list<mixed> $rows
     * @param callable(string): ?string $toRel
     */
    private function takeItems(array &$wp, string $list, array $rows, callable $toRel): void
    {
        $batch = [];
        foreach ($rows as $row) {
            if (!is_array($row) || !isset($row['id'])) {
                continue;
            }
            $link = (string) ($row['link'] ?? '');
            $rel = $this->isSiteUrl($wp, $link) ? $toRel($link) : null;
            if ($rel === null) {
                continue;
            }
            $isPost = $list === 'posts';
            $date = preg_match('/^(\d{4})-(\d{2})-(\d{2})/', (string) ($row['date'] ?? ''), $dm) === 1 ? $dm[0] : '';
            $tags = [];
            foreach (['category' => $row['categories'] ?? [], 'tag' => $row['tags'] ?? []] as $taxonomy => $ids) {
                foreach ((array) $ids as $tid) {
                    $norm = MarkerCodec::normalizeTag((string) ($wp['terms'][$taxonomy . ':' . $tid] ?? ''));
                    if ($norm !== '' && $norm !== 'uncategorized') {
                        $tags[$norm] = true;
                    }
                }
            }
            $batch[$rel] = [
                'id' => (int) $row['id'],
                'type' => $isPost ? 'post' : 'page',
                'title' => self::plain(is_array($row['title'] ?? null) ? (string) ($row['title']['rendered'] ?? '') : ''),
                'date' => $date,
                'excerpt' => self::excerpt(is_array($row['excerpt'] ?? null) ? (string) ($row['excerpt']['rendered'] ?? '') : ''),
                'tags' => array_keys($tags),
                'author' => (string) ($wp['users'][(string) ($row['author'] ?? '')] ?? ''),
            ];
            $wp['seeds'][] = $link;
            // WordPress answers ?p=<id> for any post type (a page's own shortlink uses it), ?page_id= for pages.
            $wp['query_redirects']['p=' . $row['id']] = $rel;
            if (!$isPost) {
                $wp['query_redirects']['page_id=' . $row['id']] = $rel;
            }
            if ($isPost && $date !== '') {
                $wp['months'][substr($date, 0, 4) . '/' . substr($date, 5, 2)] = true;
            }
        }
        if ($batch !== []) {
            $this->store->update((string) $wp['items_file'], static fn(array $all): array => array_merge($all, $batch));
            $this->itemsCache = null;
            $wp['item_count'] = (int) $wp['item_count'] + count($batch);
        }
    }

    /**
     * Seeds that only the REST API reveals: the home page and its feed, and the year and month archives
     * (WordPress's default date addresses; a 404 for one of these is expected on other permalink setups).
     *
     * @param array<string, mixed> $wp
     */
    private function finish(array $wp): array
    {
        $origin = (string) $wp['origin'];
        $wp['seeds'][] = $origin . '/';
        $wp['optional_seeds'][] = $origin . '/feed/';
        $years = [];
        foreach (array_keys($wp['months']) as $ym) {
            $wp['optional_seeds'][] = $origin . '/' . $ym . '/';
            $years[substr((string) $ym, 0, 4)] = true;
        }
        foreach (array_keys($years) as $y) {
            $wp['optional_seeds'][] = $origin . '/' . $y . '/';
        }
        $wp['seeds'] = array_values(array_unique($wp['seeds']));
        $wp['optional_seeds'] = array_values(array_unique($wp['optional_seeds']));
        $wp['stage'] = 'done';
        unset($wp['cursor'], $wp['failures']);
        return $wp;
    }

    /** @return array<string, mixed>|null */
    private function item(array $wp, string $relPath): ?array
    {
        $file = (string) ($wp['items_file'] ?? '');
        if ($file === '') {
            return null;
        }
        if ($this->itemsCache === null || $this->itemsCacheFile !== $file) {
            $this->itemsCache = $this->store->read($file, []);
            $this->itemsCacheFile = $file;
        }
        $item = $this->itemsCache[$relPath] ?? null;
        return is_array($item) ? $item : null;
    }

    private function itemsFile(string $jobId): string
    {
        $safe = preg_replace('/[^A-Za-z0-9_-]+/', '', $jobId) ?: 'job';
        return $this->tmpDir . '/wp-mirror-' . $safe . '-items.json';
    }

    /** @param array<string, mixed> $wp */
    private function isSiteUrl(array $wp, string $url): bool
    {
        if (!preg_match('/^https?:\/\//i', $url)) {
            return false;
        }
        $a = strtolower((string) parse_url($url, PHP_URL_HOST));
        $b = strtolower((string) parse_url((string) $wp['origin'], PHP_URL_HOST));
        return preg_replace('/^www\./', '', $a) === preg_replace('/^www\./', '', $b);
    }

    private static function origin(string $url): string
    {
        $p = parse_url($url);
        return ($p['scheme'] ?? 'https') . '://' . ($p['host'] ?? '') . (isset($p['port']) ? ':' . $p['port'] : '');
    }

    private static function plain(string $html): string
    {
        $text = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        return trim(preg_replace('/\s+/u', ' ', $text) ?? $text);
    }

    private static function excerpt(string $html): string
    {
        $text = self::plain(ContentCleaner::stripPodcastPluginBloat($html));
        $text = trim(preg_replace('/\s*(?:\[(?:&hellip;|…|\.\.\.)\]|Continue reading.*)$/u', '', $text) ?? $text);
        if ($text === '' || preg_match('/^https?:\/\//i', $text) || stripos($text, 'play in new window') !== false) {
            return '';
        }
        if (mb_strlen($text, 'UTF-8') <= 220) {
            return $text;
        }
        $cut = mb_substr($text, 0, 220, 'UTF-8');
        $space = mb_strrpos($cut, ' ', 0, 'UTF-8');
        return rtrim($space !== false && $space > 120 ? mb_substr($cut, 0, $space, 'UTF-8') : $cut, " ,;:.-–—") . '…';
    }

    /** The byline's author name (the REST API often refuses to list users). */
    private static function pageAuthor(DOMDocument $dom): string
    {
        foreach (['.entry-meta .author a', '.byline .author', '.author.vcard', '[rel="author"]'] as $sel) {
            $el = RegionSelector::queryOne($dom, $sel);
            if ($el instanceof DOMElement) {
                $name = trim(preg_replace('/\s+/u', ' ', $el->textContent) ?? '');
                if ($name !== '' && mb_strlen($name, 'UTF-8') <= 80) {
                    return $name;
                }
            }
        }
        return '';
    }

    /** The page's <title> without the " – Site Name" WordPress appends. */
    private static function documentTitle(DOMDocument $dom, string $siteName): string
    {
        $t = $dom->getElementsByTagName('title')->item(0);
        $title = trim(preg_replace('/\s+/u', ' ', $t !== null ? $t->textContent : '') ?? '');
        if ($siteName !== '') {
            foreach ([' – ', ' — ', ' | ', ' - ', ' » '] as $sep) {
                $suffix = $sep . $siteName;
                if (str_ends_with($title, $suffix) && strlen($title) > strlen($suffix)) {
                    return substr($title, 0, -strlen($suffix));
                }
            }
        }
        return $title;
    }
}
