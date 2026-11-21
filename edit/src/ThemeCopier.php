<?php
declare(strict_types=1);

namespace WYSiteIWYG;

use RuntimeException;

/**
 * THM-4: copy another site's look in one step. Fetch the start page and up to
 * four varied same-site links (a blog index, a post-like page, a deep page, a
 * shallow one), run SiteStructureAnalyzer on them in memory and build a theme
 * with ThemeImporter::importFromPages(local: false). Every fetch goes through
 * the importer's guarded path (assert_public_url, DNS pinning, manual redirects).
 *
 * Regions the analysis scored below WEAK are kept in the theme when a selector
 * was found, and reported so the owner can fix just those in the manual
 * designer with that region preselected.
 */
final class ThemeCopier
{
    public const WEAK = 0.75;
    public const MAX_EXTRA_PAGES = 4;

    private const BLOG_SEGMENTS = ['blog', 'news', 'posts', 'articles', 'journal', 'stories', 'updates', 'press'];
    private const REQUIRED = [
        'home' => ['main-menu', 'page-content'],
        'page' => ['main-menu', 'page-content'],
        'blog-post' => ['main-menu', 'blog-post-content'],
        'blog' => ['main-menu', 'blog-index-content', 'blog-items'],
    ];

    public function __construct(
        private ExternalSiteImporter $importer,
        private ThemeImporter $themeImporter,
        private ThemeManager $themes
    ) {
    }

    /**
     * @return array{theme:string, pages:array<string,string>, weak:list<array{kind:string, role:string, confidence:float, url:string}>, kinds:string[]}
     */
    public function copy(string $url, string $name, bool $rightsConfirmed): array
    {
        if (!$rightsConfirmed) {
            throw new RuntimeException('Confirm that you have the right to reuse this site\'s design and assets.');
        }
        $start = $this->importer->normalizeSourceUrl($url);
        $home = $this->importer->fetchHtmlPage($start);

        // key (the pseudo path the analyser sees) => url, html, kind
        $pages = ['index.html' => ['url' => $start, 'html' => $home, 'kind' => 'home']];
        foreach ($this->pickLinks($start, $home) as $candidate) {
            try {
                $html = $this->importer->fetchHtmlPage($candidate['url']);
            } catch (RuntimeException) {
                continue; // a link that does not load only gives less variety
            }
            $key = $this->key($candidate['url']);
            if (!isset($pages[$key])) {
                $pages[$key] = ['url' => $candidate['url'], 'html' => $html, 'kind' => $candidate['kind']];
            }
        }

        $analyzer = new SiteStructureAnalyzer(static fn(string $path, string $html): ?string => $pages[$path]['kind'] ?? null);
        $analysis = $analyzer->analyze(array_map(static fn(array $p): string => $p['html'], $pages));

        $sources = [];
        $weak = [];
        $usedPages = [];
        foreach ($analysis['clusters'] as $cluster) {
            $kind = (string) $cluster['kind'];
            if (isset($sources[$kind])) {
                continue;
            }
            $representative = (string) $cluster['representative'];
            $pageUrl = (string) ($pages[$representative]['url'] ?? $start);
            $regions = [];
            foreach ((array) $cluster['roles'] as $role => $info) {
                if ($role !== 'title' && !empty($info['selector'])) {
                    $regions[$role] = (string) $info['selector'];
                }
            }
            $missing = array_diff(self::REQUIRED[$kind] ?? self::REQUIRED['page'], array_keys($regions));
            foreach ($missing as $role) {
                $weak[] = ['kind' => $kind, 'role' => $role, 'confidence' => 0.0, 'url' => $pageUrl];
            }
            if ($missing !== []) {
                continue; // the theme falls back to its page template for this kind
            }
            foreach ((array) $cluster['roles'] as $role => $info) {
                if ($role !== 'title' && (float) ($info['confidence'] ?? 1.0) < self::WEAK) {
                    $weak[] = ['kind' => $kind, 'role' => (string) $role, 'confidence' => (float) $info['confidence'], 'url' => $pageUrl];
                }
            }
            $sources[$kind] = [
                'html' => (string) $pages[$representative]['html'],
                'base' => $pageUrl,
                'local' => false,
                'regions' => $regions,
                'title' => (string) ($cluster['roles']['title']['selector'] ?? ''),
            ];
            $usedPages[$kind] = $pageUrl;
        }
        if (!isset($sources['page']) && !isset($sources['home'])) {
            throw new RuntimeException('Could not tell the menu and content apart on that site. Use the manual designer under Advanced to pick the regions.');
        }

        $id = $this->themeImporter->importFromPages($name, $sources, ['rights_confirmed' => true, 'source_url' => $start]);
        $this->themes->updateMeta($id, ['copy_report' => ['source' => $start, 'pages' => $usedPages, 'weak' => $weak, 'fetched' => array_column($pages, 'url')]]);

        return ['theme' => $id, 'pages' => $usedPages, 'weak' => $weak, 'kinds' => array_keys($sources)];
    }

