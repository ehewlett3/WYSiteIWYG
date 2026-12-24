<?php
declare(strict_types=1);

namespace WYSite\Content;

use DOMElement;
use InvalidArgumentException;
use RuntimeException;
use WYSite\Html\ContentCleaner;
use WYSite\Html\HtmlParser;
use WYSite\Html\HtmlSplicer;
use WYSite\Html\MarkerCodec;
use WYSite\Html\RegionSelector;
use WYSite\Html\UrlLocalizer;
use WYSite\Security\CspBuilder;
use WYSite\Security\Sanitizer;
use WYSite\Storage\Backups;
use WYSite\Storage\Filesystem;
use WYSite\Storage\SettingsStore;
use WYSite\Storage\SitePath;
use WYSite\Themes\ThemeContext;
use function WYSite\h;

/**
 * Core page lifecycle, editing, optional adoption/detachment, and shared nav/template propagation.
 *
 * Key architectural guarantees:
 * - Standalone HTML pages are editable immediately via byte-splicing (adoption is 100% optional!).
 * - Theme-adopted pages propagate shared navigation (main-menu) AND shared template section edits
 *   to all other theme-adopted pages while leaving standalone / exclude_template="1" pages untouched.
 * - New pages/posts always place index.html in folders by default (<slug>/index.html) for clean URLs everywhere.
 */
final class PageService
{
    public function __construct(
        private readonly Filesystem $fs,
        private readonly SitePath $paths,
        private readonly PageIndex $index,
        private readonly SettingsStore $settings,
        private readonly TemplateRenderer $renderer,
        private readonly NavigationService $navigation,
        private readonly BlogService $blog,
        private readonly Backups $backups,
        private readonly string $siteBaseUrl,
        private readonly ?SharedBlocks $shared = null,
    ) {}

    private ?MemberAreas $areas = null;
    private ?ThemeContext $themes = null;

    /** Area themes (THM-A): pages in a theme area render from that theme's templates and stylesheet. */
    public function setThemeContext(ThemeContext $themes): void
    {
        $this->themes = $themes;
    }

    /** The templates folder a page renders from (the site's, unless it lies in a theme area). */
    public function templatesDirFor(?string $pageKey, string $kind = 'page'): string
    {
        return $this->themes?->templatesDirFor($pageKey, $kind) ?? ($this->paths->editPath() . '/templates');
    }

    /**
     * Render-context entries for a page in a theme area: its theme's stylesheet and asset base. Site pages get
     * none, so they render exactly as before. A member area's themed page also gets `member_area` (where its theme
     * is served), which makes the renderer leave out what only public pages need.
     *
     * @return array<string, mixed>
     */
    private function themeRenderCtx(?string $pageKey, string $kind): array
    {
        $ctx = $this->themes?->forPage($pageKey, $kind);
        if ($ctx === null || $ctx['area'] === '') {
            return [];
        }
        $out = ['theme_css_href' => $ctx['css_href'], 'theme_asset_base' => $ctx['asset_base']];
        if ($ctx['member_area'] !== '' && ($where = $this->themes->memberThemeLocation($ctx['member_area'])) !== null) {
            $out['member_area'] = $where;
        }
        return $out;
    }

    /**
     * The published page template of a member area that has a theme.
     *
     * @return array{0: string, 1: string} area id, template file
     */
    private function memberAreaTemplate(string $pageKey): array
    {
        if ($this->areas === null || $this->themes === null) {
            throw new RuntimeException('Member areas are not set up.');
        }
        [$area] = $this->areas->parseKey($pageKey);
        if ($this->themes->memberAreaTheme($area['id']) === null) {
            throw new RuntimeException('"' . $area['label'] . '" keeps its own look. Choose a theme for it under Themes → Member-area themes first.');
        }
        $file = $this->themes->templatesDirForMemberArea($area['id']) . '/page.html';
        if (!is_file($file)) {
            throw new RuntimeException('The theme of "' . $area['label'] . '" hasn\'t been published. Save it again under Themes → Member-area themes.');
        }
        return [$area['id'], $file];
    }

    /**
     * Adopt a member-area page into its area's theme. Its content blocks are kept; everything else (header, menu,
     * shared blocks, stylesheet) comes from the area's templates from now on, so later theme changes reach it.
     *
     * @return array<string, mixed> the page
     */
    public function adoptAreaPage(string $pageKey): array
    {
        $this->memberAreaTemplate($pageKey);
        $page = $this->readPage($pageKey);
        $this->fs->assertPagePermits((string) $page['abs_path'], 'adopt-theme');
        if (($page['mode'] ?? '') === 'adopted') {
            return $page;
        }
        $content = array_filter((array) $page['blocks'], static fn(array $b): bool => $b['type'] !== 'menu' && $b['name'] !== 'main-menu' && !SharedBlocks::isShared($b));
        if ($content === []) {
            throw new RuntimeException('This page has no content blocks (WYSITE:BEGIN … END) to keep, so adopting it would leave it empty.');
        }
        $meta = $page['meta'];
        $meta['area_theme'] = '1';
        unset($meta['exclude_template']);
        $rendered = $this->renderExistingPageFromTemplate($page, $meta, 'page', []);
        $this->fs->writeSitePage((string) $page['abs_path'], $rendered);
        return $this->readPage($pageKey);
    }

    /** Take a member-area page out of its area's theme: it keeps its current HTML, and theme changes leave it alone. */
    public function detachAreaPage(string $pageKey): array
    {
        if (!MemberAreas::isAreaKey($pageKey)) {
            throw new InvalidArgumentException('Not a member-area page.');
        }
        $page = $this->readPage($pageKey);
        $this->fs->assertPagePermits((string) $page['abs_path'], 'edit');
        $meta = $page['meta'];
        unset($meta['area_theme']);
        $this->fs->writeSitePage((string) $page['abs_path'], MarkerCodec::writeMeta($page['html'], $meta));
        return $this->readPage($pageKey);
    }

    /**
     * Re-render a member area's adopted pages from its templates (after its theme was published). Each page keeps
     * a revision, as an edit does. Locked pages, and pages the membership provider doesn't let the acting user
     * edit, are left as they were and counted.
     *
     * @return array{rebuilt: int, skipped: int}
     */
    public function rebuildAreaPages(string $areaId): array
    {
        $rebuilt = 0;
        $skipped = 0;
        foreach ($this->index->areaPages($areaId) as $summary) {
            if (($summary['mode'] ?? '') !== 'adopted') {
                continue;
            }
            if (!$this->fs->permitsPage((string) $summary['abs_path'], 'rebuild')) {
                $skipped++;
                continue;
            }
            try {
                $page = $this->readPage((string) $summary['key']);
                $this->fs->writeSitePage((string) $page['abs_path'], $this->renderExistingPageFromTemplate($page, $page['meta'], 'page', []));
                $rebuilt++;
            } catch (RuntimeException) {
                $skipped++;
            }
        }
        return ['rebuilt' => $rebuilt, 'skipped' => $skipped];
    }

    public function setMemberAreas(MemberAreas $areas): void
    {
        $this->areas = $areas;
    }

    /** Operations that only make sense on site pages (themes, menus, URLs, drafts) refuse member-area pages. */
    private static function assertSitePage(string $pageKey, string $what): void
    {
        if (MemberAreas::isAreaKey($pageKey)) {
            throw new InvalidArgumentException($what . " isn't available for member-area pages: they keep their own look and live in the area's folder.");
        }
    }

    /**
     * A new page in a member area (PA-4): a copy of the area's _template.html with its title set ({{TITLE}}
     * placeholders, else the <title> element). The path is relative to the area; folders are created as needed.
     *
     * @return array<string, mixed> the new page
     */
    public function createAreaPage(string $areaId, string $path, string $title): array
    {
        if ($this->areas === null || ($area = $this->areas->get($areaId)) === null) {
            throw new InvalidArgumentException('Unknown member area: ' . $areaId);
        }
        $title = trim(preg_replace('/\s+/u', ' ', $title) ?? $title);
        if ($title === '' || mb_strlen($title) > 300) {
            throw new InvalidArgumentException('Give the page a title (300 characters at most).');
        }
        $path = trim($path);
        if ($path === '') {
            $path = SitePath::slugifySegment($title);
        }
        if (!preg_match('/\.html?$/i', $path)) {
            $path = implode('/', array_map(static fn(string $s): string => SitePath::slugifySegment($s), explode('/', trim($path, '/')))) . '.html';
        }
        $rel = MemberAreas::normalizeRelative($path);
        $themed = $this->themes?->memberAreaTheme($areaId) !== null
            && is_file($this->themes->templatesDirForMemberArea($areaId) . '/page.html');
        $template = $this->areas->templatePath($areaId);
        if ($template === null && !$themed) {
            throw new RuntimeException('New pages in "' . $area['label'] . '" are copied from ' . $area['dir'] . '/' . MemberAreas::TEMPLATE . ', which does not exist. Ask whoever runs the area to add one.');
        }
        if (!is_writable($area['dir'])) {
            throw new RuntimeException('WYSite cannot write to ' . $area['dir'] . '. Ask whoever runs the server to let the web server\'s user write to that folder.');
        }
        $key = MemberAreas::KEY_PREFIX . $areaId . '/' . $rel;
        $abs = $this->areas->resolveInArea($area, $rel, false);
        if (file_exists($abs)) {
            throw new InvalidArgumentException('A page already exists at ' . $rel . '.');
        }
        if ($themed) {
            // An area with its own theme: the new page is adopted into it from the start.
            $html = $this->renderer->render($this->loadActiveTemplate('page', $key), [
                'relative_path' => $rel,
                'kind' => 'page',
                'title' => $title,
                'content_blocks' => [['name' => 'page-content', 'type' => 'page', 'label' => 'Page Content', 'content' => '<p></p>']],
                'meta' => ['area_theme' => '1'],
            ] + $this->themeRenderCtx($key, 'page'));
        } else {
            $html = (string) file_get_contents((string) $template);
            $safe = h($title);
            if (str_contains($html, '{{TITLE}}')) {
                $html = str_replace('{{TITLE}}', $safe, $html);
            } elseif (preg_match('/<title\b[^>]*>.*?<\/title>/si', $html)) {
                $html = preg_replace('/<title\b[^>]*>.*?<\/title>/si', '<title>' . $safe . '</title>', $html, 1) ?? $html;
            }
        }
        $dir = dirname($abs);
        if (!is_dir($dir) && !@mkdir($dir, 0777, true) && !is_dir($dir)) {
            throw new RuntimeException('WYSite cannot create the folder ' . $dir . '.');
        }
        $this->fs->writeSitePage($abs, $html, false);
        return $this->readPage($key);
    }

