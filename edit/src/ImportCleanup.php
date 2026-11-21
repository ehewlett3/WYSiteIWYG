<?php
declare(strict_types=1);

namespace WYSiteIWYG;

use RuntimeException;

/**
 * IMP-3: after a site is converted, the crawl's copies of stylesheets, fonts and
 * chrome images under assets/imported/ are used by nothing (the derived theme
 * has its own copy). This finds the files nothing references and moves them to
 * edit/storage/trash/unreferenced/<run>/ with a manifest, so the run can be
 * undone byte for byte.
 *
 * A file counts as referenced when any of these mention it: site pages
 * (managed, imported or hand-written), drafts, staged pages, saved components,
 * templates, theme stylesheets and templates (edit/themes, assets/theme,
 * assets/site.css and every other stylesheet), site settings (logo, favicon,
 * footer) and plugin media references. Markup is matched by the site path
 * itself, which covers src, srcset, <source>, poster, inline style
 * backgrounds, data-* lazy-load attributes and links alike. Stylesheets are
 * followed recursively through url() and @import, resolved relative to the
 * stylesheet; scripts through quoted file names.
 *
 * Only files below assets/imported/ are ever listed or moved: never wp-content
 * (same-folder WordPress uploads referenced in place), never edit/.
 * Files are read one at a time, so memory does not grow with the site.
 */
final class ImportCleanup
{
    private const BASE = 'assets/imported/';
    private const MAX_READ = 16_777_216;
    private const MARKUP = ['html', 'htm', 'xml', 'json', 'svg', 'php', 'txt'];
    /** Private state folders whose files still need public media. */
    private const STATE_FOLDERS = ['drafts', 'import-staging', 'components'];

    private string $rootPath;
    private string $editPath;
    /** @var array<string, string[]>|null basename => imported paths */
    private ?array $byName = null;

    public function __construct(string $rootPath, string $editPath)
    {
        $this->rootPath = rtrim($rootPath, '/');
        $this->editPath = rtrim($editPath, '/');
    }

    /**
     * @return array{files: array<int, array{path:string, bytes:int}>, count:int, bytes:int, total:int}
     */
    public function scan(): array
    {
        $imported = $this->importedFiles();
        $referenced = $this->referencedSet($imported);
        $files = [];
        $bytes = 0;
        foreach ($imported as $path) {
            if (isset($referenced[$path])) {
                continue;
            }
            $size = (int) @filesize($this->rootPath . '/' . $path);
            $files[] = ['path' => $path, 'bytes' => $size];
            $bytes += $size;
        }

        return ['files' => $files, 'count' => count($files), 'bytes' => $bytes, 'total' => count($imported)];
    }

    /**
     * Move the scanned files to the trash. Files that became referenced or
     * vanished since the scan are left alone.
     *
     * @return array{run:string, files_moved:int, bytes:int}
     */
    public function apply(?array $scan = null): array
    {
        $scan ??= $this->scan();
        $run = gmdate('Ymd\THis\Z') . '-' . bin2hex(random_bytes(3));
        $trash = $this->trashPath() . '/' . $run;
        $moved = [];
        $bytes = 0;
        foreach ($scan['files'] as $file) {
            $path = (string) $file['path'];
            $from = $this->rootPath . '/' . $path;
            if (!$this->isImportedPath($path) || !is_file($from) || is_link($from)) {
                continue;
            }
            $size = (int) filesize($from);
            Filesystem::ensureDirectory(dirname($trash . '/files/' . $path));
            if (@rename($from, $trash . '/files/' . $path)) {
                $moved[] = $path;
                $bytes += $size;
            }
        }
        if ($moved !== []) {
            Filesystem::atomicWrite($trash . '/manifest.json', (string) json_encode(['created' => gmdate('c'), 'moved' => $moved, 'bytes' => $bytes], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), 0600);
            $this->pruneEmptyDirs();
        }

        return ['run' => $moved === [] ? '' : $run, 'files_moved' => count($moved), 'bytes' => $bytes];
    }

    /** The newest clean-up run that can still be undone. */
    public function lastRun(): ?string
    {
        $runs = glob($this->trashPath() . '/*/manifest.json') ?: [];
        rsort($runs);
        return $runs !== [] ? basename(dirname($runs[0])) : null;
    }

    /** Put back every file a run moved. Returns files restored. */
    public function undo(string $run): int
    {
        if (preg_match('/^\d{8}T\d{6}Z-[0-9a-f]{6}$/', $run) !== 1) {
            throw new RuntimeException('Unknown clean-up run.');
        }
        $trash = $this->trashPath() . '/' . $run;
        $manifest = json_decode((string) @file_get_contents($trash . '/manifest.json'), true);
        if (!is_array($manifest)) {
            throw new RuntimeException('That clean-up run can no longer be undone.');
        }
        $restored = 0;
        foreach ((array) ($manifest['moved'] ?? []) as $path) {
            $from = $trash . '/files/' . $path;
            if (is_string($path) && $this->isImportedPath($path) && is_file($from)) {
                Filesystem::ensureDirectory(dirname($this->rootPath . '/' . $path));
                if (@rename($from, $this->rootPath . '/' . $path)) {
                    $restored++;
                }
            }
        }
        $this->removeTree($trash);

        return $restored;
    }

