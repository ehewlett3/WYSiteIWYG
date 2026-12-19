<?php
declare(strict_types=1);

namespace WYSite\Html;

use InvalidArgumentException;

/**
 * Canonical codec for WYSite's HTML-comment tagging system:
 *   <!-- WYSITE:META title="..." kind="..." ... -->
 *   <!-- WYSITE:BEGIN name="page-content" type="page" label="Page Content" -->...<!-- WYSITE:END name="page-content" -->
 *   <!-- WYSITE:REDIRECT to="..." -->
 *   <!-- WYSITE:COMPONENT name="..." -->
 *   <!-- WYSITE:PAGINATION -->
 */
final class MarkerCodec
{
    public const VALID_KINDS = ['home', 'page', 'blog-post', 'blog'];
    public const RESERVED_TAGS = ['edit', 'assets', 'templates', 'members'];

    private const CANONICAL_META_ORDER = [
        'title', 'kind', 'date', 'excerpt', 'hashtags', 'tag',
        'generated', 'exclude_template', 'status', 'publish_at',
        'visibility', 'author', 'image', 'admin_blocks', 'demo', 'paged',
    ];

    /** @return array<string, string> */
    public static function parseMeta(string $html): array
    {
        if (!preg_match('/<!--\s*WYSITE:META(?P<attrs>.*?)-->/si', $html, $m)) {
            return [];
        }
        return self::parseCommentAttrs($m['attrs']);
    }

    public static function hasMeta(string $html): bool
    {
        return (bool) preg_match('/<!--\s*WYSITE:META\b/i', $html);
    }

    /** @param array<string, string> $meta */
    public static function formatMeta(array $meta): string
    {
        $parts = [];
        $emitted = [];

        foreach (self::CANONICAL_META_ORDER as $key) {
            if (!isset($meta[$key]) || trim((string) $meta[$key]) === '') {
                continue;
            }
            $parts[] = $key . '="' . self::encodeAttrValue((string) $meta[$key]) . '"';
            $emitted[$key] = true;
        }
        foreach ($meta as $key => $val) {
            if (isset($emitted[$key]) || !preg_match('/^[a-z0-9_-]+$/i', (string) $key)) {
                continue;
            }
            $s = trim((string) $val);
            if ($s === '') {
                continue;
            }
            $parts[] = $key . '="' . self::encodeAttrValue($s) . '"';
        }

        return '<!-- WYSITE:META ' . implode(' ', $parts) . ' -->';
    }

    /**
     * Replace existing WYSITE:META comment, or insert one inside <head> (or top of document).
     *
     * @param array<string, string> $meta
     */
    public static function writeMeta(string $html, array $meta): string
    {
        $comment = self::formatMeta($meta);
        if (preg_match('/<!--\s*WYSITE:META.*?-->/si', $html, $m, PREG_OFFSET_CAPTURE)) {
            return substr_replace($html, $comment, $m[0][1], strlen($m[0][0]));
        }
        if (preg_match('/<head\b[^>]*>/i', $html, $m, PREG_OFFSET_CAPTURE)) {
            $pos = $m[0][1] + strlen($m[0][0]);
            return substr($html, 0, $pos) . "\n  " . $comment . substr($html, $pos);
        }
        return $comment . "\n" . $html;
    }