    /** @return array<string, mixed> */
    public function readPage(string $pageKey): array
    {
        $norm = $this->paths->normalizePageKey($pageKey);
        $abs = $this->paths->resolvePage($norm, true);
        $html = @file_get_contents($abs);
        if (!is_string($html)) {
            throw new RuntimeException('Unable to read page file.');
        }
        $isDraft = $this->paths->isDraftPath($norm);
        $rel = $this->paths->stripDraftPrefix($norm);
        $summary = $this->index->inspectFile($abs, $rel, $isDraft);
        $summary['html'] = $html;
        $summary['hash'] = sha1($html);
        $summary['blocks'] = MarkerCodec::parseBlocks($html);
        return $summary;
    }

    /** @var (\Closure(string): void)|null throws unless the acting user may open this member-area page */
    private ?\Closure $areaOpenGuard = null;

    public function setAreaOpenGuard(\Closure $guard): void
    {
        $this->areaOpenGuard = $guard;
    }

    /** Member areas have their own provider check, made before the file is read. Public editors work on adopted content only. */
    public function readForEditing(string $pageKey, bool $isAdmin): array
    {
        if (MemberAreas::isAreaKey($pageKey) && $this->areaOpenGuard !== null) {
            ($this->areaOpenGuard)($this->paths->normalizePageKey($pageKey));
        }
        $page = $this->readPage($pageKey);
        if (!$isAdmin && empty($page['area']) && !$this->isEditorPage($page)) {
            throw new RuntimeException('This page requires an administrator. Editors work on pages in the site theme.');
        }
        return $page;
    }

    public function isEditorPage(array $page): bool
    {
        return ($page['mode'] ?? '') === 'adopted' && empty($page['is_generated']) && empty($page['is_redirect'])
            && !$this->index->isExcludedPage((string) $page['path']);
    }

    /**
     * Create a new theme-adopted page or blog post.
     *
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function createPage(array $input, bool $isAdmin = true): array
    {
        $title = trim((string) ($input['title'] ?? ''));
        if ($title === '') {
            throw new InvalidArgumentException('Page title is required.');
        }
        $kind = (string) ($input['kind'] ?? 'page');
        if (!in_array($kind, ['home', 'page', 'blog-post'], true)) {
            $kind = 'page';
        }
        $isDraft = !empty($input['is_draft']);
        $visibility = strtolower(trim((string) ($input['visibility'] ?? ''))) === PageVisibility::UNLISTED
            ? PageVisibility::UNLISTED
            : PageVisibility::PUBLIC;
        $date = trim((string) ($input['date'] ?? ''));
        if ($kind === 'blog-post' && $date === '') {
            $date = gmdate('Y-m-d');
        }
        $publishAt = trim((string) ($input['publish_at'] ?? ''));
        $author = trim((string) ($input['author'] ?? ''));
        $image = trim((string) ($input['image'] ?? ''));
        $tags = MarkerCodec::parseHashtags((string) ($input['hashtags'] ?? ''));
        $excerpt = trim((string) ($input['excerpt'] ?? ''));
        $bodyHtml = trim((string) ($input['body'] ?? ''));
        if ($bodyHtml === '') {
            $bodyHtml = '<p>Start writing your ' . ($kind === 'blog-post' ? 'post' : 'page') . ' here.</p>';
        }
        $bodyHtml = Sanitizer::html($bodyHtml, ['embed_hosts' => (array) $this->settings->get('embed_hosts', [])]);

        $urlStyle = (string) $this->settings->get('url_style', 'folder');
        $rawSlug = trim((string) ($input['slug'] ?? ''));
        if ($kind === 'home') {
            $relPath = 'index.html';
        } else {
            $slugBase = $rawSlug !== '' ? $rawSlug : SitePath::slugifySegment($title);
            if ($kind === 'blog-post' && $rawSlug === '') {
                $slugBase = $this->applyPermalinkPattern($slugBase, $date);
            }
            $relPath = $this->paths->relativeForSlug($slugBase, $urlStyle);
        }

        $targetKey = $isDraft ? $this->paths->toDraftPath($relPath) : $relPath;
        $targetAbs = $this->paths->resolvePage($targetKey, false);
        if (!$isAdmin) {
            if ($kind === 'home' || in_array(strtolower($relPath), ['index.html', 'index.htm'], true) || $this->index->isExcludedPage($relPath) || is_file($targetAbs)) {
                throw new RuntimeException('Choose a new page address outside reserved folders and the homepage.');
            }
            $input['add_to_menu'] = false;
        }
        // A redirect stub is a moved page's old address, not a page: a new page may take it over. So may a new
        // Home page take over a generated latest-posts home page (that also turns the setting off, below).
        $replacesPostList = !$isDraft && $relPath === 'index.html' && $this->blog->isGeneratedListing('index.html');
        if (is_file($targetAbs) && empty($input['overwrite']) && !self::isRedirectStub($targetAbs) && !$replacesPostList) {
            throw new RuntimeException('A page already exists at "' . $relPath . '".');
        }
        $this->fs->assertPagePermits($targetAbs, 'edit');
        if (is_file($targetAbs) && !empty($input['overwrite'])) {
            $this->fs->assertPagePermits($targetAbs, 'import-overwrite');
        }
        if (!$isDraft && $tags !== []) {
            $this->blog->assertTagsDoNotCollide($tags, $relPath);
        }

        $templateHtml = $this->loadActiveTemplate($kind, $relPath);
        $menuHtml = $this->navigation->renderForPage($this->navigation->currentMenuHtml($this->templatesDirFor($relPath, $kind)), $relPath);
        $meta = [];
        if ($isDraft) {
            $meta['status'] = 'draft';
            if ($publishAt !== '') {
                $meta['publish_at'] = $publishAt;
            }
        }
        if ($visibility === PageVisibility::UNLISTED) {
            $meta['visibility'] = PageVisibility::UNLISTED;
        }
        if (!empty($input['demo'])) {
            $meta['demo'] = '1';
        }

        $html = $this->renderer->render($templateHtml, [
            'relative_path' => $relPath,
            'kind' => $kind,
            'title' => $title,
            'excerpt' => $excerpt !== '' ? $excerpt : ContentCleaner::excerptFromHtml($bodyHtml),
            'date' => $date,
            'author' => $author,
            'image' => $image,
            'tags' => $tags,
            'menu_html' => $menuHtml,
            'content_blocks' => [
                ['name' => 'page-content', 'type' => 'page', 'label' => 'Page Content', 'content' => $bodyHtml],
            ],
            'blog_post_content' => $bodyHtml,
            'meta' => $meta,
        ] + $this->themeRenderCtx($relPath, $kind));

        $this->fs->writeSitePage($targetAbs, $html);
        if ($replacesPostList && $this->settings->get('home_shows_posts', false)) {
            $this->settings->save(['home_shows_posts' => false], false);
        }

        // Only add to public shared menu when published AND not unlisted (never add drafts!)
        if (!empty($input['add_to_menu']) && !$isDraft && $visibility !== PageVisibility::UNLISTED) {
            $this->navigation->addLink($title, $this->paths->publicUrlForRelative($relPath, $urlStyle));
        }

        if (!$isDraft) {
            $this->blog->rebuildAll();
        }

        return $this->readPage($targetKey);
    }

    /**
     * Save edits to a named WYSITE:BEGIN/END block.
     * Enforces optimistic concurrency (baseHash), admin-only raw blocks, sanitization,
     * CSP refresh, and automatic shared navigation propagation when editing a menu block!
     *
     * @return array{ok: bool, hash: string, menu_propagated: int}
     */
    public function saveBlock(
        string $pageKey,
        string $blockName,
        string $newHtml,
        ?string $baseHash,
        bool $isAdmin
    ): array {
        $page = $this->readForEditing($pageKey, $isAdmin);
        $this->fs->assertPagePermits((string) $page['abs_path'], 'edit');
        if ($baseHash !== null && $baseHash !== '' && !hash_equals($page['hash'], $baseHash)) {
            throw new RuntimeException('CONFLICT: This page was modified by someone else since you opened it. Reload to see the latest version.');
        }

        $targetBlock = null;
        foreach ($page['blocks'] as $b) {
            if ($b['name'] === $blockName) {
                $targetBlock = $b;
                break;
            }
        }
        if ($targetBlock === null) {
            throw new InvalidArgumentException('Editable block "' . $blockName . '" was not found on this page.');
        }

        $adminBlocks = MarkerCodec::parseAdminBlocks($page['meta']);
        $isRawAdminBlock = in_array($blockName, $adminBlocks, true);
        if ($isRawAdminBlock && !$isAdmin) {
            throw new RuntimeException('Only administrators may edit raw HTML block "' . $blockName . '".');
        }

        if (!$isAdmin && ($targetBlock['type'] === 'menu' || $blockName === 'main-menu')) {
            throw new RuntimeException('Only administrators may change shared navigation.');
        }

        // Strip preview-only template IDs and sanitize
        $cleanHtml = preg_replace('/\s+data-wysite-(?:tid|field)="[^"]*"/i', '', $newHtml) ?? $newHtml;
        $cleanHtml = $isRawAdminBlock
            ? Sanitizer::rawAdminBlock($cleanHtml)
            : Sanitizer::html($cleanHtml, ['embed_hosts' => (array) $this->settings->get('embed_hosts', [])]);

        $menuPropagated = 0;
        $areaShared = false;

        // Shared blocks (FTR-1): admins only; on an adopted page the edit goes to every page in the theme, on a
        // member-area page to every page in the area (after this page is saved and so checked like any edit).
        $isMenu = $targetBlock['type'] === 'menu' || $blockName === 'main-menu';
        $inAreaTheme = !empty($page['area']) && ($page['mode'] ?? '') === 'adopted';
        if (SharedBlocks::isShared($targetBlock) || ($isMenu && $inAreaTheme)) {
            // A member area's themed pages share their menu through the area's templates, like a shared block.
            $areaShared = !empty($page['area']) && $this->areas !== null && $this->shared !== null;
            if (!$isAdmin) {
                throw new RuntimeException('Only administrators may edit the shared "' . $targetBlock['label'] . '" block: it appears on every page.');
            }
            if (($page['mode'] ?? '') === 'adopted' && empty($page['area']) && $this->shared !== null) {
                $sync = $this->shared->sync($blockName, $cleanHtml, true, true, $this->templatesDirFor($pageKey, (string) $page['kind']));
                $reloaded = $this->readPage($pageKey);
                return [
                    'ok' => true,
                    'hash' => $reloaded['hash'],
                    'menu_propagated' => 0,
                    'shared_propagated' => $sync['updated_pages'],
                    'shared_templates' => $sync['updated_templates'],
                    'locked_pages' => $sync['locked_pages'],
                ];
            }
        }

        // Shared Navigation Propagation on theme-adopted pages!
        if ($isMenu && ($page['mode'] ?? '') === 'adopted' && empty($page['area'])) {
            $sync = $this->navigation->syncMenu($cleanHtml, $this->templatesDirFor($pageKey, (string) $page['kind']));
            $menuPropagated = $sync['updated_pages'];
            $reloaded = $this->readPage($pageKey);
            return [
                'ok' => true,
                'hash' => $reloaded['hash'],
                'menu_propagated' => $menuPropagated,
            ];
        }

        $updated = MarkerCodec::replaceBlock($page['html'], $blockName, $cleanHtml);
        if ($updated === null) {
            throw new RuntimeException('Failed to splice updated block content.');
        }

        $updated = HtmlSplicer::applyOptionalSlots($updated);

        // Link wysite-components.css if section styles were pasted (site pages: the file is in the site's assets)
        if (empty($page['area']) && str_contains($updated, 'wy-c-')
            && !str_contains($updated, 'wysite-components.css')
            && is_file($this->paths->rootPath() . '/assets/wysite-components.css')
            && stripos($updated, '</head>') !== false
        ) {
            $prefix = UrlLocalizer::relativePrefix($page['path'], (string) $this->settings->get('url_style', 'folder'));
            $href = ($prefix === './' ? '' : $prefix) . 'assets/wysite-components.css';
            $updated = preg_replace('/<\/head>/i', '  <link rel="stylesheet" href="' . h($href) . "\">\n</head>", $updated, 1) ?? $updated;
        }

        // Refresh public CSP hash (crucial for admin raw-HTML blocks containing inline <script>!)
        if ($this->settings->get('public_csp', true) && !$page['is_draft']) {
            $updated = CspBuilder::applyPublicMetaCsp($updated);
        }

        $written = $this->fs->writeSitePage((string) $page['abs_path'], $updated);

        if ($areaShared) {
            $areaId = (string) $page['area'];
            $self = (string) $page['abs_path'];
            $files = [];
            foreach ($this->areas->pages($areaId) as $rel) {
                $abs = $this->areas->resolve('@' . $areaId . '/' . $rel);
                if ($abs !== $self) {
                    $files[] = $abs;
                }
            }
            $template = $this->areas->templatePath($areaId);
            if ($template !== null) {
                $files[] = $template;
            }
            // An area with its own theme keeps the block in its templates too, so rebuilt and new pages carry it.
            $themeTemplates = $this->themes !== null ? (glob($this->themes->templatesDirForMemberArea($areaId) . '/*.html') ?: []) : [];
            $sync = $this->shared->syncFiles($blockName, $cleanHtml, $files, $themeTemplates);
            return [
                'ok' => true,
                'hash' => sha1($written),
                'menu_propagated' => 0,
                'shared_propagated' => $sync['updated_pages'] + 1,
                'shared_templates' => $sync['updated_templates'],
                'locked_pages' => $sync['locked_pages'],
            ];
        }

        // Refresh blog/RSS excerpts if a published post body changed
        if (empty($page['area']) && !$page['is_draft'] && ($page['kind'] === 'blog-post' || ($page['tags'] ?? []) !== [])) {
            $this->blog->rebuildAll();
        }

        return [
            'ok' => true,
            'hash' => sha1($written),
            'menu_propagated' => 0,
        ];
    }

