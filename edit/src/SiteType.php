<?php
declare(strict_types=1);

namespace WYSiteIWYG;

/**
 * INST-2: what /edit/ was dropped into, and which folders no scan may enter.
 *
 * The detected type and the result of the post-install storage exposure check
 * live in edit/storage/site-type.local.json.
 */
final class SiteType
{
    public const WORDPRESS = 'wordpress';
    public const STATIC_HTML = 'static';
    public const EMPTY = 'empty';

    /** Folders that are never pages: a CMS core, dependencies, server scripts. */
    public const ALWAYS_SKIPPED = ['wp-admin', 'wp-includes', 'wp-content', 'node_modules', 'vendor', 'cgi-bin'];

    /** @var (callable(): string[])|null folders (root-relative) plugins keep out of scans, sitemaps and imports */
    private static $extraSkipped = null;

    /** Plugins: a provider of root-relative folders to skip like the always-skipped ones (e.g. members-only folders). */
    public static function setExtraSkipped(?callable $provider): void
    {
        self::$extraSkipped = $provider;
    }

    /** True when any segment of a root-relative path is an always-skipped folder. */
    public static function isSkipped(string $relativePath): bool
    {
        if (self::$extraSkipped !== null) {
            $normalized = trim(str_replace('\\', '/', $relativePath), '/');
            foreach ((self::$extraSkipped)() as $folder) {
                $folder = trim((string) $folder, '/');
                if ($folder !== '' && ($normalized === $folder || str_starts_with($normalized, $folder . '/'))) {
                    return true;
                }
            }
        }
        foreach (explode('/', strtolower(str_replace('\\', '/', $relativePath))) as $segment) {
            if (in_array($segment, self::ALWAYS_SKIPPED, true)) {
                return true;
            }
        }

        return false;
    }

    public static function detect(string $rootPath): string
    {
        $rootPath = rtrim($rootPath, '/');
        if (is_file($rootPath . '/wp-config.php') || is_dir($rootPath . '/wp-content') || is_dir($rootPath . '/wp-includes')) {
            return self::WORDPRESS;
        }
        if ((glob($rootPath . '/*.html') ?: []) !== [] || (glob($rootPath . '/*.htm') ?: []) !== []) {
            return self::STATIC_HTML;
        }

        return self::EMPTY;
    }

    /** A short welcome line matching the detected type. */
    public static function welcome(string $type): string
    {
        return match ($type) {
            self::WORDPRESS => 'This looks like a WordPress site. WYSiteIWYG will leave the WordPress folders alone; import your pages and posts from here.',
            self::STATIC_HTML => 'This folder already has HTML pages. Import them here so they become editable; nothing changes until you do.',
            default => 'This folder is empty, so you are starting fresh. Create pages from the dashboard, or import an existing site from here.',
        };
    }

    /** @return array{type:string, detected_at:string, storage_exposed:bool} */
    public static function load(string $editPath): array
    {
        $file = self::file($editPath);
        $data = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
        $data = is_array($data) ? $data : [];

        return [
            'type' => in_array($data['type'] ?? '', [self::WORDPRESS, self::STATIC_HTML, self::EMPTY], true) ? (string) $data['type'] : '',
            'detected_at' => (string) ($data['detected_at'] ?? ''),
            'storage_exposed' => !empty($data['storage_exposed']),
        ];
    }

    public static function store(string $editPath, string $type, ?bool $storageExposed = null): void
    {
        $current = self::load($editPath);
        $next = [
            'type' => $type,
            'detected_at' => $current['detected_at'] !== '' && $current['type'] === $type ? $current['detected_at'] : gmdate('c'),
            'storage_exposed' => $storageExposed ?? $current['storage_exposed'],
        ];
        Filesystem::atomicWrite(self::file($editPath), json_encode($next, JSON_PRETTY_PRINT) . "\n", 0600);
    }

    /** Record the outcome of the "is edit/storage/ readable over HTTP" probe. */
    public static function recordStorageProbe(string $editPath, array $probeRows): void
    {
        foreach ($probeRows as $row) {
            if (($row['label'] ?? '') !== 'Private storage' || ($row['status'] ?? '') === 'warn') {
                continue;
            }
            $current = self::load($editPath);
            self::store($editPath, $current['type'], ($row['status'] ?? '') === 'fail');
            return;
        }
    }

    private static function file(string $editPath): string
    {
        return rtrim($editPath, '/') . '/storage/site-type.local.json';
    }
}
