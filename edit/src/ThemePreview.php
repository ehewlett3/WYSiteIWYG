<?php
declare(strict_types=1);

namespace WYSiteIWYG;

/**
 * THM-6: choose real pages of each kind for the four-up theme preview (home, a
 * page, a post, the blog index). A kind the site does not have is skipped.
 */
final class ThemePreview
{
    public const KINDS = ['home' => 'Home', 'page' => 'Page', 'blog-post' => 'Post', 'blog' => 'Blog index'];

    /**
     * @param list<array{path:string, kind:string, paged?:string, exclude_template?:mixed}> $pages BlockRepository::listPages()
     * @return array<string, array{path:string, label:string}> kind => page
     */
    public static function pick(array $pages): array
    {
        $picked = [];
        foreach ($pages as $page) {
            $kind = (string) ($page['kind'] ?? '');
            if (!isset(self::KINDS[$kind]) || isset($picked[$kind]) || ($page['paged'] ?? '') !== '' || !empty($page['exclude_template'])) {
                continue;
            }
            $picked[$kind] = ['path' => (string) $page['path'], 'label' => self::KINDS[$kind]];
        }
        // Present them in a fixed order whatever the page order was.
        $ordered = [];
        foreach (self::KINDS as $kind => $label) {
            if (isset($picked[$kind])) {
                $ordered[$kind] = $picked[$kind];
            }
        }

        return $ordered;
    }
}
