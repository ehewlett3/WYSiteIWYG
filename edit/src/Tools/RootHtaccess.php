<?php
declare(strict_types=1);

namespace WYSite\Tools;

use WYSite\Storage\Filesystem;
use WYSite\Storage\SitePath;

/**
 * Manages ordered marked blocks (`# BEGIN WYSite <name>` ... `# END WYSite <name>`)
 * inside the parent web root `.htaccess` without ever clobbering the owner's or WordPress's rules.
 * Automatically probes the homepage after writing and rolls back immediately if Apache returns HTTP 500!
 */
final class RootHtaccess
{
    private const BLOCK_ORDER = ['core', 'moved-pages', 'redirects', 'unlisted', 'directory-index'];

    public function __construct(
        private readonly Filesystem $fs,
        private readonly SitePath $paths,
    ) {}

    public function filePath(): string
    {
        return $this->paths->rootPath() . '/.htaccess';
    }

    /**
     * Write or remove a named block in the root `.htaccess`, verifying the site still answers cleanly.
     */
    public function setBlock(string $name, ?string $rules, ?string $probeUrl = null): bool
    {
        if (!in_array($name, self::BLOCK_ORDER, true)) {
            return false;
        }
        $path = $this->filePath();
        $previous = is_file($path) ? (string) @file_get_contents($path) : null;
        $content = $previous ?? '';

        $begin = "# BEGIN WYSite {$name}";
        $end = "# END WYSite {$name}";
        $pattern = '/\r?\n?' . preg_quote($begin, '/') . '.*?' . preg_quote($end, '/') . '\r?\n?/s';
        $stripped = preg_replace($pattern, "\n", $content) ?? $content;

        // Removing a block from a site that has no .htaccess must not create an empty one.
        if ($previous === null && ($rules === null || trim($rules) === '')) {
            return true;
        }

        if ($rules !== null && trim($rules) !== '') {
            $block = $begin . "\n" . trim($rules) . "\n" . $end . "\n";
            $next = $block . "\n" . ltrim($stripped);
        } else {
            $next = ltrim($stripped);
        }

        if ($previous !== null && $next === $previous) {
            return true;
        }

        $this->fs->atomicWrite($path, $next);

        // Safety rollback probe: if Apache rejects a directive with HTTP 500, revert immediately!
        if ($probeUrl !== null && $probeUrl !== '') {
            $status = SystemCheck::probeHttpStatus($probeUrl);
            if ($status >= 500) {
                if ($previous === null) {
                    @unlink($path);
                } else {
                    $this->fs->atomicWrite($path, $previous);
                }
                return false;
            }
        }
        return true;
    }

    public function writeCoreProtection(?string $probeUrl = null): bool
    {
        $rules = <<<'APACHE'
Options -Indexes
<IfModule mod_headers.c>
  <FilesMatch "\.(?i:svg|xml)$">
    Header always set Content-Security-Policy "script-src 'none'; object-src 'none'"
  </FilesMatch>
</IfModule>
<IfModule mod_rewrite.c>
  RewriteEngine On
  RewriteRule ^(\.git|\.claude)(/|$) - [R=404,L]
</IfModule>
APACHE;
        return $this->setBlock('core', $rules, $probeUrl);
    }

    /** @param list<string> $unlistedPublicUrls */
    public function syncUnlistedHeaders(array $unlistedPublicUrls, ?string $probeUrl = null): bool
    {
        if ($unlistedPublicUrls === []) {
            return $this->setBlock('unlisted', null, $probeUrl);
        }
        $lines = ['<IfModule mod_headers.c>'];
        foreach ($unlistedPublicUrls as $url) {
            $path = '/' . trim($url, '/');
            $regex = '^' . preg_quote($path, '#') . '(?:/(?:index\.html?)?)?$';
            $lines[] = '  <If "%{REQUEST_URI} =~ m#' . $regex . '#">';
            $lines[] = '    Header always set X-Robots-Tag "noindex, nofollow"';
            $lines[] = '  </If>';
        }
        $lines[] = '</IfModule>';
        return $this->setBlock('unlisted', implode("\n", $lines), $probeUrl);
    }