    /** @return list<string> sorted names of the WYSITE:BEGIN/END blocks in a document */
    private static function blockNames(string $html): array
    {
        $names = array_map(static fn(array $b): string => (string) $b['name'], MarkerCodec::parseBlocks($html));
        sort($names);
        return $names;
    }

    private static function assertBlocksPreserved(string $before, string $after): void
    {
        if (self::blockNames($before) !== self::blockNames($after)) {
            throw new RuntimeException('This section contains editable blocks (page content or the shared menu), which a section edit would delete. Select a smaller element inside it, or edit those blocks directly.');
        }
    }

    /** The document with every WYSITE block's content blanked: what an adopted page takes from its template. */
    private static function chromeOf(string $html): string
    {
        $blocks = MarkerCodec::parseBlocks($html);
        usort($blocks, static fn(array $a, array $b): int => $b['content_start'] <=> $a['content_start']);
        foreach ($blocks as $b) {
            $html = substr_replace($html, '', (int) $b['content_start'], (int) $b['content_end'] - (int) $b['content_start']);
        }
        return $html;
    }

    /**
     * Inline title edit from the visual editor: changes only the page title (the rest of the page details are
     * kept) and, on adopted pages, re-renders the page so <title>, <h1> and meta tags follow.
     *
     * @return array{ok: bool, hash: string, title: string}
     */
    public function saveTitle(string $pageKey, string $title, ?string $baseHash, bool $isAdmin = true): array
    {
        $page = $this->readForEditing($pageKey, $isAdmin);
        $this->fs->assertPagePermits((string) $page['abs_path'], 'edit');
        if ($baseHash !== null && $baseHash !== '' && !hash_equals($page['hash'], $baseHash)) {
            throw new RuntimeException('CONFLICT: This page changed since you opened it. Reload first.');
        }
        $title = trim(preg_replace('/\s+/u', ' ', $title) ?? $title);
        if ($title === '') {
            throw new InvalidArgumentException('Title cannot be empty.');
        }
        if (mb_strlen($title) > 300) {
            throw new InvalidArgumentException('Title is too long (300 characters at most).');
        }
        $this->saveMetadata($pageKey, ['title' => $title], $isAdmin);
        $reloaded = $this->readPage($pageKey);
        return ['ok' => true, 'hash' => (string) $reloaded['hash'], 'title' => (string) $reloaded['title']];
    }

    /** @return array<string, int> {{TOKEN}} placeholder counts in a theme template */
    private static function templateTokens(string $html): array
    {
        preg_match_all('/\{\{\s*([A-Za-z0-9_]+)\s*\}\}/', $html, $m);
        $counts = array_count_values($m[1]);
        ksort($counts);
        return $counts;
    }

    /**
     * A shared-template edit must keep every content block and {{TOKEN}}: the editor submits the
     * *rendered* element, so replacing e.g. <h1>{{TITLE}}</h1> would stamp this page's title onto every
     * adopted page, and replacing <main> would drop {{PAGE_CONTENT_BLOCK}} and wipe their content.
     */
    private static function assertTemplateIntact(string $before, string $after): void
    {
        self::assertBlocksPreserved($before, $after);
        if (self::templateTokens($before) !== self::templateTokens($after)) {
            throw new RuntimeException('This part of the theme shows per-page or site-wide values (page title, page content, logo…), so editing it here would copy this page\'s values onto every adopted page. Edit the title in Page details, content in its blocks, the footer in its own block, and the site name in Settings — or select a smaller element that holds only fixed theme text.');
        }
    }

