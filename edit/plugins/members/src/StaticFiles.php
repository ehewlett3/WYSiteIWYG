<?php
declare(strict_types=1);

namespace WYSiteIWYG\PluginMembers;

defined('WYSITE_APP') || exit;

use WYSiteIWYG\Plugins\Request;
use WYSiteIWYG\Plugins\Response;

/**
 * MEM-3: locating and streaming one file of a protected folder. Pure file work
 * (no member checks): the controller calls it only after the member passed.
 */
final class StaticFiles
{
    private const MIME = [
        'html' => 'text/html; charset=utf-8', 'htm' => 'text/html; charset=utf-8', 'css' => 'text/css; charset=utf-8',
        'js' => 'text/javascript; charset=utf-8', 'mjs' => 'text/javascript; charset=utf-8', 'json' => 'application/json; charset=utf-8',
        'map' => 'application/json; charset=utf-8', 'txt' => 'text/plain; charset=utf-8', 'md' => 'text/plain; charset=utf-8',
        'csv' => 'text/csv; charset=utf-8', 'xml' => 'application/xml; charset=utf-8', 'svg' => 'image/svg+xml',
        'png' => 'image/png', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'gif' => 'image/gif', 'webp' => 'image/webp',
        'avif' => 'image/avif', 'ico' => 'image/x-icon', 'pdf' => 'application/pdf', 'woff' => 'font/woff', 'woff2' => 'font/woff2',
        'ttf' => 'font/ttf', 'otf' => 'font/otf', 'mp4' => 'video/mp4', 'webm' => 'video/webm', 'mp3' => 'audio/mpeg',
        'ogg' => 'audio/ogg', 'wav' => 'audio/wav', 'zip' => 'application/zip',
    ];
    private const INLINE_LIMIT = 1048576;

    /** Names the gate never serves: dotfiles, PHP-family source and server config. */
    public static function isBlocked(string $name): bool
    {
        // Server-side scripts (PHP, CGI, SSI…) would otherwise be handed out as source.
        return $name === '' || $name[0] === '.' || preg_match('/\.(?:php[0-9]?|phtml|pht|phps|phar|inc)(?:\.|$)/i', $name) === 1
            || preg_match('/\.(?:cgi|fcgi|pl|py|rb|sh|asp|aspx|jsp|shtml)$/i', $name) === 1
            || preg_match('/\.(?:sqlite3?|db|sql|log|bak|env|ini|htpasswd)$/i', $name) === 1;
    }

    /**
     * Split a raw request path below the folder into safe segments, or null when
     * it tries anything dubious: "..", dot segments, encoded variants, NUL,
     * backslashes, blocked names.
     *
     * @return string[]|null
     */
    public static function segments(string $raw): ?array
    {
        $out = [];
        foreach (explode('/', $raw) as $segment) {
            if ($segment === '') {
                continue;
            }
            if (preg_match('/%[0-9a-fA-F]{2}/', $segment) === 1 || preg_match('/[\x00-\x1f\x7f\\\\]/', $segment) === 1
                || $segment === '..' || $segment === '.' || self::isBlocked($segment)) {
                return null;
            }
            $out[] = $segment;
        }

        return $out;
    }

    /**
     * The real path of a file or directory below $folderDir, or null when it does
     * not exist or resolves (symlinks) outside the folder.
     *
     * @param string[] $segments
     */
    public static function locate(string $folderDir, array $segments): ?string
    {
        $root = realpath($folderDir);
        if ($root === false || is_link($folderDir)) {
            return null;
        }
        $path = realpath($root . ($segments === [] ? '' : '/' . implode('/', $segments)));
        if ($path === false || ($path !== $root && !str_starts_with($path, $root . '/'))) {
            return null;
        }
        // A link inside the folder may resolve to a name the gate never serves.
        if ($path !== $root && self::segments(substr($path, strlen($root) + 1)) === null) {
            return null;
        }

        return $path;
    }

    public static function mime(string $file): string
    {
        return self::MIME[strtolower(pathinfo($file, PATHINFO_EXTENSION))] ?? 'application/octet-stream';
    }

    /** The file as a response: type, nosniff, private caching, ETag/Last-Modified, 304. */
    public static function respond(Request $request, string $file): Response
    {
        $mtime = (int) filemtime($file);
        $size = (int) filesize($file);
        $etag = '"' . substr(sha1($mtime . '-' . $size . '-' . $file), 0, 24) . '"';
        $headers = [
            'Content-Type' => self::mime($file),
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-cache',
            'ETag' => $etag,
            'Last-Modified' => gmdate('D, d M Y H:i:s', $mtime) . ' GMT',
            'X-Robots-Tag' => 'noindex, nofollow',
            // The folder's own pages may use inline scripts; they are the site owner's files.
            'Content-Security-Policy' => "frame-ancestors 'self'",
        ];

        $match = $request->header('If-None-Match');
        $notModified = false;
        if ($match !== null && $match !== '') {
            foreach (explode(',', $match) as $candidate) {
                $candidate = trim($candidate);
                if ($candidate === '*' || preg_replace('#^W/#', '', $candidate) === $etag) {
                    $notModified = true;
                }
            }
        } elseif (($since = $request->header('If-Modified-Since')) !== null) {
            $time = strtotime($since);
            $notModified = $time !== false && $time >= $mtime;
        }
        if ($notModified) {
            return new Response('', 304, array_diff_key($headers, ['Content-Type' => 1]));
        }

        $headers['Content-Length'] = (string) $size;
        if ($request->method() === 'HEAD') {
            return new Response('', 200, $headers);
        }
        if ($size <= self::INLINE_LIMIT) {
            return new Response((string) file_get_contents($file), 200, $headers);
        }

        return Response::stream(static function () use ($file): void {
            readfile($file);
        }, 200, $headers);
    }
}
