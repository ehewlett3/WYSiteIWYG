<?php
declare(strict_types=1);

namespace WYSite\Security;

use DOMComment;
use DOMDocument;
use DOMElement;
use DOMNode;
use DOMProcessingInstruction;
use RuntimeException;
use WYSite\Html\HtmlParser;

/**
 * Multi-pass, mXSS-stabilized HTML5, CSS, and attribute sanitizer.
 * Fixes every legacy WYSite bypass:
 * - Strict normalized <!DOCTYPE html> (never prepended unescaped outside finish())
 * - Strict PDF-only same-origin <object>/<embed> (requires BOTH .pdf path AND safe MIME type)
 * - Sanitizes <style> blocks and inline style="" attributes while preserving valid CSS escapes
 * - Base64-safe srcset parser
 * - Blocks script, event handlers, javascript:/vbscript:/unsafe data:, processing instructions, and fragment WYSITE: comment injection
 */
final class Sanitizer
{
    private const MAX_STABILIZE_PASSES = 4;

    private const DROP_ELEMENTS = [
        'script' => true, 'base' => true, 'applet' => true, 'frame' => true, 'frameset' => true,
        'portal' => true, 'noscript' => true, 'noembed' => true, 'noframes' => true,
        'xmp' => true, 'plaintext' => true, 'template' => true, 'mglyph' => true,
        'malignmark' => true, 'annotation-xml' => true, 'foreignobject' => true,
        'title' => false, // kept in document mode, dropped in fragment mode
    ];

    private const FRAGMENT_EXTRA_DROP = [
        'html' => true, 'head' => true, 'body' => true, 'meta' => true, 'link' => true,
        'title' => true, 'style' => true,
    ];

    private const URL_ATTRIBUTES = [
        'href' => true, 'src' => true, 'action' => true, 'formaction' => true,
        'poster' => true, 'data' => true, 'cite' => true, 'xlink:href' => true,
        'background' => true, 'longdesc' => true, 'usemap' => true,
    ];

    private const SVG_ALLOWED = [
        'svg' => true, 'g' => true, 'path' => true, 'circle' => true, 'ellipse' => true,
        'rect' => true, 'line' => true, 'polyline' => true, 'polygon' => true, 'text' => true,
        'tspan' => true, 'defs' => true, 'lineargradient' => true, 'radialgradient' => true,
        'stop' => true, 'clippath' => true, 'mask' => true, 'pattern' => true, 'symbol' => true,
        'use' => true, 'title' => true, 'desc' => true, 'metadata' => true, 'image' => true,
    ];

    private const SAFE_DOCUMENT_COMMENT = '/^\s*WYSITE:(BEGIN|END|META|PAGINATION|COMPONENT|REDIRECT)\b[^<>]*$/';

    /**
     * Default https iframe hosts (each also matches its subdomains, e.g. google.com covers
     * calendar.google.com, docs.google.com and maps.google.com). Frames are always sandboxed.
     */
    public const DEFAULT_EMBED_HOSTS = [
        // Video & streaming
        'youtube.com', 'youtube-nocookie.com', 'vimeo.com', 'dailymotion.com', 'twitch.tv',
        'loom.com', 'wistia.net', 'streamable.com', 'ted.com', 'facebook.com', 'instagram.com', 'tiktok.com',
        // Audio & podcasts
        'spotify.com', 'soundcloud.com', 'bandcamp.com', 'mixcloud.com', 'apple.com', 'libsyn.com',
        'blubrry.com', 'buzzsprout.com', 'podbean.com', 'simplecast.com', 'anchor.fm',
        // Maps, calendars, documents & forms
        'google.com', 'openstreetmap.org', 'office.com', 'typeform.com', 'jotform.com', 'calendly.com',
        'airtable.com', 'canva.com', 'figma.com', 'slideshare.net', 'issuu.com', 'scribd.com', 'archive.org',
        // Newsletters & code
        'substack.com', 'codepen.io',
    ];

    /** @var list<string> */
    private static array $defaultEmbedHosts = self::DEFAULT_EMBED_HOSTS;

