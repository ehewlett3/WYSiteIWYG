<?php
declare(strict_types=1);

namespace WYSitePlugins\LatestPosts;

use DOMDocument;
use DOMElement;

/**
 * Reads an RSS 2.0 or Atom feed into plain items: title, link, summary (text only), time and audio address.
 * Post bodies are never read. Feeds with a DOCTYPE are refused, so no entity can be declared or expanded.
 */
final class FeedReader
{
    private const SUMMARY_MAX = 220;

    /** @return array{name: string, items: list<array{title: string, url: string, summary: string, at: int, audio: string}>}|null null when it isn't a feed */
    public static function parse(string $xml, int $limit = 50): ?array
    {
        $xml = ltrim($xml, "\xEF\xBB\xBF \t\r\n");
        if ($xml === '' || stripos($xml, '<!DOCTYPE') !== false) {
            return null;
        }
        $doc = new DOMDocument();
        $before = libxml_use_internal_errors(true);
        $loaded = $doc->loadXML($xml, LIBXML_NONET | LIBXML_COMPACT);
        libxml_clear_errors();
        libxml_use_internal_errors($before);
        $root = $doc->documentElement;
        if (!$loaded || $root === null) {
            return null;
        }
        if ($root->localName === 'feed') {
            $channel = $root;
            $tag = 'entry';
        } elseif ($root->localName === 'rss' && ($channel = self::child($root, 'channel')) !== null) {
            $tag = 'item';
        } else {
            return null;
        }

        $items = [];
        foreach ($channel->childNodes as $node) {
            if (!$node instanceof DOMElement || $node->localName !== $tag) {
                continue;
            }
            $item = self::item($node);
            if ($item !== null) {
                $items[] = $item;
            }
        }
        // Newest first. The sort is stable, so undated items keep the feed's order, after the dated ones.
        usort($items, static fn(array $a, array $b): int => $b['at'] <=> $a['at']);
        return ['name' => self::text(self::child($channel, 'title')?->textContent ?? ''), 'items' => array_slice($items, 0, $limit)];
    }

    /** @return array{title: string, url: string, summary: string, at: int, audio: string}|null */
    private static function item(DOMElement $node): ?array
    {
        $url = '';
        $audio = '';
        foreach ($node->childNodes as $el) {
            if (!$el instanceof DOMElement) {
                continue;
            }
            $isMedia = $el->localName === 'enclosure' || ($el->localName === 'link' && $el->getAttribute('rel') === 'enclosure');
            if ($isMedia) {
                if ($audio === '' && str_starts_with(strtolower($el->getAttribute('type')), 'audio/')) {
                    $audio = self::webUrl($el->getAttribute('url') ?: $el->getAttribute('href'));
                }
            } elseif ($el->localName === 'link' && $url === '' && in_array($el->getAttribute('rel'), ['', 'alternate'], true)) {
                $url = self::webUrl($el->getAttribute('href') ?: $el->textContent);
            }
        }
        $title = self::text(self::child($node, 'title')?->textContent ?? '');
        if ($title === '' || $url === '') {
            return null;
        }
        $when = '';
        foreach (['pubDate', 'published', 'updated', 'date'] as $name) {
            $when = $when !== '' ? $when : trim(self::child($node, $name)?->textContent ?? '');
        }
        $summary = self::child($node, 'description') ?? self::child($node, 'summary');
        return [
            'title' => mb_substr($title, 0, 300),
            'url' => $url,
            'summary' => self::shorten(self::text($summary?->textContent ?? '')),
            'at' => $when !== '' ? max(0, (int) strtotime($when)) : 0,
            'audio' => $audio,
        ];
    }

    private static function child(DOMElement $parent, string $name): ?DOMElement
    {
        foreach ($parent->childNodes as $el) {
            if ($el instanceof DOMElement && $el->localName === $name) {
                return $el;
            }
        }
        return null;
    }

    /** Feed text may hold HTML: keep its words only. */
    private static function text(string $raw): string
    {
        $raw = preg_replace('#<(script|style)\b.*?</\1\s*>#is', ' ', $raw) ?? '';
        $raw = preg_replace('#<(br|/p|/div|/li|/h[1-6])\b[^>]*>#i', ' ', $raw) ?? '';
        $text = html_entity_decode(strip_tags($raw), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        return trim(preg_replace('/\s+/u', ' ', $text) ?? '');
    }

    private static function shorten(string $text): string
    {
        if (mb_strlen($text) <= self::SUMMARY_MAX) {
            return $text;
        }
        $cut = mb_substr($text, 0, self::SUMMARY_MAX);
        return rtrim(preg_replace('/\s+\S*$/u', '', $cut) ?? $cut, " ,;:.–—-") . '…';
    }

    private static function webUrl(string $url): string
    {
        $url = trim($url);
        return preg_match('#^https?://[^\s"\'<>]+$#i', $url) ? $url : '';
    }
}
