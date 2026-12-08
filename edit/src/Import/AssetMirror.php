<?php
declare(strict_types=1);

namespace WYSite\Import;

use WYSite\Html\UrlCanonicalizer;
use WYSite\Html\UrlLocalizer;
use WYSite\Security\AssetPolicy;
use WYSite\Security\Sanitizer;
use WYSite\Storage\Filesystem;
use WYSite\Storage\JsonStore;
use WYSite\Storage\SettingsStore;
use WYSite\Storage\SitePath;

/**
 * Deduplicating, content-hashed asset mirror:
 * - One file per resource (canonical URL aliases + SHA-256 content dedupe)
 * - WordPress image variant collapsing (`largest` mode: 1 file per photo instead of 5!)
 * - Same-folder WordPress reuse (`wp-content/uploads/` referenced in place, zero copying!)
 * - Consolidates podcast audio into /assets/media/podcast/<file> regardless of source host (e.g. S3)
 * - Parallel streaming downloads via HttpClient::downloadBatchToFiles() with disk & byte-budget guards
 * - Single batched flush() per job tick (eliminating disk thrashing!)
 */
final class AssetMirror
{
    private const AUDIO_EXTS = ['mp3', 'm4a', 'ogg', 'oga', 'opus', 'wav', 'flac', 'aac'];

    /** @var array{urls: array<string, string>, hashes: array<string, string>, legacy_redirects: array<string, string>} */
    private array $index;
    private bool $dirty = false;
    private readonly string $indexFile;
    private int $runBytesDownloaded = 0;

    public function __construct(
        private readonly Filesystem $fs,
        private readonly JsonStore $store,
        private readonly SitePath $paths,
        private readonly SettingsStore $settings,
        private readonly HttpClient $http,
        string $storageDir,
    ) {
        $this->indexFile = rtrim($storageDir, '/') . '/asset-index.local.json';
        $raw = $this->store->read($this->indexFile, []);
        $this->index = [
            'urls' => is_array($raw['urls'] ?? null) ? $raw['urls'] : [],
            'hashes' => is_array($raw['hashes'] ?? null) ? $raw['hashes'] : [],
            'legacy_redirects' => is_array($raw['legacy_redirects'] ?? null) ? $raw['legacy_redirects'] : [],
        ];
    }

    public function resetRunBudget(): void
    {
        $this->runBytesDownloaded = 0;
    }

    public function runBytesDownloaded(): int
    {
        return $this->runBytesDownloaded;
    }

    /** @return array<string, string> oldPath => localAssetPath */
    public function legacyRedirects(): array
    {
        return $this->index['legacy_redirects'];
    }

    public function flush(): void
    {
        if (!$this->dirty) {
            return;
        }
        $this->store->write($this->indexFile, $this->index);
        $this->dirty = false;
    }

    /**
     * Look up an already-mirrored asset (or a same-folder WordPress upload on disk!).
     */
    public function lookup(string $url, ?string $sourceApex = null): ?string
    {
        $key = UrlCanonicalizer::key($url, $sourceApex, true);
        if (isset($this->index['urls'][$key])) {
            $rel = $this->index['urls'][$key];
            if (is_file($this->paths->rootPath() . '/' . $rel)) {
                return $rel;
            }
        }

        // Check WordPress unsuffixed canonical alias in `largest` mode
        if ($this->settings->get('import_image_variants', 'largest') === 'largest') {
            $origUrl = UrlCanonicalizer::stripWordPressImageSuffix($url);
            if ($origUrl !== $url) {
                $origKey = UrlCanonicalizer::key($origUrl, $sourceApex, true);
                if (isset($this->index['urls'][$origKey]) && is_file($this->paths->rootPath() . '/' . $this->index['urls'][$origKey])) {
                    $this->index['urls'][$key] = $this->index['urls'][$origKey];
                    $this->dirty = true;
                    return $this->index['urls'][$origKey];
                }
            }
        }

        // Same-folder WordPress upload detection: reuse wp-content/uploads/... in place!
        $localWp = $this->detectLocalWordPressUpload($url, $sourceApex);
        if ($localWp !== null) {
            $this->index['urls'][$key] = $localWp;
            $this->dirty = true;
            return $localWp;
        }

        return null;
    }

