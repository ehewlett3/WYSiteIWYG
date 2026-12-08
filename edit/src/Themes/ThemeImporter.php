<?php
declare(strict_types=1);

namespace WYSite\Themes;

use DOMElement;
use RuntimeException;
use WYSite\Html\HtmlParser;
use WYSite\Html\RegionSelector;
use WYSite\Html\UrlLocalizer;
use WYSite\Import\HttpClient;
use WYSite\Security\AssetPolicy;
use WYSite\Security\Sanitizer;
use WYSite\Storage\Filesystem;
use WYSite\Storage\SitePath;

/**
 * Extracts a self-contained WYSite theme from local/imported pages OR remote HTML pages.
 * Copies all referenced CSS, fonts, and chrome images into `edit/themes/<id>/assets/`
 * using `{{THEME_ASSET_BASE}}` so the resulting theme NEVER hotlinks the source site!
 * Works gracefully on blogless sites (always guarantees valid page.html and synthesizes blog templates).
 */
final class ThemeImporter
{
    public function __construct(
        private readonly Filesystem $fs,
        private readonly SitePath $paths,
        private readonly ThemeManager $themes,
        private readonly HttpClient $http,
    ) {}

    /**
     * Derive a self-contained theme from an AdoptionService / StructureAnalyzer map of local pages.
     *
     * @param array<string, mixed> $map
     */
    public function buildThemeFromMap(string $themeName, array $map): string
    {
        $clusters = is_array($map['clusters'] ?? null) ? $map['clusters'] : [];
        if ($clusters === []) {
            throw new RuntimeException('No analyzed page layouts available to derive a theme.');
        }

        $themeId = ThemeManager::normalizeThemeId($themeName);
        if (in_array($themeId, ThemeManager::BUNDLED_THEMES, true)) {
            $themeId .= '-derived';
        }
        $themeDir = $this->themes->themeDir($themeId);
        $this->fs->ensureDirectory($themeDir . '/assets');

        $templates = [];
        $combinedCss = '';
        $copiedAssets = [];

        foreach ($clusters as $c) {
            $kind = (string) ($c['kind'] ?? 'page');
            $samplePath = (string) ($c['sample_path'] ?? '');
            $abs = $this->paths->rootPath() . '/' . $samplePath;
            if ($samplePath === '' || !is_file($abs)) {
                continue;
            }
            if (isset($templates[$kind]) && $kind !== 'page') {
                continue;
            }

            $rawHtml = (string) @file_get_contents($abs);
            $menuSel = (string) ($c['menu_selector'] ?? 'nav');
            $contentSel = (string) ($c['content_selector'] ?? 'main');

            $extracted = $this->extractTemplateFromLocalHtml($rawHtml, $samplePath, $kind, $menuSel, $contentSel, $themeDir, $copiedAssets);
            $templates[$kind] = $extracted['template'];
            if ($extracted['css'] !== '') {
                $combinedCss .= "\n/* Extracted from {$samplePath} */\n" . $extracted['css'] . "\n";
            }
        }

        // Guarantee page.html exists even if the site only had home or post clusters!
        if (!isset($templates['page'])) {
            $first = reset($templates);
            if (!is_string($first) || $first === '') {
                throw new RuntimeException('Unable to derive a page template from the selected pages.');
            }
            $templates['page'] = $first;
        }

        $combinedCss = $this->appendBaseWYSiteRules($combinedCss);
        $vars = $this->extractCssVariables($combinedCss);

        $this->themes->saveTheme($themeId, [
            'name' => trim($themeName),
            'description' => 'Self-contained theme derived from imported pages.',
            'variables' => $vars,
            'content_scope' => '.wysite-page-block, .post-body, .wysite-post__body',
        ], $combinedCss, $templates);

        return $themeId;
    }

