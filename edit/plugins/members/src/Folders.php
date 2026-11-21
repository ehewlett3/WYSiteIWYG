<?php
declare(strict_types=1);

namespace WYSiteIWYG\PluginMembers;

defined('WYSITE_APP') || exit;

use InvalidArgumentException;
use RuntimeException;
use WYSiteIWYG\Filesystem;
use WYSiteIWYG\Plugins\PluginStorage;
use WYSiteIWYG\Plugins\PublicMounts;

/**
 * MEM-3: members-only site folders. The registry lives in the plugin's storage
 * (protected.json); protecting a folder writes a marked .htaccess into it that
 * hands every non-PHP request to the gate, and unprotecting removes it again,
 * only while it still carries the marker.
 */
final class Folders
{
    public const MARKER = 'WYSITE:MEMBERS-PROTECT';
    public const RESERVED = ['edit', 'assets', 'doc', 'members', 'blog', 'feed'];
    private const FILE = 'protected';

    public function __construct(private PluginStorage $storage, private string $rootPath, private string $baseUrl = '/')
    {
        $this->rootPath = rtrim(str_replace('\\', '/', $rootPath), '/');
    }

    /** @return array<string, array{groups:string[], created:int}> folder => settings */
    public function all(): array
    {
        $data = (array) $this->storage->readJson(self::FILE, []);
        $out = [];
        foreach ((array) ($data['folders'] ?? []) as $folder => $info) {
            $out[(string) $folder] = ['groups' => array_values(array_map('strval', (array) ($info['groups'] ?? []))), 'created' => (int) ($info['created'] ?? 0)];
        }
        ksort($out);

        return $out;
    }

    /** @return string[] protected folder paths (for the scan/sitemap/import exclusion), cheap to call often */
    public function paths(): array
    {
        static $cache = [];
        $file = $this->storage->dir() . '/' . self::FILE . '.json';
        clearstatcache(true, $file);
        $stamp = (string) @filemtime($file) . ':' . (string) @filesize($file);
        if (!isset($cache[$file]) || $cache[$file][0] !== $stamp) {
            $cache[$file] = [$stamp, array_keys($this->all())];
        }

        return $cache[$file][1];
    }

    /** The protected folder that contains a root-relative path, with the remainder. @return array{0:string, 1:string}|null */
    public function match(string $relative): ?array
    {
        $relative = trim($relative, '/');
        $best = null;
        foreach (array_keys($this->all()) as $folder) {
            if (($relative === $folder || str_starts_with($relative, $folder . '/')) && ($best === null || strlen($folder) > strlen($best))) {
                $best = $folder;
            }
        }

        return $best === null ? null : [$best, ltrim(substr($relative, strlen($best)), '/')];
    }

    public function groupsOf(string $folder): ?array
    {
        return $this->all()[$folder]['groups'] ?? null;
    }

    public function dir(string $folder): string
    {
        return $this->rootPath . '/' . $folder;
    }

    /** Validate a folder the admin picked; returns its normalized root-relative path. */
    public function normalize(string $folder): string
    {
        $folder = trim(str_replace('\\', '/', trim($folder)), '/');
        if ($folder === '') {
            throw new InvalidArgumentException('Pick a folder of the site.');
        }
        foreach (explode('/', $folder) as $segment) {
            if (preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]*$/', $segment) !== 1 || str_contains($segment, '..')) {
                throw new InvalidArgumentException('"' . $folder . '" is not a folder name this plugin can protect (letters, digits, dots, dashes, underscores).');
            }
        }
        if (in_array(strtolower(explode('/', $folder)[0]), self::RESERVED, true)) {
            throw new InvalidArgumentException('The folder "' . explode('/', $folder)[0] . '" belongs to the system and cannot be protected.');
        }