    /**
     * Record that $aliasUrl maps to the same local file as $localRelPath.
     */
    public function registerAlias(string $aliasUrl, string $localRelPath, ?string $sourceApex = null): void
    {
        $key = UrlCanonicalizer::key($aliasUrl, $sourceApex, true);
        if (($this->index['urls'][$key] ?? '') !== $localRelPath) {
            $this->index['urls'][$key] = $localRelPath;
            $this->dirty = true;
        }
    }

    /**
     * Mirror a batch of remote asset URLs concurrently, deduplicating by canonical URL and SHA-256 hash.
     *
     * @param list<string> $urls
     * @param array<string, list<string>> $aliasGroups primaryUrl => [siblingVariantUrls...]
     * @return array{
     *   mapped: array<string, string>,
     *   missing_permanent: list<string>,
     *   failed_transient: list<string>,
     *   downloaded: int,
     *   reused: int,
     *   bytes: int,
     *   budget_exhausted: bool,
     *   deferred: list<string>
     * }
     * `deferred` lists URLs that were not fetched (or were cut off) because $deadline passed: a caller that
     * keeps its own cursor can retry them in a later tick instead of keeping the remote URL for good.
     */
    public function mirrorBatch(
        array $urls,
        ?string $sourceApex = null,
        array $aliasGroups = [],
        ?float $deadline = null,
        bool $allowScripts = false
    ): array {
        AssetPolicy::ensureAssetsHtaccess($this->fs, $this->paths->rootPath());

        $mapped = [];
        $missingPermanent = [];
        $failedTransient = [];
        $downloaded = 0;
        $reused = 0;
        $bytesAdded = 0;
        $budgetExhausted = false;

        $budgetBytes = max(50, (int) $this->settings->get('import_byte_budget_mb', 2048)) * 1024 * 1024;
        $minFreeBytes = 256 * 1024 * 1024;

        $toDownload = [];
        $tmpDestMap = [];

        foreach (array_unique($urls) as $rawUrl) {
            $url = UrlCanonicalizer::unproxyCdn(trim($rawUrl));
            if ($url === '' || !preg_match('/^https?:\/\//i', $url)) {
                continue;
            }
            $ext = strtolower(pathinfo((string) parse_url($url, PHP_URL_PATH), PATHINFO_EXTENSION));
            if (!$allowScripts && in_array($ext, ['js', 'mjs'], true)) {
                continue;
            }

            $existing = $this->lookup($url, $sourceApex);
            if ($existing !== null) {
                $mapped[$rawUrl] = $existing;
                $mapped[$url] = $existing;
                foreach ($aliasGroups[$rawUrl] ?? [] as $alias) {
                    $this->registerAlias($alias, $existing, $sourceApex);
                    $mapped[$alias] = $existing;
                }
                $reused++;
                continue;
            }

            if ($this->runBytesDownloaded >= $budgetBytes) {
                $budgetExhausted = true;
                break;
            }
            $free = @disk_free_space($this->paths->rootPath());
            if (is_float($free) && $free < $minFreeBytes) {
                $budgetExhausted = true;
                break;
            }

            $tmpDir = $this->paths->editPath() . '/storage/tmp-dl';
            $this->fs->ensureDirectory($tmpDir, true);
            $tmpFile = $tmpDir . '/dl-' . bin2hex(random_bytes(8));
            $toDownload[$url] = $rawUrl;
            $tmpDestMap[$url] = $tmpFile;
        }

        $deferred = [];
        if ($tmpDestMap !== []) {
            $results = $this->http->downloadBatchToFiles($tmpDestMap, 25, 512 * 1024 * 1024, $deadline);
            $deadlinePassed = $deadline !== null && microtime(true) >= $deadline;
            foreach ($toDownload as $url => $rawUrl) {
                if (!isset($results[$url])) {
                    $deferred[] = $rawUrl; // never started: the deadline came first
                }
            }

            foreach ($results as $url => $res) {
                $rawUrl = $toDownload[$url] ?? $url;
                $tmpFile = $tmpDestMap[$url];

                if (!$res['ok'] || !is_file($tmpFile)) {
                    if (is_file($tmpFile)) {
                        @unlink($tmpFile);
                    }
                    $status = (int) ($res['status'] ?? 0);
                    if (in_array($status, [404, 410], true)) {
                        $missingPermanent[] = $rawUrl;
                    } else {
                        $failedTransient[] = $rawUrl;
                        if ($deadlinePassed && $status === 0) {
                            $deferred[] = $rawUrl; // most likely cut off by the deadline
                        }
                    }
                    continue;
                }

                $size = (int) (@filesize($tmpFile) ?: 0);
                if ($size === 0) {
                    @unlink($tmpFile);
                    continue;
                }

                $finalUrl = (string) ($res['final_url'] ?: $url);
                $ext = $this->inferExtension($finalUrl, (string) ($res['content_type'] ?? ''));

                // Sanitize SVG/XML/CSS before hashing & storing
                if ($ext === 'svg') {
                    $raw = (string) @file_get_contents($tmpFile);
                    @file_put_contents($tmpFile, AssetPolicy::sanitizeSvg($raw));
                    $size = (int) (@filesize($tmpFile) ?: 0);
                } elseif ($ext === 'xml') {
                    $raw = (string) @file_get_contents($tmpFile);
                    @file_put_contents($tmpFile, AssetPolicy::sanitizeXml($raw));
                    $size = (int) (@filesize($tmpFile) ?: 0);
                } elseif ($ext === 'css') {
                    $raw = (string) @file_get_contents($tmpFile);
                    $cleanCss = Sanitizer::css($raw, ['*']);
                    @file_put_contents($tmpFile, $cleanCss);
                    $size = (int) (@filesize($tmpFile) ?: 0);
                }

                $sha = @hash_file('sha256', $tmpFile);
                $keyOrig = UrlCanonicalizer::key($url, $sourceApex, true);
                $keyFinal = UrlCanonicalizer::key($finalUrl, $sourceApex, true);

                // Content-hash deduplication: if an identical file already exists on disk, reuse it!
                if (is_string($sha) && isset($this->index['hashes'][$sha])) {
                    $dupRel = $this->index['hashes'][$sha];
                    if (is_file($this->paths->rootPath() . '/' . $dupRel)) {
                        @unlink($tmpFile);
                        $this->index['urls'][$keyOrig] = $dupRel;
                        $this->index['urls'][$keyFinal] = $dupRel;
                        $this->dirty = true;
                        $mapped[$rawUrl] = $dupRel;
                        $mapped[$url] = $dupRel;
                        foreach ($aliasGroups[$rawUrl] ?? [] as $alias) {
                            $this->registerAlias($alias, $dupRel, $sourceApex);
                            $mapped[$alias] = $dupRel;
                        }
                        $reused++;
                        continue;
                    }
                }

                $targetRel = $this->chooseTargetRelativePath($finalUrl, $ext, $sha ?: bin2hex(random_bytes(4)));
                $targetAbs = $this->paths->resolveAsset($targetRel, false);
                $this->fs->ensureDirectory(dirname($targetAbs));

                // Avoid overwriting a different file at the same path
                if (is_file($targetAbs) && is_string($sha)) {
                    $existingSha = @hash_file('sha256', $targetAbs);
                    if ($existingSha !== $sha) {
                        $info = pathinfo($targetRel);
                        $dir = ($info['dirname'] ?? '.') === '.' ? '' : ($info['dirname'] . '/');
                        $targetRel = $dir . $info['filename'] . '-' . substr($sha, 0, 8) . (isset($info['extension']) ? '.' . $info['extension'] : '');
                        $targetAbs = $this->paths->resolveAsset($targetRel, false);
                    }
                }

                if (!@rename($tmpFile, $targetAbs)) {
                    $contents = @file_get_contents($tmpFile);
                    @unlink($tmpFile);
                    if (is_string($contents)) {
                        $this->fs->atomicWrite($targetAbs, $contents);
                    }
                } else {
                    @chmod($targetAbs, $this->fs->publicFileMode());
                }

                // Rewrite CSS sub-urls after placing
                if ($ext === 'css') {
                    $cssRaw = @file_get_contents($targetAbs);
                    if (is_string($cssRaw)) {
                        $this->rewriteCssAssets($targetRel, $targetAbs, $cssRaw, $finalUrl, $sourceApex, $deadline);
                    }
                }

                // Record the old address of audio consolidated into assets/media/podcast/ (old feed items and
                // podcast apps keep requesting it): only addresses on the imported site itself can be redirected.
                if (in_array($ext, self::AUDIO_EXTS, true) && $sourceApex !== null && $sourceApex !== '') {
                    foreach (array_unique([$url, $finalUrl]) as $srcUrl) {
                        $srcHost = UrlCanonicalizer::stripWww(strtolower((string) parse_url($srcUrl, PHP_URL_HOST)));
                        $srcPath = ltrim(rawurldecode((string) parse_url($srcUrl, PHP_URL_PATH)), '/');
                        if ($srcHost === UrlCanonicalizer::stripWww(strtolower($sourceApex)) && $srcPath !== '' && $srcPath !== $targetRel) {
                            $this->index['legacy_redirects'][$srcPath] = $targetRel;
                        }
                    }
                }

                $this->index['urls'][$keyOrig] = $targetRel;
                $this->index['urls'][$keyFinal] = $targetRel;
                if (is_string($sha)) {
                    $this->index['hashes'][$sha] = $targetRel;
                }
                $this->dirty = true;

                $mapped[$rawUrl] = $targetRel;
                $mapped[$url] = $targetRel;
                foreach ($aliasGroups[$rawUrl] ?? [] as $alias) {
                    $this->registerAlias($alias, $targetRel, $sourceApex);
                    $mapped[$alias] = $targetRel;
                }

                $downloaded++;
                $bytesAdded += $size;
                $this->runBytesDownloaded += $size;
            }
        }

        return [
            'mapped' => $mapped,
            'missing_permanent' => $missingPermanent,
            'failed_transient' => $failedTransient,
            'downloaded' => $downloaded,
            'reused' => $reused,
            'bytes' => $bytesAdded,
            'budget_exhausted' => $budgetExhausted,
            'deferred' => $deferred,
        ];
    }

