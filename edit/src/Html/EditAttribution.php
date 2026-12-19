<?php
declare(strict_types=1);

namespace WYSite\Html;

/**
 * Edit attribution: who last changed each marked block, recorded in the page itself.
 *
 *   <!-- WYSITE:BEGIN name="notes" type="page" label="Notes" edited-by="Ada Lovelace" edited-at="2026-12-20T15:04Z" -->
 *
 * When a page is written, every block whose content differs from the version on disk (or that is new) gets the
 * writer's name and the time (UTC). Other attributes on the marker are kept. Tools that write pages without
 * WYSite can mark their own blocks with a name starting with "ai:" (for example edited-by="ai:wiki-build"),
 * so a later run knows which blocks are still its own; WYSite never writes such a name for a person.
 */
final class EditAttribution
{
    public static function stamp(string $before, string $after, string $who, ?string $when = null): string
    {
        $who = self::cleanName($who);
        if ($who === '') {
            return $after;
        }
        $when ??= gmdate('Y-m-d\TH:i\Z');
        $old = [];
        foreach (MarkerCodec::parseBlocks($before) as $b) {
            $old[$b['name']] = self::norm($b['content']);
        }
        $changed = [];
        foreach (MarkerCodec::parseBlocks($after) as $b) {
            if (!array_key_exists($b['name'], $old) || $old[$b['name']] !== self::norm($b['content'])) {
                $changed[] = $b['name'];
            }
        }
        foreach ($changed as $name) {
            $after = MarkerCodec::withBlockAttributes($after, $name, ['edited-by' => $who, 'edited-at' => $when]) ?? $after;
        }
        return $after;
    }

    /** One line, at most 120 characters, and never a tool's "ai:" prefix. */
    public static function cleanName(string $who): string
    {
        $who = trim(preg_replace('/[\x00-\x1F\x7F\s]+/u', ' ', $who) ?? '');
        while (preg_match('/^ai:/i', $who)) {
            $who = trim(substr($who, 3));
        }
        return mb_substr($who, 0, 120);
    }

    private static function norm(string $content): string
    {
        return trim($content);
    }
}
