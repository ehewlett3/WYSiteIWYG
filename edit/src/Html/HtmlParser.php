<?php
declare(strict_types=1);

namespace WYSite\Html;

use DOMDocument;
use DOMElement;
use DOMNode;
use Masterminds\HTML5;

/**
 * Single-instance, UTF-8-safe HTML5 DOM parser & serializer with browser-matching DOM path navigation.
 * Reuses one Masterminds\HTML5 instance instead of constructing a parser per node.
 */
final class HtmlParser
{
    private static ?HTML5 $html5 = null;

    private static function engine(): HTML5
    {
        if (self::$html5 === null) {
            self::$html5 = new HTML5([
                'disable_html_ns' => true,
                'encode_entities' => false,
            ]);
        }
        return self::$html5;
    }

    /**
     * Parse a whole page into the tree a browser builds, so DOM paths sent by the editor land on the same element
     * here. The pure-PHP parser skips some HTML5 tree-construction rules (a stray </p> makes an empty <p>,
     * misnested formatting tags are re-opened), so on PHP 8.4+ the spec-compliant parser builds the tree first
     * and the pure-PHP parser reads back its well-formed serialization. Older PHP keeps the pure-PHP parse.
     */
    public static function parseDocument(string $html): DOMDocument
    {
        if (class_exists(\Dom\HTMLDocument::class)) {
            try {
                $html = \Dom\HTMLDocument::createFromString($html, LIBXML_NOERROR, 'UTF-8')->saveHtml();
            } catch (\Throwable) {
                // Fall back to the pure-PHP parse of the original markup.
            }
        }
        return self::parseWithEngine($html);
    }

    /**
     * Snippets are parsed in a <div> by the pure-PHP parser on every PHP version: a browser-exact parse there
     * would drop the tags of a lone <tr> or <td> being edited.
     */
    public static function parseFragment(string $html): DOMDocument
    {
        $wrapped = '<!DOCTYPE html><html><head><meta charset="utf-8"></head><body><div id="__wysite_frag__">' . $html . '</div></body></html>';
        return self::parseWithEngine($wrapped);
    }

    private static function parseWithEngine(string $html): DOMDocument
    {
        $dom = self::engine()->loadHTML($html);
        self::normalizeImpliedTables($dom);
        return $dom;
    }

    public static function fragmentContainer(DOMDocument $dom): ?DOMElement
    {
        return $dom->getElementById('__wysite_frag__');
    }

    public static function saveDocument(DOMDocument $dom): string
    {
        $html = self::engine()->saveHTML($dom);
        return self::restorePlaceholderTokens($html);
    }

    public static function innerHtml(DOMNode $node): string
    {
        $engine = self::engine();
        $out = '';
        foreach ($node->childNodes as $child) {
            $out .= $engine->saveHTML($child);
        }
        return self::restorePlaceholderTokens($out);
    }

    public static function outerHtml(DOMNode $node): string
    {
        return self::restorePlaceholderTokens(self::engine()->saveHTML($node));
    }

    /**
     * Restore {{TOKEN}} placeholders that HTML parsers percent-encode inside href/src attributes.
     */
    public static function restorePlaceholderTokens(string $html): string
    {
        return preg_replace('/%7B%7B([A-Za-z0-9_]+)%7D%7D/i', '{{$1}}', $html) ?? $html;
    }

    /**
     * Compute browser-matching DOM path steps from root down to $el.
     * Each step is ['tag' => lowercaseTagName, 'index' => 1-based same-tag sibling index].
     *
     * @return list<array{tag: string, index: int}>
     */
    public static function domPath(DOMElement $el): array
    {
        $steps = [];
        $cur = $el;
        while ($cur instanceof DOMElement) {
            $tag = strtolower($cur->tagName);
            $index = 1;
            $sib = $cur->previousSibling;
            while ($sib !== null) {
                if ($sib instanceof DOMElement && strtolower($sib->tagName) === $tag) {
                    $index++;
                }
                $sib = $sib->previousSibling;
            }
            $steps[] = ['tag' => $tag, 'index' => $index];
            $parent = $cur->parentNode;
            $cur = $parent instanceof DOMElement ? $parent : null;
        }
        return array_reverse($steps);
    }

    /**
     * Resolve a DOM path (either structured array or string like "html:1 > body:1 > main:1 > section:2").
     *
     * @param string|list<array{tag: string, index: int}> $path
     */
    public static function elementAt(DOMDocument $dom, string|array $path): ?DOMElement
    {
        $steps = is_string($path) ? self::parseDomPathString($path) : $path;
        if ($steps === []) {
            return null;
        }

        $cur = $dom->documentElement;
        if (!$cur instanceof DOMElement) {
            return null;
        }

        $startIdx = 0;
        if (strtolower($steps[0]['tag']) === strtolower($cur->tagName)) {
            if ((int) ($steps[0]['index'] ?? 1) !== 1) {
                return null;
            }
            $startIdx = 1;
        }

        for ($i = $startIdx; $i < count($steps); $i++) {
            $wantTag = strtolower((string) ($steps[$i]['tag'] ?? ''));
            $wantIdx = max(1, (int) ($steps[$i]['index'] ?? 1));
            $seen = 0;
            $found = null;
            foreach ($cur->childNodes as $child) {
                if ($child instanceof DOMElement && strtolower($child->tagName) === $wantTag) {
                    $seen++;
                    if ($seen === $wantIdx) {
                        $found = $child;
                        break;
                    }
                }
            }
            if ($found === null) {
                return null;
            }
            $cur = $found;
        }

        return $cur;
    }

    /**
     * @param list<array{tag: string, index: int}> $steps
     */
    public static function formatDomPath(array $steps): string
    {
        return implode(' > ', array_map(
            static fn(array $s): string => strtolower($s['tag']) . ':' . max(1, (int) $s['index']),
            $steps
        ));
    }

    /** @return list<array{tag: string, index: int}> */
    public static function parseDomPathString(string $path): array
    {
        $parts = preg_split('/\s*>\s*/', trim($path)) ?: [];
        $steps = [];
        foreach ($parts as $part) {
            $part = trim($part);
            if ($part === '') {
                continue;
            }
            if (preg_match('/^([a-z][a-z0-9-]*)(?::(\d+)|:nth-of-type\((\d+)\))?$/i', $part, $m)) {
                $idx = isset($m[2]) && $m[2] !== '' ? (int) $m[2] : (isset($m[3]) && $m[3] !== '' ? (int) $m[3] : 1);
                $steps[] = ['tag' => strtolower($m[1]), 'index' => max(1, $idx)];
            } else {
                return [];
            }
        }
        return $steps;
    }

    /**
     * Match browser HTML5 implied <tbody> wrapping for direct <tr> children of <table>
     * so browser DOM paths and server DOM paths stay 100% aligned.
     */
    private static function normalizeImpliedTables(DOMDocument $dom): void
    {
        $tables = $dom->getElementsByTagName('table');
        foreach ($tables as $table) {
            if (!$table instanceof DOMElement) {
                continue;
            }
            $tbody = null;
            $children = [];
            foreach ($table->childNodes as $child) {
                $children[] = $child;
            }
            foreach ($children as $child) {
                if ($child instanceof DOMElement && strtolower($child->tagName) === 'tr') {
                    if ($tbody === null) {
                        $tbody = $dom->createElement('tbody');
                        $table->insertBefore($tbody, $child);
                    }
                    $tbody->appendChild($child);
                } elseif ($child instanceof DOMElement) {
                    $tbody = null;
                }
            }
        }
    }
}
