<?php
declare(strict_types=1);

namespace WYSite\Content;

use RuntimeException;
use WYSite\Html\ContentCleaner;
use WYSite\Html\MarkerCodec;
use WYSite\Storage\Filesystem;
use WYSite\Storage\SettingsStore;
use WYSite\Storage\SitePath;
use function WYSite\h;

/**
 * Generates paginated blog & hashtag landing pages (/blog/, /blog/page/2/, /<tag>/), the home page when it
 * lists the latest posts (setting `home_shows_posts`), RSS 2.0 feeds (plus WordPress /feed/ mirrors and
 * /category/<tag>/ and /tag/<tag>/ redirects), sitemap.xml, and robots.txt.
 * Validates tag/page path collisions upfront and passes the precomputed post list instead of rescanning.
 */
final class BlogService
{
    public function __construct(
        private readonly Filesystem $fs,
        private readonly SitePath $paths,
        private readonly PageIndex $index,
        private readonly SettingsStore $settings,
        private readonly TemplateRenderer $renderer,
        private readonly NavigationService $navigation,
    ) {}

    /**
     * Validate that none of $tags collide with an existing user-authored (non-generated) page.
     *
     * @param list<string> $tags
     */
    public function assertTagsDoNotCollide(array $tags, ?string $ignorePagePath = null): void
    {
        foreach ($tags as $tag) {
            $norm = MarkerCodec::normalizeTag($tag);
            if ($norm === '') {
                continue;
            }
            $rel = $this->tagIndexRelativePath($norm);
            if ($ignorePagePath !== null && $rel === $ignorePagePath) {
                continue;
            }
            $abs = $this->paths->rootPath() . '/' . $rel;
            if (is_file($abs)) {
                $head = @file_get_contents($abs, false, null, 0, 8192);
                if (is_string($head)) {
                    $meta = MarkerCodec::parseMeta($head);
                    if (($meta['generated'] ?? '') !== 'tag-index' && MarkerCodec::redirectTarget($head) === null) {
                        throw new RuntimeException('Tag "#' . $norm . '" conflicts with existing page "' . $rel . '".');
                    }
                }
            }
        }
    }