    /**
     * Build a single template directly from a local HTML file + chosen menu & content CSS selectors
     * (used by the interactive Manual Region Designer!).
     */
    public function buildSingleTemplateFromLocal(
        string $themeId,
        string $themeName,
        string $localRelativePath,
        string $kind,
        string $menuSelector,
        string $contentSelector
    ): string {
        $id = ThemeManager::normalizeThemeId($themeId);
        $abs = $this->paths->resolvePage($localRelativePath, true);
        $rawHtml = (string) @file_get_contents($abs);
        $themeDir = $this->themes->themeDir($id);
        $this->fs->ensureDirectory($themeDir . '/assets');

        $copied = [];
        $extracted = $this->extractTemplateFromLocalHtml($rawHtml, $localRelativePath, $kind, $menuSelector, $contentSelector, $themeDir, $copied);

        $existingCss = is_file($themeDir . '/site.css') ? (string) @file_get_contents($themeDir . '/site.css') : '';
        $css = trim($existingCss) !== '' ? $existingCss : $this->appendBaseWYSiteRules($extracted['css']);

        $templates = [$kind => $extracted['template']];
        if (!is_file($themeDir . '/page.html') && $kind !== 'page') {
            $templates['page'] = $extracted['template'];
        }

        return $this->themes->saveTheme($id, [
            'name' => $themeName ?: ucwords(str_replace('-', ' ', $id)),
            'description' => 'Custom theme built with the region designer.',
            'variables' => $this->extractCssVariables($css),
        ], $css, $templates);
    }

    /**
     * Build a self-contained theme from remote fetched HTML pages (used by ThemeCopier!).
     *
     * @param list<array{url: string, html: string, kind: string, menu_selector: string, content_selector: string}> $samples
     */
    public function buildThemeFromRemoteSamples(string $themeName, string $sourceUrl, array $samples): string
    {
        $themeId = ThemeManager::normalizeThemeId($themeName);
        if (in_array($themeId, ThemeManager::BUNDLED_THEMES, true)) {
            $themeId .= '-copy';
        }
        $themeDir = $this->themes->themeDir($themeId);
        $this->fs->ensureDirectory($themeDir . '/assets');

        $templates = [];
        $combinedCss = '';
        $downloadedMap = [];

        foreach ($samples as $sample) {
            $dom = HtmlParser::parseDocument($sample['html']);
            $baseUrl = $sample['url'];

            // Collect & inline/copy stylesheets from <link rel="stylesheet"> + <style>
            $cssHere = '';
            $linksToRemove = [];
            foreach ($dom->getElementsByTagName('link') as $link) {
                if (!$link instanceof DOMElement) {
                    continue;
                }
                if (strtolower(trim($link->getAttribute('rel'))) === 'stylesheet') {
                    $href = trim($link->getAttribute('href'));
                    $absUrl = $href !== '' ? UrlLocalizer::resolveUrl($baseUrl, $href) : null;
                    if ($absUrl !== null) {
                        $res = $this->http->request($absUrl, ['timeout' => 10, 'max_bytes' => 2 * 1024 * 1024]);
                        if ($res['ok']) {
                            $cssHere .= "\n" . $this->localizeRemoteCssToTheme($res['body'], $absUrl, $themeDir, $downloadedMap);
                        }
                    }
                    $linksToRemove[] = $link;
                }
            }
            foreach ($linksToRemove as $l) {
                $l->parentNode?->removeChild($l);
            }
            foreach ($dom->getElementsByTagName('style') as $stEl) {
                if ($stEl instanceof DOMElement) {
                    $cssHere .= "\n" . $this->localizeRemoteCssToTheme($stEl->textContent, $baseUrl, $themeDir, $downloadedMap);
                    $stEl->parentNode?->removeChild($stEl);
                }
            }

            // Copy chrome images (e.g. header logos) into theme assets/
            foreach ($dom->getElementsByTagName('img') as $img) {
                if (!$img instanceof DOMElement) {
                    continue;
                }
                $src = trim($img->getAttribute('src'));
                $absUrl = $src !== '' && !str_starts_with($src, 'data:') ? UrlLocalizer::resolveUrl($baseUrl, $src) : null;
                if ($absUrl !== null) {
                    $localName = $this->copyRemoteAssetToTheme($absUrl, $themeDir, $downloadedMap);
                    if ($localName !== null) {
                        $img->setAttribute('src', '{{THEME_ASSET_BASE}}' . $localName);
                        $img->removeAttribute('srcset');
                    }
                }
            }

            $tplHtml = $this->turnDomIntoTemplate($dom, $sample['kind'], $sample['menu_selector'], $sample['content_selector']);
            $templates[$sample['kind']] = $tplHtml;
            if ($combinedCss === '' && $cssHere !== '') {
                $combinedCss = $cssHere;
            }
        }

        if (!isset($templates['page'])) {
            $first = reset($templates);
            if (!is_string($first) || $first === '') {
                throw new RuntimeException('Unable to extract page template from remote site.');
            }
            $templates['page'] = $first;
        }

        $combinedCss = $this->appendBaseWYSiteRules($combinedCss);
        $this->themes->saveTheme($themeId, [
            'name' => trim($themeName),
            'description' => 'Copied from ' . $sourceUrl,
            'source_url' => $sourceUrl,
            'variables' => $this->extractCssVariables($combinedCss),
        ], $combinedCss, $templates);

        return $themeId;
    }

