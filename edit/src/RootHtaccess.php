<?php
declare(strict_types=1);

namespace WYSiteIWYG;

/**
 * The site's root .htaccess, which WYSiteIWYG shares with the site owner (and
 * often with WordPress).
 *
 * WYSiteIWYG only writes marked blocks ("# BEGIN WYSiteIWYG <name>" …
 * "# END WYSiteIWYG <name>"), always at the top of the file and in a fixed
 * order, so its rules run before a WordPress catch-all. Every other line is the
 * owner's and is kept as it is. A block is written only when the site needs it:
 *
 *   core             SVG/XML never run script; .git/ and .claude/ are hidden
 *   clean-urls       about.html is served at /about/ (only for the older
 *                    "Flat files" URL style)
 *   moved-pages      301s from the addresses of pages WYSiteIWYG moved
 *   redirects        old WordPress ?p=123 addresses (SiteGenerator)
 *   unlisted         noindex headers for unlisted pages (SiteGenerator)
 *   directory-index  index.html before index.php, index.xml for /feed/
 *
 * The release zip does not ship a root .htaccess. Releases up to 2026-11
 * did: legacyState() recognises that file so it can be replaced by the blocks
 * this site needs (SiteGenerator::migrateLegacyHtaccess()).
 *
 * With a probe (the HTTP status of the home page), a write that turns the site
 * into an HTTP 500 is undone at once: Apache answers 500 for the whole site
 * when a host's AllowOverride forbids a directive.
 */
final class RootHtaccess
{
    public const ORDER = ['core', 'clean-urls', 'moved-pages', 'redirects', 'unlisted', 'directory-index'];

    private const BLOCK = '/# BEGIN WYSiteIWYG ([A-Za-z0-9_-]+)\n(.*?)# END WYSiteIWYG \1(?:\n|$)/s';

    /** Git blob ids of every root .htaccess a release or checkout shipped. */
    private const LEGACY_BLOBS = [
        '54af6e980fa7af8608172d5fc6e0d13439265740',
        'c2bff571daf231a5079748a08bcb82355ca9bccf',
        '1e1b016250fe918eb172aaa8793027eb79bf6499',
        'f9f72376d3a7051986e5b8c217568a78839b90fd',
        'bb2b4b5a3ec01bdc975e91b951b5b159d8b0aa34',
        '65fcea4b7f8f26466ce56627b5cea82d7e9c489e',
    ];

    /** The last shipped root .htaccess (blob 65fcea4…). */
    private const LEGACY_LATEST = <<<'APACHE'
Options -Indexes
DirectoryIndex index.php index.html index.xml

# SVG and XML documents can run script when opened directly from this origin.
# Imported copies are sanitized, but never let them execute anything.
<IfModule mod_headers.c>
  <FilesMatch "\.(?i:svg|xml)$">
    Header set Content-Security-Policy "script-src 'none'; object-src 'none'"
  </FilesMatch>
</IfModule>

<IfModule mod_rewrite.c>
RewriteEngine On

# A deployment may be a Git checkout. Never publish repository metadata, local
# assistant configuration, or internal continuity notes from the document root.
RewriteRule (^|/)\.(?:git|claude)(?:/|$) - [R=404,L,NC]
RewriteRule ^(?:HANDOFF(?:_[A-Z0-9_-]+)?\.md|OPUS_PROMPT\.md)$ - [R=404,L,NC]
RewriteRule ^doc(?:/|$) - [R=404,L,NC]

# Derive the URL path this site is deployed under (works at the domain root or
# in any subdirectory) and expose it as %{ENV:WYBASE}. Defaults to "/".
RewriteRule ^ - [E=WYBASE:/]
RewriteCond %{REQUEST_URI}::$1 ^(/.+/)(.+)::\2$
RewriteRule ^(.+)$ - [E=WYBASE:%1]

# Leave the editor application untouched.
RewriteRule ^edit(?:/|$) - [L]

# Canonicalize explicit index files.
RewriteCond %{THE_REQUEST} \s/+(?:[^?\s]+/)?index\.html(?:[\s?]|$) [NC]
RewriteRule ^index\.html$ %{ENV:WYBASE} [R=301,L,NE]
RewriteCond %{THE_REQUEST} \s+/+(.+/)index\.html(?:[\s?]|$) [NC]
RewriteRule ^(.+/)index\.html$ %{ENV:WYBASE}$1 [R=301,L,NE]

# Canonicalize explicit browser-requested .html URLs to trailing-slash URLs.
RewriteCond %{THE_REQUEST} \s/+(.+?)\.html(?:[\s?]|$) [NC]
RewriteRule ^(.+)\.html$ %{ENV:WYBASE}$1/ [R=301,L,NE]

# Map trailing-slash URLs back to matching .html files.
RewriteCond %{REQUEST_FILENAME} !-f
RewriteCond %{REQUEST_FILENAME} !-d
RewriteCond %{REQUEST_FILENAME}.html -f
RewriteRule ^(.+)/$ $1.html [L]
</IfModule>

APACHE;