    public static function formatBytes(int $bytes): string
    {
        return $bytes >= 1048576 ? number_format($bytes / 1048576, 1) . ' MB' : number_format(max(0.0, $bytes / 1024), 1) . ' KB';
    }

    // ------------------------------------------------------------------ scan

    /** @return string[] */
    private function importedFiles(): array
    {
        $base = $this->rootPath . '/assets/imported';
        $files = [];
        if (!is_dir($base)) {
            return $files;
        }
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($base, \FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file->isFile() && !$file->isLink() && !str_starts_with($file->getFilename(), '.')) {
                $files[] = ltrim(substr(str_replace('\\', '/', $file->getPathname()), strlen($this->rootPath)), '/');
            }
        }
        sort($files);

        return $files;
    }

    /**
     * @param string[] $imported
     * @return array<string, true> imported paths something references
     */
    private function referencedSet(array $imported): array
    {
        $known = array_flip($imported);
        $referenced = [];
        /** @var string[] $queue imported stylesheets/scripts/pages still to read */
        $queue = [];
        $mark = function (string $path) use (&$referenced, &$queue, $known): void {
            if (!isset($known[$path]) || isset($referenced[$path])) {
                return;
            }
            $referenced[$path] = true;
            if (preg_match('/\.(?:css|js|mjs|html?|svg)$/i', $path) === 1) {
                $queue[] = $path;
            }
        };

        foreach ($this->sourceFiles() as [$full, $relative]) {
            $this->scanFile($full, $relative, $mark);
        }
        foreach (Plugins\MediaReferences::paths() as $path) {
            $mark(rawurldecode(ltrim($path, '/')));
        }
        while ($queue !== []) {
            $path = array_pop($queue);
            $this->scanFile($this->rootPath . '/' . $path, $path, $mark);
        }

        return $referenced;
    }

    /**
     * Everything outside assets/imported/ that can reference media, one at a
     * time: [absolute path, root-relative path] (edit/ files use their path).
     *
     * @return \Generator<int, array{0:string, 1:string}>
     */
    private function sourceFiles(): \Generator
    {
        $iterator = new \RecursiveIteratorIterator(new \RecursiveCallbackFilterIterator(
            new \RecursiveDirectoryIterator($this->rootPath, \FilesystemIterator::SKIP_DOTS),
            function (\SplFileInfo $file): bool {
                $rel = ltrim(substr(str_replace('\\', '/', $file->getPathname()), strlen($this->rootPath)), '/');
                return !str_starts_with($file->getFilename(), '.') && !$file->isLink()
                    && rtrim($rel, '/') !== 'assets/imported' && $rel !== 'edit' && !str_starts_with($rel, 'edit/') && !SiteType::isSkipped($rel);
            }
        ));
        foreach ($iterator as $file) {
            if ($file->isFile()) {
                yield [$file->getPathname(), ltrim(substr(str_replace('\\', '/', $file->getPathname()), strlen($this->rootPath)), '/')];
            }
        }

        // Themes and templates (a theme's own copy of a crawled file counts), and
        // the private folders that hold content waiting to be published.
        $folders = [$this->editPath . '/themes', $this->editPath . '/templates'];
        foreach (self::STATE_FOLDERS as $folder) {
            $folders[] = $this->editPath . '/storage/' . $folder;
        }
        foreach ($folders as $folder) {
            if (!is_dir($folder)) {
                continue;
            }
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($folder, \FilesystemIterator::SKIP_DOTS)) as $file) {
                if ($file->isFile() && !$file->isLink()) {
                    $full = $file->getPathname();
                    yield [$full, 'edit/' . ltrim(substr(str_replace('\\', '/', $full), strlen($this->editPath)), '/')];
                }
            }
        }
        // Site settings: logo, favicon, footer and the like.
        $settings = $this->editPath . '/storage/site.local.php';
        if (is_file($settings)) {
            yield [$settings, 'edit/storage/site.local.php'];
        }
    }

    /** @param callable(string): void $mark */
    private function scanFile(string $full, string $relative, callable $mark): void
    {
        $name = strtolower($relative);
        $isCss = str_ends_with($name, '.css');
        $isJs = str_ends_with($name, '.js') || str_ends_with($name, '.mjs');
        $extension = strtolower((string) pathinfo($name, PATHINFO_EXTENSION));
        if (!$isCss && !$isJs && !in_array($extension, self::MARKUP, true)) {
            return;
        }
        if (!is_file($full) || (int) @filesize($full) > self::MAX_READ) {
            return;
        }
        $text = (string) file_get_contents($full);
        if ($text === '') {
            return;
        }

        // Markup, and the site path inside any text (also covers JSON-escaped slashes).
        $plain = str_contains($text, '\\/') ? str_replace('\\/', '/', $text) : $text;
        if (str_contains($plain, 'assets/imported/')) {
            if (preg_match_all('#assets/imported/[^"\'\s)<>?\\#,\\\\]+#', $plain, $m)) {
                foreach (array_unique($m[0]) as $path) {
                    $mark(html_entity_decode(rawurldecode($path), ENT_QUOTES, 'UTF-8'));
                }
            }
        }
        if ($isCss) {
            $this->scanCss($text, $relative, $mark);
        } elseif ($extension === 'svg' || $extension === 'html' || $extension === 'htm') {
            // Inline <style> blocks and style attributes use url() relative to the page.
            if (stripos($text, 'url(') !== false) {
                $this->scanCss(html_entity_decode($text, ENT_QUOTES, 'UTF-8'), $relative, $mark);
            }
        } elseif ($isJs) {
            $this->scanScript($text, $mark);
        }
    }

    /** @param callable(string): void $mark */
    private function scanCss(string $css, string $relative, callable $mark): void
    {
        $dir = dirname($relative);
        $urls = [];
        if (preg_match_all('/url\(\s*(["\']?)([^"\')]+)\1\s*\)/i', $css, $m)) {
            $urls = $m[2];
        }
        if (preg_match_all('/@import\s+(["\'])([^"\']+)\1/i', $css, $m)) {
            $urls = array_merge($urls, $m[2]);
        }
        foreach (array_unique($urls) as $url) {
            $url = trim(html_entity_decode($url, ENT_QUOTES, 'UTF-8'));
            if ($url === '' || preg_match('#^(?:data:|\#|[a-z][a-z0-9+.-]*:|//)#i', $url) === 1) {
                continue;
            }
            $path = rawurldecode((string) preg_replace('/[?#].*$/', '', $url));
            $resolved = str_starts_with($path, '/') ? ltrim($path, '/') : $this->resolve($dir, $path);
            if ($resolved === null || !str_starts_with($resolved, self::BASE)) {
                continue;
            }
            if (is_file($this->rootPath . '/' . $resolved)) {
                $mark($resolved);
                continue;
            }
            // The crawl may have renamed the file (query slug): keep same-named files.
            foreach ($this->namesake($resolved) as $candidate) {
                $mark($candidate);
            }
        }
    }

    /** Quoted file names in a script are kept: anything the script might load. */
    private function scanScript(string $js, callable $mark): void
    {
        if (!preg_match_all('#["\']([^"\'\s?\\#]+\.(?:png|jpe?g|gif|webp|avif|svg|ico|woff2?|ttf|otf|eot|css|js|mp4|webm|mp3|json))["\']#i', $js, $m)) {
            return;
        }
        foreach (array_unique($m[1]) as $name) {
            foreach ($this->namesake(self::BASE . basename($name)) as $candidate) {
                $mark($candidate);
            }
        }
    }

    /** @return string[] imported files with this file's name */
    private function namesake(string $path): array
    {
        if ($this->byName === null) {
            $this->byName = [];
            foreach ($this->importedFiles() as $file) {
                $this->byName[basename($file)][] = $file;
            }
        }

        return $this->byName[basename($path)] ?? [];
    }

    private function resolve(string $dir, string $path): ?string
    {
        $parts = $dir === '.' || $dir === '' ? [] : explode('/', $dir);
        foreach (explode('/', $path) as $segment) {
            if ($segment === '' || $segment === '.') {
                continue;
            }
            if ($segment === '..') {
                if ($parts === []) {
                    return null;
                }
                array_pop($parts);
                continue;
            }
            $parts[] = $segment;
        }

        return implode('/', $parts);
    }

    // ----------------------------------------------------------------- state

    private function isImportedPath(string $path): bool
    {
        return str_starts_with($path, self::BASE) && !str_contains($path, '..') && !str_contains($path, "\0");
    }

    private function trashPath(): string
    {
        // A sub-folder of its own: the duplicate clean-up lists trash/*/manifest.json.
        return $this->editPath . '/storage/trash/unreferenced';
    }

    private function pruneEmptyDirs(): void
    {
        $base = $this->rootPath . '/assets/imported';
        if (!is_dir($base)) {
            return;
        }
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($base, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST) as $item) {
            if ($item->isDir() && !$item->isLink()) {
                @rmdir($item->getPathname());
            }
        }
    }

    private function removeTree(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST) as $item) {
            $item->isDir() && !$item->isLink() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
        }
        @rmdir($dir);
    }
}
