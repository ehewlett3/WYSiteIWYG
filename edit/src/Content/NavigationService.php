<?php
declare(strict_types=1);

namespace WYSite\Content;

use DOMElement;
use WYSite\Html\HtmlParser;
use WYSite\Html\MarkerCodec;
use WYSite\Html\UrlLocalizer;
use WYSite\Security\Sanitizer;
use WYSite\Storage\Filesystem;
use WYSite\Storage\SettingsStore;
use WYSite\Storage\SitePath;
use WYSite\Themes\ThemeContext;
use function WYSite\h;

/**
 * Shared navigation engine.
 * Guarantees that editing the navigation menu on ANY theme-adopted page propagates cleanly
 * to ALL other theme-adopted pages and active templates (computing per-page aria-current="page"),
 * while leaving standalone / exclude_template="1" pages completely untouched.
 */
final class NavigationService
{
    public const DEFAULT_MENU_HTML = '<ul class="main-menu"><li><a href="./">Home</a></li><li><a href="blog/">Blog</a></li></ul>';

    public function __construct(
        private readonly Filesystem $fs,
        private readonly SitePath $paths,
        private readonly PageIndex $index,
        private readonly SettingsStore $settings,
        private readonly string $siteBaseUrl,
    ) {}

    private ?ThemeContext $themes = null;

    /** Area themes (THM-A): each theme's templates hold its own menu, shared by the pages using that theme. */
    public function setThemeContext(ThemeContext $themes): void
    {
        $this->themes = $themes;
    }

    /** The site theme's templates folder, unless another theme's is given. */
    private function scopeDir(?string $templatesDir): string
    {
        return $templatesDir ?? ($this->paths->editPath() . '/templates');
    }

    /**
     * Every theme scope: null for the site theme, then each area theme's templates folder (THM-A).
     *
     * @return list<?string>
     */
    public function scopeDirs(): array
    {
        $dirs = [null];
        foreach ($this->themes?->areaThemes() ?? [] as $themeId) {
            $dir = $this->themes->templatesDirForTheme($themeId);
            if (is_dir($dir)) {
                $dirs[] = $dir;
            }
        }
        return $dirs;
    }

    /** True when a page renders from the templates in $dir (always, on a site without area themes). */
    public function pageInScope(array $page, string $dir): bool
    {
        return $this->themes === null
            || $this->themes->templatesDirFor((string) $page['key'], (string) ($page['kind'] ?? 'page')) === $dir;
    }

    /**
     * Load the canonical page-neutral shared menu HTML (stripped of aria-current / is-current).
     * $templatesDir picks a theme area's menu; the default is the site's.
     */
    public function currentMenuHtml(?string $templatesDir = null): string
    {
        $templatesDir = $this->scopeDir($templatesDir);
        foreach (['page.html', 'home.html', 'blog-post.html', 'blog-index.html'] as $tpl) {
            $file = $templatesDir . '/' . $tpl;
            if (!is_file($file)) {
                continue;
            }
            $raw = @file_get_contents($file);
            if (!is_string($raw)) {
                continue;
            }
            foreach (MarkerCodec::parseBlocks($raw) as $b) {
                if ($b['name'] === 'main-menu' || $b['type'] === 'menu') {
                    $content = trim($b['content']);
                    if ($content !== '' && !str_contains($content, '{{MAIN_MENU}}')) {
                        return $this->normalizeMenuHtml($content);
                    }
                }
            }
        }

        // Fall back to first adopted page on disk
        foreach ($this->index->adoptedPages(false, false) as $page) {
            if (!$this->pageInScope($page, $templatesDir)) {
                continue;
            }
            $raw = @file_get_contents((string) $page['abs_path']);
            if (!is_string($raw)) {
                continue;
            }
            foreach (MarkerCodec::parseBlocks($raw) as $b) {
                if ($b['name'] === 'main-menu' || $b['type'] === 'menu') {
                    $content = trim($b['content']);
                    if ($content !== '') {
                        return $this->normalizeMenuHtml($content);
                    }
                }
            }
        }

        return self::DEFAULT_MENU_HTML;
    }

