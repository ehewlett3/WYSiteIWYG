<?php
declare(strict_types=1);

namespace WYSite\Tools;

use RuntimeException;
use WYSite\Import\HttpClient;
use WYSite\Storage\Filesystem;
use WYSite\Storage\SitePath;
use ZipArchive;

/**
 * Self-updater installing verified release ZIPs (dist/wysite.zip + dist/latest.json)
 * while preserving owner storage, templates, pages, assets, and custom themes/plugins,
 * with automatic 3-version rollback backups.
 */
final class Updater
{
    private const DEFAULT_REPO = 'ehewlett3/WYSite';
    private const DEFAULT_BRANCH = 'main';

    private readonly string $backupsDir;

    public function __construct(
        private readonly Filesystem $fs,
        private readonly SitePath $paths,
        private readonly HttpClient $http,
        string $storageDir,
    ) {
        $this->backupsDir = rtrim($storageDir, '/') . '/updates/backups';
    }

    /** @return array<string, mixed> */
    public function installedInfo(): array
    {
        $releaseFile = $this->paths->editPath() . '/src/release.json';
        if (is_file($releaseFile)) {
            $decoded = json_decode((string) @file_get_contents($releaseFile), true);
            if (is_array($decoded)) {
                return $decoded;
            }
        }
        return ['version' => '2.0.0', 'build' => 'dev', 'date' => '', 'is_git' => is_dir($this->paths->rootPath() . '/.git')];
    }

    /** @return array<string, mixed> */
    public function checkLatest(): array
    {
        $repo = getenv('WYSITE_UPDATE_REPOSITORY') ?: self::DEFAULT_REPO;
        $branch = getenv('WYSITE_UPDATE_BRANCH') ?: self::DEFAULT_BRANCH;
        $url = 'https://raw.githubusercontent.com/' . $repo . '/' . $branch . '/dist/latest.json';
        $res = $this->http->request($url, ['timeout' => 10, 'max_bytes' => 262144]);
        if (!$res['ok']) {
            throw new RuntimeException('Unable to check updates (' . $res['error'] . ').');
        }
        $latest = json_decode($res['body'], true);
        if (!is_array($latest) || empty($latest['build']) || empty($latest['sha256'])) {
            throw new RuntimeException('Invalid release manifest from update server.');
        }
        $installed = $this->installedInfo();
        $latest['update_available'] = ($installed['build'] ?? '') !== $latest['build'];
        $latest['zip_url'] = 'https://raw.githubusercontent.com/' . $repo . '/' . $branch . '/dist/wysite.zip';
        return $latest;
    }

    /**
     * Apply an update from a verified local or downloaded release ZIP.
     *
     * @return array{replaced: int, backup_id: string}
     */
    public function applyZip(string $zipPath, ?string $expectedSha256 = null): array
    {
        if (is_dir($this->paths->rootPath() . '/.git') && !defined('WYSITE_TEST_HARNESS')) {
            throw new RuntimeException('Refusing to overwrite a Git checkout. Use git pull instead.');
        }
        if (!class_exists(ZipArchive::class)) {
            throw new RuntimeException('PHP ext-zip is required to apply updates.');
        }
        if (!is_file($zipPath)) {
            throw new RuntimeException('Update archive not found.');
        }
        if ($expectedSha256 !== null && $expectedSha256 !== '') {
            $actual = hash_file('sha256', $zipPath);
            if (!is_string($actual) || !hash_equals(strtolower($expectedSha256), strtolower($actual))) {
                throw new RuntimeException('Update archive SHA-256 checksum mismatch.');
            }
        }

        $zip = new ZipArchive();
        if ($zip->open($zipPath) !== true) {
            throw new RuntimeException('Unable to open update ZIP.');
        }

        $backupId = gmdate('Ymd-His') . '-' . bin2hex(random_bytes(3));
        $this->fs->ensureDirectory($this->backupsDir, true);
        $backupZip = new ZipArchive();
        $backupPath = $this->backupsDir . '/' . $backupId . '.zip';
        if ($backupZip->open($backupPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            $zip->close();
            throw new RuntimeException('Unable to create rollback backup.');
        }

        $editRoot = $this->paths->editPath();
        $replaced = 0;

        try {
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $name = str_replace('\\', '/', (string) $zip->getNameIndex($i));
                if (!str_starts_with($name, 'edit/') || str_ends_with($name, '/') || str_contains($name, '..')) {
                    continue;
                }
                $rel = substr($name, 5);
                // NEVER touch owner storage runtime files or active templates!
                if (str_starts_with($rel, 'storage/') && $rel !== 'storage/config.php' && $rel !== 'storage/.htaccess') {
                    continue;
                }
                if (str_starts_with($rel, 'templates/')) {
                    continue;
                }
                $dest = $editRoot . '/' . $rel;
                if (is_file($dest)) {
                    // addFromString, not addFile: addFile reads lazily at close(), after the overwrite
                    // below, which made every rollback archive contain the NEW files.
                    $previous = @file_get_contents($dest);
                    if (is_string($previous)) {
                        $backupZip->addFromString($rel, $previous);
                    }
                }
                $contents = $zip->getFromIndex($i);
                if (is_string($contents)) {
                    $this->fs->atomicWrite($dest, $contents);
                    $replaced++;
                }
            }
            $backupZip->close();
            @chmod($backupPath, 0600);
        } finally {
            $zip->close();
        }

        // Keep only the last 3 rollback zips
        $zips = glob($this->backupsDir . '/*.zip') ?: [];
        rsort($zips, SORT_STRING);
        foreach (array_slice($zips, 3) as $old) {
            @unlink($old);
        }

        return ['replaced' => $replaced, 'backup_id' => $backupId];
    }

    public function rollback(): int
    {
        $zips = glob($this->backupsDir . '/*.zip') ?: [];
        if ($zips === []) {
            throw new RuntimeException('No update rollback backups found.');
        }
        rsort($zips, SORT_STRING);
        $latest = $zips[0];
        $zip = new ZipArchive();
        if ($zip->open($latest) !== true) {
            throw new RuntimeException('Unable to open rollback archive.');
        }
        $restored = 0;
        $editRoot = $this->paths->editPath();
        try {
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $rel = str_replace('\\', '/', (string) $zip->getNameIndex($i));
                if ($rel === '' || str_ends_with($rel, '/') || str_contains($rel, '..')) {
                    continue;
                }
                $raw = $zip->getFromIndex($i);
                if (is_string($raw)) {
                    $this->fs->atomicWrite($editRoot . '/' . $rel, $raw);
                    $restored++;
                }
            }
        } finally {
            $zip->close();
        }
        return $restored;
    }
}
