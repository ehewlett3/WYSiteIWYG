<?php
declare(strict_types=1);

namespace WYSiteIWYG\Plugins;

use Throwable;

/**
 * PLG-1: media that plugins use outside page HTML (gallery JSON, caches). The
 * media library's usage index and the duplicate clean-up count these paths as
 * used, so they are never trashed or merged away.
 */
final class MediaReferences
{
    /** @var (callable(): string[])|null */
    private static $provider = null;

    public static function setProvider(?callable $provider): void
    {
        self::$provider = $provider;
    }

    /** @return string[] site-relative paths (assets/uploads/a.jpg) */
    public static function paths(): array
    {
        if (self::$provider === null) {
            return [];
        }
        try {
            return array_values(array_unique(array_map(
                static fn($path): string => ltrim((string) $path, '/'),
                (array) (self::$provider)()
            )));
        } catch (Throwable $error) {
            error_log('WYSiteIWYG: plugin media references failed: ' . $error->getMessage());
            return [];
        }
    }
}
