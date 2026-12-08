<?php
declare(strict_types=1);

namespace WYSite\Html;

use DOMDocument;
use DOMElement;
use DOMXPath;
use WYSite\Security\AssetPolicy;

/**
 * Cleans imported CMS / WordPress / page-builder HTML so content is portable across themes:
 * - Strips PowerPress & MediaElement wrapper bloat (converting enclosures to clean native <audio> blocks)
 * - Unwraps Elementor, Divi, Visual Composer, and redundant WP layout wrappers
 * - Strips fixed inline pixel widths/heights that break responsive themes
 * - Builds clean UTF-8 excerpts free of bare URLs and podcast player boilerplate
 */
final class ContentCleaner
{
    private const WRAPPER_CLASS_PATTERNS = [
        '/^elementor-(?:section|container|row|column|widget-wrap|widget-container|inner)$/',
        '/^et_pb_(?:section|row|column|module|text_inner)$/',
        '/^vc_(?:row|column|column-inner|wrapper)$/',
        '/^wpb_(?:wrapper|text_column)$/',
        '/^wp-block-(?:group|column|columns)__inner-container$/',
    ];

    /**
     * Strip PowerPress / MediaElement player wrappers and noise from imported post content.
     */
    public static function stripPodcastPluginBloat(string $html): string
    {
        if (!preg_match('/powerpress|wp-audio-shortcode|mejs-|podcast:\s*play\s+in\s+new\s+window/i', $html)) {
            return $html;
        }
        $dom = HtmlParser::parseFragment($html);
        $container = HtmlParser::fragmentContainer($dom);
        if (!$container instanceof DOMElement) {
            return $html;
        }
        $xpath = new DOMXPath($dom);
        $dropQueries = [
            './/*[contains(concat(" ", normalize-space(@class), " "), " powerpress_player ")]',
            './/*[contains(@class, "powerpress_links")]',
            './/p[.//a[contains(@href, "powerpress_pinw") or contains(@class, "powerpress_link")]]',
        ];
        foreach ($dropQueries as $q) {
            $nodes = $xpath->query($q, $container);
            if ($nodes !== false) {
                $list = [];
                foreach ($nodes as $n) {
                    $list[] = $n;
                }
                foreach ($list as $n) {
                    $n->parentNode?->removeChild($n);
                }
            }
        }
        return trim(HtmlParser::innerHtml($container));
    }

    /**
     * Build a clean, semantic WYSite audio player block for a podcast enclosure.
     */
    public static function renderAudioBlock(string $audioUrl, ?string $duration = null, ?string $title = null): string
    {
        $ext = strtolower(pathinfo((string) parse_url($audioUrl, PHP_URL_PATH), PATHINFO_EXTENSION));
        $mime = AssetPolicy::mimeTypeForExtension($ext ?: 'mp3');
        $safeUrl = htmlspecialchars($audioUrl, ENT_QUOTES, 'UTF-8');
        $safeMime = htmlspecialchars($mime, ENT_QUOTES, 'UTF-8');
        $meta = [];
        if ($duration !== null && trim($duration) !== '') {
            $meta[] = '<span>Duration: ' . htmlspecialchars(trim($duration), ENT_QUOTES, 'UTF-8') . '</span>';
        }
        $meta[] = '<a href="' . $safeUrl . '" download>Download audio</a>';
        $caption = $title !== null && trim($title) !== ''
            ? '<p class="wysite-audio__title">' . htmlspecialchars(trim($title), ENT_QUOTES, 'UTF-8') . '</p>'
            : '';

        return '<figure class="wysite-audio">'
            . $caption
            . '<audio controls preload="none"><source src="' . $safeUrl . '" type="' . $safeMime . '"></audio>'
            . '<figcaption class="wysite-audio__meta">' . implode(' · ', $meta) . '</figcaption>'
            . '</figure>';
    }

