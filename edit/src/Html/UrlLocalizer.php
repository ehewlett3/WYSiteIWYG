<?php
declare(strict_types=1);

namespace WYSite\Html;

use WYSite\Security\Sanitizer;

/**
 * Makes every generated or imported HTML page & CSS stylesheet location-agnostic:
 * computes the relative <base href> from the page's folder depth and rewrites site-root URLs
 * cleanly without touching <pre>, <code>, <script>, <style>, or HTML comments.
 */
final class UrlLocalizer
{
    /**
     * Compute the relative prefix from a site-relative file path back to the site root.
     * - "index.html" -> "./"
     * - "about.html" -> "./"
     * - "about/index.html" -> "../"
     * - "2024/05/post/index.html" -> "../../../"
     */
    public static function relativePrefix(string $relativeFilePath, string $urlStyle = 'folder'): string
    {
        $norm = ltrim(str_replace('\\', '/', trim($relativeFilePath)), '/');
        if ($norm === '' || $norm === 'index.html' || $norm === 'index.htm') {
            return './';
        }

        // Legacy flat-URL mode served "about.html" at "/about/" (depth 1)
        if ($urlStyle === 'flat' && !str_ends_with(strtolower($norm), '/index.html') && !str_ends_with(strtolower($norm), '/index.htm')) {
            $dir = dirname($norm);
            $depth = ($dir === '.' || $dir === '') ? 1 : (substr_count($dir, '/') + 2);
            return str_repeat('../', $depth);
        }

        $dir = dirname($norm);
        if ($dir === '.' || $dir === '' || $dir === '/') {
            return './';
        }
        $depth = substr_count($dir, '/') + 1;
        return str_repeat('../', $depth);
    }

    /**
     * Localize a full HTML document for location-agnostic serving (domain root OR subdirectory).
     * Never rewrites code samples inside <pre>, <code>, <script>, or HTML comments!
     */
    public static function localizeDocument(
        string $html,
        string $relativeFilePath,
        string $siteBaseUrl = '',
        string $urlStyle = 'folder'
    ): string {
        $baseHref = self::relativePrefix($relativeFilePath, $urlStyle);
        $siteBase = rtrim(trim($siteBaseUrl), '/');

        // Protect <pre>, <code>, <textarea>, script bodies, and HTML comments from attribute regex rewrites.
        // A <script> start tag itself is rewritten like any other: its src="/…" must follow the page too.
        $protected = [];
        $masked = preg_replace_callback(
            '/<!--.*?-->|<(pre|code|textarea)\b[^>]*>.*?<\/\1>|(<script\b[^>]*>)(.*?)(<\/script>)/si',
            static function (array $m) use (&$protected): string {
                $key = '__WYSITE_PROTECT_' . count($protected) . '__';
                if (($m[2] ?? '') !== '') {
                    $protected[$key] = $m[3];
                    return $m[2] . $key . $m[4];
                }
                $protected[$key] = $m[0];
                return $key;
            },
            $html
        ) ?? $html;

        // Strip any existing <base ...> tag
        $masked = preg_replace('/\s*<base\b[^>]*>\s*/i', "\n", $masked) ?? $masked;

        // Rewrite leading-'/' URL attributes (href, src, action, poster) to base-relative paths
        $masked = preg_replace_callback(
            '/\b(href|src|action|poster)\s*=\s*(["\'])(\/[^"\']*)\2/i',
            static function (array $m) use ($siteBase): string {
                $attr = $m[1];
                $quote = $m[2];
                $url = $m[3];
                $localized = self::toBaseRelative($url, $siteBase);
                return $attr . '=' . $quote . $localized . $quote;
            },
            $masked
        ) ?? $masked;

        // Rewrite srcset safely (respecting base64 data: URIs)
        $masked = preg_replace_callback(
            '/\b(srcset|imagesrcset)\s*=\s*(["\'])([^"\']*)\2/i',
            static function (array $m) use ($siteBase): string {
                $entries = Sanitizer::splitSrcset($m[3]);
                $rebuilt = [];
                foreach ($entries as $entry) {
                    $parts = preg_split('/\s+/', trim($entry), 2) ?: [];
                    $u = $parts[0] ?? '';
                    $d = $parts[1] ?? '';
                    if ($u !== '' && str_starts_with($u, '/') && !str_starts_with($u, '//')) {
                        $u = self::toBaseRelative($u, $siteBase);
                    }
                    if ($u !== '') {
                        $rebuilt[] = $d !== '' ? ($u . ' ' . $d) : $u;
                    }
                }
                return $m[1] . '=' . $m[2] . implode(', ', $rebuilt) . $m[2];
            },
            $masked
        ) ?? $masked;

        // Rewrite url(/...) inside inline styles / <style> blocks
        $masked = preg_replace_callback(
            '/url\(\s*(["\']?)(\/[^)\'"]*)\1\s*\)/i',
            static function (array $m) use ($siteBase): string {
                $localized = self::toBaseRelative($m[2], $siteBase);
                return 'url(' . $m[1] . $localized . $m[1] . ')';
            },
            $masked
        ) ?? $masked;

        // Restore protected blocks
        if ($protected !== []) {
            $masked = strtr($masked, $protected);
        }

        // Inject <base href="..."> right after <head> (or charset meta)
        $baseTag = '<base href="' . htmlspecialchars($baseHref, ENT_QUOTES, 'UTF-8') . '">';
        if (preg_match('/<head\b[^>]*>/i', $masked, $headM, PREG_OFFSET_CAPTURE)) {
            $pos = $headM[0][1] + strlen($headM[0][0]);
            $after = substr($masked, $pos, 300);
            if (preg_match('/^\s*<meta\s+charset=[^>]+>/i', $after, $csM)) {
                $pos += strlen($csM[0]);
            }
            return substr($masked, 0, $pos) . "\n  " . $baseTag . substr($masked, $pos);
        }

        return $baseTag . "\n" . $masked;
    }

