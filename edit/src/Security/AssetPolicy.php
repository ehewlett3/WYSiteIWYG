<?php
declare(strict_types=1);

namespace WYSite\Security;

use DOMDocument;
use DOMElement;
use DOMXPath;
use WYSite\Storage\Filesystem;

/**
 * Enforces safe asset extensions, neutralizes dangerous filenames, ensures assets/.htaccess
 * disables PHP execution & SVG script execution, and sanitizes SVG/XML files.
 */
final class AssetPolicy
{
    public const ALLOWED_EXTENSIONS = [
        // Images
        'jpg', 'jpeg', 'png', 'gif', 'webp', 'avif', 'ico', 'svg', 'bmp', 'tif', 'tiff',
        // Fonts
        'woff', 'woff2', 'ttf', 'otf', 'eot',
        // Styles & scripts (scripts only mirrored when keep_imported_scripts=true)
        'css', 'js', 'mjs', 'map',
        // Media
        'mp3', 'm4a', 'ogg', 'oga', 'wav', 'flac', 'aac', 'opus',
        'mp4', 'm4v', 'webm', 'ogv', 'mov',
        // Documents & feeds
        'pdf', 'txt', 'csv', 'json', 'xml', 'rss', 'atom',
        'doc', 'docx', 'xls', 'xlsx', 'ppt', 'pptx', 'odt', 'ods', 'odp', 'rtf', 'epub',
        // Archives
        'zip', 'tar', 'gz',
    ];

    public const IMAGE_UPLOAD_MIME_MAP = [
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/gif' => 'gif',
        'image/webp' => 'webp',
        'image/avif' => 'avif',
        'image/svg+xml' => 'svg',
        'image/x-icon' => 'ico',
        'image/vnd.microsoft.icon' => 'ico',
    ];

    public const FORBIDDEN_EXTENSIONS = [
        'php', 'php3', 'php4', 'php5', 'php7', 'php8', 'phtml', 'pht', 'phar', 'phps',
        'shtml', 'shtm', 'cgi', 'pl', 'py', 'rb', 'sh', 'bash', 'exe', 'bat', 'cmd',
        'asp', 'aspx', 'jsp', 'jspx', 'cfm', 'htaccess', 'htpasswd', 'ini', 'user',
    ];

    public const ASSETS_HTACCESS = <<<'HTACCESS'
# WYSite asset protection — disables script execution in /assets/
Options -Indexes

<FilesMatch "\.(?i:php\d?|phtml|pht|phar|phps|shtml|cgi|pl|py|rb|sh|asp|aspx|jsp)$">
  Require all denied
</FilesMatch>

<IfModule mod_php.c>
  php_flag engine off
</IfModule>

<IfModule mod_headers.c>
  <FilesMatch "\.(?i:svg|html?|xml)$">
    Header always set Content-Security-Policy "default-src 'none'; img-src 'self' data:; style-src 'self' 'unsafe-inline'; script-src 'none'; object-src 'none'"
    Header always set X-Content-Type-Options "nosniff"
  </FilesMatch>
</IfModule>
HTACCESS;

    public static function isAllowedExtension(string $ext): bool
    {
        $ext = strtolower(ltrim($ext, '.'));
        if ($ext === '' || in_array($ext, self::FORBIDDEN_EXTENSIONS, true)) {
            return false;
        }
        return in_array($ext, self::ALLOWED_EXTENSIONS, true);
    }

    /**
     * Neutralize dangerous multi-extension names (e.g. shell.php.png -> shell-php.png, evil.php -> evil-php.txt).
     */
    public static function safeFilename(string $rawName, ?string $fallbackExt = null): string
    {
        $base = basename(str_replace('\\', '/', $rawName));
        $base = ltrim($base, '.');
        $base = preg_replace('/[^A-Za-z0-9._-]+/', '-', $base) ?? 'asset';
        $base = trim($base, '.-');
        if ($base === '') {
            $base = 'asset';
        }

        $parts = explode('.', $base);
        $ext = count($parts) > 1 ? strtolower((string) array_pop($parts)) : '';
        $stemParts = [];
        foreach ($parts as $p) {
            if ($p === '') {
                continue;
            }
            if (in_array(strtolower($p), self::FORBIDDEN_EXTENSIONS, true)) {
                $stemParts[] = strtolower($p) . '_safe';
            } else {
                $stemParts[] = $p;
            }
        }
        $stem = implode('-', $stemParts) ?: 'asset';

        if ($ext === '' && is_string($fallbackExt) && $fallbackExt !== '') {
            $ext = strtolower(ltrim($fallbackExt, '.'));
        }

        if ($ext === '') {
            return $stem . '.bin';
        }
        if (in_array($ext, self::FORBIDDEN_EXTENSIONS, true) || !self::isAllowedExtension($ext)) {
            return $stem . '-' . preg_replace('/[^a-z0-9]/', '', $ext) . '.txt';
        }
        return $stem . '.' . $ext;
    }