    /**
     * Rebuild /blog/, all tag landing pages (paginated), RSS 2.0 feeds, sitemap.xml, and robots.txt.
     *
     * @return array{pages_written: int, feeds_written: int, conflicts: list<string>}
     */
    public function rebuildAll(?string $blogTemplateHtml = null): array
    {
        // A mirrored site (e.g. a WordPress import) keeps the listing pages it came with: nothing is generated
        // over or beside them. Only the sitemap and robots.txt follow the pages.
        if ($this->settings->get('blog_listings', 'generated') === 'mirror') {
            $this->fs->withoutRevisions(function (): void {
                $this->writeSitemap();
                $this->writeRobotsTxt();
            });
            return ['pages_written' => 0, 'feeds_written' => 0, 'conflicts' => []];
        }

        $blogTemplate = $blogTemplateHtml ?? $this->loadActiveBlogTemplate();
        $allPosts = $this->index->listedBlogPosts();
        $tagsMap = $this->index->allTags();
        $menuHtml = $this->navigation->currentMenuHtml();
        $perPage = max(1, (int) $this->settings->get('posts_per_page', 10));
        $pagesWritten = 0;
        $feedsWritten = 0;
        $conflicts = [];

        // Keep track of generated paths still active so we can prune obsolete generated tag indexes
        $activeGeneratedPaths = [];

        $this->fs->withoutRevisions(function () use (
            $blogTemplate,
            $allPosts,
            $tagsMap,
            $menuHtml,
            $perPage,
            &$pagesWritten,
            &$feedsWritten,
            &$conflicts,
            &$activeGeneratedPaths
        ): void {
            // Always generate /blog/ when there are posts OR when blog/index.html is already a generated page
            $groups = [];
            if ($allPosts !== [] || $this->isExistingGenerated('blog/index.html')) {
                $groups['blog'] = $allPosts;
            }
            foreach (array_keys($tagsMap) as $tag) {
                if ($tag === 'blog') {
                    continue;
                }
                $groups[$tag] = array_values(array_filter(
                    $allPosts,
                    static fn(array $p): bool => in_array($tag, (array) ($p['tags'] ?? []), true)
                ));
            }

            foreach ($groups as $tag => $posts) {
                $baseRel = $this->tagIndexRelativePath($tag);
                $baseAbs = $this->paths->rootPath() . '/' . $baseRel;

                // Report conflict gracefully instead of aborting entire rebuild!
                if (is_file($baseAbs) && !$this->isExistingGenerated($baseRel) && !$this->isRedirectFile($baseAbs)) {
                    $conflicts[] = 'Tag "#' . $tag . '" skipped because user page "' . $baseRel . '" already exists.';
                    continue;
                }

                // Preserve any custom intro copy the user wrote in blog-index-content
                $existingIntro = $this->readExistingIntro($baseAbs, $tag);
                $totalPages = max(1, (int) ceil(count($posts) / $perPage));
                $tagDir = dirname($baseRel);
                $tagTitle = $tag === 'blog' ? 'Blog' : ('#' . $tag);
                $tagExcerpt = $tag === 'blog'
                    ? 'Latest posts and articles.'
                    : ('Posts tagged #' . $tag . '.');

                for ($pageNum = 1; $pageNum <= $totalPages; $pageNum++) {
                    $relPath = $pageNum === 1 ? $baseRel : ($tagDir . '/page/' . $pageNum . '/index.html');
                    $activeGeneratedPaths[$relPath] = true;

                    $slice = array_slice($posts, ($pageNum - 1) * $perPage, $perPage);
                    $itemsHtml = $this->renderPostCards($slice);
                    $paginationHtml = $this->renderPagination($tagDir, $pageNum, $totalPages);
                    $forPageMenu = $this->navigation->renderForPage($menuHtml, $relPath);

                    $meta = [
                        'generated' => 'tag-index',
                    ];
                    if ($pageNum > 1) {
                        $meta['paged'] = (string) $pageNum;
                    }

                    $html = $this->renderer->render($blogTemplate, [
                        'relative_path' => $relPath,
                        'kind' => 'blog',
                        'title' => $pageNum === 1 ? $tagTitle : ($tagTitle . ' — Page ' . $pageNum),
                        'excerpt' => $tagExcerpt,
                        'tag' => $tag,
                        'menu_html' => $forPageMenu,
                        'blog_index_content' => $existingIntro,
                        'blog_items' => $itemsHtml,
                        'pagination' => $paginationHtml,
                        'meta' => $meta,
                    ]);

                    if (!$this->fs->permitsPage($this->paths->rootPath() . '/' . $relPath, 'rebuild')) {
                        continue;
                    }
                    $this->fs->writeSitePage($this->paths->rootPath() . '/' . $relPath, $html);
                    $pagesWritten++;
                }

                // Write RSS 2.0 feed for this tag
                $feedPath = $this->paths->rootPath() . '/' . $tagDir . '/feed.xml';
                $feedXml = $this->buildRssFeed($tag, array_slice($posts, 0, 20));
                if ($this->fs->permitsPage($feedPath, 'rebuild')) {
                    $this->fs->atomicWrite($feedPath, $feedXml);
                    $feedsWritten++;
                }

                // WordPress compatibility feed mirrors
                if ($this->settings->stateGet('has_migrated_wp', false) || is_file($this->paths->rootPath() . '/feed/index.xml')) {
                    if ($tag === 'blog') {
                        if ($this->fs->permitsPage($this->paths->rootPath() . '/feed/index.xml', 'rebuild')) {
                            $this->fs->atomicWrite($this->paths->rootPath() . '/feed/index.xml', $feedXml);
                        }
                    } else {
                        foreach (['tag', 'category'] as $wpBase) {
                            $wpFeed = $this->paths->rootPath() . '/' . $wpBase . '/' . $tag . '/feed/index.xml';
                            if (!$this->fs->permitsPage($wpFeed, 'rebuild')) {
                                continue;
                            }
                            $this->fs->atomicWrite($wpFeed, $feedXml);
                            // The old archive page itself (otherwise a folder holding only feed/, i.e. 403).
                            $this->writeRedirectStubUnlessTaken($wpBase . '/' . $tag . '/index.html', $baseRel);
                        }
                    }
                }
            }

            // The home page lists the latest posts, like WordPress's "Your latest posts" front page. It is a
            // generated page with an editable intro; a page of the owner's own at index.html always wins.
            if ($this->settings->get('home_shows_posts', false)) {
                $homeAbs = $this->paths->rootPath() . '/index.html';
                if (is_file($homeAbs) && !$this->isGeneratedListing('index.html') && !$this->isRedirectFile($homeAbs)) {
                    $conflicts[] = 'The home page does not list the latest posts because "index.html" is a page of its own (Settings → Site).';
                } elseif ($this->fs->permitsPage($homeAbs, 'rebuild')) {
                    $tagline = trim((string) $this->settings->get('tagline', ''));
                    $html = $this->renderer->render($blogTemplate, [
                        'relative_path' => 'index.html',
                        'kind' => 'blog',
                        'title' => 'Latest Posts',
                        'excerpt' => $tagline !== '' ? $tagline : 'Latest posts and articles.',
                        'tag' => 'blog',
                        'menu_html' => $this->navigation->renderForPage($menuHtml, 'index.html'),
                        'blog_index_content' => $this->readExistingIntro($homeAbs, 'blog', $tagline !== '' ? '<p>' . h($tagline) . '</p>' : ''),
                        'blog_items' => $this->renderPostCards(array_slice($allPosts, 0, $perPage)),
                        'pagination' => $this->renderPagination('blog', 1, max(1, (int) ceil(count($allPosts) / $perPage))),
                        'meta' => ['generated' => 'tag-index', 'home' => '1'],
                    ]);
                    $this->fs->writeSitePage($homeAbs, $html);
                    $activeGeneratedPaths['index.html'] = true;
                    $pagesWritten++;
                }
            }

            // Prune stale generated tag/pagination pages no longer needed. A generated home page stays when the
            // setting is turned off (the site would have no home page otherwise); a new Home page replaces it.
            foreach ($this->index->allPublicPages(false) as $page) {
                if (!empty($page['is_generated']) && !isset($activeGeneratedPaths[$page['path']]) && $page['path'] !== 'index.html'
                    && $this->fs->permitsPage((string) $page['abs_path'], 'rebuild')
                ) {
                    $this->fs->deleteSitePage((string) $page['abs_path']);
                }
            }

            // Write sitemap.xml and default robots.txt
            $this->writeSitemap();
            $this->writeRobotsTxt();
        });

        return [
            'pages_written' => $pagesWritten,
            'feeds_written' => $feedsWritten,
            'conflicts' => $conflicts,
        ];
    }