    /** Lines only older shipped versions had. */
    private const LEGACY_EXTRA_LINES = [
        'DirectoryIndex index.php index.html',
        'RewriteCond %{THE_REQUEST} \s/+index\.html(?:[\s?]|$) [NC]',
        'RewriteRule ^index\.html$ / [R=301,L,NE]',
        'RewriteRule ^(.+/)index\.html$ /$1 [R=301,L,NE]',
        'RewriteRule ^(.+)\.html$ /$1/ [R=301,L,NE]',
        'RewriteCond %{REQUEST_URI} !^/edit(?:/|$) [NC]',
    ];

    private const WYBASE = "RewriteRule ^ - [E=WYBASE:/]\nRewriteCond %{REQUEST_URI}::$1 ^(/.+/)(.+)::\\2$\nRewriteRule ^(.+)$ - [E=WYBASE:%1]";

    private string $path;
    /** @var (callable(): ?int)|null */
    private $probe = null;

    public function __construct(string $rootPath)
    {
        $this->path = rtrim($rootPath, '/') . '/.htaccess';
    }

    public function path(): string
    {
        return $this->path;
    }

    /** A callable returning the home page's HTTP status (null: unreachable), or null for none. */
    public function setProbe(?callable $probe): void
    {
        $this->probe = $probe;
    }

    public function contents(): string
    {
        return is_file($this->path) ? (string) file_get_contents($this->path) : '';
    }

    /**
     * The file split into WYSiteIWYG's blocks (name => body, in file order) and
     * everything else.
     *
     * @return array{blocks: array<string, string>, rest: string}
     */
    public static function parse(string $contents): array
    {
        $blocks = [];
        $rest = (string) preg_replace_callback(self::BLOCK, static function (array $m) use (&$blocks): string {
            $blocks[$m[1]] = rtrim($m[2], "\n");
            return '';
        }, str_replace("\r\n", "\n", $contents));

        return ['blocks' => $blocks, 'rest' => $rest];
    }

    /** The body of one block, or null when the file doesn't have it. */
    public function block(string $name): ?string
    {
        return self::parse($this->contents())['blocks'][$name] ?? null;
    }

    /**
     * Set one block ('' removes it). Returns 'unchanged', 'written', 'reverted'
     * (the site answered HTTP 500 afterwards, so the old file is back) or
     * 'unverified' ($requireVerified and the probe could not reach the site,
     * so nothing was written).
     */
    public function write(string $name, string $body, bool $requireVerified = false): string
    {
        return $this->writeBlocks([$name => $body], $requireVerified);
    }

    /** @param array<string, string> $changes name => body ('' removes the block) */
    public function writeBlocks(array $changes, bool $requireVerified = false, bool $dropRest = false): string
    {
        $current = $this->contents();
        ['blocks' => $blocks, 'rest' => $rest] = self::parse($current);
        $changed = $dropRest && trim($rest) !== '';
        foreach ($changes as $name => $body) {
            if (preg_match('/^[A-Za-z0-9_-]+$/', (string) $name) !== 1) {
                throw new \InvalidArgumentException('Bad .htaccess block name.');
            }
            $body = rtrim(str_replace("\r\n", "\n", $body), "\n");
            if ($body === '') {
                $changed = $changed || isset($blocks[$name]);
                unset($blocks[$name]);
            } elseif (($blocks[$name] ?? null) !== $body) {
                $blocks[$name] = $body;
                $changed = true;
            }
        }
        if (!$changed) {
            return 'unchanged';
        }

        return $this->commit($current, self::compose($blocks, $dropRest ? '' : $rest), $requireVerified);
    }