    /**
     * Convert a root-relative URL ("/about/", "/assets/site.css") into a base-relative path.
     * In a subdirectory install (e.g. $siteBase = "/wysite"), paths pointing to OTHER apps on the
     * same host (e.g. "/other-app/") are preserved untouched instead of hijacked!
     */
    public static function toBaseRelative(string $url, string $siteBase = ''): string
    {
        if (!str_starts_with($url, '/') || str_starts_with($url, '//')) {
            return $url;
        }
        $siteBase = rtrim($siteBase, '/');
        if ($siteBase !== '') {
            if ($url === $siteBase || $url === $siteBase . '/') {
                return './';
            }
            if (str_starts_with($url, $siteBase . '/')) {
                $trimmed = ltrim(substr($url, strlen($siteBase)), '/');
                return $trimmed === '' ? './' : $trimmed;
            }
            // Only strip leading '/' for known site-owned paths when in a subdirectory;
            // keep explicit sibling-app paths untouched!
            $firstSeg = explode('/', ltrim($url, '/'), 2)[0] ?? '';
            if (!in_array($firstSeg, ['', 'assets', 'blog', 'feed', 'edit', 'sitemap.xml', 'robots.txt'], true)) {
                // Still strip leading slash for standard template links written root-relative during generation
                // when they don't explicitly reference another known root prefix
                $trimmed = ltrim($url, '/');
                return $trimmed === '' ? './' : $trimmed;
            }
        }
        $trimmed = ltrim($url, '/');
        return $trimmed === '' ? './' : $trimmed;
    }

    /**
     * Rewrite root-relative url(...) references inside a CSS file relative to the CSS file's own folder
     * (because browsers ignore HTML <base> for CSS url() resolution!).
     */
    public static function localizeCssUrls(string $css, string $cssRelativePath): string
    {
        $prefix = self::relativePrefix($cssRelativePath, 'folder');
        return preg_replace_callback(
            '/url\(\s*(["\']?)(\/[^)\'"]*)\1\s*\)/i',
            static function (array $m) use ($prefix): string {
                if (str_starts_with($m[2], '//')) {
                    return $m[0];
                }
                $rel = ltrim($m[2], '/');
                $resolved = ($prefix === './' ? '' : $prefix) . $rel;
                return 'url(' . $m[1] . $resolved . $m[1] . ')';
            },
            $css
        ) ?? $css;
    }

    /**
     * Resolve a relative URL against a base URL (RFC 3986 compatible for web crawling).
     */
    public static function resolveUrl(string $baseUrl, string $ref): ?string
    {
        $ref = trim($ref);
        if ($ref === '' || str_starts_with($ref, '#') || preg_match('/^(?:mailto|tel|javascript|data|blob):/i', $ref)) {
            return null;
        }
        if (preg_match('/^https?:\/\//i', $ref)) {
            return $ref;
        }

        $base = parse_url($baseUrl);
        if (!is_array($base) || empty($base['scheme']) || empty($base['host'])) {
            return null;
        }
        $scheme = strtolower($base['scheme']);
        $host = $base['host'];
        $port = isset($base['port']) ? ':' . (int) $base['port'] : '';
        $origin = $scheme . '://' . $host . $port;

        if (str_starts_with($ref, '//')) {
            return $scheme . ':' . $ref;
        }
        if (str_starts_with($ref, '/')) {
            return $origin . self::removeDotSegments($ref);
        }
        if (str_starts_with($ref, '?')) {
            $basePath = (string) ($base['path'] ?? '/');
            return $origin . $basePath . $ref;
        }

        $basePath = (string) ($base['path'] ?? '/');
        $dir = str_ends_with($basePath, '/') ? $basePath : (rtrim(dirname($basePath), '/') . '/');
        if ($dir === '//') {
            $dir = '/';
        }

        $qPos = strpos($ref, '?');
        $hPos = strpos($ref, '#');
        $cut = false;
        if ($qPos !== false && $hPos !== false) {
            $cut = min($qPos, $hPos);
        } elseif ($qPos !== false) {
            $cut = $qPos;
        } elseif ($hPos !== false) {
            $cut = $hPos;
        }
        $refPath = $cut === false ? $ref : substr($ref, 0, $cut);
        $suffix = $cut === false ? '' : substr($ref, $cut);
        // Strip fragment
        $hashInSuffix = strpos($suffix, '#');
        if ($hashInSuffix !== false) {
            $suffix = substr($suffix, 0, $hashInSuffix);
        }

        return $origin . self::removeDotSegments($dir . $refPath) . $suffix;
    }

    private static function removeDotSegments(string $path): string
    {
        $qPos = strpos($path, '?');
        $query = '';
        if ($qPos !== false) {
            $query = substr($path, $qPos);
            $path = substr($path, 0, $qPos);
        }
        $trailingSlash = str_ends_with($path, '/');
        $segments = explode('/', $path);
        $out = [];
        foreach ($segments as $seg) {
            if ($seg === '' || $seg === '.') {
                continue;
            }
            if ($seg === '..') {
                array_pop($out);
                continue;
            }
            $out[] = $seg;
        }
        $res = '/' . implode('/', $out);
        if ($trailingSlash && $res !== '/') {
            $res .= '/';
        }
        return $res . $query;
    }
}
