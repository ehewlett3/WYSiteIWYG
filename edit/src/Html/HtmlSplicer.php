<?php
declare(strict_types=1);

namespace WYSite\Html;

use DOMElement;

/**
 * Accurate raw-HTML tokenizer and byte-range splicer.
 * Replaces ONLY the targeted element's bytes so doctypes, template tokens, formatting,
 * and untouched HTML5/SVG markup elsewhere in the file stay byte-for-byte identical.
 */
final class HtmlSplicer
{
    private const VOID_ELEMENTS = [
        'area' => true, 'base' => true, 'br' => true, 'col' => true, 'embed' => true,
        'hr' => true, 'img' => true, 'input' => true, 'link' => true, 'meta' => true,
        'param' => true, 'source' => true, 'track' => true, 'wbr' => true,
    ];

    private const RAW_TEXT_ELEMENTS = [
        'script' => true, 'style' => true, 'textarea' => true, 'title' => true, 'xmp' => true,
    ];

    /**
     * Tokenize all start/end tags in raw HTML with a proper quote-aware attribute scanner
     * (never misparses unquoted `<a href=https://x/>` as self-closing).
     *
     * @return list<array{
     *   type: 'start'|'end',
     *   tag: string,
     *   start: int,
     *   end: int,
     *   self_closing: bool,
     *   attrs_raw: string
     * }>
     */
    public static function tokenize(string $html): array
    {
        $len = strlen($html);
        $i = 0;
        $tokens = [];

        while ($i < $len) {
            $lt = strpos($html, '<', $i);
            if ($lt === false) {
                break;
            }
            if ($lt + 1 >= $len) {
                break;
            }

            $next = $html[$lt + 1];

            // HTML comment: <!-- ... -->
            if (substr($html, $lt, 4) === '<!--') {
                $end = strpos($html, '-->', $lt + 4);
                $i = $end === false ? $len : ($end + 3);
                continue;
            }

            // DOCTYPE, CDATA, or processing instruction: <! ... > or <? ... >
            if ($next === '!' || $next === '?') {
                if (substr($html, $lt, 9) === '<![CDATA[') {
                    $end = strpos($html, ']]>', $lt + 9);
                    $i = $end === false ? $len : ($end + 3);
                } else {
                    $end = strpos($html, '>', $lt + 2);
                    $i = $end === false ? $len : ($end + 1);
                }
                continue;
            }

            // End tag: </tagName ...>
            if ($next === '/') {
                $p = $lt + 2;
                $nameStart = $p;
                while ($p < $len && (ctype_alnum($html[$p]) || $html[$p] === '-' || $html[$p] === ':')) {
                    $p++;
                }
                $tag = strtolower(substr($html, $nameStart, $p - $nameStart));
                $gt = strpos($html, '>', $p);
                if ($gt === false) {
                    break;
                }
                if ($tag !== '') {
                    $tokens[] = [
                        'type' => 'end',
                        'tag' => $tag,
                        'start' => $lt,
                        'end' => $gt + 1,
                        'self_closing' => false,
                        'attrs_raw' => '',
                    ];
                }
                $i = $gt + 1;
                continue;
            }

            // Start tag: <tagName ...>
            if (!ctype_alpha($next)) {
                $i = $lt + 1;
                continue;
            }

            $p = $lt + 1;
            $nameStart = $p;
            while ($p < $len && (ctype_alnum($html[$p]) || $html[$p] === '-' || $html[$p] === ':')) {
                $p++;
            }
            $tag = strtolower(substr($html, $nameStart, $p - $nameStart));
            $attrsStart = $p;

            // Scan attributes respecting quotes AND unquoted attribute values so trailing / in unquoted URL doesn't fake self-closing
            $selfClosing = false;
            $gt = false;
            $inQuote = null;
            $inUnquotedVal = false;
            $expectingVal = false;

            while ($p < $len) {
                $ch = $html[$p];
                if ($inQuote !== null) {
                    if ($ch === $inQuote) {
                        $inQuote = null;
                    }
                    $p++;
                    continue;
                }
                if ($inUnquotedVal) {
                    if (ctype_space($ch)) {
                        $inUnquotedVal = false;
                        $p++;
                        continue;
                    }
                    if ($ch === '>') {
                        $gt = $p;
                        break;
                    }
                    $p++;
                    continue;
                }
                if ($ch === '"' || $ch === "'") {
                    $inQuote = $ch;
                    $expectingVal = false;
                    $p++;
                    continue;
                }
                if ($ch === '=') {
                    $expectingVal = true;
                    $p++;
                    continue;
                }
                if (ctype_space($ch)) {
                    $p++;
                    continue;
                }
                if ($ch === '>') {
                    $gt = $p;
                    break;
                }
                if ($expectingVal) {
                    $inUnquotedVal = true;
                    $expectingVal = false;
                    $p++;
                    continue;
                }
                if ($ch === '/' && ($p + 1 < $len) && $html[$p + 1] === '>') {
                    $selfClosing = true;
                    $gt = $p + 1;
                    break;
                }
                $p++;
            }

            if ($gt === false) {
                break;
            }

            $attrsEnd = $selfClosing ? ($gt - 1) : $gt;
            $attrsRaw = substr($html, $attrsStart, max(0, $attrsEnd - $attrsStart));
            $isVoid = isset(self::VOID_ELEMENTS[$tag]);

            $tokens[] = [
                'type' => 'start',
                'tag' => $tag,
                'start' => $lt,
                'end' => $gt + 1,
                'self_closing' => $selfClosing || $isVoid,
                'attrs_raw' => $attrsRaw,
            ];

            $i = $gt + 1;

            // Raw text elements: skip straight to matching </tag>
            if (!$selfClosing && isset(self::RAW_TEXT_ELEMENTS[$tag])) {
                if (preg_match('/<\/' . preg_quote($tag, '/') . '\s*>/i', $html, $m, PREG_OFFSET_CAPTURE, $i)) {
                    $endStart = $m[0][1];
                    $endEnd = $endStart + strlen($m[0][0]);
                    $tokens[] = [
                        'type' => 'end',
                        'tag' => $tag,
                        'start' => $endStart,
                        'end' => $endEnd,
                        'self_closing' => false,
                        'attrs_raw' => '',
                    ];
                    $i = $endEnd;
                } else {
                    $i = $len;
                }
            }
        }

        return $tokens;
    }