    /** @param array<string, string> $queryRedirects e.g. ['p=123' => 'my-post/'] */
    public function syncQueryRedirects(array $queryRedirects, ?string $probeUrl = null): bool
    {
        if ($queryRedirects === []) {
            return $this->setBlock('redirects', null, $probeUrl);
        }
        $lines = ['<IfModule mod_rewrite.c>', '  RewriteEngine On'];
        foreach ($queryRedirects as $qs => $dest) {
            if (!preg_match('/^(?:p|page_id)=\d+$/', $qs)) {
                continue;
            }
            $lines[] = '  RewriteCond %{QUERY_STRING} ^' . preg_quote($qs, '') . '$';
            $lines[] = '  RewriteRule ^$ ' . ltrim($dest, '/') . '? [R=301,L]';
        }
        $lines[] = '</IfModule>';
        return $this->setBlock('redirects', implode("\n", $lines), $probeUrl);
    }

    /**
     * Real 301s for moved pages. `$redirects` maps a stub's file path to its final destination file path
     * (both site-relative, e.g. ['old/index.html' => 'new/index.html', 'legacy.html' => 'about/index.html']).
     *
     * Relative substitutions with no RewriteBase, exactly like syncQueryRedirects(): this works for installs in a
     * subdirectory of DocumentRoot and leaves WordPress's own RewriteBase alone. Paths outside a conservative
     * character set are skipped, so an odd filename can never break the whole .htaccess; those pages keep
     * working through their meta-refresh stub.
     *
     * @param array<string, string> $redirects
     */
    public function syncMovedPages(array $redirects, ?string $probeUrl = null): bool
    {
        $rules = self::movedPagesRules($redirects);
        return $this->setBlock('moved-pages', $rules === '' ? null : $rules, $probeUrl);
    }

    /** @param array<string, string> $redirects stub file path => final destination file path */
    public static function movedPagesRules(array $redirects): string
    {
        ksort($redirects, SORT_STRING);
        $lines = [];
        foreach ($redirects as $from => $to) {
            $pattern = self::movedPagePattern((string) $from);
            $target = self::movedPageTarget((string) $to);
            if ($pattern === null || $target === null) {
                continue;
            }
            $lines[] = '  RewriteRule ' . $pattern . ' ' . $target . ' [R=301,L]';
        }
        if ($lines === []) {
            return '';
        }
        return implode("\n", array_merge(['<IfModule mod_rewrite.c>', '  RewriteEngine On'], $lines, ['</IfModule>']));
    }

    /** The only characters ever written into the file: no whitespace, quotes, `$`, `%`, `\`, `?` or controls. */
    private static function isSafeRulePath(string $path): bool
    {
        // Segments may not start with "." so a stub's `to` can never climb out with "..".
        return preg_match('#^[A-Za-z0-9_~-][A-Za-z0-9._~-]*(?:/[A-Za-z0-9_~-][A-Za-z0-9._~-]*)*$#D', $path) === 1;
    }

    /** Regex (no leading slash) matching every URL a stub answers for, or null when it can't be written safely. */
    private static function movedPagePattern(string $from): ?string
    {
        if (!self::isSafeRulePath($from)) {
            return null;
        }
        // The whitelist leaves "." as the only regex metacharacter, so escaping it is all that is needed.
        $quote = static fn(string $s): string => str_replace('.', '\.', $s);
        // A folder stub answers for "slug", "slug/" and "slug/index.html"; a flat stub only for its own file.
        if (preg_match('#^(?:(.+)/)?(index\.html?)$#D', $from, $m) === 1) {
            return $m[1] === ''
                ? '^(?:' . $quote($m[2]) . ')?$'
                : '^' . $quote($m[1]) . '(?:/(?:' . $quote($m[2]) . ')?)?$';
        }
        return preg_match('#\.html?$#i', $from) === 1 ? '^' . $quote($from) . '$' : null;
    }

    /** Public URL of the destination file, relative to the site root; the home page can't be expressed relatively. */
    private static function movedPageTarget(string $to): ?string
    {
        if (!self::isSafeRulePath($to) || preg_match('#\.html?$#i', $to) !== 1) {
            return null;
        }
        $url = ltrim(preg_replace('#(?:^|/)index\.html?$#i', '/', $to) ?? $to, '/');
        return $url === '' ? null : $url;
    }
}
