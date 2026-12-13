<?php
declare(strict_types=1);

namespace WYSite\Themes;

use InvalidArgumentException;
use WYSite\Content\SharedBlocks;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use WYSite\Content\BlogService;
use WYSite\Content\NavigationService;
use WYSite\Content\PageIndex;
use WYSite\Content\PageService;
use WYSite\Html\UrlLocalizer;
use WYSite\Security\Sanitizer;
use WYSite\Storage\Backups;
use WYSite\Storage\Filesystem;
use WYSite\Storage\SettingsStore;
use WYSite\Storage\SitePath;

/**
 * Manages installed themes, CSS variable customization, scaffold publishing,
 * blog template synthesis, asset syncing (skipping unchanged files), and theme version history.
 */
final class ThemeManager
{
    public const BUNDLED_THEMES = ['editorial', 'atelier', 'nocturne', 'heritage'];
    private const MAX_VERSIONS = 20;

    /** @var array<string, array<string, mixed>>|null */
    private ?array $catalogCache = null;

    private readonly string $themesDir;

    public function __construct(
        private readonly Filesystem $fs,
        private readonly SitePath $paths,
        private readonly SettingsStore $settings,
        private readonly NavigationService $navigation,
        private readonly PageIndex $index,
        private readonly PageService $pages,
        private readonly BlogService $blog,
        private readonly Backups $backups,
        private readonly ?SharedBlocks $shared = null,
    ) {
        $this->themesDir = $this->paths->editPath() . '/themes';
    }

    public function invalidateCache(): void
    {
        $this->catalogCache = null;
    }

    public function themesDir(): string
    {
        return $this->themesDir;
    }

    /** @return array<string, array<string, mixed>> themeId => manifest */
    public function listThemes(): array
    {
        if ($this->catalogCache !== null) {
            return $this->catalogCache;
        }
        $themes = [];
        if (is_dir($this->themesDir)) {
            foreach (@scandir($this->themesDir) ?: [] as $dirName) {
                if ($dirName === '.' || $dirName === '..' || str_starts_with($dirName, '.')) {
                    continue;
                }
                if (!preg_match('/^[a-z0-9][a-z0-9-]{0,48}$/', $dirName)) {
                    continue;
                }
                $dir = $this->themesDir . '/' . $dirName;
                if (!is_dir($dir) || !is_file($dir . '/page.html') || !is_file($dir . '/site.css')) {
                    continue;
                }
                $themes[$dirName] = $this->loadManifest($dirName, $dir);
            }
        }
        uasort($themes, static function (array $a, array $b): int {
            $ab = !empty($a['bundled']) ? 0 : 1;
            $bb = !empty($b['bundled']) ? 0 : 1;
            if ($ab !== $bb) {
                return $ab <=> $bb;
            }
            return strcmp((string) $a['name'], (string) $b['name']);
        });
        $this->catalogCache = $themes;
        return $themes;
    }

    /** @return array<string, mixed> */
    public function getTheme(string $themeId): array
    {
        $all = $this->listThemes();
        if (!isset($all[$themeId])) {
            throw new InvalidArgumentException('Theme not found: ' . $themeId);
        }
        return $all[$themeId];
    }

    public function activeThemeId(): string
    {
        $id = $this->settings->activeTheme();
        $all = $this->listThemes();
        if (isset($all[$id])) {
            return $id;
        }
        return array_key_first($all) ?? 'editorial';
    }

    /**
     * Load a theme template by kind (`home`, `page`, `blog-post`, `blog`),
     * automatically falling back (`home` -> `page`) or synthesizing clean blog templates from `page.html`.
     */
    public function loadTemplate(string $themeId, string $kind): string
    {
        $dir = $this->themeDir($themeId);
        $fileMap = [
            'home' => 'home.html',
            'page' => 'page.html',
            'blog-post' => 'blog-post.html',
            'blog' => 'blog-index.html',
        ];
        $file = $fileMap[$kind] ?? 'page.html';
        if (is_file($dir . '/' . $file)) {
            $raw = @file_get_contents($dir . '/' . $file);
            if (is_string($raw) && trim($raw) !== '') {
                return $raw;
            }
        }
        $pageTpl = (string) @file_get_contents($dir . '/page.html');
        if ($kind === 'home' || $kind === 'page') {
            return $pageTpl;
        }
        return self::synthesizeBlogTemplate($pageTpl, $kind);
    }

