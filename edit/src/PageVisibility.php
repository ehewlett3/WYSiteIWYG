<?php
declare(strict_types=1);

namespace WYSiteIWYG;

/**
 * VIS-1: public vs unlisted pages.
 *
 * An unlisted page is published and opens directly, but is left out of every
 * automatically generated listing. isListed() is the single decision every
 * discovery mechanism (sitemap, feeds, tag pages, blog index, menu additions,
 * export manifests, import candidate lists) must use. Unlisted pages also carry
 * a noindex robots meta tag, kept on every write by Filesystem::writeSitePage().
 */
final class PageVisibility
{
    public const PUBLIC = '';
    public const UNLISTED = 'unlisted';

    /** Marks the robots tag we manage so a hand-written one is never removed. */
    private const MARKER = 'data-wysite="visibility"';

    public static function normalize(string $value): string
    {
        return strtolower(trim($value)) === self::UNLISTED ? self::UNLISTED : self::PUBLIC;
    }

    public static function isUnlisted(array $page): bool
    {
        return self::normalize((string) ($page['visibility'] ?? '')) === self::UNLISTED;
    }

    /** True when automatic listings may mention this page. */
    public static function isListed(array $page): bool
    {
        if (($page['status'] ?? '') === 'draft' || SitePath::isDraft((string) ($page['path'] ?? ''))) {
            return false;
        }
        if (($page['paged'] ?? '') !== '') {
            return false;
        }

        return !self::isUnlisted($page);
    }

    /**
     * Make the page's robots meta match its visibility. Called with the final
     * bytes of every managed page write; splices a single tag and leaves the rest
     * of the markup alone.
     */
    public static function applyRobots(string $html): string
    {
        if (!str_contains($html, 'WYSITE:META')
            || preg_match('/<!--\s*WYSITE:META(?P<attrs>.*?)-->/si', $html, $meta, PREG_OFFSET_CAPTURE) !== 1) {
            return $html;
        }

        $unlisted = preg_match('/\bvisibility="unlisted"/i', $meta['attrs'][0]) === 1;
        $managed = '#[ \t]*<meta\b[^>]*' . preg_quote(self::MARKER, '#') . '[^>]*>[ \t]*\n?#i';
        $tag = '<meta name="robots" content="noindex, nofollow" ' . self::MARKER . '>';

        if (!$unlisted) {
            return preg_match($managed, $html) === 1 ? (preg_replace($managed, '', $html) ?? $html) : $html;
        }

        if (preg_match($managed, $html, $existing) === 1 && str_contains($existing[0], 'noindex, nofollow')) {
            return $html;
        }
        $html = preg_replace($managed, '', $html) ?? $html;

        // A hand-written robots tag that would let the page be indexed is replaced.
        $html = preg_replace_callback(
            '#<meta\b[^>]*\bname\s*=\s*["\']robots["\'][^>]*>#i',
            static fn(array $m): string => (preg_match('/noindex/i', $m[0]) === 1 && preg_match('/nofollow/i', $m[0]) === 1) ? $m[0] : '',
            $html
        ) ?? $html;
        if (preg_match('#<meta\b[^>]*\bname\s*=\s*["\']robots["\'][^>]*>#i', $html) === 1) {
            return $html;
        }

        // Re-find the metadata comment (earlier edits may have shifted it).
        preg_match('/<!--\s*WYSITE:META.*?-->/si', $html, $found, PREG_OFFSET_CAPTURE);
        $at = $found[0][1] + strlen($found[0][0]);

        return substr($html, 0, $at) . "\n  " . $tag . substr($html, $at);
    }
}