    /**
     * Parse all WYSITE:BEGIN ... WYSITE:END blocks with exact byte offsets.
     *
     * @return list<array{
     *   name: string,
     *   type: string,
     *   label: string,
     *   content: string,
     *   start_offset: int,
     *   end_offset: int,
     *   content_start: int,
     *   content_end: int,
     *   start_marker: string,
     *   end_marker: string,
     *   attrs: array<string, string>
     * }>
     */
    public static function parseBlocks(string $html): array
    {
        $pattern = '/(?P<start><!--\s*WYSITE:BEGIN(?P<attrs>.*?)-->)(?P<content>.*?)(?P<end><!--\s*WYSITE:END\s+name="(?P<endname>[^"]+)"\s*-->)/si';
        if (!preg_match_all($pattern, $html, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) {
            return [];
        }

        $blocks = [];
        foreach ($matches as $m) {
            $attrs = self::parseCommentAttrs($m['attrs'][0]);
            $name = trim((string) ($attrs['name'] ?? ''));
            $endName = trim($m['endname'][0]);
            if ($name === '' || $name !== $endName) {
                continue;
            }
            $type = trim((string) ($attrs['type'] ?? 'page')) ?: 'page';
            $label = trim((string) ($attrs['label'] ?? ''));
            if ($label === '') {
                $label = ucwords(str_replace(['-', '_'], ' ', $name));
            }
            $fullStart = $m[0][1];
            $fullEnd = $fullStart + strlen($m[0][0]);
            $contentStart = $m['content'][1];
            $contentEnd = $contentStart + strlen($m['content'][0]);

            $blocks[] = [
                'name' => $name,
                'type' => $type,
                'label' => $label,
                'content' => $m['content'][0],
                'start_offset' => $fullStart,
                'end_offset' => $fullEnd,
                'content_start' => $contentStart,
                'content_end' => $contentEnd,
                'start_marker' => $m['start'][0],
                'end_marker' => $m['end'][0],
                'attrs' => $attrs,
            ];
        }

        return $blocks;
    }

    public static function hasBlocks(string $html): bool
    {
        return (bool) preg_match('/<!--\s*WYSITE:BEGIN\b/i', $html);
    }

    /**
     * Replace a single named block's inner content byte-for-byte without touching the rest of the file.
     */
    public static function replaceBlock(string $html, string $blockName, string $newContent): ?string
    {
        foreach (self::parseBlocks($html) as $b) {
            if ($b['name'] === $blockName) {
                $padded = "\n" . trim($newContent) . "\n";
                return substr_replace(
                    $html,
                    $padded,
                    $b['content_start'],
                    $b['content_end'] - $b['content_start']
                );
            }
        }
        return null;
    }

    /**
     * Set attributes on a named block's BEGIN marker (e.g. edited-by), keeping its other attributes and its content.
     * name, type and label come first; a null value removes an attribute. Null when the block isn't there.
     *
     * @param array<string, string|null> $set
     */
    public static function withBlockAttributes(string $html, string $blockName, array $set): ?string
    {
        foreach (self::parseBlocks($html) as $b) {
            if ($b['name'] !== $blockName) {
                continue;
            }
            $attrs = $b['attrs'];
            foreach ($set as $k => $v) {
                $k = strtolower((string) $k);
                if (!preg_match('/^[a-z0-9_-]+$/', $k) || $k === 'name') {
                    continue;
                }
                if ($v === null) {
                    unset($attrs[$k]);
                } else {
                    $attrs[$k] = $v;
                }
            }
            $ordered = ['name' => $b['name']] + array_intersect_key($attrs, ['type' => 1, 'label' => 1]) + $attrs;
            $parts = [];
            foreach ($ordered as $k => $v) {
                $parts[] = $k . '="' . self::encodeAttrValue((string) $v) . '"';
            }
            $marker = '<!-- WYSITE:BEGIN ' . implode(' ', $parts) . ' -->';
            return substr_replace($html, $marker, $b['start_offset'], strlen($b['start_marker']));
        }
        return null;
    }

    public static function wrapBlock(string $name, string $type, string $label, string $content): string
    {
        $n = self::encodeAttrValue($name);
        $t = self::encodeAttrValue($type);
        $l = self::encodeAttrValue($label);
        return "<!-- WYSITE:BEGIN name=\"{$n}\" type=\"{$t}\" label=\"{$l}\" -->\n"
            . trim($content) . "\n"
            . "<!-- WYSITE:END name=\"{$n}\" -->";
    }

    public static function redirectTarget(string $html): ?string
    {
        $head = substr($html, 0, 600);
        if (preg_match('/<!--\s*WYSITE:REDIRECT\s+to="([^"]+)"\s*-->/i', $head, $m)) {
            return html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5, 'UTF-8');
        }
        return null;
    }

    public static function formatRedirectMarker(string $to): string
    {
        return '<!-- WYSITE:REDIRECT to="' . self::encodeAttrValue($to) . '" -->';
    }

    /** @return array{name: string, html: string} */
    public static function parseComponent(string $raw, string $fallbackName): array
    {
        $name = $fallbackName;
        $body = $raw;
        if (preg_match('/^\s*<!--\s*WYSITE:COMPONENT(?P<attrs>.*?)-->\s*/si', $raw, $m)) {
            $attrs = self::parseCommentAttrs($m['attrs']);
            if (!empty($attrs['name'])) {
                $name = trim($attrs['name']);
            }
            $body = substr($raw, strlen($m[0]));
        }
        return ['name' => $name, 'html' => trim($body)];
    }

    /**
     * Normalize a single tag slug (single source of truth across pages, blog, and metadata!).
     */
    public static function normalizeTag(string $raw): string
    {
        $clean = ltrim(trim($raw), '#');
        $clean = strtolower($clean);
        $clean = preg_replace('/[^a-z0-9-]+/', '-', $clean) ?? '';
        $clean = trim($clean, '-');
        if ($clean === '' || in_array($clean, self::RESERVED_TAGS, true)) {
            return '';
        }
        return $clean;
    }

    /**
     * Parse space/comma-separated hashtags into canonical unique list of lowercase slugs.
     *
     * @return list<string>
     */
    public static function parseHashtags(string $raw): array
    {
        $tokens = preg_split('/[\s,]+/', trim($raw)) ?: [];
        $tags = [];
        foreach ($tokens as $t) {
            $norm = self::normalizeTag($t);
            if ($norm !== '') {
                $tags[$norm] = true;
            }
        }
        return array_keys($tags);
    }

    /** @param list<string> $tags */
    public static function formatHashtags(array $tags): string
    {
        $clean = [];
        foreach ($tags as $t) {
            $norm = self::normalizeTag($t);
            if ($norm !== '') {
                $clean[$norm] = '#' . $norm;
            }
        }
        return implode(' ', array_values($clean));
    }

    /** @return list<string> */
    public static function parseAdminBlocks(array $meta): array
    {
        $raw = trim((string) ($meta['admin_blocks'] ?? ''));
        if ($raw === '') {
            return [];
        }
        $parts = array_filter(array_map('trim', explode(',', $raw)), static fn(string $s): bool => $s !== '');
        return array_values(array_unique($parts));
    }

    /** @return array<string, string> */
    private static function parseCommentAttrs(string $raw): array
    {
        $attrs = [];
        if (preg_match_all('/([A-Za-z0-9_-]+)="([^"]*)"/', $raw, $matches, PREG_SET_ORDER)) {
            foreach ($matches as $m) {
                $attrs[strtolower($m[1])] = html_entity_decode($m[2], ENT_QUOTES | ENT_HTML5, 'UTF-8');
            }
        }
        return $attrs;
    }

    private static function encodeAttrValue(string $val): string
    {
        // Never allow `--` or `>` to terminate an HTML comment
        $safe = str_replace(['--', "\r", "\n"], ['-', ' ', ' '], $val);
        return htmlspecialchars($safe, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