    /**
     * Save an edit made via the Visual Section Selector!
     * - On standalone pages (or page-scoped selections): splices ONLY the target element's bytes into that page.
     * - On theme-adopted pages:
     *   - If the selection alters navigation (`main-menu` / `<nav>`): propagates across ALL theme-adopted pages!
     *   - If the selection alters shared template chrome (`scope === 'template'` + `tid`): requires admin,
     *     creates a backup, splices the template, and propagates across ALL adopted pages of that template
     *     (and optionally across all 4 active templates when editing shared nav/header/footer chrome!).
     *
     * @param array<string, mixed> $payload
     * @return array{ok: bool, hash: string, propagated_pages: int, propagated_templates: int}
     */
    public function saveSelection(array $payload, bool $isAdmin): array
    {
        if (!$isAdmin) {
            throw new RuntimeException('Only administrators may edit arbitrary sections. Edit a content block instead.');
        }
        $pageKey = (string) ($payload['path'] ?? '');
        $scope = (string) ($payload['scope'] ?? 'page'); // 'page' | 'nav' | 'template'
        $newHtml = (string) ($payload['html'] ?? '');
        $baseHash = isset($payload['baseHash']) ? (string) $payload['baseHash'] : null;
        $domPath = (string) ($payload['domPath'] ?? '');
        $outer = !empty($payload['outer']);

        $page = $this->readPage($pageKey);
        $this->fs->assertPagePermits((string) $page['abs_path'], 'edit');
        if ($baseHash !== null && $baseHash !== '' && !hash_equals($page['hash'], $baseHash)) {
            throw new RuntimeException('CONFLICT: This page changed since you opened it. Reload first.');
        }

        $cleanHtml = preg_replace('/\s+data-wysite-(?:tid|field)="[^"]*"/i', '', $newHtml) ?? $newHtml;
        $cleanHtml = Sanitizer::html($cleanHtml, ['embed_hosts' => (array) $this->settings->get('embed_hosts', [])]);

        if (!empty($page['area']) && in_array($scope, ['nav', 'template'], true)) {
            throw new RuntimeException('Member-area pages are edited in place: edit a content block, or a shared block (menu, header, footer) to change every page of the area.');
        }

        // Case 1: Editing shared nav on an adopted page -> propagates to ALL adopted pages!
        if ($scope === 'nav' && ($page['mode'] ?? '') === 'adopted') {
            $sync = $this->navigation->syncMenu($cleanHtml, $this->templatesDirFor($pageKey, (string) $page['kind']));
            $reloaded = $this->readPage($pageKey);
            return [
                'ok' => true,
                'hash' => $reloaded['hash'],
                'propagated_pages' => $sync['updated_pages'],
                'propagated_templates' => $sync['updated_templates'],
            ];
        }

        // Case 2: Editing shared template chrome on an adopted page (admin-only!)
        if ($scope === 'template' && ($page['mode'] ?? '') === 'adopted') {
            $tid = isset($payload['tid']) ? (int) $payload['tid'] : -1;
            $templateHash = (string) ($payload['templateHash'] ?? '');
            $propagateAll = !empty($payload['propagateAllTemplates']);
            $targetTag = strtolower(trim((string) ($payload['tag'] ?? '')));

            $kind = (string) $page['kind'];
            $tplFile = $this->activeTemplatePath($kind, $pageKey);
            if (!is_file($tplFile)) {
                throw new RuntimeException('Active template file not found for kind "' . $kind . '".');
            }
            $tplRaw = @file_get_contents($tplFile);
            if (!is_string($tplRaw)) {
                throw new RuntimeException('Unable to read active template.');
            }
            if ($templateHash !== '' && !hash_equals(sha1($tplRaw), $templateHash)) {
                throw new RuntimeException('CONFLICT: The active template changed since you opened this page.');
            }

            $spliced = $tid >= 0 ? HtmlSplicer::spliceByStartTagOrdinal($tplRaw, $tid, $cleanHtml) : null;
            if ($spliced === null && $domPath !== '') {
                $spliced = HtmlSplicer::spliceByDomPath($tplRaw, $domPath, $cleanHtml, $outer);
            }
            if ($spliced === null) {
                throw new RuntimeException('Unable to locate the selected section in the active template.');
            }
            self::assertTemplateIntact($tplRaw, $spliced);

            // Take a backup before propagating template changes
            $this->backups->create('template-edit');

            $this->fs->atomicWrite($tplFile, $spliced);
            $updatedTemplates = 1;
            $affectedKinds = [$kind];

            // When editing a shared header / nav / footer across all adopted pages,
            // also splice matching semantic landmark in sibling active templates!
            if ($propagateAll && in_array($targetTag, ['header', 'nav', 'footer'], true)) {
                $templatesDir = dirname($tplFile);
                foreach (['home' => 'home.html', 'page' => 'page.html', 'blog-post' => 'blog-post.html', 'blog' => 'blog-index.html'] as $sibKind => $fname) {
                    $sibFile = $templatesDir . '/' . $fname;
                    if ($sibFile === $tplFile || !is_file($sibFile)) {
                        continue;
                    }
                    $sibRaw = @file_get_contents($sibFile);
                    if (!is_string($sibRaw)) {
                        continue;
                    }
                    $sibDom = HtmlParser::parseDocument($sibRaw);
                    $matches = $sibDom->getElementsByTagName($targetTag);
                    if ($matches->length === 1 && $matches->item(0) instanceof DOMElement) {
                        $sibPath = HtmlParser::domPath($matches->item(0));
                        $sibSpliced = HtmlSplicer::spliceByDomPath($sibRaw, $sibPath, $cleanHtml, false);
                        if ($sibSpliced !== null && $sibSpliced !== $sibRaw
                            && self::blockNames($sibSpliced) === self::blockNames($sibRaw)
                            && self::templateTokens($sibSpliced) === self::templateTokens($sibRaw)
                        ) {
                            $this->fs->atomicWrite($sibFile, $sibSpliced);
                            $updatedTemplates++;
                            $affectedKinds[] = $sibKind;
                        }
                    }
                }
            }

            $rebuilt = $this->rebuildAdoptedPages(array_values(array_unique($affectedKinds)), dirname($tplFile));
            $reloaded = $this->readPage($pageKey);

            return [
                'ok' => true,
                'hash' => $reloaded['hash'],
                'propagated_pages' => $rebuilt,
                'propagated_templates' => $updatedTemplates,
            ];
        }

        // Case 3: Direct byte-splice on a standalone page (or page-scoped element) — ZERO template rewriting!
        if ($domPath === '') {
            throw new InvalidArgumentException('DOM path is required for section editing.');
        }

        $spliced = HtmlSplicer::spliceByDomPath($page['html'], $domPath, $cleanHtml, $outer);
        if ($spliced === null) {
            // Safe DOM fallback preserving doctype if raw HTML had omitted closing tags
            $dom = HtmlParser::parseDocument($page['html']);
            $el = HtmlParser::elementAt($dom, $domPath);
            if (!$el instanceof DOMElement) {
                throw new RuntimeException('Selected element could not be located in the page.');
            }
            $fragDom = HtmlParser::parseFragment($cleanHtml);
            $fragContainer = HtmlParser::fragmentContainer($fragDom);
            if ($outer && $el->parentNode !== null) {
                if ($fragContainer instanceof DOMElement) {
                    foreach ($fragContainer->childNodes as $child) {
                        $el->parentNode->insertBefore($dom->importNode($child, true), $el);
                    }
                }
                $el->parentNode->removeChild($el);
            } else {
                while ($el->firstChild !== null) {
                    $el->removeChild($el->firstChild);
                }
                if ($fragContainer instanceof DOMElement) {
                    foreach ($fragContainer->childNodes as $child) {
                        $el->appendChild($dom->importNode($child, true));
                    }
                }
            }
            $spliced = HtmlParser::saveDocument($dom);
        }
        self::assertBlocksPreserved($page['html'], $spliced);
        // On an adopted page everything outside the WYSITE blocks is re-rendered from the theme template, so a
        // change there would silently vanish at the next rebuild (and the preview's DOM is the template's).
        if (($page['mode'] ?? '') === 'adopted' && self::chromeOf($page['html']) !== self::chromeOf($spliced)) {
            throw new RuntimeException('This part of the page comes from the theme template, so a change here would be lost the next time pages are rebuilt. Edit the content blocks instead, or (as an administrator) edit it as a shared theme section.');
        }

        if (str_contains($spliced, 'wy-c-')
            && !str_contains($spliced, 'wysite-components.css')
            && is_file($this->paths->rootPath() . '/assets/wysite-components.css')
            && stripos($spliced, '</head>') !== false
        ) {
            $prefix = UrlLocalizer::relativePrefix($page['path'], (string) $this->settings->get('url_style', 'folder'));
            $href = ($prefix === './' ? '' : $prefix) . 'assets/wysite-components.css';
            $spliced = preg_replace('/<\/head>/i', '  <link rel="stylesheet" href="' . h($href) . "\">\n</head>", $spliced, 1) ?? $spliced;
        }

        $written = $this->fs->writeSitePage((string) $page['abs_path'], $spliced);
        return [
            'ok' => true,
            'hash' => sha1($written),
            'propagated_pages' => 0,
            'propagated_templates' => 0,
        ];
    }

