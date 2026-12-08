<?php
declare(strict_types=1);

namespace WYSite\Html;

use DOMDocument;
use DOMElement;
use DOMXPath;

/**
 * Generates stable, human-readable CSS selectors for layout regions (header, nav, content, footer)
 * and compiles CSS selectors into XPath queries. Quote-aware comma splitting fixes [attr="a,b"] bugs.
 */
final class RegionSelector
{
    private const VOLATILE_CLASS_PATTERNS = [
        '/^post-\d+$/', '/^page-id-\d+$/', '/^wp-block-post-\d+$/',
        '/^elementor-element-[a-f0-9]+$/', '/^et_pb_\w+_\d+$/',
        '/^active$|^current$|^open$|^is-/',
    ];

    /**
     * Generate a clean, stable CSS selector for $el inside $dom.
     */
    public static function forElement(DOMElement $el, DOMDocument $dom): string
    {
        $xpath = new DOMXPath($dom);

        // 1. Stable #id
        $id = trim($el->getAttribute('id'));
        if ($id !== '' && preg_match('/^[A-Za-z][A-Za-z0-9_-]*$/', $id) && !preg_match('/^(?:post|page|comment|widget)-\d+$/', $id)) {
            $sel = '#' . $id;
            if (self::matchesSingle($xpath, $sel, $el)) {
                return $sel;
            }
        }

        $tag = strtolower($el->tagName);

        // 2. Semantic landmark alone (main, header, nav, footer, aside)
        if (in_array($tag, ['main', 'header', 'nav', 'footer', 'article', 'aside'], true)) {
            if (self::matchesSingle($xpath, $tag, $el)) {
                return $tag;
            }
        }

        // 3. Role attribute
        $role = trim($el->getAttribute('role'));
        if ($role !== '' && preg_match('/^[a-z-]+$/', $role)) {
            $sel = $tag . '[role="' . $role . '"]';
            if (self::matchesSingle($xpath, $sel, $el)) {
                return $sel;
            }
        }

        // 4. Tag + stable semantic class
        $classes = self::stableClasses($el);
        foreach ($classes as $cls) {
            $sel = $tag . '.' . $cls;
            if (self::matchesSingle($xpath, $sel, $el)) {
                return $sel;
            }
        }
        if (count($classes) >= 2) {
            $sel = $tag . '.' . $classes[0] . '.' . $classes[1];
            if (self::matchesSingle($xpath, $sel, $el)) {
                return $sel;
            }
        }

        // 5. Anchored path walking up to nearest ID / landmark / body
        $segments = [];
        $cur = $el;
        $depth = 0;
        while ($cur instanceof DOMElement && $depth < 6) {
            $cTag = strtolower($cur->tagName);
            if ($cTag === 'html' || $cTag === 'body') {
                array_unshift($segments, $cTag);
                break;
            }
            $cId = trim($cur->getAttribute('id'));
            if ($cId !== '' && preg_match('/^[A-Za-z][A-Za-z0-9_-]*$/', $cId) && !preg_match('/^(?:post|page)-\d+$/', $cId)) {
                array_unshift($segments, '#' . $cId);
                break;
            }
            $cClasses = self::stableClasses($cur);
            $part = $cTag . ($cClasses !== [] ? '.' . $cClasses[0] : '');

            // Add nth-of-type if sibling with same tag exists
            $sameBefore = 1;
            $hasOtherSame = false;
            $sib = $cur->parentNode?->firstChild;
            $seenMe = false;
            while ($sib !== null) {
                if ($sib instanceof DOMElement && strtolower($sib->tagName) === $cTag) {
                    if ($sib === $cur) {
                        $seenMe = true;
                    } else {
                        $hasOtherSame = true;
                        if (!$seenMe) {
                            $sameBefore++;
                        }
                    }
                }
                $sib = $sib->nextSibling;
            }
            if ($hasOtherSame && $cClasses === []) {
                $part .= ':nth-of-type(' . $sameBefore . ')';
            }

            array_unshift($segments, $part);
            $parent = $cur->parentNode;
            $cur = $parent instanceof DOMElement ? $parent : null;
            $depth++;
        }

        return implode(' > ', $segments);
    }

