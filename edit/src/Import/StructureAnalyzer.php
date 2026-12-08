<?php
declare(strict_types=1);

namespace WYSite\Import;

use DOMDocument;
use DOMElement;
use WYSite\Html\HtmlParser;
use WYSite\Html\RegionSelector;
use WYSite\Security\Sanitizer;

/**
 * Two-pass streaming layout analyzer:
 * - Pass 1 streams EVERY page one DOM at a time to fingerprint top-level structure & cluster accurately
 *   (fixes legacy 400-page alphabetical slice bug!)
 * - Pass 2 samples evenly across each cluster to find shared chrome (menu, header, footer, sidebar)
 *   vs varying content regions, extract SiteIdentity, and build the content class inventory!
 */
final class StructureAnalyzer
{
    private const MAX_CLUSTER_SAMPLE = 12;

    /**
     * Analyze a list of local HTML files (abs_path + rel_path).
     *
     * @param list<array{path: string, abs_path: string}> $files
     * @return array{
     *   pages_total: int,
     *   identity: array<string, string>,
     *   clusters: list<array<string, mixed>>,
     *   content_inventory: array{classes: array<string, int>, tags: array<string, int>},
     *   sidebar_detected: bool
     * }
     */
    public function analyzeFiles(array $files): array
    {
        $clustersByFp = [];
        $titleSuffixes = [];
        $identity = [
            'site_name' => '',
            'tagline' => '',
            'language' => '',
            'logo' => '',
            'favicon' => '',
            'footer_html' => '',
        ];
        $sidebarDetected = false;

        // Pass 1: streaming fingerprint & identity sampling (1 DOM in memory at a time!)
        foreach ($files as $idx => $entry) {
            $raw = @file_get_contents($entry['abs_path']);
            if (!is_string($raw) || trim($raw) === '') {
                continue;
            }
            $dom = HtmlParser::parseDocument($raw);
            $kind = $this->classifyKind($dom, $entry['path']);
            $fp = $kind . '|' . $this->structuralFingerprint($dom);

            if (!isset($clustersByFp[$fp])) {
                $clustersByFp[$fp] = [
                    'id' => 'cluster-' . (count($clustersByFp) + 1),
                    'kind' => $kind,
                    'fingerprint' => $fp,
                    'pages' => [],
                    'sample' => [],
                ];
            }
            $clustersByFp[$fp]['pages'][] = $entry;

            // Collect site identity signals from first 15 pages
            if ($idx < 15) {
                $this->collectIdentity($dom, $identity, $titleSuffixes);
            }
        }

        // Derive site_name from common title suffix if og:site_name wasn't set
        if ($identity['site_name'] === '' && count($titleSuffixes) >= 2) {
            arsort($titleSuffixes);
            $topSuffix = array_key_first($titleSuffixes);
            if (is_string($topSuffix) && $titleSuffixes[$topSuffix] >= 2) {
                $identity['site_name'] = $topSuffix;
            }
        }

        // Pass 2: sample evenly across each cluster and detect menu/content/footer/sidebar selectors
        $clustersOut = [];
        $classCounts = [];
        $tagCounts = [];

        foreach ($clustersByFp as $cluster) {
            $allPages = $cluster['pages'];
            $count = count($allPages);
            $step = max(1, (int) floor($count / self::MAX_CLUSTER_SAMPLE));
            $sample = [];
            for ($i = 0; $i < $count && count($sample) < self::MAX_CLUSTER_SAMPLE; $i += $step) {
                $sample[] = $allPages[$i];
            }

            $menuVotes = [];
            $contentVotes = [];
            $footerHtmlSample = '';

            foreach ($sample as $sEntry) {
                $raw = @file_get_contents($sEntry['abs_path']);
                if (!is_string($raw)) {
                    continue;
                }
                $dom = HtmlParser::parseDocument($raw);

                $menuEl = $this->findMenuElement($dom);
                if ($menuEl instanceof DOMElement) {
                    $sel = RegionSelector::forElement($menuEl, $dom);
                    $menuVotes[$sel] = ($menuVotes[$sel] ?? 0) + 1;
                }

                $contentEl = $this->findContentElement($dom);
                if ($contentEl instanceof DOMElement) {
                    $sel = RegionSelector::forElement($contentEl, $dom);
                    $contentVotes[$sel] = ($contentVotes[$sel] ?? 0) + 1;
                    $this->tallyContentInventory($contentEl, $classCounts, $tagCounts);
                }

                if ($footerHtmlSample === '') {
                    $footerEl = $dom->getElementsByTagName('footer')->item(0);
                    if ($footerEl instanceof DOMElement) {
                        $footerHtmlSample = Sanitizer::html(HtmlParser::innerHtml($footerEl));
                    }
                }
                if ($dom->getElementsByTagName('aside')->length > 0) {
                    $sidebarDetected = true;
                }
            }

            if ($identity['footer_html'] === '' && $footerHtmlSample !== '') {
                $identity['footer_html'] = $footerHtmlSample;
            }

            arsort($menuVotes);
            arsort($contentVotes);
            $bestMenu = is_string(array_key_first($menuVotes)) ? (string) array_key_first($menuVotes) : 'nav';
            $bestContent = is_string(array_key_first($contentVotes)) ? (string) array_key_first($contentVotes) : 'main';

            $sampleCount = max(1, count($sample));
            $menuConf = round(($menuVotes[$bestMenu] ?? 0) / $sampleCount, 2);
            $contentConf = round(($contentVotes[$bestContent] ?? 0) / $sampleCount, 2);

            // Verify match counts across cluster pages (streaming)
            $menuMatches = 0;
            $contentMatches = 0;
            $needsAttention = [];
            foreach ($allPages as $pEntry) {
                $raw = @file_get_contents($pEntry['abs_path']);
                if (!is_string($raw)) {
                    continue;
                }
                $dom = HtmlParser::parseDocument($raw);
                $mOk = $bestMenu !== '' && RegionSelector::queryOne($dom, $bestMenu) instanceof DOMElement;
                $cOk = $bestContent !== '' && RegionSelector::queryOne($dom, $bestContent) instanceof DOMElement;
                if ($mOk) {
                    $menuMatches++;
                }
                if ($cOk) {
                    $contentMatches++;
                } else {
                    $needsAttention[] = $pEntry['path'];
                }
            }

            $clustersOut[] = [
                'id' => $cluster['id'],
                'kind' => $cluster['kind'],
                'count' => $count,
                'sample_path' => $allPages[0]['path'],
                'pages' => array_column($allPages, 'path'),
                'menu_selector' => $bestMenu,
                'menu_confidence' => $menuConf,
                'menu_matches' => $menuMatches,
                'content_selector' => $bestContent,
                'content_confidence' => $contentConf,
                'content_matches' => $contentMatches,
                'needs_attention' => $needsAttention,
            ];
        }

        arsort($classCounts);
        arsort($tagCounts);

        return [
            'pages_total' => count($files),
            'identity' => $identity,
            'clusters' => $clustersOut,
            'content_inventory' => [
                'classes' => array_slice($classCounts, 0, 40, true),
                'tags' => array_slice($tagCounts, 0, 25, true),
            ],
            'sidebar_detected' => $sidebarDetected,
        ];
    }