    /**
     * Find byte range [innerStart, innerEnd, outerStart, outerEnd] for the token at $startTokenIndex.
     *
     * @param list<array{type: string, tag: string, start: int, end: int, self_closing: bool, attrs_raw: string}> $tokens
     * @return array{inner_start: int, inner_end: int, outer_start: int, outer_end: int}|null
     */
    public static function rangeForToken(array $tokens, int $startTokenIndex): ?array
    {
        if (!isset($tokens[$startTokenIndex]) || $tokens[$startTokenIndex]['type'] !== 'start') {
            return null;
        }
        $open = $tokens[$startTokenIndex];
        if ($open['self_closing']) {
            return [
                'inner_start' => $open['end'],
                'inner_end' => $open['end'],
                'outer_start' => $open['start'],
                'outer_end' => $open['end'],
            ];
        }

        $tag = $open['tag'];
        $depth = 1;
        $count = count($tokens);
        for ($j = $startTokenIndex + 1; $j < $count; $j++) {
            $t = $tokens[$j];
            if ($t['tag'] !== $tag) {
                continue;
            }
            if ($t['type'] === 'start' && !$t['self_closing']) {
                $depth++;
            } elseif ($t['type'] === 'end') {
                $depth--;
                if ($depth === 0) {
                    return [
                        'inner_start' => $open['end'],
                        'inner_end' => $t['start'],
                        'outer_start' => $open['start'],
                        'outer_end' => $t['end'],
                    ];
                }
            }
        }
        return null;
    }