    /**
     * WYSiteIWYG's blocks first (in ORDER, then any others), then the owner's
     * lines, unchanged apart from the blank lines a removed block leaves.
     *
     * @param array<string, string> $blocks
     */
    public static function compose(array $blocks, string $rest): string
    {
        $rank = array_flip(self::ORDER);
        $names = array_keys($blocks);
        usort($names, static fn(string $a, string $b): int => [$rank[$a] ?? 100, array_search($a, array_keys($blocks), true)] <=> [$rank[$b] ?? 100, array_search($b, array_keys($blocks), true)]);
        $parts = [];
        foreach ($names as $name) {
            $parts[] = '# BEGIN WYSiteIWYG ' . $name . "\n" . $blocks[$name] . "\n# END WYSiteIWYG " . $name . "\n";
        }
        $rest = trim((string) preg_replace("/\n{3,}/", "\n\n", $rest), "\n");
        if ($rest !== '') {
            $parts[] = $rest . "\n";
        }

        return implode("\n", $parts);
    }

    /**
     * Is the file (outside WYSiteIWYG's blocks) the root .htaccess an earlier
     * release shipped? 'stock': exactly as shipped; 'edited': only lines a
     * release shipped, some removed or changed in place; 'none': no such
     * file, or it has lines of the owner's own.
     */
    public function legacyState(): string
    {
        $current = $this->contents();
        if (!str_contains($current, 'WYBASE') && !str_contains($current, 'RewriteRule ^(.+)/$ $1.html')) {
            return 'none';
        }
        $rest = trim(str_replace("\r\n", "\n", self::parse($current)['rest']), "\n");
        if ($rest === '') {
            return 'none';
        }
        if (in_array(self::blobId($rest . "\n"), self::LEGACY_BLOBS, true)) {
            return 'stock';
        }
        $known = array_flip(array_map('trim', [...explode("\n", self::LEGACY_LATEST), ...self::LEGACY_EXTRA_LINES]));
        foreach (explode("\n", $rest) as $line) {
            if (trim($line) !== '' && !isset($known[trim($line)])) {
                return 'none';
            }
        }

        return 'edited';
    }

    /** Does the file still redirect about.html to /about/ (the old shipped rule)? */
    public function legacyRedirectsHtml(): bool
    {
        return preg_match('/^\s*RewriteRule \^\(\.\+\)\\\\\.html\$ \S+\$1\/ \[R=301/m', self::parse($this->contents())['rest']) === 1;
    }

    // ------------------------------------------------------------ block bodies

    public static function coreRules(): string
    {
        return <<<'APACHE'
# SVG and XML files never run script here (imported copies are sanitized too).
<IfModule mod_headers.c>
  <FilesMatch "\.(?i:svg|xml)$">
    Header set Content-Security-Policy "script-src 'none'; object-src 'none'"
  </FilesMatch>
</IfModule>
# Never publish Git metadata or local assistant settings.
<IfModule mod_rewrite.c>
RewriteEngine On
RewriteRule (^|/)\.(?:git|claude)(?:/|$) - [R=404,L,NC]
</IfModule>
APACHE;
    }

