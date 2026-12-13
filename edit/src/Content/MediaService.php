<?php
declare(strict_types=1);

namespace WYSite\Content;

use InvalidArgumentException;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use WYSite\Security\AssetPolicy;
use WYSite\Storage\Filesystem;
use WYSite\Storage\SettingsStore;
use WYSite\Storage\SitePath;

/**
 * Media library, secure uploads, cross-site usage index (including plugin references),
 * undoable unused-asset cleanup, and SHA-256 duplicate asset deduplication.
 */
final class MediaService
{
    /** @var list<callable(): list<string>> */
    private array $extraRefProviders = [];

    private readonly string $trashDir;

    public function __construct(
        private readonly Filesystem $fs,
        private readonly SitePath $paths,
        private readonly PageIndex $index,
        private readonly SettingsStore $settings,
        string $storageDir,
        private readonly int $maxUploadBytes = 16 * 1024 * 1024,
    ) {
        $this->trashDir = rtrim($storageDir, '/') . '/trash';
    }

    /** @param callable(): list<string> $provider */
    public function addReferenceProvider(callable $provider): void
    {
        $this->extraRefProviders[] = $provider;
    }

    /** @var array<string, callable(): string> HTML kept outside pages (e.g. shared blocks) to scan for references */
    private array $htmlSources = [];

    public function addHtmlSource(string $label, callable $provider): void
    {
        $this->htmlSources[$label] = $provider;
    }

    /**
     * Validate and store an uploaded image under /assets/uploads/YYYY/MM/.
     *
     * @param array<string, mixed> $file $_FILES entry
     * @return array{path: string, url: string, size: int, mime: string}
     */
    public function uploadImage(array $file): array
    {
        [$raw, $ext, $mime, $stem] = $this->checkedImage($file);

        AssetPolicy::ensureAssetsHtaccess($this->fs, $this->paths->rootPath());

        $subDir = 'assets/uploads/' . gmdate('Y/m');
        $relPath = $subDir . '/' . $stem . '.' . $ext;
        $absPath = $this->paths->resolveAsset($relPath, false);

        // Avoid clobbering a different existing file
        $suffix = 2;
        while (is_file($absPath)) {
            $relPath = $subDir . '/' . $stem . '-' . $suffix . '.' . $ext;
            $absPath = $this->paths->resolveAsset($relPath, false);
            $suffix++;
        }

        $this->fs->atomicWrite($absPath, $raw);

        return [
            'path' => $relPath,
            'url' => $relPath,
            'size' => strlen($raw),
            'mime' => $mime,
        ];
    }

    /**
     * Store an uploaded image in a member area's own media folder (PA-4): never in the site's media library.
     * Files get the process umask (no chmod/chown). Returns the file name inside the folder.
     *
     * @param array<string, mixed> $file
     * @return array{name: string, size: int, mime: string}
     */
    public function uploadImageToFolder(array $file, string $dir): array
    {
        [$raw, $ext, $mime, $stem] = $this->checkedImage($file);
        if (is_link($dir) || (file_exists($dir) && !is_dir($dir))) {
            throw new RuntimeException('The media folder ' . $dir . ' is not a folder.');
        }
        if (!is_dir($dir) && !@mkdir($dir, 0777, true) && !is_dir($dir)) {
            throw new RuntimeException('WYSite cannot create the media folder ' . $dir . '.');
        }
        if (!is_writable($dir)) {
            throw new RuntimeException('WYSite cannot write to ' . $dir . '.');
        }
        $name = $stem . '.' . $ext;
        for ($i = 2; file_exists($dir . '/' . $name); $i++) {
            $name = $stem . '-' . $i . '.' . $ext;
        }
        $this->fs->atomicWrite($dir . '/' . $name, $raw);
        return ['name' => $name, 'size' => strlen($raw), 'mime' => $mime];
    }

    /**
     * Images in a member area's media folder (newest first), for the editor's picker.
     *
     * @return list<array{name: string, size: int, mtime: int}>
     */
    public function listFolderImages(string $dir, int $limit = 60): array
    {
        $out = [];
        foreach (@scandir($dir) ?: [] as $name) {
            $abs = $dir . '/' . $name;
            if ($name[0] === '.' || is_link($abs) || !is_file($abs) || !in_array(strtolower(pathinfo($name, PATHINFO_EXTENSION)), array_values(AssetPolicy::IMAGE_UPLOAD_MIME_MAP), true)) {
                continue;
            }
            $out[] = ['name' => $name, 'size' => (int) filesize($abs), 'mtime' => (int) filemtime($abs)];
        }
        usort($out, static fn(array $a, array $b): int => $b['mtime'] <=> $a['mtime']);
        return array_slice($out, 0, $limit);
    }

