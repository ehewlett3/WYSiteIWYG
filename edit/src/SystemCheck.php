<?php
declare(strict_types=1);

namespace WYSiteIWYG;

/**
 * Environment preflight (DROP-2): PHP version, extensions, and write access the
 * app needs, plus optional HTTP probes (is edit/storage/ publicly readable, do
 * clean URLs work). Each row is ['status' => pass|warn|fail, 'label', 'detail'].
 */
final class SystemCheck
{
    private string $rootPath;
    private string $editPath;

    public function __construct(string $rootPath, string $editPath)
    {
        $this->rootPath = rtrim($rootPath, '/');
        $this->editPath = rtrim($editPath, '/');
    }

    /**
     * IMP-9, for the go-live step: would the web server answer the home page with
     * index.php (a WordPress still in this folder) instead of index.html? Read
     * from DirectoryIndex lines in the root .htaccess (the server's own config is
     * not visible to PHP). true: index.php is listed before index.html (or
     * index.html is not listed while index.php exists); false: index.html comes
     * first; null: not determinable (no DirectoryIndex line, or nothing to
     * compare), in which case Apache's usual default applies and the caller may
     * simply mention it when a root index.php exists.
     */
    public function directoryIndexPrefersPhp(): ?bool
    {
        $htaccess = $this->rootPath . '/.htaccess';
        if (!is_file($htaccess)) {
            return null;
        }
        $order = [];
        foreach (preg_split('/\R/', (string) file_get_contents($htaccess)) ?: [] as $line) {
            if (preg_match('/^\s*DirectoryIndex\s+(.+?)\s*$/i', $line, $match) === 1) {
                // Later lines override earlier ones.
                $order = preg_split('/\s+/', strtolower($match[1])) ?: [];
            }
        }
        $php = null;
        $html = null;
        foreach (array_values($order) as $position => $name) {
            if ($php === null && preg_match('/\.php\d?$/', $name) === 1) {
                $php = $position;
            }
            if ($html === null && preg_match('/\.html?$/', $name) === 1) {
                $html = $position;
            }
        }
        if ($php === null) {
            return $html === null ? null : false;
        }

        return $html === null || $php < $html;
    }

    /** @return array<int, array{status:string, label:string, detail:string}> */
    public function run(): array
    {
        $rows = [];

        $rows[] = version_compare(PHP_VERSION, '8.2.0', '>=')
            ? $this->row('pass', 'PHP version', PHP_VERSION)
            : $this->row(version_compare(PHP_VERSION, '8.1.0', '>=') ? 'warn' : 'fail', 'PHP version', PHP_VERSION . ' — PHP 8.2 or newer is required (8.1 no longer gets security fixes).');

        $rows[] = class_exists(\Dom\HTMLDocument::class)
            ? $this->row('pass', 'HTML sanitizer', 'HTML5 parser (PHP 8.4+): saved content is serialized from the cleaned browser-compatible tree.')
            : $this->row('warn', 'HTML sanitizer', 'Compatibility mode: saved blocks are sanitized and serialized. PHP 8.4 provides the browser-compatible HTML5 parser.');

        $rows[] = class_exists(\Masterminds\HTML5::class)
            ? $this->row('pass', 'HTML5 parser', 'Bundled parser loaded (region detection and section paths match the browser).')
            : $this->row('warn', 'HTML5 parser', 'edit/src/vendor/ is missing: region detection falls back to the HTML4 parser. Re-upload the edit/ folder.');

        $extensions = [
            'dom' => ['fail', 'required for page editing, imports, and the sanitizer'],
            'libxml' => ['fail', 'required by the DOM extension'],
            'fileinfo' => ['warn', 'image uploads fall back to getimagesize()'],
            'curl' => ['warn', 'imports fall back to PHP streams (slower for large media)'],
            'openssl' => ['warn', 'needed to fetch https:// sites and AI providers'],
            'zip' => ['warn', 'backups are stored as folders instead of .zip files'],
            'mbstring' => ['warn', 'long site names are trimmed byte-wise'],
        ];
        foreach ($extensions as $extension => [$severity, $why]) {
            $rows[] = extension_loaded($extension)
                ? $this->row('pass', 'ext-' . $extension, 'loaded')
                : $this->row($severity, 'ext-' . $extension, 'missing — ' . $why . '.');
        }

        $writable = [
            '' => 'site root (new pages)',
            'assets' => 'uploads and imported assets',
            'edit/storage' => 'accounts, settings, backups',
            'edit/templates' => 'active templates',
            'edit/themes' => 'theme builder',
        ];
        foreach ($writable as $relative => $purpose) {
            $path = $this->rootPath . ($relative === '' ? '' : '/' . $relative);
            $label = 'Writable: ' . ($relative === '' ? '/' : $relative . '/');
            if (!file_exists($path)) {
                $parent = dirname($path);
                $rows[] = is_writable($parent)
                    ? $this->row('pass', $label, 'will be created (' . $purpose . ')')
                    : $this->row('fail', $label, 'missing and cannot be created — ' . $purpose . '.');
                continue;
            }
            $rows[] = $this->isWritableDirectory($path)
                ? $this->row('pass', $label, $purpose)
                : $this->row('fail', $label, 'the web server cannot write here — ' . $purpose . '. Fix the folder owner or permissions.');
        }

        $sessionPath = (string) session_save_path();
        if ($sessionPath !== '' && is_dir($sessionPath) && !is_writable($sessionPath)) {
            $rows[] = $this->row('warn', 'PHP sessions', 'session.save_path (' . $sessionPath . ') is not writable; sign-in may fail.');
        }

        return $rows;
    }