    /**
     * Up to four same-site links chosen for variety, best guess first.
     *
     * @return list<array{url:string, kind:string}>
     */
    public function pickLinks(string $startUrl, string $html): array
    {
        $host = $this->host($startUrl);
        $dom = HtmlDocument::parse($html);
        $seen = [$this->canonical($startUrl) => true];
        $links = [];
        foreach ($dom->getElementsByTagName('a') as $a) {
            $href = trim($a->getAttribute('href'));
            if ($href === '' || preg_match('/^(#|mailto:|tel:|javascript:)/i', $href) === 1) {
                continue;
            }
            $absolute = $this->absolute($href, $startUrl);
            $parts = $absolute === null ? false : parse_url($absolute);
            if (!is_array($parts) || $this->host($absolute) !== $host || !empty($parts['query'])) {
                continue;
            }
            $path = (string) ($parts['path'] ?? '/');
            if ($path === '/' || preg_match('#/(wp-(admin|content|includes|json|login)|feed|xmlrpc|cart|checkout|login)\b#i', $path) === 1
                || preg_match('#\.(?!html?$|php$)[a-z0-9]{2,5}$#i', $path) === 1) {
                continue;
            }
            $key = $this->canonical($absolute);
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $links[] = ['url' => $absolute, 'segments' => array_values(array_filter(explode('/', $path), static fn(string $s): bool => $s !== ''))];
        }

        $isPost = static fn(array $l): bool => preg_match('#/(19|20)\d{2}/\d{1,2}/#', '/' . implode('/', $l['segments']) . '/') === 1
            || (count($l['segments']) >= 2 && in_array(strtolower($l['segments'][0]), self::BLOG_SEGMENTS, true) && !in_array(strtolower($l['segments'][1]), ['page', 'category', 'tag', 'author'], true));
        $isBlog = static fn(array $l): bool => count($l['segments']) === 1 && in_array(strtolower($l['segments'][0]), self::BLOG_SEGMENTS, true);

        $picked = [];
        $take = static function (?array $link, string $kind) use (&$picked): void {
            if ($link !== null) {
                $picked[] = ['url' => $link['url'], 'kind' => $kind];
            }
        };
        $take($this->first($links, $isBlog), 'blog');
        $take($this->first($links, $isPost), 'blog-post');
        $plain = array_values(array_filter($links, static fn(array $l): bool => !$isPost($l) && !$isBlog($l) && !in_array(strtolower($l['segments'][0] ?? ''), ['category', 'tag', 'author'], true)));
        usort($plain, static fn(array $a, array $b): int => count($b['segments']) <=> count($a['segments']));
        $take($plain[0] ?? null, 'page'); // the deepest page
        $take($plain !== [] ? $plain[count($plain) - 1] : null, 'page'); // and the shallowest

        $out = [];
        foreach ($picked as $p) {
            $out[$p['url']] ??= $p;
        }

        return array_slice(array_values($out), 0, self::MAX_EXTRA_PAGES);
    }

    private function first(array $links, callable $test): ?array
    {
        foreach ($links as $link) {
            if ($test($link)) {
                return $link;
            }
        }
        return null;
    }

    private function key(string $url): string
    {
        $path = trim((string) parse_url($url, PHP_URL_PATH), '/');
        $path = (string) preg_replace('#\.(html?|php)$#i', '', $path);
        return ($path === '' ? '' : $path . '/') . 'index.html';
    }

    private function host(string $url): string
    {
        return (string) preg_replace('/^www\./', '', strtolower((string) parse_url($url, PHP_URL_HOST)));
    }

    private function canonical(string $url): string
    {
        return $this->host($url) . '/' . trim((string) parse_url($url, PHP_URL_PATH), '/');
    }

    private function absolute(string $href, string $base): ?string
    {
        if (preg_match('#^https?://#i', $href) === 1) {
            return preg_replace('/#.*$/', '', $href);
        }
        $parts = parse_url($base);
        if (!is_array($parts) || empty($parts['host'])) {
            return null;
        }
        $scheme = $parts['scheme'] ?? 'https';
        $origin = $scheme . '://' . $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '');
        $href = (string) preg_replace('/#.*$/', '', $href);
        if (str_starts_with($href, '//')) {
            return $scheme . ':' . $href;
        }
        if (str_starts_with($href, '/')) {
            return $origin . $href;
        }
        $dir = (string) ($parts['path'] ?? '/');
        $dir = str_ends_with($dir, '/') ? $dir : dirname($dir) . '/';
        $segments = [];
        foreach (explode('/', $dir . $href) as $segment) {
            if ($segment === '..') {
                array_pop($segments);
            } elseif ($segment !== '.' && $segment !== '') {
                $segments[] = $segment;
            }
        }

        return $origin . '/' . implode('/', $segments) . (str_ends_with($href, '/') ? '/' : '');
    }
}