    /**
     * Validate an uploaded image: size, type (by content), SVG sanitizing, a safe file stem.
     *
     * @param array<string, mixed> $file
     * @return array{0: string, 1: string, 2: string, 3: string} raw bytes, extension, mime, stem
     */
    private function checkedImage(array $file): array
    {
        $err = (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE);
        if ($err !== UPLOAD_ERR_OK) {
            throw new RuntimeException('File upload failed (error code ' . $err . ').');
        }
        $tmpPath = (string) ($file['tmp_name'] ?? '');
        if ($tmpPath === '' || !is_file($tmpPath)) {
            throw new RuntimeException('Uploaded file is missing.');
        }
        $size = (int) (@filesize($tmpPath) ?: 0);
        if ($size <= 0 || $size > $this->maxUploadBytes) {
            throw new InvalidArgumentException('Upload must be between 1 byte and ' . round($this->maxUploadBytes / 1048576) . ' MB.');
        }

        $mime = $this->detectMime($tmpPath, (string) ($file['name'] ?? ''));
        $ext = AssetPolicy::IMAGE_UPLOAD_MIME_MAP[$mime] ?? null;
        if ($ext === null) {
            throw new InvalidArgumentException('Unsupported image type (' . $mime . '). Allowed: JPEG, PNG, GIF, WebP, AVIF, SVG, ICO.');
        }

        $raw = @file_get_contents($tmpPath);
        if (!is_string($raw)) {
            throw new RuntimeException('Unable to read uploaded image.');
        }
        if ($ext === 'svg') {
            $raw = AssetPolicy::sanitizeSvg($raw);
        }

        $origName = (string) ($file['name'] ?? ('image.' . $ext));
        $stem = pathinfo(AssetPolicy::safeFilename($origName, $ext), PATHINFO_FILENAME);
        return [$raw, $ext, $mime, $stem];
    }