    /** @param list<array<string, mixed>> $posts */
    public function renderPostCards(array $posts): string
    {
        if ($posts === []) {
            return '<p class="blog-empty">No posts published yet.</p>';
        }
        $cards = [];
        foreach ($posts as $p) {
            $url = (string) ($p['url'] ?? '');
            $href = $url === '' ? './' : $url;
            $title = (string) ($p['title'] ?? 'Untitled');
            $date = (string) ($p['date'] ?? '');
            $dateHuman = $date !== '' && strtotime($date) !== false ? gmdate('F j, Y', strtotime($date)) : $date;
            $excerpt = trim((string) ($p['excerpt'] ?? ''));
            if ($excerpt === '' && is_file((string) $p['abs_path'])) {
                $raw = @file_get_contents((string) $p['abs_path']);
                if (is_string($raw)) {
                    $blocks = MarkerCodec::parseBlocks($raw);
                    $body = '';
                    foreach ($blocks as $b) {
                        if ($b['type'] !== 'menu') {
                            $body = $b['content'];
                            break;
                        }
                    }
                    $excerpt = ContentCleaner::excerptFromHtml($body !== '' ? $body : $raw, 180);
                }
            }
            $image = trim((string) ($p['image'] ?? ''));
            $imgHtml = '';
            if ($image !== '') {
                $src = ltrim($image, '/');
                $imgHtml = '<a class="blog-card__media" href="' . h($href) . '"><img src="' . h($src) . '" alt="' . h($title) . '" loading="lazy"></a>';
            }
            $author = trim((string) ($p['author'] ?? ''));
            $metaBits = [];
            if ($dateHuman !== '') {
                $metaBits[] = '<time datetime="' . h($date) . '">' . h($dateHuman) . '</time>';
            }
            if ($author !== '') {
                $metaBits[] = '<span class="blog-card__author">' . h($author) . '</span>';
            }
            $tagsHtml = $this->renderer->renderTagLinks((array) ($p['tags'] ?? []));

            $cards[] = '<article class="blog-card">'
                . $imgHtml
                . '<div class="blog-card__body">'
                . ($metaBits !== [] ? '<div class="blog-card__meta">' . implode(' · ', $metaBits) . '</div>' : '')
                . '<h2 class="blog-card__title"><a href="' . h($href) . '">' . h($title) . '</a></h2>'
                . ($excerpt !== '' ? '<p class="blog-card__excerpt">' . h($excerpt) . '</p>' : '')
                . $tagsHtml
                . '</div></article>';
        }
        return '<div class="blog-grid">' . implode("\n", $cards) . '</div>';
    }