    /**
     * Find the byte range of the element carrying a specific attribute value (e.g. data-wysite-tid="12").
     *
     * @return array{inner_start: int, inner_end: int, outer_start: int, outer_end: int, tag: string}|null
     */
    public static function findByAttribute(string $html, string $attrName, string $attrValue, ?array $tokens = null): ?array
    {
        $tokens ??= self::tokenize($html);
        $pattern = '/\b' . preg_quote($attrName, '/') . '\s*=\s*(?:"' . preg_quote($attrValue, '/') . '"|\'' . preg_quote($attrValue, '/') . '\')/i';

        foreach ($tokens as $idx => $tok) {
            if ($tok['type'] !== 'start') {
                continue;
            }
            if (preg_match($pattern, $tok['attrs_raw'])) {
                $range = self::rangeForToken($tokens, $idx);
                if ($range !== null) {
                    $range['tag'] = $tok['tag'];
                    return $range;
                }
            }
        }
        return null;
    }

    /**
     * Replace the inner HTML (or outer HTML) of an element located by its DOM path,
     * splicing ONLY that element's byte span in the original file!
     * Returns null if raw-tag structure diverges from parsed HTML5 DOM (e.g. omitted closing tags).
     */
    public static function spliceByDomPath(string $html, string|array $domPath, string $replacement, bool $outer = false): ?string
    {
        $dom = HtmlParser::parseDocument($html);
        $target = HtmlParser::elementAt($dom, $domPath);
        if (!$target instanceof DOMElement) {
            return null;
        }
        $tag = strtolower($target->tagName);

        // Count which occurrence of <$tag> this element is in document order
        $allOfTag = $dom->getElementsByTagName($tag);
        $targetOccurrence = -1;
        $domTotal = $allOfTag->length;
        for ($i = 0; $i < $domTotal; $i++) {
            if ($allOfTag->item($i) === $target) {
                $targetOccurrence = $i;
                break;
            }
        }
        if ($targetOccurrence < 0) {
            return null;
        }

        $tokens = self::tokenize($html);
        $rawOccurrences = [];
        foreach ($tokens as $idx => $tok) {
            if ($tok['type'] === 'start' && $tok['tag'] === $tag) {
                $rawOccurrences[] = $idx;
            }
        }

        // Exact occurrence parity check prevents splicing the wrong element when implied tags exist
        if (count($rawOccurrences) !== $domTotal) {
            return null;
        }

        $range = self::rangeForToken($tokens, $rawOccurrences[$targetOccurrence]);
        if ($range === null) {
            return null;
        }

        if ($outer) {
            return substr_replace($html, $replacement, $range['outer_start'], $range['outer_end'] - $range['outer_start']);
        }
        return substr_replace($html, $replacement, $range['inner_start'], $range['inner_end'] - $range['inner_start']);
    }

    /**
     * Replace the inner HTML of the Nth start tag (0-based among all annotated template elements)
     * identified by data-wysite-tid index.
     */
    public static function spliceByStartTagOrdinal(string $html, int $ordinal, string $innerHtml): ?string
    {
        $tokens = self::tokenize($html);
        $seen = 0;
        foreach ($tokens as $idx => $tok) {
            if ($tok['type'] !== 'start') {
                continue;
            }
            if ($seen === $ordinal) {
                $range = self::rangeForToken($tokens, $idx);
                if ($range === null) {
                    return null;
                }
                return substr_replace($html, $innerHtml, $range['inner_start'], $range['inner_end'] - $range['inner_start']);
            }
            $seen++;
        }
        return null;
    }