    /**
     * Update page metadata (title, kind, excerpt, date, author, image, hashtags, visibility, publish_at, exclude_template, admin_blocks).
     * Validates tags FIRST, preserves explicit kind, AND immediately re-renders adopted pages so HTML never goes stale!
     *
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function saveMetadata(string $pageKey, array $input, bool $isAdmin): array
    {
        $page = $this->readForEditing($pageKey, $isAdmin);
        $this->fs->assertPagePermits((string) $page['abs_path'], 'edit');
        if (!empty($page['area'])) {
            // Member-area pages: only the title (and the editor's own fields); no theme, menu, tags or blog.
            $input = array_intersect_key($input, array_flip(['title', 'excerpt', 'author', 'image', 'date']))
                + ['kind' => 'page', 'hashtags' => '', 'exclude_template' => true, 'visibility' => PageVisibility::UNLISTED];
        }
        if (!$isAdmin && empty($page['area'])) {
            // Layout and visibility changes can also rewrite the shared navigation.
            $input = array_intersect_key($input, array_flip(['title', 'excerpt', 'date', 'author', 'image', 'hashtags', 'publish_at']));
        }
        $oldMeta = $page['meta'];
        $wasUnlisted = PageVisibility::isUnlisted($page);

        $title = trim((string) ($input['title'] ?? $page['title']));
        if ($title === '') {
            throw new InvalidArgumentException('Title cannot be empty.');
        }

        // Explicit kind — NEVER demote home to page or silently turn a page into a post!
        $kind = (string) ($input['kind'] ?? $page['kind']);
        if (!in_array($kind, MarkerCodec::VALID_KINDS, true)) {
            $kind = $page['kind'];
        }
        if ($kind === 'home' && $page['path'] !== 'index.html' && ($oldMeta['kind'] ?? '') !== 'home') {
            $kind = 'page';
        }

        $tags = MarkerCodec::parseHashtags((string) ($input['hashtags'] ?? $page['hashtags']));
        if (!$page['is_draft'] && $tags !== []) {
            $this->blog->assertTagsDoNotCollide($tags, $page['path']);
        }

        $visibility = strtolower(trim((string) ($input['visibility'] ?? ($wasUnlisted ? 'unlisted' : '')))) === PageVisibility::UNLISTED
            ? PageVisibility::UNLISTED
            : PageVisibility::PUBLIC;

        $excludeTemplate = array_key_exists('exclude_template', $input)
            ? !empty($input['exclude_template'])
            : (bool) $page['exclude_template'];

        $newMeta = $oldMeta;
        $newMeta['title'] = $title;
        $newMeta['kind'] = $kind;
        $newMeta['excerpt'] = trim((string) ($input['excerpt'] ?? $page['excerpt']));
        $newMeta['date'] = trim((string) ($input['date'] ?? $page['date']));
        $newMeta['author'] = trim((string) ($input['author'] ?? $page['author']));
        $newMeta['image'] = trim((string) ($input['image'] ?? $page['image']));
        $newMeta['hashtags'] = MarkerCodec::formatHashtags($tags);
        $newMeta['visibility'] = $visibility;
        if ($page['is_draft']) {
            $newMeta['status'] = 'draft';
            $newMeta['publish_at'] = trim((string) ($input['publish_at'] ?? $page['publish_at']));
        }
        if ($excludeTemplate) {
            $newMeta['exclude_template'] = '1';
        } else {
            unset($newMeta['exclude_template']);
        }
        if ($isAdmin && array_key_exists('admin_blocks', $input)) {
            $rawAdmin = trim((string) $input['admin_blocks']);
            if ($rawAdmin !== '') {
                $newMeta['admin_blocks'] = $rawAdmin;
            } else {
                unset($newMeta['admin_blocks']);
            }
        }

        // If theme-adopted (and staying adopted), immediately re-render using the active template so
        // <title>, <h1>, <meta description>, og:*, <time>, and tag chips are 100% up to date!
        if (!$excludeTemplate && $page['blocks'] !== []) {
            $rendered = $this->renderExistingPageFromTemplate($page, $newMeta, $kind, $tags);
            $this->fs->writeSitePage((string) $page['abs_path'], $rendered);
        } else {
            // Standalone / exclude_template page: update META comment + <title> + robots meta without altering layout!
            $html = MarkerCodec::writeMeta($page['html'], $newMeta);
            if (preg_match('/<title\b[^>]*>.*?<\/title>/si', $html)) {
                $html = preg_replace('/<title\b[^>]*>.*?<\/title>/si', '<title>' . h($title) . '</title>', $html, 1) ?? $html;
            }
            $html = PageVisibility::applyRobotsMeta($html);
            $this->fs->writeSitePage((string) $page['abs_path'], $html);
        }

        if (!empty($page['area'])) {
            return $this->readPage($pageKey);
        }

        // Remove from menu once when transitioning Public -> Unlisted
        if (!$wasUnlisted && $visibility === PageVisibility::UNLISTED && !$page['is_draft']) {
            $this->navigation->removeLink($page['url']);
        }

        if (!$page['is_draft']) {
            $this->blog->rebuildAll();
        }

        return $this->readPage($pageKey);
    }

    /**
     * Publish a private draft into the public site root.
     */
    public function publishDraft(string $draftKey, bool $isAdmin = true): array
    {
        if (!$this->paths->isDraftPath($draftKey)) {
            throw new InvalidArgumentException('Page is not a draft.');
        }
        $page = $this->readForEditing($draftKey, $isAdmin);
        $publicRel = $page['path'];
        $publicAbs = $this->paths->resolvePage($publicRel, false);
        if (is_file($publicAbs)) {
            throw new RuntimeException('Cannot publish: "' . $publicRel . '" already exists publicly.');
        }
        $this->fs->assertPagePermits($publicAbs, 'edit');
        if ($page['tags'] !== []) {
            $this->blog->assertTagsDoNotCollide($page['tags'], $publicRel);
        }

        $meta = $page['meta'];
        unset($meta['status'], $meta['publish_at']);
        if ($page['kind'] === 'blog-post' && empty($meta['date'])) {
            $meta['date'] = gmdate('Y-m-d');
        }

        $html = (!$page['exclude_template'] && $page['blocks'] !== [])
            ? $this->renderExistingPageFromTemplate($page, $meta, $page['kind'], $page['tags'])
            : MarkerCodec::writeMeta($page['html'], $meta);

        $this->fs->writeSitePage($publicAbs, $html);
        $this->fs->deleteSitePage((string) $page['abs_path']);
        $this->blog->rebuildAll();

        return $this->readPage($publicRel);
    }

    /**
     * Unpublish a public page back into private drafts.
     */
    public function unpublishPage(string $publicKey): array
    {
        self::assertSitePage($publicKey, 'Unpublishing');
        if ($this->paths->isDraftPath($publicKey)) {
            throw new InvalidArgumentException('Page is already a draft.');
        }
        $page = $this->readPage($publicKey);
        $this->fs->assertPagePermits((string) $page['abs_path'], 'delete');
        $draftKey = $this->paths->toDraftPath($page['path']);
        $draftAbs = $this->paths->resolvePage($draftKey, false);

        $meta = $page['meta'];
        $meta['status'] = 'draft';
        $html = MarkerCodec::writeMeta($page['html'], $meta);

        $this->fs->writeSitePage($draftAbs, $html);
        $this->fs->deleteSitePage((string) $page['abs_path']);
        $this->navigation->removeLink($page['url']);
        $this->blog->rebuildAll();

        return $this->readPage($draftKey);
    }

    /**
     * Lazily publish all scheduled drafts whose publish_at <= today (UTC).
     *
     * @return list<string> Published relative paths
     */
    public function publishDueDrafts(): array
    {
        $today = gmdate('Y-m-d');
        $published = [];
        foreach ($this->index->allDrafts() as $draft) {
            $at = trim((string) ($draft['publish_at'] ?? ''));
            if ($at === '' || !preg_match('/^\d{4}-\d{2}-\d{2}/', $at)) {
                continue;
            }
            if (substr($at, 0, 10) <= $today) {
                if (!$this->fs->permitsPage($this->paths->resolvePage((string) $draft['path'], false), 'edit')) {
                    continue;
                }
                try {
                    $this->publishDraft((string) $draft['key']);
                    $published[] = (string) $draft['path'];
                } catch (\Throwable) {
                    continue;
                }
            }
        }
        return $published;
    }

    /** When the next scheduled draft falls due (UTC midnight of its date, as publishDueDrafts reads it), or null. */
    public function nextDraftDue(): ?int
    {
        $today = gmdate('Y-m-d');
        $next = null;
        foreach ($this->index->allDrafts() as $draft) {
            $at = trim((string) ($draft['publish_at'] ?? ''));
            if (!preg_match('/^\d{4}-\d{2}-\d{2}/', $at) || substr($at, 0, 10) <= $today) {
                continue;
            }
            $ts = strtotime(substr($at, 0, 10) . 'T00:00:00Z');
            if ($ts !== false) {
                $next = $next === null ? $ts : min($next, $ts);
            }
        }
        return $next;
    }

    /**
     * Move/rename a page to a new slug/path, leaving a WYSITE:REDIRECT stub at the old address
     * and updating shared navigation links automatically.
     *
     * Bulk callers pass $rebuild = false and do the menu update and blog rebuild once at the end
     * (each is a whole-site pass, so doing them per page is quadratic). $urlStyle overrides the saved
     * setting, so a conversion to folder URLs can run while the setting still says "flat".
     */
    public function movePage(string $pageKey, string $newSlug, bool $rebuild = true, ?string $urlStyle = null): array
    {
        self::assertSitePage($pageKey, 'Moving');
        $page = $this->readPage($pageKey);
        $urlStyle ??= (string) $this->settings->get('url_style', 'folder');
        $newRel = $this->paths->relativeForSlug($newSlug, $urlStyle);
        if ($newRel === $page['path']) {
            return $page;
        }

        $newKey = $page['is_draft'] ? $this->paths->toDraftPath($newRel) : $newRel;
        $newAbs = $this->paths->resolvePage($newKey, false);
        if (is_file($newAbs) && !self::isRedirectStub($newAbs)) {
            throw new RuntimeException('Destination "' . $newRel . '" already exists.');
        }
        $this->fs->assertPagePermits((string) $page['abs_path'], 'move');
        $this->fs->assertPagePermits($newAbs, 'edit');

        $oldUrl = $page['url'];
        $newUrl = $this->paths->publicUrlForRelative($newRel, $urlStyle);

        // Re-localize <base href> for the new folder depth!
        $html = $this->relocateHtml($page['html'], (string) $page['path'], $newRel, $urlStyle);
        $this->fs->writeSitePage($newAbs, $html);

        if ($page['is_draft']) {
            $this->fs->deleteSitePage((string) $page['abs_path']);
        } else {
            // Write redirect stub at the old path so old bookmarks/links keep working on every server!
            $stub = self::redirectStubHtml($page['path'], $newRel, $newUrl, $urlStyle);
            $this->fs->writeSitePage((string) $page['abs_path'], $stub, false);
            if ($rebuild) {
                $this->navigation->replaceLink($oldUrl, $newUrl);
                $this->blog->rebuildAll();
            }
        }

        return $this->readPage($newKey);
    }

    /**
     * Re-point a moved/copied page's relative URLs at its new location. Pages carrying a <base> follow
     * WYSite's site-root convention and are re-localized. Hand-made pages without one resolve relative
     * URLs against their own folder (docs/guide.html -> img/pic.png is docs/img/pic.png), so they get a
     * <base> pointing back at that original folder and nothing else is rewritten.
     */
    private function relocateHtml(string $html, string $oldRel, string $newRel, string $urlStyle): string
    {
        $head = preg_split('/<\/head\s*>/i', $html, 2)[0] ?? $html;
        if (preg_match('/<base\b[^>]*\bhref\s*=/i', $head) === 1) {
            return UrlLocalizer::localizeDocument($html, $newRel, $this->siteBaseUrl, $urlStyle);
        }
        $dirParts = static function (string $rel): array {
            $dir = dirname(str_replace('\\', '/', $rel));
            return ($dir === '.' || $dir === '' || $dir === '/') ? [] : array_values(array_filter(explode('/', $dir), 'strlen'));
        };
        $from = $dirParts($newRel);
        $to = $dirParts($oldRel);
        if ($from === $to) {
            return $html;
        }
        $common = 0;
        while ($common < count($from) && $common < count($to) && $from[$common] === $to[$common]) {
            $common++;
        }
        $rest = array_slice($to, $common);
        $href = str_repeat('../', count($from) - $common) . ($rest !== [] ? implode('/', $rest) . '/' : '');
        $tag = '<base href="' . h($href === '' ? './' : $href) . '">';
        if (preg_match('/<head\b[^>]*>/i', $html, $m, PREG_OFFSET_CAPTURE)) {
            $pos = $m[0][1] + strlen($m[0][0]);
            if (preg_match('/^\s*<meta\s+charset=[^>]*>/i', substr($html, $pos, 300), $cs)) {
                $pos += strlen($cs[0]);
            }
            return substr($html, 0, $pos) . "\n  " . $tag . substr($html, $pos);
        }
        return $tag . "\n" . $html;
    }