    /**
     * Clean page-builder wrappers and rigid inline dimensions when adopting imported content into a new theme.
     */
    public static function cleanPageBuilderMarkup(string $html): string
    {
        $html = self::stripPodcastPluginBloat($html);
        // Remove Gutenberg block comments (<!-- wp:... -->)
        $html = preg_replace('/<!--\s*\/?wp:.*?-->/si', '', $html) ?? $html;

        $dom = HtmlParser::parseFragment($html);
        $container = HtmlParser::fragmentContainer($dom);
        if (!$container instanceof DOMElement) {
            return trim($html);
        }

        // Unwrap page-builder div/section wrappers bottom-up
        $xpath = new DOMXPath($dom);
        $elements = $xpath->query('.//div | .//section | .//span', $container);
        $list = [];
        if ($elements !== false) {
            foreach ($elements as $el) {
                if ($el instanceof DOMElement) {
                    $list[] = $el;
                }
            }
        }
        foreach (array_reverse($list) as $el) {
            if ($el->hasAttribute('data-wysite-embed')) {
                continue;
            }
            $classes = preg_split('/\s+/', trim($el->getAttribute('class'))) ?: [];
            $isWrapper = false;
            foreach ($classes as $cls) {
                foreach (self::WRAPPER_CLASS_PATTERNS as $pattern) {
                    if (preg_match($pattern, $cls)) {
                        $isWrapper = true;
                        break 2;
                    }
                }
            }
            // Also strip rigid width/height px in inline styles on blocks
            if ($el->hasAttribute('style')) {
                $cleanedStyle = preg_replace('/(?:^|;)\s*(?:width|min-width|max-width|height|min-height)\s*:\s*\d+(?:\.\d+)?px\s*(?=(?:;|$))/i', '', $el->getAttribute('style')) ?? '';
                $cleanedStyle = trim($cleanedStyle, " \t\n\r;");
                if ($cleanedStyle === '') {
                    $el->removeAttribute('style');
                } else {
                    $el->setAttribute('style', $cleanedStyle);
                }
            }

            if ($isWrapper && $el->parentNode !== null) {
                while ($el->firstChild !== null) {
                    $el->parentNode->insertBefore($el->firstChild, $el);
                }
                $el->parentNode->removeChild($el);
            } elseif (strtolower($el->tagName) === 'div' && trim($el->textContent) === '' && !$xpath->query('.//img|.//svg|.//audio|.//video|.//iframe|.//hr', $el)?->length) {
                $el->parentNode?->removeChild($el);
            }
        }

        return trim(HtmlParser::innerHtml($container));
    }

    /**
     * Produce a clean UTF-8 excerpt from HTML (strips bare leading URLs and podcast player text).
     */
    public static function excerptFromHtml(string $html, int $maxChars = 180): string
    {
        $cleaned = self::stripPodcastPluginBloat($html);
        // Drop non-text elements, then put a space at block/line boundaries so strip_tags() doesn't
        // run words together ("<h1>About</h1><p>Our team" must not become "AboutOur team").
        $cleaned = preg_replace('/<(style|script|template|noscript)\b[^>]*>.*?<\/\1\s*>/is', ' ', $cleaned) ?? $cleaned;
        $cleaned = preg_replace('/<\/?(?:p|div|h[1-6]|li|ul|ol|dt|dd|dl|blockquote|pre|section|article|header|footer|aside|nav|figure|figcaption|table|tr|td|th|br|hr)\b[^>]*>/i', ' $0', $cleaned) ?? $cleaned;
        $text = html_entity_decode(strip_tags($cleaned), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        // Strip leading bare URLs (common in auto-generated WordPress excerpts with PowerPress)
        $text = preg_replace('/^\s*https?:\/\/\S+\s*/i', '', $text) ?? $text;
        $text = preg_replace('/Podcast:\s*Play in new window\s*\|\s*Download\s*(?:Subscribe:\s*RSS)?/i', '', $text) ?? $text;
        $text = trim(preg_replace('/\s+/u', ' ', $text) ?? '');

        if (mb_strlen($text, 'UTF-8') <= $maxChars) {
            return $text;
        }
        $slice = mb_substr($text, 0, $maxChars, 'UTF-8');
        $lastSpace = mb_strrpos($slice, ' ', 0, 'UTF-8');
        if ($lastSpace !== false && $lastSpace > (int) ($maxChars * 0.6)) {
            $slice = mb_substr($slice, 0, $lastSpace, 'UTF-8');
        }
        return rtrim($slice, " .,;:-") . '…';
    }

    /**
     * Convert classic WordPress double-newline plain text into semantic paragraphs (wpautop-lite)
     * while leaving already-block-structured HTML untouched.
     */
    public static function wpautop(string $content): string
    {
        $content = trim($content);
        if ($content === '') {
            return '';
        }
        // If already Gutenberg or already uses <p>/<div>/<section>/<article>, strip wp comments and return
        if (str_contains($content, '<!-- wp:') || preg_match('/<(?:p|div|section|article|h[1-6]|ul|ol|table|figure)\b/i', $content)) {
            return trim(preg_replace('/<!--\s*\/?wp:.*?-->/si', '', $content) ?? $content);
        }

        $normalized = str_replace(["\r\n", "\r"], "\n", $content);
        $paras = preg_split('/\n{2,}/', $normalized) ?: [];
        $out = [];
        foreach ($paras as $p) {
            $p = trim($p);
            if ($p === '') {
                continue;
            }
            if (preg_match('/^<(?:blockquote|pre|ul|ol|table|figure|hr|h[1-6]|audio|video|iframe)\b/i', $p)) {
                $out[] = $p;
            } else {
                $out[] = '<p>' . str_replace("\n", "<br>\n", $p) . '</p>';
            }
        }
        return implode("\n\n", $out);
    }
}
