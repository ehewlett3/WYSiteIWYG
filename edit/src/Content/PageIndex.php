<?php
declare(strict_types=1);

namespace WYSite\Content;

use WYSite\Html\MarkerCodec;
use WYSite\Storage\Filesystem;
use WYSite\Storage\SettingsStore;
use WYSite\Storage\SitePath;
use WYSite\Themes\ThemeContext;

/**
 * Fast, generation-cached site page index.
 * Reads only the first 16 KB of each HTML file to extract metadata, title, kind, and adoption status,
 * eliminating the O(N^2) full-tree reads of legacy WYSite!
 */
final class PageIndex
{
    public const SYSTEM_EXCLUDED_DIRS = [
        'edit', 'assets', 'wp-admin', 'wp-includes', 'wp-content',
        'node_modules', 'vendor', 'cgi-bin',
    ];

    private const HEADER_READ_BYTES = 16384;

    private int $cachedGen = -1;

    /** @var list<array<string, mixed>>|null */
    private ?array $publicCache = null;

    /** @var list<array<string, mixed>>|null */
    private ?array $draftsCache = null;

    private ?MemberAreas $areas = null;

    public function __construct(
        private readonly Filesystem $fs,
        private readonly SitePath $paths,
        private readonly SettingsStore $settings,
    ) {}

    /** Member areas (PA-1) are listed only through areaPages(): never in all(), allPublicPages() or anything built on them. */
    public function setMemberAreas(MemberAreas $areas): void
    {
        $this->areas = $areas;
    }

    /**
     * The pages of one member area, each scanned separately from the site.
     *
     * @return list<array<string, mixed>>
     */
    public function areaPages(string $areaId): array
    {
        if ($this->areas === null) {
            return [];
        }
        $out = [];
        foreach ($this->areas->pages($areaId) as $rel) {
            $rec = $this->inspectKey(MemberAreas::KEY_PREFIX . $areaId . '/' . $rel);
            if ($rec !== null) {
                $out[] = $rec;
            }
        }
        return $out;
    }

    public function invalidate(): void
    {
        $this->cachedGen = -1;
        $this->publicCache = null;
        $this->draftsCache = null;
    }

    /**
     * Detect what kind of site /edit/ was dropped into.
     *
     * @return 'wordpress'|'static'|'empty'
     */
    public function detectSiteType(): string
    {
        $root = $this->paths->rootPath();
        if (is_file($root . '/wp-config.php') || is_dir($root . '/wp-content')) {
            return 'wordpress';
        }
        if ($this->allPublicPages(false) !== []) {
            return 'static';
        }
        return 'empty';
    }

    /**
     * List all non-redirect HTML pages in the web root (both adopted AND standalone!).
     *
     * @return list<array<string, mixed>>
     */
    public function allPublicPages(bool $includeRedirects = false): array
    {
        $this->ensureFresh();
        assert($this->publicCache !== null);
        if ($includeRedirects) {
            return $this->publicCache;
        }
        return array_values(array_filter(
            $this->publicCache,
            static fn(array $p): bool => empty($p['is_redirect']) && empty($p['area'])
        ));
    }

    /**
     * List all private drafts under edit/storage/drafts/.
     *
     * @return list<array<string, mixed>>
     */
    public function allDrafts(): array
    {
        $this->ensureFresh();
        assert($this->draftsCache !== null);
        return $this->draftsCache;
    }

    /**
     * Combined list of all public pages and drafts, sorted cleanly.
     *
     * @return list<array<string, mixed>>
     */
    public function all(bool $includeGenerated = true): array
    {
        $list = array_merge($this->allPublicPages(false), $this->allDrafts());
        if (!$includeGenerated) {
            $list = array_values(array_filter($list, static fn(array $p): bool => empty($p['is_generated'])));
        }
        return $list;
    }