    /**
     * Synthesize a theme-matched blog-post or blog-index template directly from the theme's own page.html
     * so custom/imported blogless themes never break or borrow another theme's look!
     */
    public static function synthesizeBlogTemplate(string $pageTemplate, string $kind): string
    {
        $tpl = $pageTemplate;
        if ($kind === 'blog-post') {
            $postSlot = '<article class="wysite-post">'
                . '<header class="wysite-post__header"><p class="wysite-post__meta"><time datetime="{{DATE}}">{{DATE_HUMAN}}</time> {{AUTHOR}}</p>{{TAG_LINKS}}</header>'
                . '<div class="wysite-post__body"><!-- WYSITE:BEGIN name="blog-post-content" type="blog-post" label="Post Content" -->{{BLOG_POST_CONTENT}}<!-- WYSITE:END name="blog-post-content" --></div>'
                . '</article>';
            if (str_contains($tpl, '{{PAGE_CONTENT_BLOCKS}}')) {
                $tpl = str_replace('{{PAGE_CONTENT_BLOCKS}}', $postSlot, $tpl);
            } elseif (str_contains($tpl, '{{PAGE_CONTENT_BLOCK}}')) {
                $tpl = preg_replace('/\{\{PAGE_CONTENT_BLOCK\}\}/', $postSlot, $tpl, 1) ?? $tpl;
                $tpl = str_replace('{{PAGE_CONTENT_BLOCK}}', '', $tpl);
            }
            return $tpl;
        }

        // blog index
        $indexSlot = '<div class="wysite-blog-intro"><!-- WYSITE:BEGIN name="blog-index-content" type="blog" label="Blog Intro" -->{{BLOG_INDEX_CONTENT}}<!-- WYSITE:END name="blog-index-content" --></div>'
            . "\n{{BLOG_ITEMS}}\n{{PAGINATION}}";
        if (str_contains($tpl, '{{PAGE_CONTENT_BLOCKS}}')) {
            $tpl = str_replace('{{PAGE_CONTENT_BLOCKS}}', $indexSlot, $tpl);
        } elseif (str_contains($tpl, '{{PAGE_CONTENT_BLOCK}}')) {
            $tpl = preg_replace('/\{\{PAGE_CONTENT_BLOCK\}\}/', $indexSlot, $tpl, 1) ?? $tpl;
            $tpl = str_replace('{{PAGE_CONTENT_BLOCK}}', '', $tpl);
        }
        return $tpl;
    }

    /**
     * Publish the theme's templates to edit/templates/, its stylesheet (+ :root variables) to /assets/site.css,
     * its assets/ to /assets/theme/<id>/ (skipping unchanged files!), and /assets/wysite-content.css.
     */
    public function publishScaffold(string $themeId): void
    {
        $theme = $this->getTheme($themeId);
        $dir = $this->themeDir($themeId);
        $tplOutDir = $this->paths->editPath() . '/templates';
        $this->fs->ensureDirectory($tplOutDir);

        $menuHtml = $this->navigation->currentMenuHtml();
        // The shared footer carries over to the new theme, as the menu does (FTR-1).
        $footerBlock = $this->shared?->footerBlock();
        $themeAssetBase = '/assets/theme/' . $themeId . '/';

        // Publish templates
        $kinds = [
            'page' => 'page.html',
            'blog-post' => 'blog-post.html',
            'blog' => 'blog-index.html',
        ];
        foreach ($kinds as $kind => $outName) {
            $raw = $this->loadTemplate($themeId, $kind);
            $prepared = $this->prepareActiveTemplate($raw, $menuHtml, $themeAssetBase, $footerBlock);
            $this->fs->atomicWrite($tplOutDir . '/' . $outName, $prepared);
        }

        // Optional home.html: publish if theme has one, DELETE stale one if it doesn't!
        $homeOut = $tplOutDir . '/home.html';
        if (is_file($dir . '/home.html')) {
            $homeRaw = (string) @file_get_contents($dir . '/home.html');
            $this->fs->atomicWrite($homeOut, $this->prepareActiveTemplate($homeRaw, $menuHtml, $themeAssetBase, $footerBlock));
        } elseif (is_file($homeOut)) {
            @unlink($homeOut);
        }

        // Publish theme assets/ (skipping identical files by size + sha1!)
        $this->publishThemeAssets($themeId, $dir);

        // Publish /assets/site.css with localized URLs and :root customizer variables
        $this->publishStylesheet($themeId, $theme);

        // Publish scoped /assets/wysite-content.css
        $this->publishContentCompatCss((string) ($theme['content_scope'] ?? '.wysite-page-block, .post-body, .wysite-post__body'));
    }