    /**
     * HTTP probes against this deployment. $siteUrl is the absolute URL of the
     * site root (e.g. https://example.org/sub/). Failures to connect are warnings,
     * never failures: some hosts block loopback requests.
     *
     * @return array<int, array{status:string, label:string, detail:string}>
     */
    public function probe(string $siteUrl, ?string $flatPagePath = null): array
    {
        $rows = [];
        $siteUrl = rtrim($siteUrl, '/') . '/';

        $status = $this->httpStatus($siteUrl . 'edit/storage/.htaccess');
        if ($status === null) {
            $rows[] = $this->row('warn', 'Private storage', 'Could not reach this site over HTTP to check (loopback blocked?).');
        } elseif ($status === 200) {
            $rows[] = $this->row('fail', 'Private storage', 'edit/storage/ is publicly readable. This server ignores .htaccess (nginx, Caddy, php -S…): deny /edit/storage/, /edit/tests/ and /.git/ in its config (see README).');
        } else {
            $rows[] = $this->row('pass', 'Private storage', 'edit/storage/ is not served (HTTP ' . $status . ').');
        }

        if ($flatPagePath !== null) {
            $clean = preg_replace('/\.html?$/i', '', $flatPagePath) . '/';
            $status = $this->httpStatus($siteUrl . $clean);
            if ($status === 200) {
                $rows[] = $this->row('pass', 'Clean URLs', '/' . $clean . ' serves ' . $flatPagePath . '.');
            } elseif ($status !== null) {
                $rows[] = $this->row('fail', 'Clean URLs', '/' . $clean . ' returned HTTP ' . $status . ': flat .html pages need the root .htaccess rewrite rules. Use Manager → "Convert to folder URLs" to work on any server.');
            }
        }

        return $rows;
    }

    /** True if every row passed or only warned. */
    public static function hasFailures(array $rows): bool
    {
        foreach ($rows as $row) {
            if ($row['status'] === 'fail') {
                return true;
            }
        }

        return false;
    }

    private function isWritableDirectory(string $path): bool
    {
        if (!is_dir($path) || !is_writable($path)) {
            return false;
        }

        // is_writable() can be wrong under ACLs/open_basedir; try a real file.
        $probe = $path . '/.wysite-write-test-' . bin2hex(random_bytes(4));
        if (@file_put_contents($probe, 'x') === false) {
            return false;
        }
        @unlink($probe);
        return true;
    }

    /** HTTP status of a GET to $url (no redirects followed), null when it cannot be reached. */
    public function httpStatus(string $url): ?int
    {
        $context = stream_context_create([
            'http' => ['method' => 'GET', 'timeout' => 4, 'ignore_errors' => true, 'follow_location' => 0, 'user_agent' => 'WYSiteIWYG system check'],
            'ssl' => ['verify_peer' => false, 'verify_peer_name' => false],
        ]);
        $handle = @fopen($url, 'rb', false, $context);
        if (!is_resource($handle)) {
            return null;
        }
        $meta = stream_get_meta_data($handle);
        fclose($handle);

        $status = null;
        foreach ((array) ($meta['wrapper_data'] ?? []) as $header) {
            if (preg_match('#^HTTP/\S+\s+(\d{3})#', (string) $header, $match) === 1) {
                $status = (int) $match[1];
            }
        }

        return $status;
    }

    private function row(string $status, string $label, string $detail): array
    {
        return ['status' => $status, 'label' => $label, 'detail' => $detail];
    }
}