    /**
     * Theme-adopted pages (participate in shared theme, navigation propagation, and template rebuilds).
     * Excludes standalone pages and pages with exclude_template="1".
     *
     * @return list<array<string, mixed>>
     */
    public function adoptedPages(bool $includeDrafts = true, bool $includeGenerated = false): array
    {
        $pool = $includeDrafts ? $this->all($includeGenerated) : $this->allPublicPages(false);
        return array_values(array_filter($pool, static function (array $p) use ($includeGenerated): bool {
            if (!$includeGenerated && !empty($p['is_generated'])) {
                return false;
            }
            return ($p['mode'] ?? '') === 'adopted';
        }));
    }

    /**
     * Standalone pages (either unmanaged HTML or adopted-in-place with exclude_template="1").
     *
     * @return list<array<string, mixed>>
     */
    public function standalonePages(): array
    {
        return array_values(array_filter(
            $this->allPublicPages(false),
            static fn(array $p): bool => ($p['mode'] ?? '') !== 'adopted' && empty($p['is_generated'])
        ));
    }

    /**
     * Published, listed blog posts (plus any listed pages carrying hashtags), sorted newest first.
     *
     * @return list<array<string, mixed>>
     */
    public function listedBlogPosts(?string $tag = null): array
    {
        $wantTag = $tag !== null ? MarkerCodec::normalizeTag($tag) : null;
        $posts = [];
        foreach ($this->allPublicPages(false) as $page) {
            if (!PageVisibility::isListed($page) || !empty($page['is_generated'])) {
                continue;
            }
            $isPost = ($page['kind'] ?? '') === 'blog-post';
            $tags = is_array($page['tags'] ?? null) ? $page['tags'] : [];
            if (!$isPost && $tags === []) {
                continue;
            }
            if ($wantTag !== null && $wantTag !== '' && $wantTag !== 'blog') {
                if (!in_array($wantTag, $tags, true)) {
                    continue;
                }
            }
            $posts[] = $page;
        }

        usort($posts, static function (array $a, array $b): int {
            $da = (string) ($a['date'] ?? '');
            $db = (string) ($b['date'] ?? '');
            $cmp = strcmp($db, $da);
            if ($cmp !== 0) {
                return $cmp;
            }
            return ($b['mtime'] ?? 0) <=> ($a['mtime'] ?? 0);
        });

        return $posts;
    }

    /** @return array<string, int> tag => post count */
    public function allTags(): array
    {
        $counts = [];
        foreach ($this->listedBlogPosts() as $post) {
            foreach ((array) ($post['tags'] ?? []) as $t) {
                $counts[$t] = ($counts[$t] ?? 0) + 1;
            }
        }
        ksort($counts);
        return $counts;
    }

    /** @return array<string, mixed>|null */
    public function find(string $pageKey): ?array
    {
        $norm = $this->paths->normalizePageKey($pageKey);
        foreach ($this->all(true) as $p) {
            if (($p['key'] ?? '') === $norm) {
                return $p;
            }
        }
        return null;
    }

    /** @return list<string> */
    public function excludedTopDirs(): array
    {
        $custom = $this->settings->get('exclude_paths', []);
        $extra = $this->settings->stateGet('extra_excluded_dirs', []);
        $all = self::SYSTEM_EXCLUDED_DIRS;
        foreach (array_merge(is_array($custom) ? $custom : [], is_array($extra) ? $extra : []) as $dir) {
            $clean = trim(str_replace('\\', '/', (string) $dir), '/');
            if ($clean !== '') {
                $all[] = strtolower($clean);
            }
        }
        return array_values(array_unique($all));
    }

    /**
     * Summary of one page looked up by key, without listing the whole tree.
     * Resumable jobs keep a list of keys and call this per item: `all()` would rescan
     * the tree after every write (each write bumps the cache generation).
     *
     * @return array<string, mixed>|null null when the file has gone away since the key was listed
     */
    public function inspectKey(string $pageKey): ?array
    {
        try {
            $norm = $this->paths->normalizePageKey($pageKey);
            $abs = $this->paths->resolvePage($norm, true);
        } catch (\InvalidArgumentException) {
            return null;
        }
        if (MemberAreas::isAreaKey($norm)) {
            return $this->inspectFile($abs, $norm, false);
        }
        return $this->inspectFile($abs, $this->paths->stripDraftPrefix($norm), $this->paths->isDraftPath($norm));
    }

