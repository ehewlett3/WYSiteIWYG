<?php
declare(strict_types=1);

namespace WYSite\Themes;

use DOMElement;
use RuntimeException;
use WYSite\Html\HtmlParser;
use WYSite\Html\UrlCanonicalizer;
use WYSite\Html\UrlLocalizer;
use WYSite\Import\HttpClient;
use WYSite\Import\StructureAnalyzer;
use WYSite\Storage\Filesystem;

/**
 * One-step "Copy another site's look":
 * Fetches the start URL + up to 4 varied same-site pages (SSRF-safe!), analyzes them in memory
 * with StructureAnalyzer, builds a self-contained theme via ThemeImporter, and reports any
 * low-confidence regions (< 0.75) for optional manual refinement.
 */
final class ThemeCopier
{
    public function __construct(
        private readonly Filesystem $fs,
        private readonly HttpClient $http,
        private readonly StructureAnalyzer $analyzer,
        private readonly ThemeImporter $importer,
        private readonly string $storageDir,
    ) {}

    /**
     * @return array{theme_id: string, pages_sampled: int, low_confidence: list<array{kind: string, role: string, confidence: float}>}
     */
    public function copyFromUrl(string $startUrl, string $themeName): array
    {
        $startUrl = trim($startUrl);
        if (!preg_match('/^https?:\/\//i', $startUrl)) {
            throw new RuntimeException('Please enter a valid http:// or https:// URL.');
        }

        $homeRes = $this->http->request($startUrl, ['timeout' => 15, 'max_bytes' => 4 * 1024 * 1024]);
        if (!$homeRes['ok'] || trim($homeRes['body']) === '') {
            throw new RuntimeException('Unable to fetch ' . $startUrl . ' (' . $homeRes['error'] . ').');
        }

        $finalStart = $homeRes['final_url'] ?: $startUrl;
        $fetched = [$finalStart => $homeRes['body']];

        // Pick up to 4 varied internal links (e.g. a shallow page, a deep post, a /blog/ index)
        $dom = HtmlParser::parseDocument($homeRes['body']);
        $candidates = [];
        foreach ($dom->getElementsByTagName('a') as $a) {
            if (!$a instanceof DOMElement) {
                continue;
            }
            $href = trim($a->getAttribute('href'));
            $abs = $href !== '' ? UrlLocalizer::resolveUrl($finalStart, $href) : null;
            if ($abs === null || !UrlCanonicalizer::sameSite($finalStart, $abs)) {
                continue;
            }
            $path = (string) parse_url($abs, PHP_URL_PATH);
            if ($path === '' || $path === '/' || preg_match('/\.(?:jpg|jpeg|png|gif|webp|pdf|zip|xml|css|js)$/i', $path)) {
                continue;
            }
            $candidates[$abs] = substr_count(trim($path, '/'), '/');
        }

        $toFetch = array_slice(array_keys($candidates), 0, 4);
        if ($toFetch !== []) {
            $batch = $this->http->fetchBatch($toFetch, 12, 4 * 1024 * 1024);
            foreach ($batch as $u => $r) {
                if ($r['ok'] && str_contains(strtolower($r['content_type'] ?: 'text/html'), 'html')) {
                    $fetched[$r['final_url'] ?: $u] = $r['body'];
                }
            }
        }

        // Write temporary sample files in private storage so StructureAnalyzer can analyze them cleanly
        $tmpDir = rtrim($this->storageDir, '/') . '/import-samples/copy-' . bin2hex(random_bytes(4));
        $this->fs->ensureDirectory($tmpDir, true);
        $files = [];
        $urlByPath = [];
        $htmlByPath = [];
        $idx = 0;

        try {
            foreach ($fetched as $url => $html) {
                $rel = $idx === 0 ? 'index.html' : ('sample-' . $idx . '/index.html');
                $abs = $tmpDir . '/' . $rel;
                $this->fs->atomicWrite($abs, $html, 0600, true);
                $files[] = ['path' => $rel, 'abs_path' => $abs];
                $urlByPath[$rel] = $url;
                $htmlByPath[$rel] = $html;
                $idx++;
            }

            $analysis = $this->analyzer->analyzeFiles($files);
            $samples = [];
            $lowConfidence = [];

            foreach ($analysis['clusters'] as $c) {
                $sp = (string) $c['sample_path'];
                $samples[] = [
                    'url' => $urlByPath[$sp] ?? $finalStart,
                    'html' => $htmlByPath[$sp] ?? $homeRes['body'],
                    'kind' => (string) $c['kind'],
                    'menu_selector' => (string) $c['menu_selector'],
                    'content_selector' => (string) $c['content_selector'],
                ];
                if ((float) ($c['menu_confidence'] ?? 0) < 0.75) {
                    $lowConfidence[] = ['kind' => (string) $c['kind'], 'role' => 'menu', 'confidence' => (float) $c['menu_confidence']];
                }
                if ((float) ($c['content_confidence'] ?? 0) < 0.75) {
                    $lowConfidence[] = ['kind' => (string) $c['kind'], 'role' => 'content', 'confidence' => (float) $c['content_confidence']];
                }
            }

            $themeId = $this->importer->buildThemeFromRemoteSamples($themeName, $finalStart, $samples);

            return [
                'theme_id' => $themeId,
                'pages_sampled' => count($fetched),
                'low_confidence' => $lowConfidence,
            ];
        } finally {
            // Clean up temp sample directory
            foreach ($files as $f) {
                @unlink($f['abs_path']);
                @rmdir(dirname($f['abs_path']));
            }
            @rmdir($tmpDir);
        }
    }
}
