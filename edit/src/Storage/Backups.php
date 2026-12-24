<?php
declare(strict_types=1);

namespace WYSite\Storage;

use InvalidArgumentException;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use ZipArchive;

/**
 * Full pre-bulk-operation ZIP snapshots (pages, templates, custom themes — never mirrored media or secrets).
 * Opens each archive once instead of per-file during restore.
 */
final class Backups
{
    private const BUNDLED_THEMES = ['editorial', 'atelier', 'nocturne', 'heritage'];
    private const SKIP_DIRS = ['edit', 'assets', 'wp-admin', 'wp-includes', 'wp-content', 'node_modules', 'vendor', 'cgi-bin'];

    private readonly string $backupsDir;

    /** @var (\Closure(): array<string, string>)|null member-area pages: "@area/page.html" => absolute path */
    private ?\Closure $areaPages = null;

    public function __construct(
        private readonly Filesystem $fs,
        private readonly SitePath $paths,
        string $storageDir,
        private readonly int $maxBackups = 10,
    ) {
        $this->backupsDir = rtrim($storageDir, '/') . '/backups';
    }

    /** Backups include member-area pages (PA-4), stored under their keys and restored into their areas. */
    public function setAreaPages(\Closure $areaPages): void
    {
        $this->areaPages = $areaPages;
    }

    public function create(string $label = 'snapshot'): string
    {
        $safeLabel = preg_replace('/[^a-z0-9-]+/', '-', strtolower($label)) ?? 'snapshot';
        $safeLabel = trim($safeLabel, '-') ?: 'snapshot';
        $id = gmdate('Ymd-His') . '-' . substr(bin2hex(random_bytes(3)), 0, 6) . '-' . $safeLabel;
        $this->fs->ensureDirectory($this->backupsDir, true);

        $entries = $this->collectSiteEntries();

        if (class_exists(ZipArchive::class)) {
            $zipPath = $this->backupsDir . '/' . $id . '.zip';
            $zip = new ZipArchive();
            $oldUmask = umask(0077);
            try {
                if ($zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
                    throw new RuntimeException('Unable to create backup archive.');
                }
                foreach ($entries as $arcName => $absPath) {
                    $zip->addFile($absPath, $arcName);
                }
                $zip->close();
                @chmod($zipPath, 0600);
            } finally {
                umask($oldUmask);
            }
        } else {
            $dir = $this->backupsDir . '/' . $id;
            $this->fs->ensureDirectory($dir, true);
            foreach ($entries as $arcName => $absPath) {
                $dest = $dir . '/' . $arcName;
                $raw = @file_get_contents($absPath);
                if (is_string($raw)) {
                    $this->fs->atomicWrite($dest, $raw, 0600, true);
                }
            }
        }

        $this->prune();
        return $id;
    }

    /** @return list<array{id: string, label: string, created_at: string, size: int, files: int, format: string}> */
    public function list(): array
    {
        if (!is_dir($this->backupsDir)) {
            return [];
        }
        $items = [];
        $entries = @scandir($this->backupsDir);
        if (!is_array($entries)) {
            return [];
        }
        foreach ($entries as $name) {
            if ($name === '.' || $name === '..' || str_starts_with($name, '.')) {
                continue;
            }
            $full = $this->backupsDir . '/' . $name;
            if (is_file($full) && str_ends_with($name, '.zip')) {
                $id = substr($name, 0, -4);
                $count = 0;
                if (class_exists(ZipArchive::class)) {
                    $zip = new ZipArchive();
                    if ($zip->open($full) === true) {
                        $count = $zip->numFiles;
                        $zip->close();
                    }
                }
                $items[] = [
                    'id' => $id,
                    'label' => $this->extractLabel($id),
                    'created_at' => $this->extractTime($id, @filemtime($full) ?: 0),
                    'size' => (int) (@filesize($full) ?: 0),
                    'files' => $count,
                    'format' => 'zip',
                ];
            } elseif (is_dir($full)) {
                $items[] = [
                    'id' => $name,
                    'label' => $this->extractLabel($name),
                    'created_at' => $this->extractTime($name, @filemtime($full) ?: 0),
                    'size' => $this->dirSize($full),
                    'files' => $this->dirCount($full),
                    'format' => 'dir',
                ];
            }
        }
        usort($items, static fn(array $a, array $b): int => strcmp($b['id'], $a['id']));
        return $items;
    }