    private function classifyKind(DOMDocument $dom, string $relPath): string
    {
        if ($relPath === 'index.html' || $relPath === 'index.htm') {
            return 'home';
        }
        if (preg_match('#^(?:blog|category|tag|archive)/#i', $relPath)) {
            return 'blog';
        }
        $body = $dom->getElementsByTagName('body')->item(0);
        if ($body instanceof DOMElement) {
            $cls = ' ' . strtolower($body->getAttribute('class')) . ' ';
            if (str_contains($cls, ' single-post ') || str_contains($cls, ' single ')) {
                return 'blog-post';
            }
        }
        foreach ($dom->getElementsByTagName('meta') as $m) {
            if ($m instanceof DOMElement) {
                $prop = strtolower($m->getAttribute('property'));
                if ($prop === 'article:published_time' || ($prop === 'og:type' && strtolower($m->getAttribute('content')) === 'article')) {
                    return 'blog-post';
                }
            }
        }
        return 'page';
    }

    private function structuralFingerprint(DOMDocument $dom): string
    {
        $body = $dom->getElementsByTagName('body')->item(0);
        if (!$body instanceof DOMElement) {
            return 'empty';
        }
        $sig = [];
        foreach ($body->childNodes as $c) {
            if ($c instanceof DOMElement) {
                $tag = strtolower($c->tagName);
                if (in_array($tag, ['script', 'style', 'noscript'], true)) {
                    continue;
                }
                $role = strtolower($c->getAttribute('role'));
                $sig[] = $role !== '' ? ($tag . '[' . $role . ']') : $tag;
            }
        }
        return implode('+', array_slice($sig, 0, 10));
    }