    public function tagIndexRelativePath(string $tag): string
    {
        $norm = MarkerCodec::normalizeTag($tag);
        if ($norm === '' || $norm === 'blog') {
            return 'blog/index.html';
        }
        $prefix = trim((string) $this->settings->get('tag_prefix', ''), '/');
        return ($prefix !== '' ? $prefix . '/' : '') . $norm . '/index.html';
    }

    /** @param list<array<string, mixed>> $posts */
    private function buildRssFeed(string $tag, array $posts): string
    {
        $siteName = (string) $this->settings->get('site_name', 'My Site');
        $tagline = (string) $this->settings->get('tagline', '');
        $lang = (string) $this->settings->get('language', 'en');
        $base = $this->settings->canonicalBaseUrl('https://example.invalid');
        $feedTitle = $tag === 'blog' ? $siteName : ($siteName . ' — #' . $tag);
        $tagDir = dirname($this->tagIndexRelativePath($tag));
        $channelLink = $base . '/' . $tagDir . '/';
        $feedUrl = $base . '/' . $tagDir . '/feed.xml';

        $itemsXml = [];
        foreach ($posts as $p) {
            $link = $base . '/' . ltrim((string) ($p['url'] ?? ''), '/');
            $title = (string) ($p['title'] ?? 'Untitled');
            $excerpt = trim((string) ($p['excerpt'] ?? ''));
            $ts = !empty($p['date']) && strtotime((string) $p['date']) !== false
                ? strtotime((string) $p['date'])
                : ((int) ($p['mtime'] ?? time()));
            $pubDate = gmdate(DATE_RSS, $ts);

            $contentHtml = '';
            if (is_file((string) $p['abs_path'])) {
                $raw = @file_get_contents((string) $p['abs_path']);
                if (is_string($raw)) {
                    foreach (MarkerCodec::parseBlocks($raw) as $b) {
                        if ($b['name'] === 'blog-post-content' || str_starts_with($b['name'], 'page-content')) {
                            $contentHtml .= $b['content'] . "\n";
                        }
                    }
                }
            }
            $contentHtml = trim($contentHtml);
            if ($excerpt === '' && $contentHtml !== '') {
                $excerpt = ContentCleaner::excerptFromHtml($contentHtml, 200);
            }
            $cdataSafe = str_replace(']]>', ']]]]><![CDATA[>', $contentHtml);

            $cats = '';
            foreach ((array) ($p['tags'] ?? []) as $t) {
                $cats .= '      <category>' . $this->xmlEscape((string) $t) . "</category>\n";
            }

            $itemsXml[] = "    <item>\n"
                . '      <title>' . $this->xmlEscape($title) . "</title>\n"
                . '      <link>' . $this->xmlEscape($link) . "</link>\n"
                . '      <guid isPermaLink="true">' . $this->xmlEscape($link) . "</guid>\n"
                . '      <pubDate>' . $this->xmlEscape($pubDate) . "</pubDate>\n"
                . '      <description>' . $this->xmlEscape($excerpt) . "</description>\n"
                . ($cdataSafe !== '' ? '      <content:encoded><![CDATA[' . $cdataSafe . "]]></content:encoded>\n" : '')
                . $cats
                . "    </item>";
        }

        return "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n"
            . "<rss version=\"2.0\" xmlns:atom=\"http://www.w3.org/2005/Atom\" xmlns:content=\"http://purl.org/rss/1.0/modules/content/\">\n"
            . "  <channel>\n"
            . '    <title>' . $this->xmlEscape($feedTitle) . "</title>\n"
            . '    <link>' . $this->xmlEscape($channelLink) . "</link>\n"
            . '    <description>' . $this->xmlEscape($tagline !== '' ? $tagline : $feedTitle) . "</description>\n"
            . '    <language>' . $this->xmlEscape($lang) . "</language>\n"
            . '    <lastBuildDate>' . gmdate(DATE_RSS) . "</lastBuildDate>\n"
            . '    <atom:link href="' . $this->xmlEscape($feedUrl) . "\" rel=\"self\" type=\"application/rss+xml\" />\n"
            . implode("\n", $itemsXml) . "\n"
            . "  </channel>\n"
            . "</rss>\n";
    }

