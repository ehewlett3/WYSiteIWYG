<?php
declare(strict_types=1);

namespace WYSite\Html;

/**
 * Canonicalizes URLs into stable resource identity keys for deduplication:
 * - Normalizes apex vs www for the source host
 * - Unproxies Jetpack Photon CDN URLs (i0-i3.wp.com)
 * - Strips tracking and cache-buster query parameters
 * - Strips WordPress image size suffixes for variant grouping
 */
final class UrlCanonicalizer
{
    private const IGNORED_QUERY_PARAMS = [
        'utm_source', 'utm_medium', 'utm_campaign', 'utm_term', 'utm_content', 'utm_id',
        'fbclid', 'gclid', 'mc_cid', 'mc_eid', 'ref', 'ver', 'v', 'cb', 'cachebust',
        'ssl', 'w', 'h', 'resize', 'fit', 'quality', 'strip', '_',
    ];

    public static function unproxyCdn(string $url): string
    {
        $parts = parse_url($url);
        if (!is_array($parts) || empty($parts['host'])) {
            return $url;
        }
        $host = strtolower($parts['host']);
        // Jetpack Photon: https://i0.wp.com/example.com/wp-content/uploads/a.jpg?fit=800%2C600&ssl=1
        if (preg_match('/^i[0-3]\.wp\.com$/', $host)) {
            $path = ltrim((string) ($parts['path'] ?? ''), '/');
            if (preg_match('#^([a-z0-9.-]+\.[a-z]{2,})(/.*)$#i', $path, $m)) {
                return 'https://' . strtolower($m[1]) . $m[2];
            }
        }
        return $url;
    }

    public static function normalizeHost(string $host, ?string $sourceApex = null): string
    {
        $h = strtolower(trim($host, '.'));
        if (function_exists('idn_to_ascii')) {
            $ascii = @idn_to_ascii($h, IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46);
            if (is_string($ascii) && $ascii !== '') {
                $h = strtolower($ascii);
            }
        }
        if ($sourceApex !== null && $sourceApex !== '') {
            $apex = self::stripWww($sourceApex);
            if (self::stripWww($h) === $apex) {
                return $apex;
            }
        }
        return $h;
    }

    public static function stripWww(string $host): string
    {
        $h = strtolower(trim($host, '.'));
        return str_starts_with($h, 'www.') ? substr($h, 4) : $h;
    }

    public static function sameSite(string $urlA, string $urlB): bool
    {
        $a = parse_url($urlA, PHP_URL_HOST);
        $b = parse_url($urlB, PHP_URL_HOST);
        if (!is_string($a) || !is_string($b)) {
            return false;
        }
        return self::stripWww($a) === self::stripWww($b);
    }

    /**
     * Canonical key for page or asset deduplication.
     *
     * @param list<string> $extraIgnoredParams
     */
    public static function key(string $url, ?string $sourceApex = null, bool $isAsset = false, array $extraIgnoredParams = []): string
    {
        $url = self::unproxyCdn(trim($url));
        $parts = parse_url($url);
        if (!is_array($parts) || empty($parts['host'])) {
            return strtolower($url);
        }

        $scheme = strtolower((string) ($parts['scheme'] ?? 'https'));
        $host = self::normalizeHost($parts['host'], $sourceApex);
        $port = isset($parts['port']) ? (int) $parts['port'] : null;
        $defaultPort = ($scheme === 'https' && $port === 443) || ($scheme === 'http' && $port === 80);
        $portStr = ($port !== null && !$defaultPort) ? ':' . $port : '';

        $path = (string) ($parts['path'] ?? '/');
        if ($path === '') {
            $path = '/';
        }
        if (!$isAsset) {
            $path = preg_replace('#/index\.html?$#i', '/', $path) ?? $path;
            if ($path !== '/' && !preg_match('/\.[a-z0-9]{1,6}$/i', $path)) {
                $path = rtrim($path, '/') . '/';
            }
        }

        $queryStr = '';
        if (!empty($parts['query'])) {
            parse_str($parts['query'], $q);
            $ignore = array_fill_keys(array_merge(self::IGNORED_QUERY_PARAMS, $extraIgnoredParams), true);
            $kept = [];
            foreach ($q as $k => $v) {
                $kl = strtolower((string) $k);
                if (isset($ignore[$kl]) || str_starts_with($kl, 'utm_')) {
                    continue;
                }
                $kept[(string) $k] = $v;
            }
            if ($kept !== []) {
                ksort($kept);
                $queryStr = '?' . http_build_query($kept);
            }
        }

        // Ignore http vs https difference in dedup key (same host+path is the same resource)
        return $host . $portStr . $path . $queryStr;
    }

    /**
     * Strip WordPress generated image size suffixes (-300x200, -1024x683, -scaled) to derive the canonical original URL.
     */
    public static function stripWordPressImageSuffix(string $url): string
    {
        $parts = parse_url($url);
        if (!is_array($parts) || empty($parts['path'])) {
            return $url;
        }
        $path = $parts['path'];
        $cleaned = preg_replace('/-(?:\d+x\d+|scaled)(?=\.(?:jpe?g|png|gif|webp|avif)$)/i', '', $path) ?? $path;
        if ($cleaned === $path) {
            return $url;
        }
        $scheme = isset($parts['scheme']) ? $parts['scheme'] . '://' : '';
        $host = $parts['host'] ?? '';
        $port = isset($parts['port']) ? ':' . $parts['port'] : '';
        return $scheme . $host . $port . $cleaned;
    }
}