    /**
     * Mirror CSS url(...) dependencies (fonts, background images) referenced by a downloaded stylesheet
     * and localize them relative to the CSS file's own folder.
     */
    private function rewriteCssAssets(string $cssRel, string $cssAbs, string $cssRaw, string $remoteCssUrl, ?string $sourceApex, ?float $deadline): void
    {
        if (!preg_match_all('/url\(\s*(["\']?)([^)\'"]+)\1\s*\)/i', $cssRaw, $m)) {
            return;
        }
        $subUrls = [];
        $refToAbs = [];
        foreach ($m[2] as $ref) {
            $refTrim = trim($ref);
            if ($refTrim === '' || str_starts_with($refTrim, 'data:') || str_starts_with($refTrim, '#')) {
                continue;
            }
            $resolved = UrlLocalizer::resolveUrl($remoteCssUrl, $refTrim);
            if ($resolved !== null && preg_match('/^https?:\/\//i', $resolved)) {
                $subUrls[] = $resolved;
                $refToAbs[$refTrim] = $resolved;
            }
        }
        if ($subUrls === []) {
            return;
        }

        // Only mirror fonts/images (avoid infinite CSS-on-CSS recursion)
        $subRes = $this->mirrorBatch(array_slice(array_unique($subUrls), 0, 40), $sourceApex, [], $deadline, false);
        $prefix = UrlLocalizer::relativePrefix($cssRel, 'folder');

        $rewritten = preg_replace_callback('/url\(\s*(["\']?)([^)\'"]+)\1\s*\)/i', static function (array $hit) use ($refToAbs, $subRes, $prefix): string {
            $ref = trim($hit[2]);
            $abs = $refToAbs[$ref] ?? null;
            if ($abs !== null && isset($subRes['mapped'][$abs])) {
                $localRel = $subRes['mapped'][$abs];
                $relFromCss = ($prefix === './' ? '' : $prefix) . ltrim($localRel, '/');
                return 'url(' . $hit[1] . $relFromCss . $hit[1] . ')';
            }
            return $hit[0];
        }, $cssRaw) ?? $cssRaw;

        if ($rewritten !== $cssRaw) {
            $this->fs->atomicWrite($cssAbs, $rewritten);
        }
    }