    public function duplicatePage(string $pageKey, string $newSlug): array
    {
        self::assertSitePage($pageKey, 'Duplicating');
        $page = $this->readPage($pageKey);
        $urlStyle = (string) $this->settings->get('url_style', 'folder');
        $newRel = $this->paths->relativeForSlug($newSlug, $urlStyle);
        $newKey = $page['is_draft'] ? $this->paths->toDraftPath($newRel) : $newRel;
        $newAbs = $this->paths->resolvePage($newKey, false);
        if (is_file($newAbs)) {
            throw new RuntimeException('Destination "' . $newRel . '" already exists.');
        }
        $this->fs->assertPagePermits($newAbs, 'edit');

        $meta = $page['meta'];
        $meta['title'] = $page['title'] . ' (Copy)';
        if (($meta['kind'] ?? '') === 'home') {
            $meta['kind'] = 'page';
        }
        unset($meta['demo']);
        $html = MarkerCodec::writeMeta($page['html'], $meta);
        $html = $this->relocateHtml($html, (string) $page['path'], $newRel, $urlStyle);
        $this->fs->writeSitePage($newAbs, $html);

        if (!$page['is_draft']) {
            $this->blog->rebuildAll();
        }
        return $this->readPage($newKey);
    }

    public function deletePage(string $pageKey): void
    {
        $page = $this->readPage($pageKey);
        $this->fs->assertPagePermits((string) $page['abs_path'], 'delete');
        $this->fs->deleteSitePage((string) $page['abs_path']);
        if (!$page['is_draft'] && empty($page['area'])) {
            $this->navigation->removeLink($page['url']);
            $this->blog->rebuildAll();
        }
    }

    /**
     * OPTIONAL ADOPTION MODE A: Adopt a standalone page IN PLACE (keeps its exact original HTML/CSS/look,
     * adds WYSITE:META exclude_template="1" and wraps the detected main content region in WYSITE:BEGIN/END).
     */
    public function adoptPageInPlace(string $pageKey, ?string $contentSelector = null): array
    {
        $page = $this->readPage($pageKey);
        $this->fs->assertPagePermits((string) $page['abs_path'], 'adopt-in-place');
        $html = $page['html'];

        $meta = $page['meta'];
        $meta['title'] = $page['title'];
        $meta['kind'] = $page['kind'];
        $meta['exclude_template'] = '1';

        if (!MarkerCodec::hasBlocks($html)) {
            $dom = HtmlParser::parseDocument($html);
            $target = $this->locateContentContainer($dom, $contentSelector);
            if ($target instanceof DOMElement) {
                $path = HtmlParser::domPath($target);
                $inner = HtmlParser::innerHtml($target);
                $wrapped = "\n" . MarkerCodec::wrapBlock('page-content', 'page', 'Page Content', $inner) . "\n";
                $spliced = HtmlSplicer::spliceByDomPath($html, $path, $wrapped, false);
                if ($spliced !== null) {
                    $html = $spliced;
                }
            }
        }

        $html = MarkerCodec::writeMeta($html, $meta);
        $this->fs->writeSitePage((string) $page['abs_path'], $html);
        return $this->readPage($pageKey);
    }

    /**
     * OPTIONAL ADOPTION MODE B: Adopt a standalone page INTO the active theme so it shares the site's
     * templates and navigation propagation — while preserving its exact URL/folder path!
     */
    public function adoptPageIntoTheme(
        string $pageKey,
        ?string $contentSelector = null,
        ?string $forceKind = null,
        bool $cleanMarkup = false
    ): array {
        self::assertSitePage($pageKey, 'Adopting into the theme');
        $page = $this->readPage($pageKey);
        $this->fs->assertPagePermits((string) $page['abs_path'], 'adopt-theme');
        $dom = HtmlParser::parseDocument($page['html']);

        // Extract content
        $container = $this->locateContentContainer($dom, $contentSelector);
        $bodyHtml = $container instanceof DOMElement ? HtmlParser::innerHtml($container) : '';
        if (trim($bodyHtml) === '') {
            $bodyEl = $dom->getElementsByTagName('body')->item(0);
            $bodyHtml = $bodyEl instanceof DOMElement ? HtmlParser::innerHtml($bodyEl) : $page['html'];
        }

        // Remove duplicate nav/header/footer chrome if we fell back to <body>
        if ($container instanceof DOMElement && strtolower($container->tagName) === 'body') {
            $bodyHtml = $this->stripChromeElements($bodyHtml);
        }

        if ($cleanMarkup) {
            $bodyHtml = ContentCleaner::cleanPageBuilderMarkup($bodyHtml);
        }
        $bodyHtml = Sanitizer::html($bodyHtml, ['embed_hosts' => (array) $this->settings->get('embed_hosts', [])]);

        // Auto-detect WordPress / blog post metadata if not forced
        $detected = $this->detectPostMetadata($dom, $page['path']);
        $kind = $forceKind ?? $detected['kind'];
        if (!in_array($kind, ['home', 'page', 'blog-post'], true)) {
            $kind = $page['path'] === 'index.html' ? 'home' : 'page';
        }

        $title = $detected['title'] !== '' ? $detected['title'] : $page['title'];
        $excerpt = $detected['excerpt'] !== '' ? $detected['excerpt'] : ContentCleaner::excerptFromHtml($bodyHtml);
        $tags = $detected['tags'];

        // Avoid duplicate H1 when the theme template renders {{TITLE}} in an <h1>
        $bodyHtml = $this->stripLeadingDuplicateH1($bodyHtml, $title);

        $templateHtml = $this->loadActiveTemplate($kind, (string) $page['key']);
        $menuHtml = $this->navigation->renderForPage($this->navigation->currentMenuHtml($this->templatesDirFor((string) $page['key'], $kind)), $page['path']);
        $meta = $page['meta'];
        unset($meta['exclude_template']);

        $rendered = $this->renderer->render($templateHtml, [
            'relative_path' => $page['path'],
            'kind' => $kind,
            'title' => $title,
            'excerpt' => $excerpt,
            'date' => $detected['date'],
            'author' => $detected['author'],
            'image' => $detected['image'],
            'tags' => $tags,
            'menu_html' => $menuHtml,
            'content_blocks' => [
                ['name' => 'page-content', 'type' => 'page', 'label' => 'Page Content', 'content' => $bodyHtml],
            ],
            'blog_post_content' => $bodyHtml,
            'meta' => $meta,
        ] + $this->themeRenderCtx((string) $page['key'], $kind));

        $this->fs->writeSitePage((string) $page['abs_path'], $rendered);
        return $this->readPage($pageKey);
    }

    /**
     * Detach a theme-adopted page so future theme switches and template edits leave it untouched.
     */
    public function detachFromTheme(string $pageKey): array
    {
        self::assertSitePage($pageKey, 'Detaching from the theme');
        $page = $this->readPage($pageKey);
        $this->fs->assertPagePermits((string) $page['abs_path'], 'edit');
        $meta = $page['meta'];
        $meta['exclude_template'] = '1';
        $html = MarkerCodec::writeMeta($page['html'], $meta);
        $this->fs->writeSitePage((string) $page['abs_path'], $html);
        return $this->readPage($pageKey);
    }

    /**
     * Re-render all theme-adopted pages (optionally filtered by template kind) from active templates.
     * Wrapped in withoutRevisions() (caller takes a backup first).
     *
     * @param list<string>|null $onlyKinds
     */
    public function rebuildAdoptedPages(?array $onlyKinds = null, ?string $templatesDir = null): int
    {
        $count = 0;
        $this->fs->withoutRevisions(function () use ($onlyKinds, $templatesDir, &$count): void {
            foreach ($this->index->adoptedPages(true, false) as $summary) {
                if ($onlyKinds !== null && !in_array($summary['kind'], $onlyKinds, true)) {
                    continue;
                }
                // Only the pages of one theme, when a theme's templates changed (THM-A)
                if ($templatesDir !== null && $this->templatesDirFor((string) $summary['key'], (string) $summary['kind']) !== $templatesDir) {
                    continue;
                }
                if (!$this->fs->permitsPage((string) $summary['abs_path'], 'rebuild')) {
                    continue;
                }
                $page = $this->readPage((string) $summary['key']);
                $rendered = $this->renderExistingPageFromTemplate($page, $page['meta'], $page['kind'], $page['tags']);
                $this->fs->writeSitePage((string) $page['abs_path'], $rendered);
                $count++;
            }
            if (($onlyKinds === null || in_array('blog', $onlyKinds, true))
                && ($templatesDir === null || $templatesDir === $this->templatesDirFor(null))) {
                $this->blog->rebuildAll();
            }
        });
        return $count;
    }

    /**
     * Resumable variant of rebuildAdoptedPages(): re-render the pages in $keys from $cursor until
     * the deadline. Blog indexes and feeds are left to the caller so a job rebuilds them once at
     * the end rather than once per chunk. A page that fails to render is reported, not fatal, so
     * one broken file cannot stall a rebuild of thousands.
     *
     * @param list<string> $keys
     * @return array{cursor: int, rebuilt: int, failed: list<string>}
     */
    public function rebuildAdoptedChunk(array $keys, int $cursor, float $deadline): array
    {
        $rebuilt = 0;
        $failed = [];
        $total = count($keys);
        $start = $cursor;
        $this->fs->withoutRevisions(function () use ($keys, $total, $deadline, $start, &$cursor, &$rebuilt, &$failed): void {
            // Always render at least one page per chunk, so a deadline that has already passed still makes progress.
            while ($cursor < $total && ($cursor === $start || microtime(true) < $deadline)) {
                $key = (string) $keys[$cursor];
                $cursor++;
                try {
                    $page = $this->readPage($key);
                    if (!$this->fs->permitsPage((string) $page['abs_path'], 'rebuild')) {
                        continue;
                    }
                    $rendered = $this->renderExistingPageFromTemplate($page, $page['meta'], $page['kind'], $page['tags']);
                    $this->fs->writeSitePage((string) $page['abs_path'], $rendered);
                    $rebuilt++;
                } catch (\Throwable) {
                    $failed[] = $key;
                }
            }
        });
        return ['cursor' => $cursor, 'rebuilt' => $rebuilt, 'failed' => $failed];
    }