    public function writeSitemap(): void
    {
        $base = $this->settings->canonicalBaseUrl('');
        $urls = [];
        foreach ($this->index->allPublicPages(false) as $page) {
            if (!PageVisibility::isListed($page)) {
                continue;
            }
            $loc = ($base !== '' ? $base . '/' : '/') . ltrim((string) ($page['url'] ?? ''), '/');
            $lastmod = !empty($page['mtime']) ? gmdate('Y-m-d', (int) $page['mtime']) : gmdate('Y-m-d');
            $urls[] = "  <url>\n    <loc>" . $this->xmlEscape($loc) . "</loc>\n    <lastmod>" . $lastmod . "</lastmod>\n  </url>";
        }
        $xml = "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n"
            . "<urlset xmlns=\"http://www.sitemaps.org/schemas/sitemap/0.9\">\n"
            . implode("\n", $urls) . "\n"
            . "</urlset>\n";
        $this->fs->atomicWrite($this->paths->rootPath() . '/sitemap.xml', $xml);
    }

    public function writeRobotsTxt(): void
    {
        $robotsFile = $this->paths->rootPath() . '/robots.txt';
        if (is_file($robotsFile)) {
            $existing = @file_get_contents($robotsFile);
            if (is_string($existing) && !str_contains($existing, '# WYSite')) {
                return; // Owner customized robots.txt — leave it alone!
            }
        }
        $base = $this->settings->canonicalBaseUrl('');
        $lines = [
            '# WYSite default robots.txt',
            'User-agent: *',
            'Disallow: /edit/',
        ];
        if ($base !== '') {
            $lines[] = 'Sitemap: ' . $base . '/sitemap.xml';
        }
        $this->fs->atomicWrite($robotsFile, implode("\n", $lines) . "\n");
    }

    private function renderPagination(string $tagDir, int $page, int $total): string
    {
        if ($total <= 1) {
            return '';
        }
        $links = [];
        if ($page > 1) {
            $prev = $page === 2 ? ($tagDir . '/') : ($tagDir . '/page/' . ($page - 1) . '/');
            $links[] = '<a class="pagination__prev" href="' . h($prev) . '">&larr; Newer</a>';
        }
        $links[] = '<span class="pagination__status">Page ' . $page . ' of ' . $total . '</span>';
        if ($page < $total) {
            $next = $tagDir . '/page/' . ($page + 1) . '/';
            $links[] = '<a class="pagination__next" href="' . h($next) . '">Older &rarr;</a>';
        }
        return '<nav class="pagination" aria-label="Pagination">' . implode(' ', $links) . '</nav>';
    }