        return $folder;
    }

    /** @param string[] $groups known group names (empty: any signed-in member) */
    public function protect(string $folder, array $groups, array $knownGroups): void
    {
        $folder = $this->normalize($folder);
        $dir = $this->dir($folder);
        if (is_link($dir) || !is_dir($dir)) {
            throw new InvalidArgumentException('The folder "' . $folder . '" does not exist on this site.');
        }
        $real = realpath($dir);
        $root = realpath($this->rootPath);
        if ($real === false || $root === false || !str_starts_with($real, $root . '/')) {
            throw new InvalidArgumentException('The folder "' . $folder . '" is not inside the site.');
        }
        $stub = $dir . '/index.php';
        if (is_file($stub) && PublicMounts::ownerOf((string) file_get_contents($stub, false, null, 0, 300)) !== null) {
            throw new InvalidArgumentException('The folder "' . $folder . '" is a plugin\'s public page and cannot be protected.');
        }
        $all = $this->all();
        foreach (array_keys($all) as $other) {
            if ($other !== $folder && (str_starts_with($other, $folder . '/') || str_starts_with($folder, $other . '/'))) {
                throw new InvalidArgumentException('The folder "' . $folder . '" overlaps the protected folder "' . $other . '".');
            }
        }
        $groups = array_values(array_unique(array_map('strtolower', array_map('strval', $groups))));
        foreach ($groups as $group) {
            if (!in_array($group, array_map('strtolower', $knownGroups), true)) {
                throw new InvalidArgumentException('There is no group "' . $group . '".');
            }
        }

        $htaccess = $dir . '/.htaccess';
        if (file_exists($htaccess) || is_link($htaccess)) {
            if (is_link($htaccess) || !is_file($htaccess) || self::ownerOf((string) file_get_contents($htaccess, false, null, 0, 300)) === null) {
                throw new InvalidArgumentException('The folder "' . $folder . '" already has its own .htaccess, which this plugin will not overwrite. Move its rules elsewhere first.');
            }
        }
        if (!is_writable($dir)) {
            throw new RuntimeException('The folder "' . $folder . '" is not writable by the web server, so the protecting .htaccess cannot be written.');
        }
        Filesystem::atomicWrite($htaccess, $this->htaccess($folder));
        $all[$folder] = ['groups' => $groups, 'created' => $all[$folder]['created'] ?? time()];
        $this->save($all);
    }

    public function unprotect(string $folder): void
    {
        $folder = $this->normalize($folder);
        $all = $this->all();
        unset($all[$folder]);
        $this->save($all);
        $htaccess = $this->dir($folder) . '/.htaccess';
        if (is_file($htaccess) && !is_link($htaccess) && self::ownerOf((string) file_get_contents($htaccess, false, null, 0, 300)) === $folder) {
            @unlink($htaccess);
        }
    }

    /** Is the marked .htaccess of a protected folder still in place? */
    public function htaccessInPlace(string $folder): bool
    {
        $htaccess = $this->dir($folder) . '/.htaccess';

        return is_file($htaccess) && !is_link($htaccess) && self::ownerOf((string) file_get_contents($htaccess, false, null, 0, 300)) === $folder;
    }

    public function htaccess(string $folder): string
    {
        $base = '/' . trim($this->baseUrl, '/');
        $base = $base === '/' ? '/' : $base . '/';

        return '# ' . self::MARKER . ' folder="' . $folder . '" — generated by WYSite (Members); unprotect the folder in Members to remove' . "\n"
            . "Options -Indexes\n"
            . "<IfModule mod_rewrite.c>\n"
            . "RewriteEngine On\n"
            . "# PHP files run as usual: the app must call the include facade itself.\n"
            . "RewriteCond %{REQUEST_URI} !\\.(?:php[0-9]?|phtml|phar)$ [NC]\n"
            . 'RewriteRule ^(.*)$ ' . $base . 'members/index.php/gate/' . $folder . "/$1 [L,QSA]\n"
            . "</IfModule>\n";
    }

    /** The folder named in a marked .htaccess, or null for foreign files. */
    public static function ownerOf(string $contents): ?string
    {
        return preg_match('/' . self::MARKER . ' folder="([^"]+)"/', substr($contents, 0, 300), $m) === 1 ? $m[1] : null;
    }

    /** Does the folder hold PHP files that need the include facade? */
    public function hasPhp(string $folder): bool
    {
        $dir = $this->dir($folder);
        if (!is_dir($dir)) {
            return false;
        }
        $count = 0;
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS)) as $file) {
            if (++$count > 2000) {
                break;
            }
            if (preg_match('/\.(?:php[0-9]?|phtml)$/i', $file->getFilename()) === 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * After saving: fetch a file of the folder without cookies. When the server
     * ignores .htaccess the file comes back 200 and the folder is NOT protected.
     *
     * @param callable(string): ?int $fetchStatus
     * @return array{status:string, detail:string, nginx:string}
     */
    public function selfCheck(string $folder, string $siteUrl, callable $fetchStatus): array
    {
        $nginx = self::nginxSnippet($folder, $this->baseUrl);
        $probe = $this->probeFile($folder);
        $url = rtrim($siteUrl, '/') . '/' . $folder . '/' . $probe;
        $status = $fetchStatus($url);
        if ($status === null) {
            return ['status' => 'warn', 'detail' => 'Could not reach ' . $url . ' to check that the folder is protected (loopback blocked?). Open it in a private window to confirm you are sent to the sign-in page.', 'nginx' => $nginx];
        }
        if ($status === 200) {
            return ['status' => 'fail', 'detail' => 'The folder is NOT protected: ' . $url . ' was served without signing in. This server ignores .htaccess (nginx, Caddy, php -S…). Add the nginx rule below (or the equivalent) and run the check again.', 'nginx' => $nginx];
        }
        if (in_array($status, [301, 302, 303, 307, 308, 401, 403], true)) {
            return ['status' => 'pass', 'detail' => 'Protected: ' . $url . ' answers HTTP ' . $status . ' without signing in.', 'nginx' => ''];
        }

        return ['status' => 'warn', 'detail' => $url . ' answered HTTP ' . $status . ', so the check is inconclusive. Open it in a private window to confirm.', 'nginx' => $nginx];
    }

    /** A servable file name in the folder (index.html, else the first plain file), else "". */
    private function probeFile(string $folder): string
    {
        $dir = $this->dir($folder);
        if (is_file($dir . '/index.html')) {
            return 'index.html';
        }
        foreach (scandir($dir) ?: [] as $entry) {
            if ($entry[0] !== '.' && is_file($dir . '/' . $entry) && !is_link($dir . '/' . $entry) && !StaticFiles::isBlocked($entry)) {
                return rawurlencode($entry);
            }
        }

        return '';
    }

    public static function nginxSnippet(string $folder, string $baseUrl = '/'): string
    {
        $base = '/' . trim($baseUrl, '/');
        $base = $base === '/' ? '' : $base;

        // ^~ keeps other regex locations (image caching rules…) from serving files
        // directly, but it also skips the server's PHP location: PHP needs its own
        // nested location, or nginx would send PHP source as a static file.
        return "location ^~ {$base}/{$folder}/ {\n"
            . "    # members-only folder: PHP runs as usual, everything else goes to the gate\n"
            . "    location ~* \\.(php[0-9]?|phtml|phar)\$ {\n"
            . "        # For PHP apps here, replace the next line with the lines of your main\n"
            . "        # PHP location (include fastcgi…; fastcgi_pass …;). Until then PHP\n"
            . "        # files answer 403, so their source is never sent.\n"
            . "        return 403;\n"
            . "    }\n"
            . "    rewrite ^{$base}/{$folder}/(.*)\$ {$base}/members/index.php/gate/{$folder}/\$1 last;\n"
            . '}';
    }

    /** The two lines a separate PHP app puts at the top of its entry file. */
    public function facadeSnippet(string $editPath, string $siteRoot): string
    {
        return "<?php\n\$members = require " . var_export(rtrim($editPath, '/') . '/plugins/members/include.php', true) . ";\n"
            . "\$members->require(); // or \$members->require(['staff']) for a group";
    }

    private function save(array $folders): void
    {
        $this->storage->writeJson(self::FILE, ['folders' => $folders]);
    }
}