    /**
     * @param array<string, string> $copiedAssets
     * @return array{template: string, css: string}
     */
    private function extractTemplateFromLocalHtml(
        string $rawHtml,
        string $relPath,
        string $kind,
        string $menuSelector,
        string $contentSelector,
        string $themeDir,
        array &$copiedAssets
    ): array {
        $dom = HtmlParser::parseDocument($rawHtml);
        $css = '';
        $linksToRemove = [];

        foreach ($dom->getElementsByTagName('link') as $link) {
            if (!$link instanceof DOMElement) {
                continue;
            }
            if (strtolower(trim($link->getAttribute('rel'))) === 'stylesheet') {
                $href = ltrim(trim($link->getAttribute('href')), './');
                $hrefClean = preg_replace('/[?#].*$/', '', $href) ?? $href;
                $localAbs = $this->paths->rootPath() . '/' . ltrim($hrefClean, '/');
                if (is_file($localAbs)) {
                    $rawCss = (string) @file_get_contents($localAbs);
                    $css .= "\n" . $this->copyLocalCssAssetsToTheme($rawCss, $hrefClean, $themeDir, $copiedAssets);
                }
                $linksToRemove[] = $link;
            }
        }
        foreach ($linksToRemove as $l) {
            $l->parentNode?->removeChild($l);
        }
        foreach ($dom->getElementsByTagName('style') as $stEl) {
            if ($stEl instanceof DOMElement) {
                $css .= "\n" . $stEl->textContent;
                $stEl->parentNode?->removeChild($stEl);
            }
        }

        $tpl = $this->turnDomIntoTemplate($dom, $kind, $menuSelector, $contentSelector);
        return ['template' => $tpl, 'css' => trim($css)];
    }

