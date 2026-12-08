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
}