    /**
     * Re-render a single already-adopted page using the active template (preserving all content blocks!).
     *
     * @param array<string, mixed> $page
     * @param array<string, string> $meta
     * @param list<string> $tags
     */
    public function renderExistingPageFromTemplate(
        array $page,
        array $meta,
        string $kind,
        array $tags,
        ?string $overrideTemplateHtml = null,
        ?string $overrideCssHref = null,
        ?string $overrideAssetBase = null,
        bool $skipCsp = false
    ): string {
        $templateHtml = $overrideTemplateHtml ?? $this->loadActiveTemplate($kind, (string) ($page['key'] ?? ''));
        $contentBlocks = [];
        $blogPostParts = [];
        $blogIndexContent = '';

        foreach ((array) ($page['blocks'] ?? []) as $b) {
            // The menu and shared blocks (the footer…) come from the template, not from the page.
            if ($b['type'] === 'menu' || $b['name'] === 'main-menu' || SharedBlocks::isShared($b)) {
                continue;
            }
            if ($b['name'] === 'blog-index-content') {
                $blogIndexContent = (string) $b['content'];
            } elseif ($b['name'] === 'blog-post-content') {
                $blogPostParts[] = (string) $b['content'];
                $contentBlocks[] = [
                    'name' => 'page-content',
                    'type' => 'page',
                    'label' => 'Page Content',
                    'content' => (string) $b['content'],
                ];
            } else {
                $contentBlocks[] = [
                    'name' => (string) $b['name'],
                    'type' => (string) ($b['type'] ?? 'page'),
                    'label' => (string) ($b['label'] ?? 'Page Content'),
                    'content' => (string) $b['content'],
                ];
                $blogPostParts[] = (string) $b['content'];
            }
        }

        $menuHtml = $this->navigation->renderForPage($this->navigation->currentMenuHtml(), (string) $page['path']);
        $ctx = [
            'relative_path' => (string) $page['path'],
            'kind' => $kind,
            'title' => (string) ($meta['title'] ?? $page['title']),
            'excerpt' => (string) ($meta['excerpt'] ?? $page['excerpt'] ?? ''),
            'date' => (string) ($meta['date'] ?? $page['date'] ?? ''),
            'author' => (string) ($meta['author'] ?? $page['author'] ?? ''),
            'image' => (string) ($meta['image'] ?? $page['image'] ?? ''),
            'tag' => (string) ($meta['tag'] ?? ''),
            'tags' => $tags,
            'menu_html' => $menuHtml,
            'content_blocks' => $contentBlocks,
            'blog_post_content' => implode("\n", $blogPostParts),
            'blog_index_content' => $blogIndexContent,
            'meta' => $meta,
            'skip_csp' => $skipCsp,
        ];
        // Only render blog cards when the template actually uses {{BLOG_ITEMS}}! (Fixes O(N^2) bottleneck!)
        if (str_contains($templateHtml, '{{BLOG_ITEMS}}')) {
            $ctx['blog_items'] = $this->blog->renderPostCards($this->index->listedBlogPosts());
        }
        if ($overrideTemplateHtml === null) {
            $ctx = $this->themeRenderCtx((string) ($page['key'] ?? ''), $kind) + $ctx;
        }
        if ($overrideCssHref !== null) {
            $ctx['theme_css_href'] = $overrideCssHref;
        }
        if ($overrideAssetBase !== null) {
            $ctx['theme_asset_base'] = $overrideAssetBase;
        }
        $rendered = $this->renderer->render($templateHtml, $ctx);
        // Keep each content block's own attributes (who edited it, and when) through the re-render.
        foreach ((array) ($page['blocks'] ?? []) as $b) {
            $extra = array_diff_key((array) ($b['attrs'] ?? []), ['name' => 1, 'type' => 1, 'label' => 1]);
            if ($extra !== [] && !SharedBlocks::isShared($b) && $b['type'] !== 'menu') {
                $rendered = MarkerCodec::withBlockAttributes($rendered, (string) $b['name'], $extra) ?? $rendered;
            }
        }
        return $rendered;
    }

    /**
     * Flat `.html` pages (`about.html`) that "Convert to folder URLs" should move, as site-relative paths.
     * Folder indexes (`x/index.html`) and the home page are already clean.
     *
     * @return list<string>
     */
    public function flatPagesToConvert(): array
    {
        $out = [];
        foreach ($this->index->allPublicPages(false) as $page) {
            $rel = (string) $page['path'];
            if (!preg_match('#(^|/)index\.html?$#i', $rel)) {
                $out[] = $rel;
            }
        }
        return $out;
    }

    /**
     * Move one flat page to `<name>/index.html`, leaving a redirect stub. Skips menu/blog work: the caller
     * rebuilds once via finishFolderConversion() using the returned links.
     *
     * @return array{moved: bool, detail: string, old_url: string, new_url: string}
     */
    public function convertFlatPage(string $rel): array
    {
        $stem = preg_replace('/\.html?$/i', '', $rel) ?? $rel;
        $targetRel = $stem . '/index.html';
        $none = ['old_url' => '', 'new_url' => ''];
        if (is_file($this->paths->rootPath() . '/' . $targetRel)) {
            return ['moved' => false, 'detail' => 'Skipped ' . $rel . ' (' . $targetRel . ' already exists)'] + $none;
        }
        if (!$this->fs->permitsPage($this->paths->rootPath() . '/' . $rel, 'move')) {
            return ['moved' => false, 'detail' => 'Skipped ' . $rel . ' (locked)'] + $none;
        }
        try {
            $this->movePage($rel, $stem, false, 'folder');
        } catch (\Throwable $e) {
            return ['moved' => false, 'detail' => 'Skipped ' . $rel . ' (' . $e->getMessage() . ')'] + $none;
        }
        return [
            'moved' => true,
            'detail' => $rel . ' → ' . $targetRel,
            'old_url' => $this->paths->publicUrlForRelative($rel, 'folder'),
            'new_url' => $this->paths->publicUrlForRelative($targetRel, 'folder'),
        ];
    }

    /**
     * Last step of a folder-URL conversion: one menu update, one blog/feed rebuild, then switch the site
     * to folder URLs.
     *
     * @param array<string, string> $links old public URL => new public URL
     */
    public function finishFolderConversion(array $links): void
    {
        $this->navigation->replaceLinks($links);
        $this->blog->rebuildAll();
        $this->settings->save(['url_style' => 'folder'], false);
    }

    /**
     * Deploy demo starter pages — STRICTLY skips any path that already exists (never overwrites owner pages!).
     *
     * @return array{created: list<string>, skipped: list<string>}
     */
    public function deployDemoSite(): array
    {
        $specs = [
            [
                'slug' => 'index',
                'kind' => 'home',
                'title' => 'Welcome',
                'excerpt' => 'Static HTML pages edited in place with zero databases.',
                'body' => '<h2>Your site, plain HTML</h2><p>Click any section in the editor to start writing. Everything stays fast, portable static HTML with zero database overhead.</p><ul><li>Edit marked regions or select any section on any page</li><li>Navigation edits automatically sync across theme-adopted pages</li><li>Keep standalone HTML pages untouched or adopt them anytime</li></ul>',
                'add_to_menu' => true,
            ],
            [
                'slug' => 'about',
                'kind' => 'page',
                'title' => 'About',
                'excerpt' => 'About this site and how it is built.',
                'body' => '<p>This page lives in <code>about/index.html</code> so <code>/about/</code> works cleanly on every web server without rewrite rules.</p><p>Try editing the navigation menu on this page and watch the change propagate to every other adopted page.</p>',
                'add_to_menu' => true,
            ],
            [
                'slug' => 'hello-world',
                'kind' => 'blog-post',
                'title' => 'Hello from WYSite',
                'excerpt' => 'Your first static blog post with automatic RSS feeds and hashtag archives.',
                'hashtags' => '#news #welcome',
                'date' => gmdate('Y-m-d'),
                'body' => '<p>Welcome to your new blog. Posts automatically appear on <strong>/blog/</strong>, get their own tag pages, and publish to <strong>/blog/feed.xml</strong>.</p>',
                'add_to_menu' => false,
            ],
        ];

        $created = [];
        $skipped = [];
        $urlStyle = (string) $this->settings->get('url_style', 'folder');

        foreach ($specs as $spec) {
            $rel = $spec['kind'] === 'home' ? 'index.html' : $this->paths->relativeForSlug($spec['slug'], $urlStyle);
            $abs = $this->paths->rootPath() . '/' . $rel;
            if (is_file($abs)) {
                $skipped[] = $rel;
                continue;
            }
            $spec['demo'] = true;
            $this->createPage($spec);
            $created[] = $rel;
        }

        return ['created' => $created, 'skipped' => $skipped];
    }

    /**
     * Delete ONLY pages created with demo="1" (never touches owner pages!).
     */
    public function deleteDemoContent(): int
    {
        $deleted = 0;
        foreach ($this->index->all(false) as $page) {
            if (!empty($page['demo'])) {
                $this->fs->deleteSitePage((string) $page['abs_path']);
                $deleted++;
            }
        }
        if ($deleted > 0) {
            $this->blog->rebuildAll();
        }
        return $deleted;
    }

    private static function isRedirectStub(string $absPath): bool
    {
        $head = @file_get_contents($absPath, false, null, 0, 600);
        return is_string($head) && MarkerCodec::redirectTarget($head) !== null;
    }