    /**
     * Sanitize and normalize menu HTML using UTF-8-safe HTML5 DOM parsing (zero mojibake!):
     * strips per-page aria-current / is-current and ensures the primary list has class="main-menu".
     */
    public function normalizeMenuHtml(string $html): string
    {
        $sanitized = Sanitizer::html($html);
        if (trim($sanitized) === '') {
            return self::DEFAULT_MENU_HTML;
        }

        $dom = HtmlParser::parseFragment($sanitized);
        $container = HtmlParser::fragmentContainer($dom);
        if (!$container instanceof DOMElement) {
            return self::DEFAULT_MENU_HTML;
        }

        // Strip per-page active markers from all links and items
        foreach ($container->getElementsByTagName('a') as $a) {
            if ($a instanceof DOMElement) {
                $a->removeAttribute('aria-current');
                $cls = trim(preg_replace('/\bis-current\b/', '', $a->getAttribute('class')) ?? '');
                if ($cls === '') {
                    $a->removeAttribute('class');
                } else {
                    $a->setAttribute('class', preg_replace('/\s+/', ' ', $cls) ?? $cls);
                }
            }
        }

        // Ensure first <ul> or <ol> carries class="main-menu"
        $firstList = null;
        foreach ($container->childNodes as $child) {
            if ($child instanceof DOMElement && in_array(strtolower($child->tagName), ['ul', 'ol'], true)) {
                $firstList = $child;
                break;
            }
        }
        if ($firstList instanceof DOMElement) {
            $cls = trim($firstList->getAttribute('class'));
            if (!preg_match('/\bmain-menu\b/', $cls)) {
                $firstList->setAttribute('class', trim($cls . ' main-menu'));
            }
        }

        return trim(HtmlParser::innerHtml($container));
    }

    /**
     * Mark the menu link matching $pageRelativePath with aria-current="page" and class="is-current".
     */
    public function renderForPage(string $menuHtml, string $pageRelativePath): string
    {
        $urlStyle = (string) $this->settings->get('url_style', 'folder');
        $targetKey = $this->canonicalLinkKey($this->paths->publicUrlForRelative($pageRelativePath, $urlStyle));

        $dom = HtmlParser::parseFragment($menuHtml);
        $container = HtmlParser::fragmentContainer($dom);
        if (!$container instanceof DOMElement) {
            return $menuHtml;
        }

        foreach ($container->getElementsByTagName('a') as $a) {
            if (!$a instanceof DOMElement) {
                continue;
            }
            $href = trim($a->getAttribute('href'));
            if ($href === '' || preg_match('/^(?:https?:|mailto:|tel:|#)/i', $href)) {
                continue;
            }
            $localized = UrlLocalizer::toBaseRelative($href, $this->siteBaseUrl);
            $a->setAttribute('href', $localized);

            $linkKey = $this->canonicalLinkKey($localized);
            if ($linkKey === $targetKey) {
                $a->setAttribute('aria-current', 'page');
                $cls = trim($a->getAttribute('class'));
                if (!preg_match('/\bis-current\b/', $cls)) {
                    $a->setAttribute('class', trim($cls . ' is-current'));
                }
            }
        }

        return trim(HtmlParser::innerHtml($container));
    }

    /**
     * Propagate a shared menu update across ALL active templates AND ALL theme-adopted pages (and drafts),
     * while leaving standalone / exclude_template="1" pages completely untouched.
     * Wrapped in withoutRevisions() so editing one menu link does not spam N duplicate revisions!
     *
     * Fully locked pages are skipped and counted in locked_pages.
     *
     * @return array{updated_pages: int, updated_templates: int, locked_pages: int}
     */
    public function syncMenu(string $rawMenuHtml, ?string $templatesDir = null): array
    {
        $canonical = $this->normalizeMenuHtml($rawMenuHtml);
        $updatedTemplates = 0;
        $updatedPages = 0;
        $lockedPages = 0;
        $templatesDir = $this->scopeDir($templatesDir);

        $this->fs->withoutRevisions(function () use ($canonical, $templatesDir, &$updatedTemplates, &$updatedPages, &$lockedPages): void {
            // 1. Update the active templates of this theme (edit/templates/*.html, or a theme area's folder)
            if (is_dir($templatesDir)) {
                foreach (glob($templatesDir . '/*.html') ?: [] as $tplFile) {
                    $raw = @file_get_contents($tplFile);
                    if (!is_string($raw)) {
                        continue;
                    }
                    $updated = MarkerCodec::replaceBlock($raw, 'main-menu', $canonical);
                    if ($updated !== null && $updated !== $raw) {
                        $this->fs->atomicWrite($tplFile, $updated);
                        $updatedTemplates++;
                    }
                }
            }

            // 2. Propagate to EVERY theme-adopted page (including generated blog/tag indexes & drafts!)
            // Strictly skips standalone and exclude_template="1" pages!
            foreach ($this->index->adoptedPages(true, true) as $page) {
                if (!$this->pageInScope($page, $templatesDir)) {
                    continue; // pages of another theme keep that theme's menu
                }
                $abs = (string) $page['abs_path'];
                $rel = (string) $page['path'];
                $raw = @file_get_contents($abs);
                if (!is_string($raw)) {
                    continue;
                }
                $forPage = $this->renderForPage($canonical, $rel);
                $updated = MarkerCodec::replaceBlock($raw, 'main-menu', $forPage);
                if ($updated !== null && $updated !== $raw) {
                    if (!$this->fs->permitsPage($abs, 'shared-sync')) {
                        $lockedPages++;
                        continue;
                    }
                    $this->fs->writeSitePage($abs, $updated, false);
                    $updatedPages++;
                }
            }
        });

        return ['updated_pages' => $updatedPages, 'updated_templates' => $updatedTemplates, 'locked_pages' => $lockedPages];
    }