    /**
     * Query $dom with a CSS selector (supports comma-separated alternatives, >, descendant, #id, .class, [attr="val"], :nth-of-type(N)).
     *
     * @return list<DOMElement>
     */
    public static function queryAll(DOMDocument $dom, string $selector): array
    {
        $xpathExpr = self::toXPath($selector);
        if ($xpathExpr === '') {
            return [];
        }
        $xpath = new DOMXPath($dom);
        $list = @$xpath->query($xpathExpr);
        if ($list === false) {
            return [];
        }
        $out = [];
        foreach ($list as $node) {
            if ($node instanceof DOMElement) {
                $out[] = $node;
            }
        }
        return $out;
    }

    public static function queryOne(DOMDocument $dom, string $selector): ?DOMElement
    {
        $all = self::queryAll($dom, $selector);
        return $all[0] ?? null;
    }

    /**
     * Split comma-separated selector alternatives while ignoring commas inside quotes or parentheses.
     *
     * @return list<string>
     */
    public static function splitAlternatives(string $selector): array
    {
        $out = [];
        $buf = '';
        $inQuote = null;
        $parenDepth = 0;
        $bracketDepth = 0;
        $len = strlen($selector);

        for ($i = 0; $i < $len; $i++) {
            $ch = $selector[$i];
            if ($inQuote !== null) {
                $buf .= $ch;
                if ($ch === $inQuote && ($i === 0 || $selector[$i - 1] !== '\\')) {
                    $inQuote = null;
                }
                continue;
            }
            if ($ch === '"' || $ch === "'") {
                $inQuote = $ch;
                $buf .= $ch;
                continue;
            }
            if ($ch === '(') {
                $parenDepth++;
                $buf .= $ch;
                continue;
            }
            if ($ch === ')' && $parenDepth > 0) {
                $parenDepth--;
                $buf .= $ch;
                continue;
            }
            if ($ch === '[') {
                $bracketDepth++;
                $buf .= $ch;
                continue;
            }
            if ($ch === ']' && $bracketDepth > 0) {
                $bracketDepth--;
                $buf .= $ch;
                continue;
            }
            if ($ch === ',' && $parenDepth === 0 && $bracketDepth === 0) {
                if (trim($buf) !== '') {
                    $out[] = trim($buf);
                }
                $buf = '';
                continue;
            }
            $buf .= $ch;
        }
        if (trim($buf) !== '') {
            $out[] = trim($buf);
        }
        return $out;
    }

    public static function toXPath(string $selector): string
    {
        $alts = self::splitAlternatives($selector);
        $xpaths = [];
        foreach ($alts as $alt) {
            $compiled = self::compileSingle($alt);
            if ($compiled !== '') {
                $xpaths[] = $compiled;
            }
        }
        return implode(' | ', $xpaths);
    }

    private static function compileSingle(string $selector): string
    {
        // Tokenize combinators ('>' vs whitespace) outside quotes/brackets/parens
        $parts = [];
        $combinators = [];
        $buf = '';
        $inQuote = null;
        $bracket = 0;
        $paren = 0;
        $len = strlen($selector);

        for ($i = 0; $i < $len; $i++) {
            $ch = $selector[$i];
            if ($inQuote !== null) {
                $buf .= $ch;
                if ($ch === $inQuote) {
                    $inQuote = null;
                }
                continue;
            }
            if ($ch === '"' || $ch === "'") {
                $inQuote = $ch;
                $buf .= $ch;
                continue;
            }
            if ($ch === '[') {
                $bracket++;
                $buf .= $ch;
                continue;
            }
            if ($ch === ']' && $bracket > 0) {
                $bracket--;
                $buf .= $ch;
                continue;
            }
            if ($ch === '(') {
                $paren++;
                $buf .= $ch;
                continue;
            }
            if ($ch === ')' && $paren > 0) {
                $paren--;
                $buf .= $ch;
                continue;
            }
            if ($bracket === 0 && $paren === 0 && $ch === '>') {
                if (trim($buf) !== '') {
                    $parts[] = trim($buf);
                    $buf = '';
                }
                $combinators[count($parts) - 1] = '/';
                continue;
            }
            if ($bracket === 0 && $paren === 0 && ctype_space($ch)) {
                if (trim($buf) !== '') {
                    $parts[] = trim($buf);
                    $buf = '';
                    $combinators[count($parts) - 1] = '//';
                }
                continue;
            }
            $buf .= $ch;
        }
        if (trim($buf) !== '') {
            $parts[] = trim($buf);
        }
        if ($parts === []) {
            return '';
        }

        $xpath = '';
        foreach ($parts as $idx => $simple) {
            $axis = $idx === 0 ? '//' : ($combinators[$idx - 1] ?? '//');
            $xpath .= $axis . self::compileSimple($simple);
        }
        return $xpath;
    }