    /**
     * Build a single page summary record by inspecting only the head/markers of a file.
     *
     * @return array<string, mixed>
     */
    public function inspectFile(string $absPath, string $relativePath, bool $isDraft): array
    {
        $head = $this->readHead($absPath);
        $redirect = MarkerCodec::redirectTarget($head);
        $meta = MarkerCodec::parseMeta($head);
        $hasMeta = $meta !== [];
        $hasBlocks = MarkerCodec::hasBlocks($head);

        // If markers weren't in first 16 KB (e.g., giant inline <style> in <head>), scan full file once for BEGIN marker
        if (!$hasBlocks && !$redirect) {
            $size = (int) (@filesize($absPath) ?: 0);
            if ($size > self::HEADER_READ_BYTES && $size <= 4 * 1024 * 1024) {
                $full = @file_get_contents($absPath);
                if (is_string($full)) {
                    $hasBlocks = MarkerCodec::hasBlocks($full);
                    if (!$hasMeta) {
                        $meta = MarkerCodec::parseMeta($full);
                        $hasMeta = $meta !== [];
                    }
                }
            }
        }

        $excludeTemplate = !empty($meta['exclude_template']) && $meta['exclude_template'] !== '0';
        $mode = 'standalone';
        if ($hasBlocks && !$excludeTemplate) {
            $mode = 'adopted';
        } elseif ($hasBlocks && $excludeTemplate) {
            $mode = 'standalone_marked';
        }

        $title = trim((string) ($meta['title'] ?? ''));
        if ($title === '' && preg_match('/<title\b[^>]*>(.*?)<\/title>/si', $head, $tm)) {
            $title = trim(html_entity_decode(strip_tags($tm[1]), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        }
        if ($title === '') {
            $base = basename(dirname($relativePath) !== '.' && basename($relativePath) === 'index.html' ? dirname($relativePath) : $relativePath, '.html');
            $title = $base === 'index' ? 'Home' : ucwords(str_replace(['-', '_'], ' ', $base));
        }

        $kind = (string) ($meta['kind'] ?? '');
        if (!in_array($kind, MarkerCodec::VALID_KINDS, true)) {
            $kind = ($relativePath === 'index.html' || $relativePath === 'index.htm') ? 'home' : 'page';
        }
        // A member-area page (PA-1): its key is its path; it is served by the membership app at the area's URL.
        $area = '';
        if (MemberAreas::isAreaKey($relativePath)) {
            // Never part of the site's theme, menus or blog: edited in place, in its own look, unless the area has a
            // theme and the page was adopted into it (area_theme="1"); then it renders from the area's templates.
            $area = (string) substr(explode('/', $relativePath, 2)[0], 1);
            $kind = 'page';
            $isDraft = false;
            $areaThemes = $this->settings->get(ThemeContext::MEMBER_SETTING, []);
            $inAreaTheme = $mode === 'adopted' && ($meta['area_theme'] ?? '') === '1'
                && is_array($areaThemes) && (string) ($areaThemes[$area] ?? '') !== '';
            $excludeTemplate = !$inAreaTheme;
            $mode = $inAreaTheme ? 'adopted' : ($mode === 'adopted' ? 'standalone_marked' : $mode);
            $meta['hashtags'] = '';
        }

        $tags = MarkerCodec::parseHashtags((string) ($meta['hashtags'] ?? ''));
        $urlStyle = (string) $this->settings->get('url_style', 'folder');
        $key = $isDraft ? (SitePath::DRAFT_PREFIX . $relativePath) : $relativePath;
        $publicUrl = $area !== '' && $this->areas !== null
            ? $this->areas->urlFor($relativePath)
            : $this->paths->publicUrlForRelative($relativePath, $urlStyle);

        return [
            'key' => $key,
            'path' => $relativePath,
            'abs_path' => $absPath,
            'url' => $publicUrl,
            'title' => $title,
            'kind' => $kind,
            'mode' => $mode, // 'adopted' | 'standalone_marked' | 'standalone'
            'is_draft' => $isDraft,
            'is_unlisted' => $area !== '' || strtolower((string) ($meta['visibility'] ?? '')) === PageVisibility::UNLISTED,
            'area' => $area,
            'is_generated' => ($meta['generated'] ?? '') === 'tag-index',
            'is_redirect' => $redirect !== null,
            'redirect_to' => $redirect ?? '',
            'exclude_template' => $excludeTemplate,
            'date' => (string) ($meta['date'] ?? ''),
            'publish_at' => (string) ($meta['publish_at'] ?? ''),
            'excerpt' => (string) ($meta['excerpt'] ?? ''),
            'author' => (string) ($meta['author'] ?? ''),
            'image' => (string) ($meta['image'] ?? ''),
            'tags' => $tags,
            'hashtags' => MarkerCodec::formatHashtags($tags),
            'demo' => ($meta['demo'] ?? '') === '1',
            'meta' => $meta,
            'mtime' => (int) (@filemtime($absPath) ?: 0),
            'size' => (int) (@filesize($absPath) ?: 0),
        ];
    }

    private function ensureFresh(): void
    {
        $gen = $this->fs->generation();
        if ($this->publicCache !== null && $this->cachedGen === $gen) {
            return;
        }
        $excluded = $this->excludedTopDirs();
        $this->publicCache = $this->scanTree($this->paths->rootPath(), '', false, $excluded);
        $this->draftsCache = is_dir($this->paths->draftsDir())
            ? $this->scanTree($this->paths->draftsDir(), '', true, [])
            : [];
        $this->cachedGen = $gen;
    }

    /**
     * @param list<string> $excludedDirs
     * @return list<array<string, mixed>>
     */
    private function scanTree(string $dir, string $prefix, bool $isDraft, array $excludedDirs): array
    {
        $entries = @scandir($dir);
        if (!is_array($entries)) {
            return [];
        }
        $results = [];
        foreach ($entries as $name) {
            if ($name === '.' || $name === '..' || str_starts_with($name, '.')) {
                continue;
            }
            $rel = $prefix === '' ? $name : ($prefix . '/' . $name);
            $abs = $dir . '/' . $name;
            if (is_link($abs)) {
                continue;
            }
            if (is_dir($abs)) {
                if (!$isDraft && $this->isExcludedDir($rel, $excludedDirs)) {
                    continue;
                }
                foreach ($this->scanTree($abs, $rel, $isDraft, $excludedDirs) as $child) {
                    $results[] = $child;
                }
                continue;
            }
            if (is_file($abs) && preg_match('/\.html?$/i', $name)) {
                $results[] = $this->inspectFile($abs, $rel, $isDraft);
            }
        }

        if ($prefix === '') {
            usort($results, static function (array $a, array $b): int {
                if (($a['path'] ?? '') === 'index.html') {
                    return -1;
                }
                if (($b['path'] ?? '') === 'index.html') {
                    return 1;
                }
                return strcmp((string) ($a['path'] ?? ''), (string) ($b['path'] ?? ''));
            });
        }
        return $results;
    }

    public function isExcludedPage(string $path): bool
    {
        return $this->isExcludedDir(dirname($path), $this->excludedTopDirs());
    }

    /** @param list<string> $excludedDirs */
    private function isExcludedDir(string $relPath, array $excludedDirs): bool
    {
        $lower = strtolower(trim($relPath, '/'));
        foreach ($excludedDirs as $ex) {
            if ($lower === $ex || str_starts_with($lower, $ex . '/')) {
                return true;
            }
        }
        return false;
    }

    private function readHead(string $absPath): string
    {
        $fp = @fopen($absPath, 'rb');
        if ($fp === false) {
            return '';
        }
        $chunk = @fread($fp, self::HEADER_READ_BYTES);
        @fclose($fp);
        return is_string($chunk) ? $chunk : '';
    }
}
