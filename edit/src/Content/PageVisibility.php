<?php
declare(strict_types=1);

namespace WYSite\Content;

use WYSite\Html\MarkerCodec;

/**
 * Single source of truth for page visibility (public vs unlisted vs draft vs paginated).
 * Used uniformly by sitemap, RSS feeds, blog/tag indexes, menus, and static exports.
 */
final class PageVisibility
{
    public const PUBLIC = '';
    public const UNLISTED = 'unlisted';

    private const ROBOTS_TAG = '<meta name="robots" content="noindex, nofollow" data-wysite="visibility">';

    /** @param array<string, mixed> $page */
    public static function isDraft(array $page): bool
    {
        if (!empty($page['is_draft'])) {
            return true;
        }
        $meta = is_array($page['meta'] ?? null) ? $page['meta'] : $page;
        return strtolower((string) ($meta['status'] ?? '')) === 'draft';
    }

    /** @param array<string, mixed> $page */
    public static function isUnlisted(array $page): bool
    {
        $meta = is_array($page['meta'] ?? null) ? $page['meta'] : $page;
        return strtolower((string) ($meta['visibility'] ?? '')) === self::UNLISTED;
    }

    /** @param array<string, mixed> $page */
    public static function isPaginated(array $page): bool
    {
        $meta = is_array($page['meta'] ?? null) ? $page['meta'] : $page;
        return trim((string) ($meta['paged'] ?? '')) !== '';
    }

    /** @param array<string, mixed> $page */
    public static function isListed(array $page): bool
    {
        if (self::isDraft($page) || self::isUnlisted($page) || self::isPaginated($page)) {
            return false;
        }
        if (!empty($page['is_redirect'])) {
            return false;
        }
        return true;
    }

    /**
     * Ensure unlisted pages always carry <meta name="robots" content="noindex, nofollow" data-wysite="visibility">,
     * and remove that marker tag if a page is changed back to public.
     */
    public static function applyRobotsMeta(string $html): string
    {
        $meta = MarkerCodec::parseMeta($html);
        $unlisted = strtolower((string) ($meta['visibility'] ?? '')) === self::UNLISTED;

        $cleaned = preg_replace(
            '/\s*<meta\s+name=["\']robots["\'][^>]*data-wysite=["\']visibility["\'][^>]*>\s*/i',
            "\n",
            $html
        ) ?? $html;

        if (!$unlisted) {
            return $cleaned;
        }

        if (preg_match('/<head\b[^>]*>/i', $cleaned, $m, PREG_OFFSET_CAPTURE)) {
            $pos = $m[0][1] + strlen($m[0][0]);
            return substr($cleaned, 0, $pos) . "\n  " . self::ROBOTS_TAG . substr($cleaned, $pos);
        }
        return self::ROBOTS_TAG . "\n" . $cleaned;
    }
}