    private static function compileSimple(string $simple): string
    {
        $tag = '*';
        $rest = $simple;
        if (preg_match('/^([a-zA-Z][a-zA-Z0-9_-]*)/', $rest, $m)) {
            $tag = strtolower($m[1]);
            $rest = substr($rest, strlen($m[0]));
        } elseif (str_starts_with($rest, '*')) {
            $rest = substr($rest, 1);
        }

        $predicates = [];

        // Extract [attr...] first so quoted values aren't parsed as .class or #id
        $rest = preg_replace_callback(
            '/\[([A-Za-z0-9_:-]+)(?:\s*([~^$*|]?=)\s*(?:"([^"]*)"|\'([^\']*)\'|([^\]]+)))?\]/',
            static function (array $m) use (&$predicates): string {
                $attr = '@' . $m[1];
                $op = $m[2] ?? '';
                $val = $m[3] !== '' ? $m[3] : ($m[4] !== '' ? $m[4] : ($m[5] ?? ''));
                $lit = self::xpathLiteral($val);
                if ($op === '') {
                    $predicates[] = $attr;
                } elseif ($op === '=') {
                    $predicates[] = "{$attr}={$lit}";
                } elseif ($op === '~=') {
                    $predicates[] = "contains(concat(' ', normalize-space({$attr}), ' '), " . self::xpathLiteral(' ' . $val . ' ') . ')';
                } elseif ($op === '^=') {
                    $predicates[] = "starts-with({$attr}, {$lit})";
                } elseif ($op === '*=') {
                    $predicates[] = "contains({$attr}, {$lit})";
                }
                return '';
            },
            $rest
        ) ?? $rest;

        // :nth-of-type(N)
        $rest = preg_replace_callback('/:nth-of-type\((\d+)\)/i', static function (array $m) use (&$predicates): string {
            $predicates[] = (string) max(1, (int) $m[1]);
            return '';
        }, $rest) ?? $rest;

        // #id
        if (preg_match_all('/#([A-Za-z0-9_-]+)/', $rest, $idM)) {
            foreach ($idM[1] as $id) {
                $predicates[] = '@id=' . self::xpathLiteral($id);
            }
        }

        // .class
        if (preg_match_all('/\.([A-Za-z0-9_-]+)/', $rest, $clsM)) {
            foreach ($clsM[1] as $cls) {
                $predicates[] = "contains(concat(' ', normalize-space(@class), ' '), " . self::xpathLiteral(' ' . $cls . ' ') . ')';
            }
        }

        return $tag . ($predicates !== [] ? '[' . implode('][', $predicates) . ']' : '');
    }

    private static function xpathLiteral(string $s): string
    {
        if (!str_contains($s, "'")) {
            return "'" . $s . "'";
        }
        if (!str_contains($s, '"')) {
            return '"' . $s . '"';
        }
        $parts = explode("'", $s);
        return 'concat(' . implode(", \"'\", ", array_map(static fn(string $p): string => "'" . $p . "'", $parts)) . ')';
    }

    private static function matchesSingle(DOMXPath $xpath, string $selector, DOMElement $target): bool
    {
        $expr = self::toXPath($selector);
        if ($expr === '') {
            return false;
        }
        $list = @$xpath->query($expr);
        return $list !== false && $list->length === 1 && $list->item(0) === $target;
    }

    /** @return list<string> */
    private static function stableClasses(DOMElement $el): array
    {
        $raw = trim($el->getAttribute('class'));
        if ($raw === '') {
            return [];
        }
        $out = [];
        foreach (preg_split('/\s+/', $raw) ?: [] as $cls) {
            if ($cls === '' || !preg_match('/^[A-Za-z][A-Za-z0-9_-]*$/', $cls)) {
                continue;
            }
            $volatile = false;
            foreach (self::VOLATILE_CLASS_PATTERNS as $p) {
                if (preg_match($p, $cls)) {
                    $volatile = true;
                    break;
                }
            }
            if (!$volatile) {
                $out[] = $cls;
            }
        }
        return $out;
    }
}