    /**
     * Area themes (THM-A): publish a theme used by a site folder. Its templates go to edit/templates/<id>/ and its
     * stylesheet to /assets/site-<id>.css; the site theme's files are untouched. A theme published for the first
     * time starts with the site's menu and footer; after that it keeps its own.
     */
    public function publishAreaTheme(string $themeId, ThemeContext $context): void
    {
        $theme = $this->getTheme($themeId);
        $dir = $this->themeDir($themeId);
        $tplOutDir = $context->templatesDirForTheme($themeId);
        $existing = is_dir($tplOutDir) && (glob($tplOutDir . '/*.html') ?: []) !== [];
        $menuHtml = $this->navigation->currentMenuHtml($existing ? $tplOutDir : null);
        $footerBlock = $this->shared?->footerBlock($existing ? $tplOutDir : null);
        $this->fs->ensureDirectory($tplOutDir);
        $themeAssetBase = '/assets/theme/' . $themeId . '/';
        foreach (['page' => 'page.html', 'blog-post' => 'blog-post.html'] as $kind => $outName) {
            $raw = $this->loadTemplate($themeId, $kind);
            $this->fs->atomicWrite($tplOutDir . '/' . $outName, $this->prepareActiveTemplate($raw, $menuHtml, $themeAssetBase, $footerBlock, ThemeContext::cssHrefForTheme($themeId)));
        }
        $this->publishThemeAssets($themeId, $dir);
        $this->publishStylesheet($themeId, $theme, ltrim(ThemeContext::cssHrefForTheme($themeId), '/'));
    }

    /**
     * Save new area-theme rules and bring the site in line: publish each area theme, remove the files of themes no
     * longer used by any area, and re-render the adopted pages (pages leaving an area go back to the site theme).
     * A backup is taken first.
     *
     * @param list<array{path: string, theme: string}> $areas already validated
     * @return array{backup_id: string, pages_updated: int, removed: list<string>}
     */
    public function applyAreaThemes(array $areas, ThemeContext $context): array
    {
        $backupId = $this->backups->create('area-themes');
        $before = $context->areaThemes();
        $this->settings->save([ThemeContext::SETTING => $areas], true);
        foreach ($context->areaThemes() as $themeId) {
            $this->publishAreaTheme($themeId, $context);
        }
        $removed = [];
        foreach (array_diff($before, $context->areaThemes()) as $gone) {
            $this->removeAreaThemeFiles($gone, $context);
            $removed[] = $gone;
        }
        $pagesUpdated = $this->pages->rebuildAdoptedPages(['home', 'page', 'blog-post']);
        return ['backup_id' => $backupId, 'pages_updated' => $pagesUpdated, 'removed' => $removed];
    }