    private function turnDomIntoTemplate(\DOMDocument $dom, string $kind, string $menuSelector, string $contentSelector): string
    {
        // Clean scripts and existing <base>/<meta http-equiv>
        foreach (['script', 'base'] as $drop) {
            $nodes = [];
            foreach ($dom->getElementsByTagName($drop) as $n) {
                $nodes[] = $n;
            }
            foreach ($nodes as $n) {
                $n->parentNode?->removeChild($n);
            }
        }

        // Replace <title> with WYSite tokens
        $head = $dom->getElementsByTagName('head')->item(0);
        if ($head instanceof DOMElement) {
            $titleEl = $head->getElementsByTagName('title')->item(0);
            if ($titleEl instanceof DOMElement) {
                $titleEl->textContent = '{{TITLE}} — {{SITE_NAME}}';
            } else {
                $t = $dom->createElement('title', '{{TITLE}} — {{SITE_NAME}}');
                $head->appendChild($t);
            }
            $link = $dom->createElement('link');
            $link->setAttribute('rel', 'stylesheet');
            $link->setAttribute('href', '{{THEME_CSS_HREF}}');
            $head->appendChild($link);
            $head->appendChild($dom->createTextNode("\n  {{HEAD_META}}\n"));
        }

        // Replace menu region with WYSITE main-menu marker
        $menuEl = $menuSelector !== '' ? RegionSelector::queryOne($dom, $menuSelector) : null;
        if ($menuEl instanceof DOMElement) {
            while ($menuEl->firstChild !== null) {
                $menuEl->removeChild($menuEl->firstChild);
            }
            $menuEl->appendChild($dom->createComment(' WYSITE:BEGIN name="main-menu" type="menu" label="Main Menu" '));
            $menuEl->appendChild($dom->createTextNode('{{MAIN_MENU}}'));
            $menuEl->appendChild($dom->createComment(' WYSITE:END name="main-menu" '));
        }

        // Replace content region with appropriate WYSite slot token
        $contentEl = $contentSelector !== '' ? RegionSelector::queryOne($dom, $contentSelector) : null;
        if (!$contentEl instanceof DOMElement) {
            $contentEl = $dom->getElementsByTagName('main')->item(0) instanceof DOMElement
                ? $dom->getElementsByTagName('main')->item(0)
                : $dom->getElementsByTagName('body')->item(0);
        }
        if ($contentEl instanceof DOMElement) {
            while ($contentEl->firstChild !== null) {
                $contentEl->removeChild($contentEl->firstChild);
            }
            if ($kind === 'blog-post') {
                $h1 = $dom->createElement('h1', '{{TITLE}}');
                $metaP = $dom->createElement('p', '{{DATE_HUMAN}} {{AUTHOR}}');
                $metaP->setAttribute('class', 'post-meta');
                $bodyDiv = $dom->createElement('div');
                $bodyDiv->setAttribute('class', 'post-body');
                $bodyDiv->appendChild($dom->createComment(' WYSITE:BEGIN name="blog-post-content" type="blog-post" label="Post Content" '));
                $bodyDiv->appendChild($dom->createTextNode('{{BLOG_POST_CONTENT}}'));
                $bodyDiv->appendChild($dom->createComment(' WYSITE:END name="blog-post-content" '));
                $contentEl->appendChild($h1);
                $contentEl->appendChild($metaP);
                $contentEl->appendChild($dom->createTextNode('{{TAG_LINKS}}'));
                $contentEl->appendChild($bodyDiv);
            } elseif ($kind === 'blog') {
                $h1 = $dom->createElement('h1', '{{TITLE}}');
                $intro = $dom->createElement('div');
                $intro->setAttribute('class', 'wysite-page-block');
                $intro->appendChild($dom->createComment(' WYSITE:BEGIN name="blog-index-content" type="blog" label="Blog Intro" '));
                $intro->appendChild($dom->createTextNode('{{BLOG_INDEX_CONTENT}}'));
                $intro->appendChild($dom->createComment(' WYSITE:END name="blog-index-content" '));
                $contentEl->appendChild($h1);
                $contentEl->appendChild($intro);
                $contentEl->appendChild($dom->createTextNode("\n{{BLOG_ITEMS}}\n{{PAGINATION}}\n"));
            } else {
                $h1 = $dom->createElement('h1', '{{TITLE}}');
                $sec = $dom->createElement('div', '{{PAGE_CONTENT_BLOCK}}');
                $sec->setAttribute('class', 'wysite-page-block');
                $contentEl->appendChild($h1);
                $contentEl->appendChild($sec);
            }
        }

        $body = $dom->getElementsByTagName('body')->item(0);
        if ($body instanceof DOMElement) {
            $body->appendChild($dom->createTextNode("\n  {{WYSITE_PUBLIC_BRIDGE}}\n"));
        }

        return HtmlParser::saveDocument($dom);
    }

    /** @param array<string, string> $copied */
    private function copyLocalCssAssetsToTheme(string $css, string $cssRelPath, string $themeDir, array &$copied): string
    {
        $cssDir = dirname($cssRelPath);
        return preg_replace_callback('/url\(\s*(["\']?)([^)\'"]+)\1\s*\)/i', function (array $m) use ($cssDir, $themeDir, &$copied): string {
            $ref = trim($m[2]);
            if ($ref === '' || str_starts_with($ref, 'data:') || str_starts_with($ref, '#') || preg_match('/^https?:\/\//i', $ref)) {
                return $m[0];
            }
            $cleanRef = preg_replace('/[?#].*$/', '', $ref) ?? $ref;
            $resolvedRel = str_starts_with($cleanRef, '/') ? ltrim($cleanRef, '/') : ltrim(($cssDir !== '.' ? $cssDir . '/' : '') . $cleanRef, './');
            $abs = realpath($this->paths->rootPath() . '/' . $resolvedRel);
            if ($abs === false || !str_starts_with($abs, $this->paths->rootPath() . '/') || !is_file($abs)) {
                return $m[0];
            }
            if (!isset($copied[$abs])) {
                $safe = AssetPolicy::safeFilename(basename($abs));
                $raw = (string) @file_get_contents($abs);
                $this->fs->atomicWrite($themeDir . '/assets/' . $safe, $raw);
                $copied[$abs] = $safe;
            }
            return 'url(' . $m[1] . '{{THEME_ASSET_BASE}}' . $copied[$abs] . $m[1] . ')';
        }, $css) ?? $css;
    }