    private function findMenuElement(DOMDocument $dom): ?DOMElement
    {
        $candidates = [
            'header nav ul', 'nav.main-nav ul', 'nav[role="navigation"] ul',
            '.main-menu', 'header nav', 'nav ul', 'nav',
        ];
        foreach ($candidates as $sel) {
            $el = RegionSelector::queryOne($dom, $sel);
            if ($el instanceof DOMElement && $el->getElementsByTagName('a')->length >= 2) {
                return $el;
            }
        }
        return null;
    }

    private function findContentElement(DOMDocument $dom): ?DOMElement
    {
        $candidates = [
            '.entry-content', '.wp-block-post-content', 'article .post-content',
            '[itemprop="articleBody"]', 'main article', 'main', '[role="main"]',
            '#content', '#main', '.site-content', 'article',
        ];
        foreach ($candidates as $sel) {
            $el = RegionSelector::queryOne($dom, $sel);
            if ($el instanceof DOMElement && mb_strlen(trim($el->textContent), 'UTF-8') >= 30) {
                return $el;
            }
        }
        return $dom->getElementsByTagName('body')->item(0) instanceof DOMElement
            ? $dom->getElementsByTagName('body')->item(0)
            : null;
    }

    /**
     * @param array<string, string> $identity
     * @param array<string, int> $titleSuffixes
     */
    private function collectIdentity(DOMDocument $dom, array &$identity, array &$titleSuffixes): void
    {
        if ($identity['language'] === '') {
            $lang = trim((string) $dom->documentElement?->getAttribute('lang'));
            if ($lang !== '') {
                $identity['language'] = $lang;
            }
        }

        foreach ($dom->getElementsByTagName('meta') as $m) {
            if (!$m instanceof DOMElement) {
                continue;
            }
            $prop = strtolower(trim($m->getAttribute('property') ?: $m->getAttribute('name')));
            $val = trim($m->getAttribute('content'));
            if ($val === '') {
                continue;
            }
            if ($prop === 'og:site_name' && $identity['site_name'] === '') {
                $identity['site_name'] = $val;
            }
        }

        $titleEl = $dom->getElementsByTagName('title')->item(0);
        if ($titleEl instanceof DOMElement) {
            $t = trim($titleEl->textContent);
            if (preg_match('/(?:\||—|–|-)\s*([^|—–-]{2,60})$/u', $t, $sm)) {
                $suf = trim($sm[1]);
                $titleSuffixes[$suf] = ($titleSuffixes[$suf] ?? 0) + 1;
            }
        }

        if ($identity['tagline'] === '') {
            $desc = RegionSelector::queryOne($dom, '.site-description, .site-tagline');
            if ($desc instanceof DOMElement) {
                $identity['tagline'] = trim($desc->textContent);
            }
        }

        if ($identity['logo'] === '') {
            $logoImg = RegionSelector::queryOne($dom, 'img.custom-logo, .site-logo img, header .logo img, header a img');
            if ($logoImg instanceof DOMElement) {
                $src = trim($logoImg->getAttribute('src'));
                if ($src !== '' && !str_starts_with($src, 'data:')) {
                    $identity['logo'] = ltrim($src, './');
                }
            }
        }

        if ($identity['favicon'] === '') {
            foreach ($dom->getElementsByTagName('link') as $l) {
                if ($l instanceof DOMElement && str_contains(strtolower($l->getAttribute('rel')), 'icon')) {
                    $href = trim($l->getAttribute('href'));
                    if ($href !== '') {
                        $identity['favicon'] = ltrim($href, './');
                        break;
                    }
                }
            }
        }
    }

    /**
     * @param array<string, int> $classCounts
     * @param array<string, int> $tagCounts
     */
    private function tallyContentInventory(DOMElement $root, array &$classCounts, array &$tagCounts): void
    {
        foreach ($root->getElementsByTagName('*') as $el) {
            if (!$el instanceof DOMElement) {
                continue;
            }
            $tag = strtolower($el->tagName);
            $tagCounts[$tag] = ($tagCounts[$tag] ?? 0) + 1;
            $clsAttr = trim($el->getAttribute('class'));
            if ($clsAttr !== '') {
                foreach (preg_split('/\s+/', $clsAttr) ?: [] as $cls) {
                    if ($cls !== '' && preg_match('/^[a-zA-Z][a-zA-Z0-9_-]{1,50}$/', $cls)) {
                        $classCounts[$cls] = ($classCounts[$cls] ?? 0) + 1;
                    }
                }
            }
        }
    }
}