    private function loadActiveBlogTemplate(): string
    {
        $active = $this->paths->editPath() . '/templates/blog-index.html';
        if (is_file($active)) {
            $raw = @file_get_contents($active);
            if (is_string($raw) && trim($raw) !== '') {
                return $raw;
            }
        }
        // Fallback minimal semantic blog template
        return <<<'HTML'
<!DOCTYPE html>
<html lang="{{SITE_LANG}}">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>{{TITLE}} — {{SITE_NAME}}</title>
  <link rel="stylesheet" href="{{THEME_CSS_HREF}}">
  {{HEAD_META}}
</head>
<body class="{{BODY_CLASS}}">
  <header class="site-header"><div class="site-shell"><a class="site-brand" href="./">{{SITE_LOGO}}</a><nav class="site-nav" aria-label="Main navigation"><!-- WYSITE:BEGIN name="main-menu" type="menu" label="Main Menu" -->{{MAIN_MENU}}<!-- WYSITE:END name="main-menu" --></nav></div></header>
  <main class="site-main"><div class="site-shell"><h1>{{TITLE}}</h1><!-- WYSITE:BEGIN name="blog-index-content" type="blog" label="Blog Intro" -->{{BLOG_INDEX_CONTENT}}<!-- WYSITE:END name="blog-index-content" -->{{BLOG_ITEMS}}{{PAGINATION}}</div></main>
  <footer class="site-footer"><div class="site-shell">{{FOOTER}}</div></footer>
  {{WYSITE_PUBLIC_BRIDGE}}
</body>
</html>
HTML;
    }

    /** Whether the page at $relPath is one this service generates (a listing, or the latest-posts home page). */
    public function isGeneratedListing(string $relPath): bool
    {
        return $this->isExistingGenerated($relPath);
    }

    /** Redirect $fromRel to $toRel's folder unless a page (other than an old redirect) is already there. */
    private function writeRedirectStubUnlessTaken(string $fromRel, string $toRel): void
    {
        $abs = $this->paths->rootPath() . '/' . $fromRel;
        if (is_file($abs) && !$this->isRedirectFile($abs)) {
            return;
        }
        if (!$this->fs->permitsPage($abs, 'rebuild')) {
            return;
        }
        $stub = PageService::redirectStubHtml($fromRel, $toRel, $this->paths->publicUrlForRelative($toRel, 'folder'), 'folder');
        if (!is_file($abs) || @file_get_contents($abs) !== $stub) {
            $this->fs->writeSitePage($abs, $stub, false);
        }
    }

    private function isExistingGenerated(string $relPath): bool
    {
        $abs = $this->paths->rootPath() . '/' . $relPath;
        if (!is_file($abs)) {
            return false;
        }
        $head = @file_get_contents($abs, false, null, 0, 8192);
        return is_string($head) && (MarkerCodec::parseMeta($head)['generated'] ?? '') === 'tag-index';
    }

    private function isRedirectFile(string $abs): bool
    {
        $head = @file_get_contents($abs, false, null, 0, 600);
        return is_string($head) && MarkerCodec::redirectTarget($head) !== null;
    }

    private function readExistingIntro(string $absPath, string $tag, ?string $default = null): string
    {
        if (is_file($absPath)) {
            $raw = @file_get_contents($absPath);
            if (is_string($raw)) {
                foreach (MarkerCodec::parseBlocks($raw) as $b) {
                    if ($b['name'] === 'blog-index-content') {
                        return trim($b['content']);
                    }
                }
            }
        }
        return $default ?? ($tag === 'blog' ? '<p>Stories, updates, and notes.</p>' : ('<p>Articles tagged #' . h($tag) . '.</p>'));
    }

    private function xmlEscape(string $value): string
    {
        return htmlspecialchars($value, ENT_XML1 | ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