    public function zipPathForDownload(string $id): ?string
    {
        $this->assertValidId($id);
        $zip = $this->backupsDir . '/' . $id . '.zip';
        return is_file($zip) ? $zip : null;
    }

    /** @return list<string> ids of the member areas whose pages are in this ZIP backup */
    public function memberAreasIn(string $id): array
    {
        $path = $this->zipPathForDownload($id);
        $zip = new ZipArchive();
        if ($path === null || $zip->open($path) !== true) {
            throw new RuntimeException('Unable to open backup archive.');
        }
        $areas = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            if (preg_match('#^@([^/]+)/#', (string) $zip->getNameIndex($i), $m) === 1) {
                $areas[$m[1]] = true;
            }
        }
        $zip->close();
        return array_map('strval', array_keys($areas));
    }

    public function restore(string $id): int
    {
        $this->assertValidId($id);
        $zipPath = $this->backupsDir . '/' . $id . '.zip';
        $dirPath = $this->backupsDir . '/' . $id;

        $restored = 0;
        $this->fs->withoutRevisions(function () use ($zipPath, $dirPath, &$restored): void {
            if (is_file($zipPath) && class_exists(ZipArchive::class)) {
                $zip = new ZipArchive();
                if ($zip->open($zipPath) !== true) {
                    throw new RuntimeException('Unable to open backup archive.');
                }
                try {
                    for ($i = 0; $i < $zip->numFiles; $i++) {
                        $arcName = $zip->getNameIndex($i);
                        if (!is_string($arcName) || str_ends_with($arcName, '/')) {
                            continue;
                        }
                        $contents = $zip->getFromIndex($i);
                        if (!is_string($contents)) {
                            continue;
                        }
                        if ($this->restoreEntry($arcName, $contents)) {
                            $restored++;
                        }
                    }
                } finally {
                    $zip->close();
                }
            } elseif (is_dir($dirPath)) {
                $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dirPath, RecursiveDirectoryIterator::SKIP_DOTS));
                foreach ($it as $file) {
                    if (!$file->isFile()) {
                        continue;
                    }
                    $abs = str_replace('\\', '/', $file->getPathname());
                    $arcName = ltrim(substr($abs, strlen(str_replace('\\', '/', $dirPath))), '/');
                    $contents = @file_get_contents($abs);
                    if (is_string($contents) && $this->restoreEntry($arcName, $contents)) {
                        $restored++;
                    }
                }
            } else {
                throw new InvalidArgumentException('Backup not found.');
            }
        });

        return $restored;
    }

    public function delete(string $id): void
    {
        $this->assertValidId($id);
        $zipPath = $this->backupsDir . '/' . $id . '.zip';
        $dirPath = $this->backupsDir . '/' . $id;
        if (is_file($zipPath)) {
            @unlink($zipPath);
        } elseif (is_dir($dirPath)) {
            $this->removeDir($dirPath);
        }
    }

    /** @return array<string, string> archivePath => absPath */
    private function collectSiteEntries(): array
    {
        $entries = [];
        $root = $this->paths->rootPath();
        if (is_dir($root)) {
            $this->collectHtmlFiles($root, '', $entries);
        }

        if ($this->areaPages !== null) {
            foreach (($this->areaPages)() as $key => $abs) {
                $entries[$key] = $abs;
            }
        }

        // Active templates
        $templatesDir = $this->paths->editPath() . '/templates';
        if (is_dir($templatesDir)) {
            foreach (glob($templatesDir . '/*.html') ?: [] as $tpl) {
                $entries['edit/templates/' . basename($tpl)] = $tpl;
            }
            // Area themes' active templates (THM-A)
            foreach (glob($templatesDir . '/*/*.html') ?: [] as $tpl) {
                $theme = basename(dirname($tpl));
                if (preg_match('/^[a-z0-9-]+$/', $theme) && !is_link(dirname($tpl))) {
                    $entries['edit/templates/' . $theme . '/' . basename($tpl)] = $tpl;
                }
            }
        }

        // Custom themes (templates + CSS + manifest)
        $themesDir = $this->paths->editPath() . '/themes';
        if (is_dir($themesDir)) {
            foreach (@scandir($themesDir) ?: [] as $tid) {
                if ($tid === '.' || $tid === '..' || str_starts_with($tid, '.') || in_array($tid, self::BUNDLED_THEMES, true)) {
                    continue;
                }
                $tDir = $themesDir . '/' . $tid;
                if (!is_dir($tDir)) {
                    continue;
                }
                foreach (['theme.json', 'site.css', 'page.html', 'home.html', 'blog-post.html', 'blog-index.html'] as $f) {
                    if (is_file($tDir . '/' . $f)) {
                        $entries['edit/themes/' . $tid . '/' . $f] = $tDir . '/' . $f;
                    }
                }
            }
        }

        return $entries;
    }

    /** @param array<string, string> $entries */
    private function collectHtmlFiles(string $dir, string $prefix, array &$entries): void
    {
        $items = @scandir($dir);
        if (!is_array($items)) {
            return;
        }
        foreach ($items as $name) {
            if ($name === '.' || $name === '..' || str_starts_with($name, '.')) {
                continue;
            }
            $rel = $prefix === '' ? $name : $prefix . '/' . $name;
            $abs = $dir . '/' . $name;
            if (is_link($abs)) {
                continue;
            }
            if (is_dir($abs)) {
                if ($prefix === '' && in_array(strtolower($name), self::SKIP_DIRS, true)) {
                    continue;
                }
                $this->collectHtmlFiles($abs, $rel, $entries);
            } elseif (is_file($abs) && preg_match('/\.html?$/i', $name)) {
                $entries[$rel] = $abs;
            }
        }
    }

    private function restoreEntry(string $arcName, string $contents): bool
    {
        $arcName = ltrim(str_replace('\\', '/', $arcName), '/');
        if ($arcName === '' || str_contains($arcName, '..') || str_contains($arcName, "\0")) {
            return false;
        }
        if (str_starts_with($arcName, 'edit/templates/') && preg_match('#^edit/templates/(?:[a-z0-9-]+/)?[a-z0-9-]+\.html$#', $arcName)) {
            $dest = $this->paths->editPath() . '/' . substr($arcName, 5);
            $this->fs->atomicWrite($dest, $contents);
            return true;
        }
        if (str_starts_with($arcName, 'edit/themes/') && preg_match('#^edit/themes/[a-z0-9-]+/(theme\.json|site\.css|[a-z0-9-]+\.html)$#', $arcName)) {
            $dest = $this->paths->editPath() . '/' . substr($arcName, 5);
            $this->fs->atomicWrite($dest, $contents);
            return true;
        }
        if (str_starts_with($arcName, 'edit/')) {
            return false;
        }
        try {
            $dest = $this->paths->resolvePage($arcName, false);
            $this->fs->atomicWrite($dest, $contents);
            return true;
        } catch (InvalidArgumentException) {
            return false;
        }
    }

    private function assertValidId(string $id): void
    {
        if (!preg_match('/^[0-9]{8}-[0-9]{6}-[a-f0-9]{6}-[a-z0-9-]+$/', $id)) {
            throw new InvalidArgumentException('Invalid backup identifier.');
        }
    }

    private function prune(): void
    {
        $list = $this->list();
        if (count($list) <= $this->maxBackups) {
            return;
        }
        foreach (array_slice($list, $this->maxBackups) as $old) {
            $this->delete($old['id']);
        }
    }

    private function extractLabel(string $id): string
    {
        $parts = explode('-', $id, 4);
        return isset($parts[3]) ? str_replace('-', ' ', $parts[3]) : $id;
    }

    private function extractTime(string $id, int $mtime): string
    {
        if (preg_match('/^(\d{4})(\d{2})(\d{2})-(\d{2})(\d{2})(\d{2})-/', $id, $m)) {
            return "{$m[1]}-{$m[2]}-{$m[3]} {$m[4]}:{$m[5]}:{$m[6]} UTC";
        }
        return $mtime > 0 ? gmdate('Y-m-d H:i:s', $mtime) . ' UTC' : $id;
    }

    private function dirSize(string $dir): int
    {
        $sum = 0;
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, RecursiveDirectoryIterator::SKIP_DOTS));
        foreach ($it as $f) {
            if ($f->isFile()) {
                $sum += (int) $f->getSize();
            }
        }
        return $sum;
    }

    private function dirCount(string $dir): int
    {
        $n = 0;
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, RecursiveDirectoryIterator::SKIP_DOTS));
        foreach ($it as $f) {
            if ($f->isFile()) {
                $n++;
            }
        }
        return $n;
    }

    private function removeDir(string $dir): void
    {
        $it = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($dir, RecursiveDirectoryIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($it as $item) {
            if ($item->isDir()) {
                @rmdir($item->getPathname());
            } else {
                @unlink($item->getPathname());
            }
        }
        @rmdir($dir);
    }
}