    /** The older "Flat files" URL style: about.html is served at /about/. */
    public static function cleanUrlRules(): string
    {
        return "# \"Flat files\" URL style (Settings → Site): about.html is served at /about/,\n"
            . "# and its .html address redirects there.\n"
            . "<IfModule mod_rewrite.c>\nRewriteEngine On\n" . self::WYBASE . "\n"
            . "RewriteCond %{THE_REQUEST} \\s/+(?:[^?\\s]+/)?index\\.html(?:[\\s?]|$) [NC]\n"
            . "RewriteRule ^index\\.html$ %{ENV:WYBASE} [R=301,L,NE]\n"
            . "RewriteCond %{THE_REQUEST} \\s+/+(.+/)index\\.html(?:[\\s?]|$) [NC]\n"
            . "RewriteRule ^(?!edit/)(.+/)index\\.html$ %{ENV:WYBASE}$1 [R=301,L,NE]\n"
            . "RewriteCond %{THE_REQUEST} \\s/+(.+?)\\.html(?:[\\s?]|$) [NC]\n"
            . "RewriteRule ^(?!edit/)(.+)\\.html$ %{ENV:WYBASE}$1/ [R=301,L,NE]\n"
            . "RewriteCond %{REQUEST_FILENAME} !-f\n"
            . "RewriteCond %{REQUEST_FILENAME} !-d\n"
            . "RewriteCond %{REQUEST_FILENAME}.html -f\n"
            . "RewriteRule ^(?!edit/)(.+)/$ $1.html [L]\n"
            . '</IfModule>';
    }

    /**
     * 301s for pages WYSiteIWYG moved (their old files are forwarding pages,
     * which work on every server; this makes it a real redirect on Apache).
     *
     * @param array<string, string> $moves old page path => new base-relative URL ("about/")
     */
    public static function movedPageRules(array $moves): string
    {
        $rules = [];
        ksort($moves, SORT_STRING);
        foreach ($moves as $from => $to) {
            $from = (string) $from;
            if (!self::plainPath($from) || ($to !== '' && !self::plainPath($to))) {
                continue; // odd characters: the forwarding page still works
            }
            $pattern = preg_match('#^(.*/)?index\.html?$#i', $from, $m) === 1
                ? self::quote((string) ($m[1] ?? '')) . '(?:' . self::quote(basename($from)) . ')?'
                : self::quote($from);
            if ($pattern === '(?:' . self::quote(basename($from)) . ')?') {
                continue; // never redirect the home page
            }
            $rules[] = 'RewriteRule ^' . $pattern . '$ %{ENV:WYBASE}' . $to . ' [R=301,L,NE]';
        }
        if ($rules === []) {
            return '';
        }

        return "# Pages moved by WYSiteIWYG: their old addresses redirect (301).\n"
            . "<IfModule mod_rewrite.c>\nRewriteEngine On\n" . self::WYBASE . "\n" . implode("\n", $rules) . "\n</IfModule>";
    }

    /** $phpFirst keeps a WordPress index.php answering the home page until go-live. */
    public static function directoryIndexRules(bool $phpFirst): string
    {
        return $phpFirst
            ? "# WordPress's index.php answers the home page until you go live (Migrate, step 6).\n"
              . "# index.xml serves feeds at /feed/.\nDirectoryIndex index.php index.html index.htm index.xml"
            : "# index.html answers each folder; index.xml serves feeds at /feed/.\nDirectoryIndex index.html index.htm index.php index.xml";
    }

    public static function blobId(string $contents): string
    {
        return sha1('blob ' . strlen($contents) . "\0" . $contents);
    }

    // ------------------------------------------------------------- internals

    private function commit(string $current, string $next, bool $requireVerified): string
    {
        if ($next === $current) {
            return 'unchanged';
        }
        $before = $this->probe !== null ? ($this->probe)() : null;
        if ($requireVerified && $before === null) {
            return 'unverified';
        }
        $existed = is_file($this->path);
        $this->store($next);
        if ($this->probe === null) {
            return 'written';
        }
        $after = ($this->probe)();
        $broken = $after !== null && $after >= 500 && ($before === null || $before < 500);
        if ($broken || ($requireVerified && $after === null)) {
            $existed ? $this->store($current) : @unlink($this->path);
            return $broken ? 'reverted' : 'unverified';
        }

        return 'written';
    }

    private function store(string $contents): void
    {
        if ($contents === '') {
            if (is_file($this->path)) {
                @unlink($this->path);
            }
            return;
        }
        Filesystem::atomicWrite($this->path, $contents, 0644);
    }

    private static function plainPath(string $path): bool
    {
        return preg_match('#^[A-Za-z0-9._~/-]+$#', $path) === 1 && !str_contains($path, '..');
    }

    private static function quote(string $text): string
    {
        return (string) preg_replace('/[.\\\\+*?\[^\]$(){}=!<>|:#-]/', '\\\\$0', $text);
    }
}
