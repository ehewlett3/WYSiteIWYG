<?php
declare(strict_types=1);

namespace WYSiteIWYG;

/**
 * THM-5: what the AI designer is told about the site being themed, and the
 * "Restyle my current site" sample. Everything here is read from this site's
 * own files; nothing is fetched.
 */
final class AiThemeContext
{
    private const CONTENT_BLOCK_CHARS = 1500;

    /** @param callable(): ?ImportMap $importMap the Import map (null/unanalysed when there is none) */
    public function __construct(
        private string $rootPath,
        private BlockRepository $repository,
        private SiteSettings $settings,
        private ThemeManager $themes,
        private ExternalSiteImporter $importer,
        private $importMap
    ) {
    }

    /**
     * @return array{inventory:array, menu:array{items:int,depth:int}, logo:bool, content_block:string}
     */
    public function context(): array
    {
        $map = $this->map();
        $inventory = (array) ($map['inventory'] ?? []);
        $classes = (array) ($inventory['classes'] ?? []);
        arsort($classes);
        $tags = (array) ($inventory['tags'] ?? []);
        arsort($tags);
        $pages = $this->repository->listPages();

        return [
            'inventory' => ['classes' => array_slice($classes, 0, 40, true), 'tags' => array_slice($tags, 0, 30, true)],
            'menu' => $this->menuShape($pages),
            'logo' => trim((string) $this->settings->get('logo')) !== '',
            'content_block' => $this->contentBlock($pages),
        ];
    }

    /**
     * The site's own outline and CSS as a design sample: the imported site's
     * largest layout when there is one, else the live home page and the active
     * theme's stylesheet.
     *
     * @return array{url:string, html:string, css:string}|null
     */
    public function restyleSample(): ?array
    {
        $map = $this->map();
        $html = '';
        $base = '';
        $cluster = $map['clusters'][0] ?? null;
        if (is_array($cluster) && !empty($cluster['representative'])) {
            $html = $this->importer->importedPageHtml((string) $cluster['representative']);
            $base = (string) $cluster['representative'];
        }
        if ($html === '' && is_file($this->rootPath . '/index.html')) {
            $html = (string) file_get_contents($this->rootPath . '/index.html');
            $base = 'index.html';
        }
        if ($html === '') {
            return null;
        }

        $css = '';
        $dom = HtmlDocument::parse($html);
        $count = 0;
        foreach ($dom->getElementsByTagName('link') as $link) {
            if ($count >= 6 || !str_contains(' ' . strtolower($link->getAttribute('rel')) . ' ', ' stylesheet ')) {
                continue;
            }
            $file = $this->localFile($link->getAttribute('href'), $base);
            if ($file !== null && strlen($css) < 400_000) {
                $css .= "\n" . (string) file_get_contents($file);
                $count++;
            }
        }
        foreach ($dom->getElementsByTagName('style') as $style) {
            $css .= "\n" . $style->textContent;
        }
        if (trim($css) === '') {
            $themeCss = $this->rootPath . '/assets/site.css';
            $css = is_file($themeCss) ? (string) file_get_contents($themeCss) : '';
        }

        return ['url' => 'this site (its current look)', 'html' => $html, 'css' => $css];
    }

    private function map(): array
    {
        $map = ($this->importMap)();

        return $map instanceof ImportMap ? ($map->load() ?? []) : [];
    }

    private function localFile(string $href, string $basePath): ?string
    {
        $href = (string) preg_replace('/[?#].*$/', '', trim($href));
        if ($href === '' || preg_match('#^(https?:)?//#i', $href) === 1) {
            return null;
        }
        $relative = str_starts_with($href, '/') ? ltrim($href, '/') : (str_contains($basePath, '/') ? dirname($basePath) . '/' : '') . $href;
        $parts = [];
        foreach (explode('/', $relative) as $part) {
            if ($part === '..') {
                array_pop($parts);
            } elseif ($part !== '' && $part !== '.') {
                $parts[] = $part;
            }
        }
        $relative = implode('/', $parts);
        $file = $this->rootPath . '/' . $relative;

        return $relative !== '' && !str_starts_with($relative, 'edit/') && preg_match('/\.css$/i', $relative) === 1 && is_file($file) ? $file : null;
    }

    /** @return array{items:int, depth:int} the shape of the main menu on the first page that has one */
    private function menuShape(array $pages): array
    {
        foreach (array_slice($pages, 0, 5) as $page) {
            $file = $this->rootPath . '/' . $page['path'];
            $html = is_file($file) ? (string) file_get_contents($file) : '';
            if (!str_contains($html, 'main-menu')) {
                continue;
            }
            $dom = HtmlDocument::parse($html);
            $xpath = new \DOMXPath($dom);
            $list = $xpath->query("//ul[contains(concat(' ', normalize-space(@class), ' '), ' main-menu ')]")->item(0);
            if ($list instanceof \DOMElement) {
                $depth = 1;
                foreach ($xpath->query('.//li', $list) ?: [] as $li) {
                    $level = 0;
                    for ($node = $li; $node instanceof \DOMElement && $node !== $list; $node = $node->parentNode) {
                        $level += $node->nodeName === 'ul' ? 1 : 0;
                    }
                    $depth = max($depth, $level + 1);
                }

                return ['items' => (int) ($xpath->evaluate('count(.//li)', $list)), 'depth' => $depth];
            }
        }

        return ['items' => 0, 'depth' => 0];
    }

    /** One real content block (HTML), truncated, from the first managed page that has enough text. */
    private function contentBlock(array $pages): string
    {
        foreach ($pages as $page) {
            if (!in_array($page['kind'], ['page', 'blog-post', 'home'], true)) {
                continue;
            }
            try {
                $blocks = $this->repository->getPage((string) $page['path'])['blocks'] ?? [];
            } catch (\Throwable) {
                continue;
            }
            foreach ($blocks as $block) {
                $html = trim((string) ($block['content'] ?? ''));
                if (strlen(strip_tags($html)) >= 120) {
                    return mb_strimwidth($html, 0, self::CONTENT_BLOCK_CHARS, '…');
                }
            }
        }

        return '';
    }
}