    private function removeAreaThemeFiles(string $themeId, ThemeContext $context): void
    {
        if (!preg_match('/^[a-z0-9][a-z0-9-]{0,48}$/', $themeId)) {
            return;
        }
        $dir = $context->templatesDirForTheme($themeId);
        foreach (glob($dir . '/*.html') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($dir);
        @unlink($this->paths->rootPath() . ThemeContext::cssHrefForTheme($themeId));
    }

    /**
     * Publish ONLY /assets/site.css (fast path when saving theme color/font customizer variables!).
     * $outRel publishes another file instead, such as an area theme's assets/site-<id>.css.
     */
    public function publishStylesheet(string $themeId, ?array $theme = null, string $outRel = 'assets/site.css'): void
    {
        $theme ??= $this->getTheme($themeId);
        $dir = $this->themeDir($themeId);
        $css = (string) @file_get_contents($dir . '/site.css');
        $css = str_replace('{{THEME_ASSET_BASE}}', '/assets/theme/' . $themeId . '/', $css);
        $css = str_replace('/edit/themes/' . $themeId . '/assets/', '/assets/theme/' . $themeId . '/', $css);
        $css = UrlLocalizer::localizeCssUrls($css, $outRel);

        // Append owner's sanitized :root variable overrides
        $savedVars = $this->settings->themeVariables($themeId);
        $overrideLines = [];
        foreach ((array) ($theme['variables'] ?? []) as $def) {
            $name = self::sanitizeCssVarName((string) ($def['name'] ?? ''));
            if ($name === '' || !isset($savedVars[$name])) {
                continue;
            }
            $val = self::sanitizeCssVarValue($savedVars[$name]);
            if ($val !== '') {
                $overrideLines[] = "  --{$name}: {$val};";
            }
        }
        if ($overrideLines !== []) {
            $css = rtrim($css) . "\n\n/* WYSite Theme Customizer */\n:root {\n" . implode("\n", $overrideLines) . "\n}\n";
        }

        $this->fs->atomicWrite($this->paths->rootPath() . '/' . $outRel, $css);
    }

    /**
     * Full theme apply: backup -> publish scaffold -> re-render all adopted pages -> rebuild blog/feeds -> record theme -> verify consistency.
     *
     * @return array{backup_id: string, pages_updated: int, excluded_pages: int, standalone_pages: int, theme: string}
     */
    public function applyTheme(string $themeId): array
    {
        $this->getTheme($themeId);
        $backupId = $this->backups->create('apply-theme-' . $themeId);
        $this->publishScaffold($themeId);
        $this->settings->stateSave(['theme' => $themeId]);

        $pagesUpdated = $this->pages->rebuildAdoptedPages();
        $excluded = count(array_filter(
            $this->index->allPublicPages(false),
            static fn(array $p): bool => !empty($p['exclude_template'])
        ));
        $standalone = count(array_filter(
            $this->index->allPublicPages(false),
            static fn(array $p): bool => ($p['mode'] ?? '') === 'standalone'
        ));

        return [
            'backup_id' => $backupId,
            'pages_updated' => $pagesUpdated,
            'excluded_pages' => $excluded,
            'standalone_pages' => $standalone,
            'theme' => $themeId,
        ];
    }

    /**
     * Build inline CSS stylesheet URL or inline preview CSS for a theme without publishing it live.
     */
    public function renderThemeCssForPreview(string $themeId): string
    {
        $theme = $this->getTheme($themeId);
        $dir = $this->themeDir($themeId);
        $css = (string) @file_get_contents($dir . '/site.css');
        $css = str_replace('{{THEME_ASSET_BASE}}', '/edit/themes/' . $themeId . '/assets/', $css);

        $savedVars = $this->settings->themeVariables($themeId);
        $lines = [];
        foreach ((array) ($theme['variables'] ?? []) as $def) {
            $name = self::sanitizeCssVarName((string) ($def['name'] ?? ''));
            if ($name !== '' && isset($savedVars[$name])) {
                $val = self::sanitizeCssVarValue($savedVars[$name]);
                if ($val !== '') {
                    $lines[] = "  --{$name}: {$val};";
                }
            }
        }
        if ($lines !== []) {
            $css .= "\n:root {\n" . implode("\n", $lines) . "\n}\n";
        }
        return Sanitizer::css($css, ['*']);
    }

    /**
     * Save custom theme files (used by AI Theme Studio, ThemeImporter, Manual Builder).
     *
     * @param array<string, mixed> $manifest
     * @param array<string, string> $templates kind => html ('page', optional 'home', 'blog-post', 'blog-index')
     */
    public function saveTheme(string $themeId, array $manifest, string $css, array $templates, bool $snapshotPrevious = false): string
    {
        $id = self::normalizeThemeId($themeId);
        $dir = $this->themesDir . '/' . $id;

        if ($snapshotPrevious && is_dir($dir) && is_file($dir . '/site.css')) {
            $this->snapshotVersion($id);
        }

        $this->fs->ensureDirectory($dir);
        $manifest['name'] = trim((string) ($manifest['name'] ?? ucwords(str_replace('-', ' ', $id))));
        $manifest['description'] = trim((string) ($manifest['description'] ?? ''));
        if (isset($manifest['variables']) && is_array($manifest['variables'])) {
            $cleanVars = [];
            foreach ($manifest['variables'] as $v) {
                if (!is_array($v)) {
                    continue;
                }
                $vn = self::sanitizeCssVarName((string) ($v['name'] ?? ''));
                if ($vn === '') {
                    continue;
                }
                $cleanVars[] = [
                    'name' => $vn,
                    'label' => trim((string) ($v['label'] ?? $vn)),
                    'type' => in_array($v['type'] ?? 'color', ['color', 'font', 'text'], true) ? $v['type'] : 'color',
                    'default' => self::sanitizeCssVarValue((string) ($v['default'] ?? '')),
                ];
            }
            $manifest['variables'] = $cleanVars;
        }

        $this->fs->atomicWrite(
            $dir . '/theme.json',
            json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n"
        );
        $this->fs->atomicWrite($dir . '/site.css', Sanitizer::css($css, ['*']));

        $allowedFiles = ['page.html', 'home.html', 'blog-post.html', 'blog-index.html'];
        foreach ($templates as $name => $html) {
            $fname = str_ends_with($name, '.html') ? $name : ($name === 'blog' ? 'blog-index.html' : $name . '.html');
            if (!in_array($fname, $allowedFiles, true)) {
                continue;
            }
            $this->fs->atomicWrite($dir . '/' . $fname, Sanitizer::document($html));
        }

        $this->invalidateCache();
        return $id;
    }

    public function deleteTheme(string $themeId): void
    {
        if (in_array($themeId, self::BUNDLED_THEMES, true)) {
            throw new RuntimeException('Bundled themes cannot be deleted.');
        }
        if ($themeId === $this->activeThemeId()) {
            throw new RuntimeException('Switch to another theme before deleting the active theme.');
        }
        $usedBy = array_column(array_filter(
            (array) $this->settings->get(ThemeContext::SETTING, []),
            static fn($a): bool => is_array($a) && ($a['theme'] ?? '') === $themeId
        ), 'path');
        if ($usedBy !== []) {
            throw new RuntimeException('The folder(s) ' . implode(', ', $usedBy) . ' use this theme. Change their area theme first.');
        }
        $dir = $this->themeDir($themeId);
        if (!is_dir($dir)) {
            return;
        }
        $it = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($dir, RecursiveDirectoryIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($it as $item) {
            if ($item->isDir()) {
                @rmdir($item->getPathname());
            } else {
                @unlink($item->getPathname());
            }
        }
        @rmdir($dir);
        $this->invalidateCache();
    }

    public function snapshotVersion(string $themeId): string
    {
        $dir = $this->themeDir($themeId);
        $verDir = $dir . '/.versions';
        $verId = gmdate('Ymd-His') . '-' . bin2hex(random_bytes(2));
        $dest = $verDir . '/' . $verId;
        $this->fs->ensureDirectory($dest, true);

        foreach (['theme.json', 'site.css', 'page.html', 'home.html', 'blog-post.html', 'blog-index.html'] as $f) {
            if (is_file($dir . '/' . $f)) {
                $raw = @file_get_contents($dir . '/' . $f);
                if (is_string($raw)) {
                    $this->fs->atomicWrite($dest . '/' . $f, $raw, 0600, true);
                }
            }
        }

        // Prune old versions beyond MAX_VERSIONS
        $versions = $this->listVersions($themeId);
        if (count($versions) > self::MAX_VERSIONS) {
            foreach (array_slice($versions, self::MAX_VERSIONS) as $old) {
                $oldDir = $verDir . '/' . $old['id'];
                foreach (glob($oldDir . '/*') ?: [] as $of) {
                    @unlink($of);
                }
                @rmdir($oldDir);
            }
        }
        return $verId;
    }

    /** @return list<array{id: string, created_at: string}> */
    public function listVersions(string $themeId): array
    {
        $verDir = $this->themeDir($themeId) . '/.versions';
        if (!is_dir($verDir)) {
            return [];
        }
        $out = [];
        foreach (@scandir($verDir) ?: [] as $name) {
            if ($name === '.' || $name === '..' || !is_dir($verDir . '/' . $name)) {
                continue;
            }
            $out[] = [
                'id' => $name,
                'created_at' => gmdate('Y-m-d H:i:s', @filemtime($verDir . '/' . $name) ?: 0) . ' UTC',
            ];
        }
        usort($out, static fn(array $a, array $b): int => strcmp($b['id'], $a['id']));
        return $out;
    }

    public function revertVersion(string $themeId, string $versionId): void
    {
        if (!preg_match('/^[0-9]{8}-[0-9]{6}-[a-f0-9]{4}$/', $versionId)) {
            throw new InvalidArgumentException('Invalid version id.');
        }
        $dir = $this->themeDir($themeId);
        $src = $dir . '/.versions/' . $versionId;
        if (!is_dir($src)) {
            throw new InvalidArgumentException('Theme version not found.');
        }
        $this->snapshotVersion($themeId);
        foreach (['theme.json', 'site.css', 'page.html', 'home.html', 'blog-post.html', 'blog-index.html'] as $f) {
            if (is_file($src . '/' . $f)) {
                $raw = @file_get_contents($src . '/' . $f);
                if (is_string($raw)) {
                    $this->fs->atomicWrite($dir . '/' . $f, $raw);
                }
            }
        }
        $this->invalidateCache();
    }

    public static function normalizeThemeId(string $raw): string
    {
        $id = strtolower(trim($raw));
        $id = preg_replace('/[^a-z0-9-]+/', '-', $id) ?? '';
        $id = trim($id, '-');
        if ($id === '' || strlen($id) > 48) {
            throw new InvalidArgumentException('Theme ID must be 1–48 lowercase letters, digits, or hyphens.');
        }
        return $id;
    }

    public static function sanitizeCssVarName(string $name): string
    {
        $n = ltrim(trim($name), '-');
        return preg_match('/^[a-zA-Z][a-zA-Z0-9_-]{0,48}$/', $n) ? $n : '';
    }

    /**
     * Strictly sanitize CSS variable values (blocks `;`, `{`, `}`, `<`, `>`, url(), expression()).
     */
    public static function sanitizeCssVarValue(string $value): string
    {
        $v = trim(str_replace(["\r", "\n", "\0", ';', '{', '}', '<', '>'], '', $value));
        if ($v === '' || preg_match('/(?:javascript:|expression\(|url\s*\()/i', $v)) {
            return '';
        }
        return mb_substr($v, 0, 120, 'UTF-8');
    }

    public function themeDir(string $themeId): string
    {
        $id = self::normalizeThemeId($themeId);
        return $this->themesDir . '/' . $id;
    }

    /** @return array<string, mixed> */
    private function loadManifest(string $id, string $dir): array
    {
        $data = [];
        if (is_file($dir . '/theme.json')) {
            $raw = @file_get_contents($dir . '/theme.json');
            if (is_string($raw)) {
                $decoded = json_decode($raw, true);
                if (is_array($decoded)) {
                    $data = $decoded;
                }
            }
        }

        $vars = [];
        if (is_array($data['variables'] ?? null)) {
            foreach ($data['variables'] as $v) {
                if (!is_array($v)) {
                    continue;
                }
                $vn = self::sanitizeCssVarName((string) ($v['name'] ?? ''));
                if ($vn === '') {
                    continue;
                }
                $vars[] = [
                    'name' => $vn,
                    'label' => trim((string) ($v['label'] ?? ucwords(str_replace('-', ' ', $vn)))),
                    'type' => in_array($v['type'] ?? 'color', ['color', 'font', 'text'], true) ? $v['type'] : 'color',
                    'default' => self::sanitizeCssVarValue((string) ($v['default'] ?? '')),
                ];
            }
        }

        return [
            'id' => $id,
            'name' => trim((string) ($data['name'] ?? ucwords(str_replace('-', ' ', $id)))),
            'description' => trim((string) ($data['description'] ?? '')),
            'bundled' => in_array($id, self::BUNDLED_THEMES, true),
            'ai_generated' => !empty($data['ai_generated']),
            'source_url' => (string) ($data['source_url'] ?? ''),
            'content_scope' => (string) ($data['content_scope'] ?? '.wysite-page-block, .post-body, .wysite-post__body'),
            'variables' => $vars,
            'has_home_template' => is_file($dir . '/home.html'),
            'has_blog_templates' => is_file($dir . '/blog-post.html') && is_file($dir . '/blog-index.html'),
            'versions_count' => count($this->listVersions($id)),
            'swatches' => is_array($data['swatches'] ?? null) ? array_values(array_map([self::class, 'sanitizeCssVarValue'], $data['swatches'])) : [],
        ];
    }

    private function prepareActiveTemplate(string $raw, string $menuHtml, string $themeAssetBase, ?string $footerBlock = null, string $cssHref = '/assets/site.css'): string
    {
        $out = str_replace('{{THEME_CSS_HREF}}', $cssHref, $raw);
        $out = str_replace('{{THEME_ASSET_BASE}}', $themeAssetBase, $out);
        $out = str_replace('{{MAIN_MENU}}', $menuHtml, $out);
        if ($footerBlock !== null) {
            $out = str_replace('{{FOOTER}}', $footerBlock, $out);
        }
        return $out;
    }

    private function publishThemeAssets(string $themeId, string $themeDir): void
    {
        $srcDir = $themeDir . '/assets';
        if (!is_dir($srcDir)) {
            return;
        }
        $destBase = $this->paths->rootPath() . '/assets/theme/' . $themeId;
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($srcDir, RecursiveDirectoryIterator::SKIP_DOTS));
        foreach ($it as $file) {
            if (!$file->isFile() || str_starts_with($file->getFilename(), '.')) {
                continue;
            }
            $abs = str_replace('\\', '/', $file->getPathname());
            $rel = ltrim(substr($abs, strlen(str_replace('\\', '/', $srcDir))), '/');
            $dest = $destBase . '/' . $rel;

            $contents = @file_get_contents($abs);
            if (!is_string($contents)) {
                continue;
            }
            if (strtolower($file->getExtension()) === 'css') {
                $contents = UrlLocalizer::localizeCssUrls($contents, 'assets/theme/' . $themeId . '/' . $rel);
            }

            // Skip write if destination already has identical size + hash!
            if (is_file($dest) && @filesize($dest) === strlen($contents) && @sha1_file($dest) === sha1($contents)) {
                continue;
            }
            $this->fs->atomicWrite($dest, $contents);
        }
    }

    private function publishContentCompatCss(string $scope): void
    {
        $src = $this->paths->editPath() . '/assets/content-compat.css';
        if (!is_file($src)) {
            return;
        }
        $raw = (string) @file_get_contents($src);
        $safeScope = preg_replace('/[^A-Za-z0-9_.,\s>#~:()\[\]="\'-]/', '', $scope) ?: '.wysite-page-block';
        $out = str_replace('%SCOPE%', $safeScope, $raw);
        $dest = $this->paths->rootPath() . '/assets/wysite-content.css';
        if (is_file($dest) && @filesize($dest) === strlen($out) && @sha1_file($dest) === sha1($out)) {
            return;
        }
        $this->fs->atomicWrite($dest, $out);
    }
}