    /**
     * Append a link to the shared menu and propagate to all adopted pages.
     */
    public function addLink(string $title, string $publicUrl): void
    {
        $menu = $this->currentMenuHtml();
        $href = $publicUrl === '' ? './' : ltrim($publicUrl, '/');
        $targetKey = $this->canonicalLinkKey($href);

        $dom = HtmlParser::parseFragment($menu);
        $container = HtmlParser::fragmentContainer($dom);
        if (!$container instanceof DOMElement) {
            return;
        }

        // Skip if already present
        foreach ($container->getElementsByTagName('a') as $a) {
            if ($a instanceof DOMElement && $this->canonicalLinkKey($a->getAttribute('href')) === $targetKey) {
                return;
            }
        }

        $ul = null;
        foreach ($container->childNodes as $child) {
            if ($child instanceof DOMElement && in_array(strtolower($child->tagName), ['ul', 'ol'], true)) {
                $ul = $child;
                break;
            }
        }
        if (!$ul instanceof DOMElement) {
            $ul = $dom->createElement('ul');
            $ul->setAttribute('class', 'main-menu');
            $container->appendChild($ul);
        }

        $li = $dom->createElement('li');
        $a = $dom->createElement('a');
        $a->setAttribute('href', $href);
        $a->textContent = $title;
        $li->appendChild($a);
        $ul->appendChild($li);

        $this->syncMenu(HtmlParser::innerHtml($container));
    }

    /**
     * Update menu links pointing at $oldPublicUrl to $newPublicUrl (used when moving/renaming pages).
     */
    public function replaceLink(string $oldPublicUrl, string $newPublicUrl): void
    {
        $this->replaceLinks([$oldPublicUrl => $newPublicUrl]);
    }

    /**
     * Re-point many menu links with ONE menu propagation (bulk moves would otherwise rewrite every
     * adopted page once per link).
     *
     * @param array<string, string> $oldToNew old public URL => new public URL
     */
    public function replaceLinks(array $oldToNew): void
    {
        $byKey = [];
        foreach ($oldToNew as $old => $new) {
            $byKey[$this->canonicalLinkKey((string) $old)] = $new === '' ? './' : ltrim((string) $new, '/');
        }
        if ($byKey === []) {
            return;
        }

        $dom = HtmlParser::parseFragment($this->currentMenuHtml());
        $container = HtmlParser::fragmentContainer($dom);
        if (!$container instanceof DOMElement) {
            return;
        }

        $changed = false;
        foreach ($container->getElementsByTagName('a') as $a) {
            $key = $a instanceof DOMElement ? $this->canonicalLinkKey($a->getAttribute('href')) : null;
            if ($key !== null && isset($byKey[$key])) {
                $a->setAttribute('href', $byKey[$key]);
                $changed = true;
            }
        }
        if ($changed) {
            $this->syncMenu(HtmlParser::innerHtml($container));
        }
    }