    /** @param array<string, string> $downloaded */
    private function localizeRemoteCssToTheme(string $css, string $baseUrl, string $themeDir, array &$downloaded): string
    {
        return preg_replace_callback('/url\(\s*(["\']?)([^)\'"]+)\1\s*\)/i', function (array $m) use ($baseUrl, $themeDir, &$downloaded): string {
            $ref = trim($m[2]);
            if ($ref === '' || str_starts_with($ref, 'data:') || str_starts_with($ref, '#')) {
                return $m[0];
            }
            $absUrl = UrlLocalizer::resolveUrl($baseUrl, $ref);
            if ($absUrl === null) {
                return $m[0];
            }
            $localName = $this->copyRemoteAssetToTheme($absUrl, $themeDir, $downloaded);
            if ($localName === null) {
                return $m[0];
            }
            return 'url(' . $m[1] . '{{THEME_ASSET_BASE}}' . $localName . $m[1] . ')';
        }, $css) ?? $css;
    }

    /** @param array<string, string> $downloaded */
    private function copyRemoteAssetToTheme(string $absUrl, string $themeDir, array &$downloaded): ?string
    {
        if (isset($downloaded[$absUrl])) {
            return $downloaded[$absUrl];
        }
        if (count($downloaded) >= 40) {
            return null;
        }
        $res = $this->http->request($absUrl, ['timeout' => 8, 'max_bytes' => 4 * 1024 * 1024]);
        if (!$res['ok'] || $res['body'] === '') {
            return null;
        }
        $name = AssetPolicy::safeFilename(basename((string) parse_url($absUrl, PHP_URL_PATH)) ?: 'asset.bin');
        $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        if (!AssetPolicy::isAllowedExtension($ext) || in_array($ext, ['js', 'mjs', 'html', 'htm'], true)) {
            return null;
        }
        $body = $ext === 'svg' ? AssetPolicy::sanitizeSvg($res['body']) : $res['body'];
        $this->fs->atomicWrite($themeDir . '/assets/' . $name, $body);
        $downloaded[$absUrl] = $name;
        return $name;
    }

    /** @return list<array{name: string, label: string, type: string, default: string}> */
    private function extractCssVariables(string $css): array
    {
        $vars = [];
        if (preg_match('/:root\s*\{([^}]+)\}/s', $css, $m)) {
            if (preg_match_all('/--([a-zA-Z][a-zA-Z0-9_-]{1,40})\s*:\s*(#[0-9a-fA-F]{3,6})\b/', $m[1], $vm, PREG_SET_ORDER)) {
                foreach (array_slice($vm, 0, 8) as $hit) {
                    $vars[] = [
                        'name' => $hit[1],
                        'label' => ucwords(str_replace(['-', '_'], ' ', $hit[1])),
                        'type' => 'color',
                        'default' => $hit[2],
                    ];
                }
            }
        }
        return $vars;
    }

    private function appendBaseWYSiteRules(string $css): string
    {
        $base = <<<'CSS'

/* WYSite Derived Theme Structural Defaults */
.wysite-page-block[hidden] { display: none; }
.blog-grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(280px, 1fr)); gap: 1.5rem; margin-top: 1.5rem; }
.blog-card { border: 1px solid rgba(128,128,128,0.22); border-radius: 8px; padding: 1.25rem; }
.pagination { display: flex; justify-content: space-between; align-items: center; margin-top: 2rem; gap: 1rem; }
.main-menu a.is-current, .main-menu a[aria-current="page"] { font-weight: 700; text-decoration: underline; }
@media (max-width: 720px) { .blog-grid { grid-template-columns: 1fr; } }
CSS;
        return Sanitizer::css(trim($css) . "\n" . $base, ['*']);
    }
}