    public static function ensureAssetsHtaccess(Filesystem $fs, string $rootPath): void
    {
        $assetsDir = rtrim($rootPath, '/') . '/assets';
        $htaccess = $assetsDir . '/.htaccess';
        if (!is_file($htaccess)) {
            $fs->atomicWrite($htaccess, self::ASSETS_HTACCESS . "\n");
        }
    }

    /**
     * Make an SVG file inert (removes scripts, foreignObject, event handlers, javascript: URLs, XXE entities).
     */
    public static function sanitizeSvg(string $svg): string
    {
        // Strip DOCTYPE (including optional [...] internal subset with nested <!ENTITY>) before XML parse
        $clean = preg_replace('/<!DOCTYPE\s+[^\[>]*(?:\[[^\]]*\])?\s*>/si', '', $svg) ?? $svg;
        $clean = preg_replace('/<!ENTITY[^>]*>/si', '', $clean) ?? $clean;
        $clean = preg_replace('/<\?.*?\?>/s', '', $clean) ?? $clean;

        $prev = libxml_use_internal_errors(true);
        $dom = new DOMDocument('1.0', 'UTF-8');
        $loaded = $dom->loadXML($clean, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        libxml_clear_errors();
        libxml_use_internal_errors($prev);

        if (!$loaded || !$dom->documentElement || strtolower($dom->documentElement->localName) !== 'svg') {
            return '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 1 1"></svg>';
        }

        $dropTags = ['script', 'foreignobject', 'iframe', 'object', 'embed', 'audio', 'video', 'handler', 'listener'];
        $xpath = new DOMXPath($dom);
        $nodes = $xpath->query('//*');
        $toRemove = [];
        if ($nodes !== false) {
            foreach ($nodes as $node) {
                if (!$node instanceof DOMElement) {
                    continue;
                }
                $tag = strtolower($node->localName);
                if (in_array($tag, $dropTags, true)) {
                    $toRemove[] = $node;
                    continue;
                }
                // Block SMIL <set>/<animate> rewriting href/xlink:href
                if (in_array($tag, ['set', 'animate', 'animatetransform', 'animatemotion'], true)) {
                    $attrName = strtolower(trim($node->getAttribute('attributeName')));
                    if ($attrName === 'href' || $attrName === 'xlink:href' || str_starts_with($attrName, 'on')) {
                        $toRemove[] = $node;
                        continue;
                    }
                }
                if ($tag === 'style') {
                    $node->textContent = Sanitizer::css($node->textContent);
                }

                $attrsToRemove = [];
                foreach ($node->attributes as $attr) {
                    $aName = strtolower($attr->name);
                    $aLocal = strtolower($attr->localName);
                    $val = $attr->value;
                    if (str_starts_with($aLocal, 'on') || str_starts_with($aName, 'on')) {
                        $attrsToRemove[] = $attr->name;
                    } elseif ($aLocal === 'href' || $aName === 'xlink:href' || $aLocal === 'src') {
                        if (!Sanitizer::isSafeSvgHref($val)) {
                            $attrsToRemove[] = $attr->name;
                        }
                    } elseif ($aLocal === 'style') {
                        $node->setAttribute($attr->name, Sanitizer::inlineStyle($val));
                    }
                }
                foreach ($attrsToRemove as $rm) {
                    $node->removeAttribute($rm);
                }
            }
        }
        foreach ($toRemove as $el) {
            $el->parentNode?->removeChild($el);
        }

        $out = $dom->saveXML($dom->documentElement);
        return is_string($out) ? $out : '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 1 1"></svg>';
    }

    public static function sanitizeXml(string $xml): string
    {
        $clean = preg_replace('/<!DOCTYPE\s+[^\[>]*(?:\[[^\]]*\])?\s*>/si', '', $xml) ?? $xml;
        $clean = preg_replace('/<!ENTITY[^>]*>/si', '', $clean) ?? $clean;
        $clean = preg_replace('/<\?(?!xml\b).*?\?>/si', '', $clean) ?? $clean;
        return $clean;
    }

    public static function mimeTypeForExtension(string $ext): string
    {
        return match (strtolower(ltrim($ext, '.'))) {
            'mp3' => 'audio/mpeg',
            'm4a' => 'audio/mp4',
            'ogg', 'oga' => 'audio/ogg',
            'opus' => 'audio/opus',
            'wav' => 'audio/wav',
            'flac' => 'audio/flac',
            'aac' => 'audio/aac',
            'mp4', 'm4v' => 'video/mp4',
            'webm' => 'video/webm',
            'jpg', 'jpeg' => 'image/jpeg',
            'png' => 'image/png',
            'gif' => 'image/gif',
            'webp' => 'image/webp',
            'avif' => 'image/avif',
            'svg' => 'image/svg+xml',
            'pdf' => 'application/pdf',
            'css' => 'text/css',
            'js', 'mjs' => 'application/javascript',
            'json' => 'application/json',
            'xml', 'rss' => 'application/xml',
            default => 'application/octet-stream',
        };
    }
}