    public static function redirectStubHtml(string $fromRelPath, string $toRelPath, string $toPublicUrl, string $urlStyle = 'folder'): string
    {
        $prefix = UrlLocalizer::relativePrefix($fromRelPath, $urlStyle);
        $href = $toPublicUrl === '' ? $prefix : (($prefix === './' ? '' : $prefix) . ltrim($toPublicUrl, '/'));
        return "<!DOCTYPE html>\n"
            . MarkerCodec::formatRedirectMarker($toRelPath) . "\n"
            . "<html lang=\"en\">\n<head>\n"
            . "  <meta charset=\"utf-8\">\n"
            . "  <meta http-equiv=\"refresh\" content=\"0; url=" . h($href) . "\">\n"
            . "  <link rel=\"canonical\" href=\"" . h($href) . "\">\n"
            . "  <title>Redirecting…</title>\n"
            . "</head>\n<body>\n"
            . "  <p>This page has moved to <a href=\"" . h($href) . "\">" . h($href) . "</a>.</p>\n"
            . "</body>\n</html>\n";
    }

    /** The active template of a kind: the site theme's, or (given a page key in a theme area) that theme's. */
    public function activeTemplatePath(string $kind, ?string $pageKey = null): string
    {
        $dir = $this->templatesDirFor($pageKey, $kind);
        $map = [
            'home' => $dir . '/home.html',
            'page' => $dir . '/page.html',
            'blog-post' => $dir . '/blog-post.html',
            'blog' => $dir . '/blog-index.html',
        ];
        if ($kind === 'home' && !is_file($map['home'])) {
            return $map['page'];
        }
        return $map[$kind] ?? $map['page'];
    }

    public function loadActiveTemplate(string $kind, ?string $pageKey = null): string
    {
        $file = $this->activeTemplatePath($kind, $pageKey !== '' ? $pageKey : null);
        if (is_file($file)) {
            $raw = @file_get_contents($file);
            if (is_string($raw) && trim($raw) !== '') {
                return $raw;
            }
        }
        // Fallback minimal template if active templates haven't been published yet
        if ($kind === 'blog-post') {
            return <<<'HTML'
<!DOCTYPE html>
<html lang="{{SITE_LANG}}">
<head>
  <meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
  <title>{{TITLE}} — {{SITE_NAME}}</title>
  <link rel="stylesheet" href="{{THEME_CSS_HREF}}">
  {{HEAD_META}}
</head>
<body class="{{BODY_CLASS}}">
  <header class="site-header"><div class="site-shell"><a class="site-brand" href="./">{{SITE_LOGO}}</a><nav class="site-nav" aria-label="Main navigation"><!-- WYSITE:BEGIN name="main-menu" type="menu" label="Main Menu" -->{{MAIN_MENU}}<!-- WYSITE:END name="main-menu" --></nav></div></header>
  <main class="site-main"><article class="site-shell"><header class="post-header"><h1>{{TITLE}}</h1><p class="post-meta"><time datetime="{{DATE}}">{{DATE_HUMAN}}</time> {{AUTHOR}}</p>{{TAG_LINKS}}</header><div class="post-body"><!-- WYSITE:BEGIN name="blog-post-content" type="blog-post" label="Post Content" -->{{BLOG_POST_CONTENT}}<!-- WYSITE:END name="blog-post-content" --></div></article></main>
  <footer class="site-footer"><div class="site-shell">{{FOOTER}}</div></footer>
  {{WYSITE_PUBLIC_BRIDGE}}
</body>
</html>
HTML;
        }
        return <<<'HTML'
<!DOCTYPE html>
<html lang="{{SITE_LANG}}">
<head>
  <meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
  <title>{{TITLE}} — {{SITE_NAME}}</title>
  <link rel="stylesheet" href="{{THEME_CSS_HREF}}">
  {{HEAD_META}}
</head>
<body class="{{BODY_CLASS}}">
  <header class="site-header"><div class="site-shell"><a class="site-brand" href="./">{{SITE_LOGO}}</a><nav class="site-nav" aria-label="Main navigation"><!-- WYSITE:BEGIN name="main-menu" type="menu" label="Main Menu" -->{{MAIN_MENU}}<!-- WYSITE:END name="main-menu" --></nav></div></header>
  <main class="site-main"><div class="site-shell"><h1>{{TITLE}}</h1><section class="wysite-page-block">{{PAGE_CONTENT_BLOCK}}</section><section class="wysite-page-block" data-wysite-optional>{{PAGE_CONTENT_BLOCK}}</section></div></main>
  <footer class="site-footer"><div class="site-shell">{{FOOTER}}</div></footer>
  {{WYSITE_PUBLIC_BRIDGE}}
</body>
</html>
HTML;
    }

    private function applyPermalinkPattern(string $slug, string $date): string
    {
        $pattern = (string) $this->settings->get('permalink_pattern', '{slug}');
        $ts = $date !== '' && strtotime($date) !== false ? strtotime($date) : time();
        $replacements = [
            '{slug}' => $slug,
            '{yyyy}' => gmdate('Y', $ts),
            '{mm}' => gmdate('m', $ts),
            '{dd}' => gmdate('d', $ts),
        ];
        return trim(strtr($pattern, $replacements), '/');
    }

    private function locateContentContainer(\DOMDocument $dom, ?string $customSelector): ?DOMElement
    {
        $selectors = [];
        if ($customSelector !== null && trim($customSelector) !== '') {
            $selectors[] = trim($customSelector);
        }
        $selectors = array_merge($selectors, [
            '.entry-content', '.wp-block-post-content', 'article .post-content',
            '[itemprop="articleBody"]', 'main article', 'main', '[role="main"]', 'article', 'body',
        ]);
        foreach ($selectors as $sel) {
            $el = RegionSelector::queryOne($dom, $sel);
            if ($el instanceof DOMElement && trim($el->textContent) !== '') {
                return $el;
            }
        }
        return $dom->getElementsByTagName('body')->item(0) instanceof DOMElement
            ? $dom->getElementsByTagName('body')->item(0)
            : null;
    }

    private function stripChromeElements(string $html): string
    {
        $dom = HtmlParser::parseFragment($html);
        $container = HtmlParser::fragmentContainer($dom);
        if (!$container instanceof DOMElement) {
            return $html;
        }
        foreach (['header', 'footer', 'nav', 'aside'] as $tag) {
            $nodes = [];
            foreach ($container->childNodes as $c) {
                if ($c instanceof DOMElement && strtolower($c->tagName) === $tag) {
                    $nodes[] = $c;
                }
            }
            foreach ($nodes as $n) {
                $n->parentNode?->removeChild($n);
            }
        }
        return trim(HtmlParser::innerHtml($container));
    }

    private function stripLeadingDuplicateH1(string $html, string $title): string
    {
        if (preg_match('/^\s*<h1\b[^>]*>(.*?)<\/h1>\s*/si', $html, $m)) {
            $h1Text = trim(html_entity_decode(strip_tags($m[1]), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
            if (mb_strtolower($h1Text, 'UTF-8') === mb_strtolower(trim($title), 'UTF-8')) {
                return trim(substr($html, strlen($m[0])));
            }
        }
        return $html;
    }

    /**
     * Detect WordPress/blog post metadata from an imported HTML document.
     *
     * @return array{kind: string, title: string, excerpt: string, date: string, author: string, image: string, tags: list<string>}
     */
    private function detectPostMetadata(\DOMDocument $dom, string $relPath): array
    {
        $isPost = false;
        $date = '';
        $author = '';
        $image = '';
        $excerpt = '';
        $title = '';
        $tags = [];

        // Check body classes for WordPress single-post signals
        $body = $dom->getElementsByTagName('body')->item(0);
        if ($body instanceof DOMElement) {
            $cls = ' ' . strtolower($body->getAttribute('class')) . ' ';
            if (str_contains($cls, ' single-post ') || str_contains($cls, ' single ')) {
                $isPost = true;
            }
        }

        // Check meta tags
        foreach ($dom->getElementsByTagName('meta') as $meta) {
            if (!$meta instanceof DOMElement) {
                continue;
            }
            $prop = strtolower(trim($meta->getAttribute('property') ?: $meta->getAttribute('name')));
            $content = trim($meta->getAttribute('content'));
            if ($content === '') {
                continue;
            }
            if ($prop === 'article:published_time') {
                $isPost = true;
                if ($date === '' && preg_match('/^(\d{4}-\d{2}-\d{2})/', $content, $dm)) {
                    $date = $dm[1];
                }
            } elseif ($prop === 'og:type' && strtolower($content) === 'article') {
                $isPost = true;
            } elseif (($prop === 'og:description' || $prop === 'description') && $excerpt === '') {
                $excerpt = $content;
            } elseif ($prop === 'og:title' && $title === '') {
                $title = $content;
            } elseif ($prop === 'og:image' && $image === '') {
                $image = $content;
            } elseif ($prop === 'author' && $author === '') {
                $author = $content;
            }
        }

        // Fallback H1 title
        if ($title === '') {
            $h1 = $dom->getElementsByTagName('h1')->item(0);
            if ($h1 instanceof DOMElement) {
                $title = trim($h1->textContent);
            }
        }

        // Check <time datetime>
        if ($date === '') {
            $timeEl = $dom->getElementsByTagName('time')->item(0);
            if ($timeEl instanceof DOMElement && preg_match('/^(\d{4}-\d{2}-\d{2})/', trim($timeEl->getAttribute('datetime')), $dm)) {
                $date = $dm[1];
                $isPost = true;
            }
        }

        // Extract rel="tag" / rel="category" links
        foreach ($dom->getElementsByTagName('a') as $a) {
            if (!$a instanceof DOMElement) {
                continue;
            }
            $rel = strtolower($a->getAttribute('rel'));
            if (preg_match('/\b(?:tag|category)\b/', $rel)) {
                $norm = MarkerCodec::normalizeTag(trim($a->textContent));
                if ($norm !== '') {
                    $tags[$norm] = true;
                }
            }
        }

        $kind = $relPath === 'index.html' ? 'home' : ($isPost ? 'blog-post' : 'page');
        return [
            'kind' => $kind,
            'title' => $title,
            'excerpt' => $excerpt,
            'date' => $date,
            'author' => $author,
            'image' => $image,
            'tags' => array_keys($tags),
        ];
    }
}