    /**
     * Single-pass toggle of `hidden` attribute on elements carrying `data-wysite-optional`
     * whose inner WYSITE blocks are all empty. Tokenizes the HTML ONCE!
     */
    public static function applyOptionalSlots(string $html): string
    {
        if (!str_contains($html, 'data-wysite-optional')) {
            return $html;
        }

        $tokens = self::tokenize($html);
        /** @var list<array{start: int, end: int, replacement: string}> $edits */
        $edits = [];

        foreach ($tokens as $idx => $tok) {
            if ($tok['type'] !== 'start' || !preg_match('/\bdata-wysite-optional\b/i', $tok['attrs_raw'])) {
                continue;
            }
            $range = self::rangeForToken($tokens, $idx);
            if ($range === null) {
                continue;
            }

            $inner = substr($html, $range['inner_start'], $range['inner_end'] - $range['inner_start']);
            $blocks = MarkerCodec::parseBlocks($inner);
            if ($blocks === []) {
                continue;
            }

            $allEmpty = true;
            foreach ($blocks as $b) {
                $text = trim(strip_tags($b['content'], '<img><svg><video><audio><iframe><hr><input><button>'));
                if ($text !== '' || preg_match('/<(?:img|svg|video|audio|iframe|hr)\b/i', $b['content'])) {
                    $allEmpty = false;
                    break;
                }
            }

            $openTag = substr($html, $tok['start'], $tok['end'] - $tok['start']);
            $hasHidden = (bool) preg_match('/\bhidden(?:\s*=\s*(?:"[^"]*"|\'[^\']*\'|[^\s>]+))?/i', $tok['attrs_raw']);

            if ($allEmpty && !$hasHidden) {
                $updated = preg_replace('/>$/', ' hidden>', $openTag) ?? $openTag;
                $edits[] = ['start' => $tok['start'], 'end' => $tok['end'], 'replacement' => $updated];
            } elseif (!$allEmpty && $hasHidden) {
                $updated = preg_replace('/\s+\bhidden(?:\s*=\s*(?:"[^"]*"|\'[^\']*\'|[^\s>]+))?/i', '', $openTag) ?? $openTag;
                $edits[] = ['start' => $tok['start'], 'end' => $tok['end'], 'replacement' => $updated];
            }
        }

        if ($edits === []) {
            return $html;
        }

        // Apply from end to start so byte offsets stay valid
        usort($edits, static fn(array $a, array $b): int => $b['start'] <=> $a['start']);
        foreach ($edits as $e) {
            $html = substr_replace($html, $e['replacement'], $e['start'], $e['end'] - $e['start']);
        }
        return $html;
    }

    /**
     * Replace inner HTML of every `[data-wysite-embed]` element using a callback,
     * splicing bytes without re-serializing the rest of the page.
     *
     * @param callable(array<string, string>, string): ?string $renderer Receives decoded attributes & existing inner HTML; returns new inner HTML or null to leave untouched
     */
    public static function spliceEmbeds(string $html, callable $renderer): string
    {
        if (!str_contains($html, 'data-wysite-embed')) {
            return $html;
        }
        $tokens = self::tokenize($html);
        $edits = [];
        $skipUntil = -1;

        foreach ($tokens as $idx => $tok) {
            if ($tok['start'] < $skipUntil || $tok['type'] !== 'start') {
                continue;
            }
            if (!preg_match('/\bdata-wysite-embed\s*=\s*(?:"([^"]+)"|\'([^\']+)\')/i', $tok['attrs_raw'])) {
                continue;
            }
            $range = self::rangeForToken($tokens, $idx);
            if ($range === null) {
                continue;
            }
            $attrs = self::parseAttributes($tok['attrs_raw']);
            $existingInner = substr($html, $range['inner_start'], $range['inner_end'] - $range['inner_start']);
            $rendered = $renderer($attrs, $existingInner);
            if ($rendered !== null && $rendered !== $existingInner) {
                $edits[] = [
                    'start' => $range['inner_start'],
                    'end' => $range['inner_end'],
                    'replacement' => $rendered,
                ];
            }
            $skipUntil = $range['outer_end'];
        }

        if ($edits === []) {
            return $html;
        }
        usort($edits, static fn(array $a, array $b): int => $b['start'] <=> $a['start']);
        foreach ($edits as $e) {
            $html = substr_replace($html, $e['replacement'], $e['start'], $e['end'] - $e['start']);
        }
        return $html;
    }

    /** @return array<string, string> */
    public static function parseAttributes(string $raw): array
    {
        $attrs = [];
        if (preg_match_all('/([A-Za-z0-9_:-]+)\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s"\'=<>`]+))/', $raw, $matches, PREG_SET_ORDER)) {
            foreach ($matches as $m) {
                $val = $m[2] !== '' ? $m[2] : ($m[3] !== '' ? $m[3] : ($m[4] ?? ''));
                $attrs[strtolower($m[1])] = html_entity_decode($val, ENT_QUOTES | ENT_HTML5, 'UTF-8');
            }
        }
        return $attrs;
    }
}