    /**
     * Remove a menu link matching $publicUrl (used when unlisting or deleting a page).
     */
    public function removeLink(string $publicUrl): bool
    {
        $menu = $this->currentMenuHtml();
        $targetKey = $this->canonicalLinkKey($publicUrl);

        $dom = HtmlParser::parseFragment($menu);
        $container = HtmlParser::fragmentContainer($dom);
        if (!$container instanceof DOMElement) {
            return false;
        }

        $removed = false;
        $toRemove = [];
        foreach ($container->getElementsByTagName('a') as $a) {
            if ($a instanceof DOMElement && $this->canonicalLinkKey($a->getAttribute('href')) === $targetKey) {
                $parent = $a->parentNode;
                if ($parent instanceof DOMElement && strtolower($parent->tagName) === 'li') {
                    // Only remove the <li> if it doesn't hold nested submenus
                    $hasSubmenu = $parent->getElementsByTagName('ul')->length > 0 || $parent->getElementsByTagName('ol')->length > 0;
                    $toRemove[] = $hasSubmenu ? $a : $parent;
                } else {
                    $toRemove[] = $a;
                }
            }
        }
        foreach ($toRemove as $node) {
            $node->parentNode?->removeChild($node);
            $removed = true;
        }

        if ($removed) {
            $this->syncMenu(HtmlParser::innerHtml($container));
        }
        return $removed;
    }

    /**
     * Parse top-level + nested menu items into a clean array for the visual Navigation Builder UI.
     *
     * @return list<array{label: string, href: string, children: list<array{label: string, href: string}>}>
     */
    public function parseMenuItems(?string $menuHtml = null): array
    {
        $html = $menuHtml ?? $this->currentMenuHtml();
        $dom = HtmlParser::parseFragment($html);
        $container = HtmlParser::fragmentContainer($dom);
        if (!$container instanceof DOMElement) {
            return [];
        }
        $ul = null;
        foreach ($container->childNodes as $c) {
            if ($c instanceof DOMElement && in_array(strtolower($c->tagName), ['ul', 'ol'], true)) {
                $ul = $c;
                break;
            }
        }
        if (!$ul instanceof DOMElement) {
            return [];
        }

        $items = [];
        foreach ($ul->childNodes as $li) {
            if (!$li instanceof DOMElement || strtolower($li->tagName) !== 'li') {
                continue;
            }
            $label = '';
            $href = '';
            $children = [];
            foreach ($li->childNodes as $child) {
                if ($child instanceof DOMElement && strtolower($child->tagName) === 'a' && $label === '') {
                    $label = trim($child->textContent);
                    $href = trim($child->getAttribute('href'));
                } elseif ($child instanceof DOMElement && in_array(strtolower($child->tagName), ['ul', 'ol'], true)) {
                    foreach ($child->childNodes as $subLi) {
                        if ($subLi instanceof DOMElement && strtolower($subLi->tagName) === 'li') {
                            $subA = $subLi->getElementsByTagName('a')->item(0);
                            if ($subA instanceof DOMElement) {
                                $children[] = [
                                    'label' => trim($subA->textContent),
                                    'href' => trim($subA->getAttribute('href')),
                                ];
                            }
                        }
                    }
                }
            }
            if ($label !== '') {
                $items[] = ['label' => $label, 'href' => $href ?: './', 'children' => $children];
            }
        }
        return $items;
    }

    /**
     * Build clean menu HTML from structured Navigation Builder items.
     *
     * @param list<array{label: string, href: string, children?: list<array{label: string, href: string}>}> $items
     */
    public static function buildMenuHtml(array $items): string
    {
        if ($items === []) {
            return self::DEFAULT_MENU_HTML;
        }
        $lis = [];
        foreach ($items as $item) {
            $label = trim((string) ($item['label'] ?? ''));
            $href = trim((string) ($item['href'] ?? './'));
            if ($label === '') {
                continue;
            }
            $subHtml = '';
            $children = is_array($item['children'] ?? null) ? $item['children'] : [];
            if ($children !== []) {
                $subLis = [];
                foreach ($children as $c) {
                    $cl = trim((string) ($c['label'] ?? ''));
                    $ch = trim((string) ($c['href'] ?? './'));
                    if ($cl !== '') {
                        $subLis[] = '<li><a href="' . h($ch) . '">' . h($cl) . '</a></li>';
                    }
                }
                if ($subLis !== []) {
                    $subHtml = '<ul>' . implode('', $subLis) . '</ul>';
                }
            }
            $lis[] = '<li><a href="' . h($href) . '">' . h($label) . '</a>' . $subHtml . '</li>';
        }
        return '<ul class="main-menu">' . implode('', $lis) . '</ul>';
    }

    private function canonicalLinkKey(string $url): string
    {
        $u = trim($url);
        $u = preg_replace('/[?#].*$/', '', $u) ?? $u;
        $u = ltrim($u, './');
        $u = preg_replace('#(^|/)index\.html?$#i', '$1', $u) ?? $u;
        $u = trim($u, '/');
        if (str_ends_with(strtolower($u), '.html')) {
            $u = substr($u, 0, -5);
        }
        return strtolower($u);
    }
}
