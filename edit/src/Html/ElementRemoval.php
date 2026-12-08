<?php
declare(strict_types=1);

namespace WYSite\Html;

use DOMComment;
use DOMDocument;
use DOMElement;
use DOMText;
use DOMXPath;
use SplObjectStorage;

/**
 * Removes elements from a page's raw HTML byte-exactly: every other byte of the file stays as it was.
 *
 * A wrapper that holds nothing but removed elements goes with them when its id or class says it exists
 * for them (a sidebar widget around a search box, the comments area around a reply form), so no empty
 * box is left behind. Other emptied wrappers stay: they may be grid cells or styled boxes.
 *
 * Never removes <html>, <head> or <body>, anything holding a WYSite region marker, or a wrapper at or
 * above <main> / <article>. An element whose bytes can't be located exactly (the parsed tree and the raw
 * tags disagree, e.g. omitted end tags) is left alone and counted as skipped.
 */
final class ElementRemoval
{
    private const NEVER = ['html', 'head', 'body'];
    private const STOP_AT = ['html', 'head', 'body', 'main', 'article'];
    private const WRAPPER_WORDS = '/(?:^|[^a-z])(?:widget|comments?|respond|search)(?:[^a-z]|$)/i';

    /**
     * @param list<DOMElement> $targets elements of $dom, which was parsed from $html
     * @return array{html: string, removed: int, skipped: int}
     */
    public static function remove(string $html, DOMDocument $dom, array $targets): array
    {
        $xp = new DOMXPath($dom);
        $valid = [];
        $skipped = 0;
        foreach ($targets as $el) {
            if (in_array(strtolower($el->tagName), self::NEVER, true) || self::holdsMarker($xp, $el)) {
                $skipped++;
                continue;
            }
            $valid[] = $el;
        }

        // The outermost elements to cut: targets not inside another target, grown into emptied wrappers.
        $cut = new SplObjectStorage();
        foreach ($valid as $el) {
            $cut->attach($el);
        }
        foreach ($valid as $el) {
            for ($a = $el->parentNode; $a instanceof DOMElement; $a = $a->parentNode) {
                if ($cut->contains($a)) {
                    $cut->detach($el);
                    break;
                }
            }
        }
        do {
            $grew = false;
            foreach (self::members($cut) as $el) {
                if (!$cut->contains($el)) {
                    continue;
                }
                $parent = $el->parentNode;
                if (!$parent instanceof DOMElement || !self::isOwnWrapper($parent, $cut)) {
                    continue;
                }
                foreach ($parent->childNodes as $c) {
                    if ($c instanceof DOMElement) {
                        $cut->detach($c);
                    }
                }
                $cut->attach($parent);
                $grew = true;
            }
        } while ($grew);

        // Locate each cut in the raw bytes (the n-th <tag> of the tree is the n-th raw <tag>).
        $tokens = HtmlSplicer::tokenize($html);
        $rawStarts = [];
        foreach ($tokens as $i => $t) {
            if ($t['type'] === 'start') {
                $rawStarts[$t['tag']][] = $i;
            }
        }
        $ranges = [];
        $failed = new SplObjectStorage();
        foreach (self::members($cut) as $el) {
            $range = self::rawRange($html, $dom, $tokens, $rawStarts, $el);
            if ($range === null) {
                $failed->attach($el);
                continue;
            }
            $ranges[] = $range;
        }
        $removed = 0;
        foreach ($valid as $el) {
            $top = $el;
            while (!$cut->contains($top) && $top->parentNode instanceof DOMElement) {
                $top = $top->parentNode;
            }
            if ($failed->contains($top)) {
                $skipped++;
            } else {
                $removed++;
            }
        }

        usort($ranges, static fn(array $a, array $b): int => $b[0] <=> $a[0]);
        foreach ($ranges as [$start, $end]) {
            $html = substr($html, 0, $start) . substr($html, $end);
        }
        return ['html' => $html, 'removed' => $removed, 'skipped' => $skipped];
    }

    /**
     * @param list<array<string, mixed>> $tokens
     * @param array<string, list<int>> $rawStarts
     * @return array{0: int, 1: int}|null
     */
    private static function rawRange(string $html, DOMDocument $dom, array $tokens, array $rawStarts, DOMElement $el): ?array
    {
        $tag = strtolower($el->tagName);
        $all = $dom->getElementsByTagName($tag);
        $raw = $rawStarts[$tag] ?? [];
        if (count($raw) !== $all->length) {
            return null;
        }
        $nth = -1;
        foreach ($all as $i => $node) {
            if ($node === $el) {
                $nth = $i;
                break;
            }
        }
        $range = $nth < 0 ? null : HtmlSplicer::rangeForToken($tokens, $raw[$nth]);
        if ($range === null) {
            return null;
        }
        $start = $range['outer_start'];
        $end = $range['outer_end'];

        // WordPress labels closing tags (</div><!-- #comments -->): the label goes with its element.
        if (preg_match('/\G<!--\s*([#.])([\w-]+)\s*-->/', $html, $m, 0, $end) === 1) {
            $names = $m[1] === '#'
                ? [$el->getAttribute('id')]
                : (preg_split('/\s+/', trim($el->getAttribute('class'))) ?: []);
            if (in_array($m[2], $names, true)) {
                $end += strlen($m[0]);
            }
        }
        // An element on lines of its own takes its indentation and line break along.
        $lineStart = $start;
        while ($lineStart > 0 && ($html[$lineStart - 1] === ' ' || $html[$lineStart - 1] === "\t")) {
            $lineStart--;
        }
        if ($lineStart === 0 || $html[$lineStart - 1] === "\n") {
            if (substr($html, $end, 2) === "\r\n") {
                return [$lineStart, $end + 2];
            }
            if (substr($html, $end, 1) === "\n") {
                return [$lineStart, $end + 1];
            }
        }
        return [$start, $end];
    }

    /** The parent holds only cut elements, blank text and ordinary comments, and is named as their wrapper. */
    private static function isOwnWrapper(DOMElement $parent, SplObjectStorage $cut): bool
    {
        if (in_array(strtolower($parent->tagName), self::STOP_AT, true)) {
            return false;
        }
        if (preg_match(self::WRAPPER_WORDS, $parent->getAttribute('id') . ' ' . $parent->getAttribute('class')) !== 1) {
            return false;
        }
        foreach ($parent->childNodes as $c) {
            if ($c instanceof DOMElement) {
                if (!$cut->contains($c)) {
                    return false;
                }
            } elseif ($c instanceof DOMComment) {
                if (self::isMarker($c)) {
                    return false;
                }
            } elseif (!$c instanceof DOMText || trim($c->data) !== '') {
                return false;
            }
        }
        return true;
    }

    private static function holdsMarker(DOMXPath $xp, DOMElement $el): bool
    {
        foreach ($xp->query('.//comment()', $el) ?: [] as $c) {
            if ($c instanceof DOMComment && self::isMarker($c)) {
                return true;
            }
        }
        return false;
    }

    private static function isMarker(DOMComment $c): bool
    {
        return str_starts_with(ltrim($c->data), 'WYSITE:');
    }

    /** @return list<DOMElement> */
    private static function members(SplObjectStorage $set): array
    {
        $out = [];
        foreach ($set as $obj) {
            if ($obj instanceof DOMElement) {
                $out[] = $obj;
            }
        }
        return $out;
    }
}