    /**
     * List all media assets under assets/uploads/ and assets/imported/ with usage counts.
     *
     * @return list<array{path: string, name: string, folder: string, ext: string, is_image: bool, size: int, mtime: int, used_by: list<string>}>
     */
    public function listMedia(bool $includeUsage = true): array
    {
        $usage = $includeUsage ? $this->usageIndex() : [];
        $items = [];
        $root = $this->paths->rootPath();

        foreach (['assets/uploads', 'assets/imported', 'assets/media'] as $sub) {
            $dir = $root . '/' . $sub;
            if (!is_dir($dir)) {
                continue;
            }
            $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, RecursiveDirectoryIterator::SKIP_DOTS));
            foreach ($it as $file) {
                if (!$file->isFile() || str_starts_with($file->getFilename(), '.')) {
                    continue;
                }
                $abs = str_replace('\\', '/', $file->getPathname());
                $rel = ltrim(substr($abs, strlen($root)), '/');
                $ext = strtolower($file->getExtension());
                $isImg = in_array($ext, ['jpg', 'jpeg', 'png', 'gif', 'webp', 'avif', 'svg', 'ico'], true);
                $items[] = [
                    'path' => $rel,
                    'name' => $file->getFilename(),
                    'folder' => $sub,
                    'ext' => $ext,
                    'is_image' => $isImg,
                    'size' => (int) $file->getSize(),
                    'mtime' => (int) $file->getMTime(),
                    'used_by' => $usage[$rel] ?? [],
                ];
            }
        }

        usort($items, static fn(array $a, array $b): int => $b['mtime'] <=> $a['mtime']);
        return $items;
    }

    /**
     * Build a map of site-relative asset path => list of referencing pages/sources.
     *
     * @return array<string, list<string>>
     */
    public function usageIndex(): array
    {
        $refs = [];
        $addRef = static function (string $assetRel, string $source) use (&$refs): void {
            $norm = ltrim(str_replace('\\', '/', $assetRel), './');
            $norm = preg_replace('/[?#].*$/', '', $norm) ?? $norm;
            if (!str_starts_with($norm, 'assets/')) {
                return;
            }
            $refs[$norm][$source] = true;
        };

        $pattern = '#(?:^|["\'(\s,=])(?:\.\./|\./|/)?(assets/(?:uploads|imported|media|theme)/[A-Za-z0-9._/%~+-]+)#i';

        // Scan all public pages and drafts
        foreach ($this->index->all(true) as $page) {
            $abs = (string) $page['abs_path'];
            if ((int) ($page['size'] ?? 0) > 8 * 1024 * 1024) {
                continue;
            }
            $raw = @file_get_contents($abs);
            if (is_string($raw) && preg_match_all($pattern, $raw, $m)) {
                foreach ($m[1] as $hit) {
                    $addRef(rawurldecode($hit), (string) $page['key']);
                }
            }
        }

        // Scan CSS files under /assets/
        foreach (glob($this->paths->rootPath() . '/assets/*.css') ?: [] as $cssFile) {
            $raw = @file_get_contents($cssFile);
            if (is_string($raw) && preg_match_all($pattern, $raw, $m)) {
                foreach ($m[1] as $hit) {
                    $addRef(rawurldecode($hit), 'assets/' . basename($cssFile));
                }
            }
        }

        // Scan site settings (logo, favicon, footer)
        foreach (['logo', 'favicon', 'footer_html'] as $k) {
            $v = (string) $this->settings->get($k, '');
            if ($v !== '' && preg_match_all($pattern, ' ' . $v, $m)) {
                foreach ($m[1] as $hit) {
                    $addRef(rawurldecode($hit), 'settings:' . $k);
                }
            }
        }

        // Plugin media references (e.g., Gallery plugin!)
        foreach ($this->htmlSources as $label => $provider) {
            $v = (string) $provider();
            if ($v !== '' && preg_match_all($pattern, ' ' . $v, $m)) {
                foreach ($m[1] as $hit) {
                    $addRef(rawurldecode($hit), (string) $label);
                }
            }
        }

        foreach ($this->extraRefProviders as $provider) {
            foreach ($provider() as $path) {
                $addRef((string) $path, 'plugin');
            }
        }

        $out = [];
        foreach ($refs as $asset => $sources) {
            $out[$asset] = array_keys($sources);
        }
        return $out;
    }

    /**
     * Move a single asset or a batch of unused assets to undoable trash.
     *
     * @param list<string> $relativePaths
     * @return array{trash_id: string, moved: int, bytes_reclaimed: int}
     */
    public function moveToTrash(array $relativePaths, string $label = 'media'): array
    {
        $trashId = gmdate('Ymd-His') . '-' . bin2hex(random_bytes(3)) . '-' . preg_replace('/[^a-z0-9-]+/', '', strtolower($label));
        $destBase = $this->trashDir . '/' . $trashId;
        $moved = 0;
        $bytes = 0;

        foreach ($relativePaths as $rel) {
            try {
                $abs = $this->paths->resolveAsset($rel, true);
            } catch (InvalidArgumentException) {
                continue;
            }
            if (!str_starts_with(ltrim($rel, '/'), 'assets/')) {
                continue;
            }
            $size = (int) (@filesize($abs) ?: 0);
            $dest = $destBase . '/' . ltrim($rel, '/');
            $this->fs->ensureDirectory(dirname($dest), true);
            if (@rename($abs, $dest)) {
                $moved++;
                $bytes += $size;
            }
        }

        return ['trash_id' => $trashId, 'moved' => $moved, 'bytes_reclaimed' => $bytes];
    }

    public function restoreTrash(string $trashId): int
    {
        if (!preg_match('/^[0-9]{8}-[0-9]{6}-[a-f0-9]{6}-[a-z0-9-]+$/', $trashId)) {
            throw new InvalidArgumentException('Invalid trash batch id.');
        }
        $srcBase = $this->trashDir . '/' . $trashId;
        if (!is_dir($srcBase)) {
            throw new InvalidArgumentException('Trash batch not found.');
        }

        $restored = 0;
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($srcBase, RecursiveDirectoryIterator::SKIP_DOTS));
        foreach ($it as $file) {
            if (!$file->isFile()) {
                continue;
            }
            $abs = str_replace('\\', '/', $file->getPathname());
            $rel = ltrim(substr($abs, strlen(str_replace('\\', '/', $srcBase))), '/');
            try {
                $dest = $this->paths->resolveAsset($rel, false);
                $this->fs->ensureDirectory(dirname($dest));
                if (@rename($abs, $dest)) {
                    $restored++;
                }
            } catch (InvalidArgumentException) {
                continue;
            }
        }
        return $restored;
    }

    /**
     * Find exact byte-identical duplicate assets under assets/imported/ and assets/uploads/.
     *
     * @return list<array{hash: string, size: int, keep: string, duplicates: list<string>}>
     */
    public function findDuplicates(): array
    {
        $bySize = [];
        foreach ($this->listMedia(false) as $item) {
            if ($item['size'] > 0) {
                $bySize[$item['size']][] = $item['path'];
            }
        }

        $byHash = [];
        $root = $this->paths->rootPath();
        foreach ($bySize as $size => $paths) {
            if (count($paths) < 2) {
                continue;
            }
            foreach ($paths as $rel) {
                $h = @hash_file('sha256', $root . '/' . $rel);
                if (is_string($h)) {
                    $byHash[$h]['size'] = $size;
                    $byHash[$h]['paths'][] = $rel;
                }
            }
        }

        $groups = [];
        foreach ($byHash as $hash => $info) {
            if (count($info['paths']) < 2) {
                continue;
            }
            sort($info['paths']);
            $groups[] = [
                'hash' => $hash,
                'size' => $info['size'],
                'keep' => $info['paths'][0],
                'duplicates' => array_slice($info['paths'], 1),
            ];
        }
        return $groups;
    }

    /**
     * Deduplicate exact duplicate assets: rewrite all references in pages/CSS to the kept file,
     * then move duplicates to undoable trash!
     *
     * @return array{groups: int, files_trashed: int, bytes_reclaimed: int, pages_updated: int, trash_id: string}
     */
    public function deduplicate(): array
    {
        $groups = $this->findDuplicates();
        if ($groups === []) {
            return ['groups' => 0, 'files_trashed' => 0, 'bytes_reclaimed' => 0, 'pages_updated' => 0, 'trash_id' => ''];
        }

        $replaceMap = [];
        $toTrash = [];
        foreach ($groups as $g) {
            foreach ($g['duplicates'] as $dup) {
                $replaceMap[$dup] = $g['keep'];
                $toTrash[] = $dup;
            }
        }

        $pagesUpdated = 0;
        $keepForLocked = [];
        $this->fs->withoutRevisions(function () use ($replaceMap, &$pagesUpdated, &$keepForLocked): void {
            foreach ($this->index->all(true) as $page) {
                $raw = @file_get_contents((string) $page['abs_path']);
                if (!is_string($raw)) {
                    continue;
                }
                $next = strtr($raw, $replaceMap);
                if ($next !== $raw) {
                    if (!$this->fs->permitsPage((string) $page['abs_path'], 'bulk')) {
                        // A fully locked page keeps its references, so the duplicates it uses stay too.
                        foreach (array_keys($replaceMap) as $dup) {
                            if (str_contains($raw, (string) $dup)) {
                                $keepForLocked[(string) $dup] = true;
                            }
                        }
                        continue;
                    }
                    $this->fs->writeSitePage((string) $page['abs_path'], $next, false);
                    $pagesUpdated++;
                }
            }
        });
        $toTrash = array_values(array_filter($toTrash, static fn($d): bool => !isset($keepForLocked[(string) $d])));

        $trash = $this->moveToTrash($toTrash, 'dedupe');
        return [
            'groups' => count($groups),
            'files_trashed' => $trash['moved'],
            'bytes_reclaimed' => $trash['bytes_reclaimed'],
            'pages_updated' => $pagesUpdated,
            'trash_id' => $trash['trash_id'],
        ];
    }

    private function detectMime(string $tmpPath, string $origName): string
    {
        if (function_exists('finfo_open')) {
            $fi = @finfo_open(FILEINFO_MIME_TYPE);
            if ($fi !== false) {
                $m = @finfo_file($fi, $tmpPath);
                @finfo_close($fi);
                if (is_string($m) && $m !== '') {
                    // SVGs are sometimes detected as text/plain or text/xml
                    if (($m === 'text/plain' || $m === 'text/xml' || $m === 'application/xml') && str_ends_with(strtolower($origName), '.svg')) {
                        $head = (string) @file_get_contents($tmpPath, false, null, 0, 512);
                        if (stripos($head, '<svg') !== false) {
                            return 'image/svg+xml';
                        }
                    }
                    return strtolower($m);
                }
            }
        }
        $imgInfo = @getimagesize($tmpPath);
        if (is_array($imgInfo) && !empty($imgInfo['mime'])) {
            return strtolower((string) $imgInfo['mime']);
        }
        if (str_ends_with(strtolower($origName), '.svg')) {
            $head = (string) @file_get_contents($tmpPath, false, null, 0, 512);
            if (stripos($head, '<svg') !== false) {
                return 'image/svg+xml';
            }
        }
        return 'application/octet-stream';
    }
}