    private function detectLocalWordPressUpload(string $url, ?string $sourceApex): ?string
    {
        $path = ltrim((string) parse_url($url, PHP_URL_PATH), '/');
        if (!str_starts_with($path, 'wp-content/uploads/')) {
            return null;
        }
        // Only reuse on-disk wp-content/uploads when host matches sourceApex (or wp-content/uploads exists locally)
        $host = (string) parse_url($url, PHP_URL_HOST);
        if ($sourceApex !== null && $host !== '' && UrlCanonicalizer::stripWww($host) !== UrlCanonicalizer::stripWww($sourceApex)) {
            return null;
        }
        $local = $this->paths->rootPath() . '/' . $path;
        if (is_file($local) && !is_link($local)) {
            return $path;
        }
        return null;
    }

    private function chooseTargetRelativePath(string $url, string $ext, string $hashFallback): string
    {
        $parts = parse_url($url);
        $rawPath = (string) ($parts['path'] ?? '');
        $baseName = basename($rawPath);
        if ($baseName === '' || $baseName === '/') {
            $baseName = 'asset-' . substr($hashFallback, 0, 8) . ($ext !== '' ? '.' . $ext : '');
        }
        $safeFile = AssetPolicy::safeFilename($baseName, $ext);

        // Consolidate all podcast/audio files into one clean directory regardless of S3/CDN host!
        if (in_array($ext, self::AUDIO_EXTS, true)) {
            return 'assets/media/podcast/' . $safeFile;
        }

        $host = preg_replace('/[^a-z0-9.-]+/', '-', strtolower((string) ($parts['host'] ?? 'site'))) ?? 'site';
        $dir = trim((string) dirname($rawPath), '/.');
        $dirSegs = [];
        if ($dir !== '') {
            foreach (explode('/', $dir) as $s) {
                $clean = preg_replace('/[^A-Za-z0-9._-]+/', '-', ltrim($s, '.')) ?? '';
                if ($clean !== '' && $clean !== '..') {
                    $dirSegs[] = $clean;
                }
            }
        }
        // Keep path concise
        if (count($dirSegs) > 4) {
            $dirSegs = array_slice($dirSegs, -4);
        }
        $sub = $dirSegs !== [] ? (implode('/', $dirSegs) . '/') : '';
        return 'assets/imported/' . $host . '/' . $sub . $safeFile;
    }

    private function inferExtension(string $url, string $contentType): string
    {
        $ext = strtolower(pathinfo((string) parse_url($url, PHP_URL_PATH), PATHINFO_EXTENSION));
        if ($ext !== '' && AssetPolicy::isAllowedExtension($ext)) {
            return $ext;
        }
        $ct = strtolower(trim(explode(';', $contentType, 2)[0]));
        return match ($ct) {
            'image/jpeg' => 'jpg',
            'image/png' => 'png',
            'image/gif' => 'gif',
            'image/webp' => 'webp',
            'image/avif' => 'avif',
            'image/svg+xml' => 'svg',
            'image/x-icon', 'image/vnd.microsoft.icon' => 'ico',
            'text/css' => 'css',
            'application/javascript', 'text/javascript' => 'js',
            'font/woff2' => 'woff2',
            'font/woff' => 'woff',
            'font/ttf' => 'ttf',
            'application/pdf' => 'pdf',
            'audio/mpeg' => 'mp3',
            'audio/mp4', 'audio/x-m4a' => 'm4a',
            'audio/ogg' => 'ogg',
            'video/mp4' => 'mp4',
            'video/webm' => 'webm',
            default => $ext,
        };
    }
}