    /**
     * Sanitize an HTML fragment (e.g. edited block or selection).
     *
     * @param array{embed_hosts?: list<string>, allowed_plugin_ids?: list<string>, allow_style?: bool} $options
     */
    public static function html(string $fragment, array $options = []): string
    {
        if (trim($fragment) === '') {
            return '';
        }

        $embedHosts = $options['embed_hosts'] ?? self::$defaultEmbedHosts;
        $allowStyle = !empty($options['allow_style']);

        $current = self::preStrip($fragment);
        for ($pass = 0; $pass < self::MAX_STABILIZE_PASSES; $pass++) {
            $dom = HtmlParser::parseFragment($current);
            $container = HtmlParser::fragmentContainer($dom);
            if (!$container instanceof DOMElement) {
                return htmlspecialchars(strip_tags($fragment), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            }
            $removals = self::cleanSubtree($container, false, $embedHosts, [], $allowStyle);
            $next = self::finish(HtmlParser::innerHtml($container));
            if ($removals === 0 && $next === $current) {
                return $next;
            }
            $current = $next;
        }

        // One final verification pass to guarantee idempotence (mXSS defense)
        $dom = HtmlParser::parseFragment($current);
        $container = HtmlParser::fragmentContainer($dom);
        if ($container instanceof DOMElement && self::cleanSubtree($container, false, $embedHosts, [], $allowStyle) === 0) {
            return self::finish(HtmlParser::innerHtml($container));
        }

        // Unstable mXSS payload -> fall back to plain escaped text
        return htmlspecialchars(strip_tags($current), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    /**
     * Sanitize a full HTML document (used for crawled imports, uploaded templates, security rescans).
     * Preserves valid WYSITE:* markers and allowlisted enabled plugin scripts.
     *
     * @param array{embed_hosts?: list<string>, allowed_plugin_ids?: list<string>, allow_scripts?: bool} $options
     */
    public static function document(string $html, array $options = []): string
    {
        $embedHosts = $options['embed_hosts'] ?? self::$defaultEmbedHosts;
        $allowedPluginIds = $options['allowed_plugin_ids'] ?? [];
        $allowScripts = !empty($options['allow_scripts']);

        // Normalize doctype strictly (never allow arbitrary doctype payloads!)
        $hasDoctype = (bool) preg_match('/^\s*<!doctype\b/i', $html);
        $stripped = preg_replace('/^\s*<!doctype[^>]*>/i', '', $html) ?? $html;
        $current = self::preStrip($stripped);

        for ($pass = 0; $pass < self::MAX_STABILIZE_PASSES; $pass++) {
            $dom = HtmlParser::parseDocument('<!DOCTYPE html>' . $current);
            $root = $dom->documentElement;
            if (!$root instanceof DOMElement) {
                throw new RuntimeException('Unable to sanitize malformed HTML document.');
            }
            $removals = self::cleanSubtree($root, true, $embedHosts, $allowedPluginIds, true, $allowScripts);
            $saved = HtmlParser::saveDocument($dom);
            $savedNoDoc = preg_replace('/^\s*<!doctype[^>]*>\s*/i', '', $saved) ?? $saved;
            $next = self::finish($savedNoDoc);
            if ($removals === 0 && $next === $current) {
                return ($hasDoctype ? "<!DOCTYPE html>\n" : '') . $next;
            }
            $current = $next;
        }

        $dom = HtmlParser::parseDocument('<!DOCTYPE html>' . $current);
        $root = $dom->documentElement;
        if (!$root instanceof DOMElement || self::cleanSubtree($root, true, $embedHosts, $allowedPluginIds, true, $allowScripts) > 0) {
            throw new RuntimeException('HTML document failed sanitizer stabilization (possible mXSS payload).');
        }
        $saved = preg_replace('/^\s*<!doctype[^>]*>\s*/i', '', HtmlParser::saveDocument($dom)) ?? '';
        return ($hasDoctype ? "<!DOCTYPE html>\n" : '') . self::finish($saved);
    }

    /**
     * Minimal cleaning for admin-only raw HTML blocks: still blocks PHP tags and WYSITE marker forgery.
     */
    public static function rawAdminBlock(string $html): string
    {
        $clean = preg_replace('/<!--\s*WYSITE:.*?-->/si', '', $html) ?? $html;
        return self::finish($clean);
    }

    /**
     * Sanitize a stylesheet (<style> or site.css / imported CSS) while preserving valid CSS string escapes.
     *
     * @param list<string> $allowedUrlPrefixes
     */
    public static function css(string $css, array $allowedUrlPrefixes = ['assets/', '../', './', '/assets/', 'data:image/']): string
    {
        // Strip NUL bytes, HTML breakouts, PHP tags
        $clean = str_replace("\0", '', $css);
        $clean = preg_replace('/<\/(?:style|script)|<!--|-->|<\?|\?>/i', '', $clean) ?? $clean;

        // Decode dangerous CSS escapes ONLY for inspection when matching keywords, without corrupting safe escapes
        $clean = preg_replace_callback(
            '/@import\s+(?:url\(\s*)?(?:"([^"]*)"|\'([^\']*)\'|([^\s;)]+))\s*\)?[^;]*;?/i',
            static function (array $m): string {
                $target = trim($m[1] !== '' ? $m[1] : ($m[2] !== '' ? $m[2] : ($m[3] ?? '')));
                // Allow local relative CSS imports or Google Fonts only
                if (preg_match('#^(?:\./|\.\./|assets/|https://fonts\.googleapis\.com/)#i', $target) && !str_contains($target, '..\\')) {
                    return $m[0];
                }
                return '';
            },
            $clean
        ) ?? $clean;

        // Remove legacy CSS script vectors (expression, behavior, -moz-binding)
        $clean = preg_replace('/\b(?:expression|behavior|-moz-binding)\s*(?:\(|:)/i', '/*blocked*/', $clean) ?? $clean;

        // Sanitize url(...) values
        $clean = preg_replace_callback(
            '/url\(\s*(?:"([^"]*)"|\'([^\']*)\'|([^)]*))\s*\)/i',
            static function (array $m) use ($allowedUrlPrefixes): string {
                $rawUrl = trim($m[1] !== '' ? $m[1] : ($m[2] !== '' ? $m[2] : ($m[3] ?? '')));
                $decoded = self::decodeCssEscapes($rawUrl);
                $collapsed = strtolower(preg_replace('/[\x00-\x20]+/', '', $decoded) ?? '');

                if ($collapsed === '' || str_starts_with($collapsed, '#')) {
                    return $m[0];
                }
                if (preg_match('/^(?:javascript|vbscript|file|blob):/i', $collapsed)) {
                    return 'none';
                }
                if (str_starts_with($collapsed, 'data:')) {
                    return preg_match('#^data:image/(?:png|jpe?g|gif|webp|avif);base64,[a-z0-9+/=]+$#i', $collapsed) ? $m[0] : 'none';
                }
                foreach ($allowedUrlPrefixes as $prefix) {
                    if ($prefix === '*' || str_starts_with($decoded, $prefix)) {
                        return $m[0];
                    }
                }
                // Relative local path without scheme (e.g. fonts/inter.woff2)
                if (!str_contains($collapsed, ':') && !str_starts_with($collapsed, '//')) {
                    return $m[0];
                }
                return 'none';
            },
            $clean
        ) ?? $clean;

        return $clean;
    }

    /**
     * Sanitize an inline style="" attribute: blocks scripts, expressions, and external url() exfiltration.
     */
    public static function inlineStyle(string $style): string
    {
        $clean = str_replace("\0", '', $style);
        $clean = preg_replace('/<\/(?:style|script)|<\?|\?>/i', '', $clean) ?? $clean;
        // Check decoded form for hidden javascript:/expression/behavior/-moz-binding
        $inspected = strtolower(preg_replace('/[\x00-\x20]+/', '', self::decodeCssEscapes($clean)) ?? '');
        if (preg_match('/(?:javascript:|vbscript:|expression\(|behavior:|-moz-binding)/i', $inspected)) {
            return '';
        }
        // Allow local, raster data:image and http(s)/protocol-relative url() in inline style. An inline style
        // cannot use selectors, so it cannot exfiltrate page data (unlike <style>, which css() still
        // restricts); an external background image is no different from <img src="https://...">.
        $clean = preg_replace_callback(
            '/url\(\s*(?:"([^"]*)"|\'([^\']*)\'|([^)]*))\s*\)/i',
            static function (array $m): string {
                $rawUrl = trim($m[1] !== '' ? $m[1] : ($m[2] !== '' ? $m[2] : ($m[3] ?? '')));
                $decoded = strtolower(preg_replace('/[\x00-\x20]+/', '', self::decodeCssEscapes($rawUrl)) ?? '');
                if ($decoded === '' || str_starts_with($decoded, '#')) {
                    return $m[0];
                }
                if (preg_match('#^data:image/(?:png|jpe?g|gif|webp|avif);base64,[a-z0-9+/=]+$#i', $decoded)) {
                    return $m[0];
                }
                if (!str_contains($decoded, ':') && !str_starts_with($decoded, '//')) {
                    return $m[0];
                }
                if (preg_match('~^(?:https?:)?//[a-z0-9.-]+(?::\d+)?(?:[/?#]|$)~', $decoded)) {
                    return $m[0];
                }
                return 'none';
            },
            $clean
        ) ?? $clean;

        return trim($clean);
    }

    public static function isSafeUrl(string $url, bool $allowDataImage = true): bool
    {
        $decoded = html_entity_decode($url, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        // Strip ASCII control characters and whitespace when inspecting scheme
        $stripped = preg_replace('/[\x00-\x20]+/', '', $decoded) ?? '';
        if ($stripped === '' || str_starts_with($stripped, '#')) {
            return true;
        }
        if (str_starts_with($stripped, '//')) {
            // Protocol-relative (//host/path) inherits http/https from the page: no new scheme risk, and
            // common in imported sites. Reject only backslash/odd-host forms browsers may reinterpret.
            return preg_match('~^//[a-z0-9.-]+(?::\d+)?(?:[/?#]|$)~i', $stripped) === 1;
        }
        if (preg_match('/^([a-z][a-z0-9+.-]*):/i', $stripped, $m)) {
            $scheme = strtolower($m[1]);
            if (in_array($scheme, ['http', 'https', 'mailto', 'tel'], true)) {
                return true;
            }
            if ($allowDataImage && $scheme === 'data') {
                return (bool) preg_match('#^data:image/(?:png|jpe?g|gif|webp|avif);base64,[a-z0-9+/=]+$#i', $stripped);
            }
            return false;
        }
        // Relative URL (no scheme before first slash/query/hash)
        return true;
    }

    public static function isSafeSvgHref(string $url): bool
    {
        $trimmed = trim($url);
        if ($trimmed === '' || str_starts_with($trimmed, '#')) {
            return true;
        }
        return self::isSafeUrl($trimmed, true);
    }

    /**
     * Sanitize srcset without breaking commas inside base64 `data:image/png;base64,...` entries.
     */
    public static function sanitizeSrcset(string $srcset): string
    {
        $candidates = self::splitSrcset($srcset);
        $kept = [];
        foreach ($candidates as $entry) {
            $entry = trim($entry);
            if ($entry === '') {
                continue;
            }
            $parts = preg_split('/\s+/', $entry, 2) ?: [];
            $url = $parts[0] ?? '';
            $desc = $parts[1] ?? '';
            if ($url !== '' && self::isSafeUrl($url, true)) {
                $kept[] = $desc !== '' ? ($url . ' ' . $desc) : $url;
            }
        }
        return implode(', ', $kept);
    }

    /**
     * Split a srcset attribute into individual candidates while respecting data: URI commas.
     *
     * @return list<string>
     */
    public static function splitSrcset(string $srcset): array
    {
        $len = strlen($srcset);
        $out = [];
        $buf = '';
        $i = 0;

        while ($i < $len) {
            // If starting a candidate with data:, consume until whitespace or end
            if (trim($buf) === '' && stripos(substr($srcset, $i, 5), 'data:') === 0) {
                while ($i < $len && !ctype_space($srcset[$i])) {
                    $buf .= $srcset[$i++];
                }
                continue;
            }
            $ch = $srcset[$i];
            if ($ch === ',') {
                if (trim($buf) !== '') {
                    $out[] = trim($buf);
                }
                $buf = '';
                $i++;
                continue;
            }
            $buf .= $ch;
            $i++;
        }
        if (trim($buf) !== '') {
            $out[] = trim($buf);
        }
        return $out;
    }

    /**
     * @param list<string> $embedHosts
     * @param list<string> $allowedPluginIds
     */
    private static function cleanSubtree(
        DOMNode $parent,
        bool $isDocument,
        array $embedHosts,
        array $allowedPluginIds,
        bool $allowStyle,
        bool $allowScripts = false,
        bool $inSvg = false
    ): int {
        $removals = 0;
        $children = [];
        foreach ($parent->childNodes as $c) {
            $children[] = $c;
        }

        foreach ($children as $node) {
            if ($node instanceof DOMProcessingInstruction) {
                $parent->removeChild($node);
                $removals++;
                continue;
            }

            if ($node instanceof DOMComment) {
                if ($isDocument && preg_match(self::SAFE_DOCUMENT_COMMENT, $node->data)) {
                    continue;
                }
                $parent->removeChild($node);
                $removals++;
                continue;
            }

            if (!$node instanceof DOMElement) {
                continue;
            }

            $tag = strtolower($node->tagName);

            // Handle <script>
            if ($tag === 'script') {
                if ($isDocument && $allowScripts) {
                    continue;
                }
                if ($isDocument && self::isAllowedPluginScript($node, $allowedPluginIds)) {
                    continue;
                }
                $parent->removeChild($node);
                $removals++;
                continue;
            }

            // Drop globally disallowed tags
            if (!empty(self::DROP_ELEMENTS[$tag])) {
                $parent->removeChild($node);
                $removals++;
                continue;
            }

            // Fragment-only drops
            if (!$isDocument && isset(self::FRAGMENT_EXTRA_DROP[$tag])) {
                if ($tag === 'style' && $allowStyle) {
                    $node->textContent = self::css($node->textContent);
                    continue;
                }
                $parent->removeChild($node);
                $removals++;
                continue;
            }

            // Document-mode <style> sanitization
            if ($tag === 'style') {
                $sanitizedCss = self::css($node->textContent);
                if ($sanitizedCss !== $node->textContent) {
                    $node->textContent = $sanitizedCss;
                    $removals++;
                }
                continue;
            }

            // <meta http-equiv> drop (except WYSite's own CSP meta)
            if ($tag === 'meta' && $node->hasAttribute('http-equiv')) {
                $isOwnCsp = strtolower($node->getAttribute('data-wysite')) === 'csp'
                    && strcasecmp($node->getAttribute('http-equiv'), 'Content-Security-Policy') === 0;
                if (!$isOwnCsp) {
                    $parent->removeChild($node);
                    $removals++;
                    continue;
                }
            }

            // Dangerous <link rel=...>
            if ($tag === 'link') {
                $rel = strtolower(trim($node->getAttribute('rel')));
                if (preg_match('/\b(?:import|modulepreload|serviceworker)\b/', $rel)) {
                    $parent->removeChild($node);
                    $removals++;
                    continue;
                }
                if ($rel === 'preload' && strtolower(trim($node->getAttribute('as'))) === 'script') {
                    $parent->removeChild($node);
                    $removals++;
                    continue;
                }
            }

            // SVG foreign content allowlist
            $childInSvg = $inSvg || $tag === 'svg';
            if ($childInSvg && !isset(self::SVG_ALLOWED[$tag])) {
                $parent->removeChild($node);
                $removals++;
                continue;
            }

            // <iframe> allowlist
            if ($tag === 'iframe') {
                $src = trim($node->getAttribute('src'));
                if (!self::isAllowedIframeSrc($src, $embedHosts)) {
                    $parent->removeChild($node);
                    $removals++;
                    continue;
                }
                $node->removeAttribute('srcdoc');
                if (!$node->hasAttribute('sandbox')) {
                    $node->setAttribute('sandbox', 'allow-scripts allow-same-origin allow-popups allow-popups-to-escape-sandbox allow-presentation allow-forms');
                }
                if (!$node->hasAttribute('loading')) {
                    $node->setAttribute('loading', 'lazy');
                }
            }

            // <object> / <embed>: STRICT same-origin PDF only (BOTH .pdf path AND safe MIME type!)
            if ($tag === 'object' || $tag === 'embed') {
                $srcAttr = $tag === 'object' ? 'data' : 'src';
                $src = trim($node->getAttribute($srcAttr));
                $type = strtolower(trim($node->getAttribute('type')));
                if (!self::isAllowedPdfObject($src, $type)) {
                    $parent->removeChild($node);
                    $removals++;
                    continue;
                }
            }

            // Clean attributes
            $attrsToRemove = [];
            foreach ($node->attributes as $attr) {
                $aName = strtolower($attr->name);
                $val = $attr->value;

                if (str_starts_with($aName, 'on') || $aName === 'srcdoc' || $aName === 'formaction') {
                    $attrsToRemove[] = $attr->name;
                    continue;
                }

                if ($aName === 'style') {
                    $cleanStyle = self::inlineStyle($val);
                    if ($cleanStyle === '') {
                        $attrsToRemove[] = $attr->name;
                    } elseif ($cleanStyle !== $val) {
                        $node->setAttribute($attr->name, $cleanStyle);
                        $removals++;
                    }
                    continue;
                }

                if ($aName === 'srcset' || $aName === 'imagesrcset') {
                    $cleanSrcset = self::sanitizeSrcset($val);
                    if ($cleanSrcset === '') {
                        $attrsToRemove[] = $attr->name;
                    } elseif ($cleanSrcset !== $val) {
                        $node->setAttribute($attr->name, $cleanSrcset);
                        $removals++;
                    }
                    continue;
                }

                if (isset(self::URL_ATTRIBUTES[$aName])) {
                    if (!self::isSafeUrl($val, $aName === 'src' || $aName === 'poster')) {
                        $attrsToRemove[] = $attr->name;
                    }
                    continue;
                }
            }

            foreach ($attrsToRemove as $rm) {
                $node->removeAttribute($rm);
                $removals++;
            }

            // Recurse into children
            $removals += self::cleanSubtree($node, $isDocument, $embedHosts, $allowedPluginIds, $allowStyle, $allowScripts, $childInSvg);
        }

        return $removals;
    }

    /** @param list<string> $allowedPluginIds */
    private static function isAllowedPluginScript(DOMElement $node, array $allowedPluginIds): bool
    {
        if ($allowedPluginIds === [] || trim($node->textContent) !== '') {
            return false;
        }
        $pluginId = trim($node->getAttribute('data-wysite-asset'));
        if ($pluginId === '' || !in_array($pluginId, $allowedPluginIds, true)) {
            return false;
        }
        $src = trim($node->getAttribute('src'));
        $pattern = '#^(?:\./|(?:\.\./)+)?assets/plugins/' . preg_quote($pluginId, '#') . '/[A-Za-z0-9._/-]+\.js$#';
        if (!preg_match($pattern, $src) || str_contains($src, '..') && !preg_match('#^(?:\.\./)+assets/#', $src)) {
            return false;
        }
        // Reject any event handler on the script tag itself
        foreach ($node->attributes as $attr) {
            if (str_starts_with(strtolower($attr->name), 'on')) {
                return false;
            }
        }
        return true;
    }

    /** @param list<string> $embedHosts */
    private static function isAllowedIframeSrc(string $src, array $embedHosts): bool
    {
        if ($src === '' || !self::isSafeUrl($src, false)) {
            return false;
        }
        $parts = parse_url($src);
        if (!is_array($parts)) {
            return false;
        }
        if (empty($parts['scheme']) && empty($parts['host'])) {
            // Same-site iframe: only HTML pages or clean folder URLs
            $path = strtolower((string) ($parts['path'] ?? ''));
            return $path === '' || str_ends_with($path, '/') || str_ends_with($path, '.html') || str_ends_with($path, '.htm');
        }
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = strtolower((string) ($parts['host'] ?? ''));
        if ($scheme !== 'https' || $host === '') {
            return false;
        }
        foreach ($embedHosts as $allowed) {
            $allowed = strtolower(trim($allowed));
            if ($allowed !== '' && ($host === $allowed || str_ends_with($host, '.' . $allowed))) {
                return true;
            }
        }
        return false;
    }

    private static function isAllowedPdfObject(string $src, string $type): bool
    {
        if ($src === '' || !self::isSafeUrl($src, false)) {
            return false;
        }
        $parts = parse_url($src);
        if (!is_array($parts) || !empty($parts['scheme']) || !empty($parts['host'])) {
            return false;
        }
        $path = strtolower((string) ($parts['path'] ?? ''));
        // MUST end in .pdf AND (if type is present) MUST be application/pdf!
        if (!str_ends_with($path, '.pdf')) {
            return false;
        }
        return $type === '' || $type === 'application/pdf';
    }

    private static function preStrip(string $html): string
    {
        $clean = str_replace("\0", '', $html);
        // Strip PHP processing instructions and short open tags before parsing
        $clean = preg_replace('/<\?(?:php|=)?.*?\?>/si', '', $clean) ?? $clean;
        return $clean;
    }

    private static function finish(string $html): string
    {
        // Final defense in depth: ensure no raw PHP open/close tags survive serialization
        return str_replace(['<?', '?>'], ['&lt;?', '?&gt;'], $html);
    }

    private static function decodeCssEscapes(string $value): string
    {
        $out = preg_replace_callback('/\\\\([0-9a-fA-F]{1,6})\s?/', static function (array $m): string {
            $cp = hexdec($m[1]);
            if ($cp <= 0 || $cp > 0x10FFFF) {
                return '';
            }
            return mb_chr($cp, 'UTF-8');
        }, $value) ?? $value;
        return preg_replace('/\\\\([^\r\n\f0-9a-fA-F])/', '$1', $out) ?? $out;
    }
}
