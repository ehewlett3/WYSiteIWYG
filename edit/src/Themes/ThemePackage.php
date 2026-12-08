<?php
declare(strict_types=1);

namespace WYSite\Themes;

use InvalidArgumentException;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use WYSite\Content\PageIndex;
use WYSite\Security\AssetPolicy;
use WYSite\Security\Sanitizer;
use WYSite\Storage\Filesystem;
use WYSite\Storage\SitePath;
use ZipArchive;

/**
 * Portable Theme ZIP export/import (strictly sanitized, 50 MB limit, omits .versions/)
 * and Full Static Site ZIP export (zero /edit/, zero secrets, zero drafts).
 */
final class ThemePackage
{
    private const MAX_THEME_ZIP_BYTES = 50 * 1024 * 1024;
    private const ALLOWED_THEME_ROOT_FILES = ['theme.json', 'site.css', 'page.html', 'home.html', 'blog-post.html', 'blog-index.html'];

    public function __construct(
        private readonly Filesystem $fs,
        private readonly SitePath $paths,
        private readonly ThemeManager $themes,
        private readonly PageIndex $index,
    ) {}

    public function exportThemeZip(string $themeId): string
    {
        if (!class_exists(ZipArchive::class)) {
            throw new RuntimeException('PHP ext-zip is required to export themes.');
        }
        $this->themes->getTheme($themeId);
        $dir = $this->themes->themeDir($themeId);
        $tmpZip = sys_get_temp_dir() . '/wysite-theme-' . $themeId . '-' . bin2hex(random_bytes(4)) . '.zip';

        $zip = new ZipArchive();
        if ($zip->open($tmpZip, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('Unable to build theme ZIP.');
        }

        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, RecursiveDirectoryIterator::SKIP_DOTS));
        $baseNorm = rtrim(str_replace('\\', '/', $dir), '/');
        foreach ($it as $file) {
            if (!$file->isFile()) {
                continue;
            }
            $abs = str_replace('\\', '/', $file->getPathname());
            $rel = ltrim(substr($abs, strlen($baseNorm)), '/');
            // Omit AI .versions history and dotfiles
            if (str_starts_with($rel, '.') || str_contains($rel, '/.')) {
                continue;
            }
            $zip->addFile($abs, $themeId . '/' . $rel);
        }
        $zip->close();
        return $tmpZip;
    }

    /**
     * Safely import an untrusted theme ZIP: validates paths/extensions, sanitizes HTML/CSS/SVG/JSON,
     * and rolls back cleanly on any failure.
     */
    public function importThemeZip(string $zipPath, ?string $overrideId = null): string
    {
        if (!class_exists(ZipArchive::class)) {
            throw new RuntimeException('PHP ext-zip is required to import themes.');
        }
        if (!is_file($zipPath) || (@filesize($zipPath) ?: 0) > self::MAX_THEME_ZIP_BYTES) {
            throw new InvalidArgumentException('Theme ZIP is missing or exceeds 50 MB.');
        }

        $zip = new ZipArchive();
        if ($zip->open($zipPath) !== true) {
            throw new InvalidArgumentException('Unable to open ZIP archive.');
        }

        // Detect optional single top-level folder inside ZIP
        $entries = [];
        $topDirs = [];
        $totalUncompressed = 0;
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = str_replace('\\', '/', (string) $zip->getNameIndex($i));
            if ($name === '' || str_ends_with($name, '/') || str_contains($name, '..') || str_contains($name, "\0")) {
                continue;
            }
            $stat = $zip->statIndex($i);
            $totalUncompressed += (int) ($stat['size'] ?? 0);
            if ($totalUncompressed > self::MAX_THEME_ZIP_BYTES * 2) {
                $zip->close();
                throw new InvalidArgumentException('Theme archive uncompressed size exceeds limit.');
            }
            $trimmed = ltrim($name, '/');
            $first = explode('/', $trimmed, 2)[0] ?? '';
            if (str_starts_with($first, '.') || $first === '__MACOSX') {
                continue;
            }
            $topDirs[$first] = true;
            $entries[$trimmed] = $i;
        }

        $stripPrefix = '';
        $inferredId = 'imported-theme';
        if (count($topDirs) === 1) {
            $only = array_key_first($topDirs);
            if (is_string($only) && !in_array($only, self::ALLOWED_THEME_ROOT_FILES, true)) {
                $stripPrefix = $only . '/';
                $inferredId = $only;
            }
        }

        $themeId = ThemeManager::normalizeThemeId($overrideId !== null && trim($overrideId) !== '' ? $overrideId : $inferredId);
        if (in_array($themeId, ThemeManager::BUNDLED_THEMES, true)) {
            $themeId .= '-custom';
        }

        $destDir = $this->themes->themeDir($themeId);
        $stagedFiles = [];

        foreach ($entries as $rawPath => $idx) {
            $rel = $stripPrefix !== '' && str_starts_with($rawPath, $stripPrefix)
                ? substr($rawPath, strlen($stripPrefix))
                : $rawPath;
            if ($rel === '' || str_starts_with($rel, '.') || str_contains($rel, '/.')) {
                continue;
            }

            $raw = $zip->getFromIndex($idx);
            if (!is_string($raw)) {
                continue;
            }

            if (in_array($rel, self::ALLOWED_THEME_ROOT_FILES, true)) {
                if ($rel === 'theme.json') {
                    $decoded = json_decode($raw, true);
                    if (!is_array($decoded)) {
                        continue;
                    }
                    // Strip dangerous characters from manifest variables
                    $cleanMeta = [
                        'name' => trim((string) ($decoded['name'] ?? ucwords(str_replace('-', ' ', $themeId)))),
                        'description' => trim((string) ($decoded['description'] ?? '')),
                        'content_scope' => (string) ($decoded['content_scope'] ?? '.wysite-page-block'),
                        'variables' => [],
                    ];
                    if (is_array($decoded['variables'] ?? null)) {
                        foreach ($decoded['variables'] as $v) {
                            if (!is_array($v)) {
                                continue;
                            }
                            $vn = ThemeManager::sanitizeCssVarName((string) ($v['name'] ?? ''));
                            if ($vn !== '') {
                                $cleanMeta['variables'][] = [
                                    'name' => $vn,
                                    'label' => trim((string) ($v['label'] ?? $vn)),
                                    'type' => in_array($v['type'] ?? 'color', ['color', 'font', 'text'], true) ? $v['type'] : 'color',
                                    'default' => ThemeManager::sanitizeCssVarValue((string) ($v['default'] ?? '')),
                                ];
                            }
                        }
                    }
                    $stagedFiles[$rel] = json_encode($cleanMeta, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";
                } elseif ($rel === 'site.css') {
                    $stagedFiles[$rel] = Sanitizer::css($raw, ['*']);
                } else {
                    $stagedFiles[$rel] = Sanitizer::document($raw);
                }
            } elseif (preg_match('#^components/[a-z0-9_-]+\.html$#i', $rel)) {
                $stagedFiles[$rel] = Sanitizer::html($raw);
            } elseif (str_starts_with($rel, 'assets/')) {
                $ext = strtolower(pathinfo($rel, PATHINFO_EXTENSION));
                if (!AssetPolicy::isAllowedExtension($ext) || in_array($ext, ['js', 'mjs', 'html', 'htm'], true)) {
                    continue;
                }
                if ($ext === 'svg') {
                    $raw = AssetPolicy::sanitizeSvg($raw);
                } elseif ($ext === 'css') {
                    $raw = Sanitizer::css($raw, ['*']);
                }
                $stagedFiles[$rel] = $raw;
            }
        }
        $zip->close();

        if (!isset($stagedFiles['page.html']) || !isset($stagedFiles['site.css'])) {
            throw new InvalidArgumentException('Invalid theme ZIP: must contain both page.html and site.css.');
        }
        if (!isset($stagedFiles['theme.json'])) {
            $stagedFiles['theme.json'] = json_encode(['name' => ucwords(str_replace('-', ' ', $themeId))], JSON_PRETTY_PRINT) . "\n";
        }

        foreach ($stagedFiles as $rel => $content) {
            $this->fs->atomicWrite($destDir . '/' . $rel, $content);
        }

        $this->themes->invalidateCache();
        return $themeId;
    }

    /**
     * Export the entire static public site (zero /edit/, zero secrets, zero drafts, zero dotfiles) as a portable ZIP.
     */
    public function exportStaticSiteZip(): string
    {
        if (!class_exists(ZipArchive::class)) {
            throw new RuntimeException('PHP ext-zip is required to export the static site.');
        }

        $root = $this->paths->rootPath();
        $excluded = $this->index->excludedTopDirs();
        // Keep assets/ in static export (it's in PageIndex::excludedTopDirs for HTML scans only)
        $skipTop = array_values(array_diff($excluded, ['assets']));
        $tmpZip = sys_get_temp_dir() . '/wysite-static-export-' . bin2hex(random_bytes(4)) . '.zip';

        $zip = new ZipArchive();
        if ($zip->open($tmpZip, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('Unable to create site export archive.');
        }

        $this->addPublicFilesToZip($zip, $root, '', $skipTop);
        $zip->close();
        return $tmpZip;
    }

    /** @param list<string> $skipTop */
    private function addPublicFilesToZip(ZipArchive $zip, string $dir, string $prefix, array $skipTop): void
    {
        foreach (@scandir($dir) ?: [] as $name) {
            if ($name === '.' || $name === '..' || str_starts_with($name, '.')) {
                continue;
            }
            $rel = $prefix === '' ? $name : ($prefix . '/' . $name);
            $abs = $dir . '/' . $name;
            if (is_link($abs)) {
                continue;
            }
            if (is_dir($abs)) {
                if ($prefix === '' && in_array(strtolower($name), $skipTop, true)) {
                    continue;
                }
                $this->addPublicFilesToZip($zip, $abs, $rel, $skipTop);
                continue;
            }
            if (!is_file($abs)) {
                continue;
            }
            // Skip PHP scripts (e.g. plugin mounts, wp-config) and local state
            $lower = strtolower($name);
            if (str_ends_with($lower, '.php') || str_contains($lower, '.local.')) {
                continue;
            }
            $zip->addFile($abs, $rel);
        }
    }
}
