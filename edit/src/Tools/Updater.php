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
    private const DEFAULT_REPO = 'ehewlett3/WYSiteIWYG';
    // 2.x is on `main`. (1.x installs ask `main` too; their updater refuses 2.x manifests, and this one
    // refuses 1.x releases through its major-version guard.)
    private const DEFAULT_BRANCH = 'main';
    /** Rollback-archive entry listing files the update created, so rollback can delete them. */
    private const ADDED_MANIFEST = '.wysite-added.json';

    private readonly string $backupsDir;
    /**
     * @var array<string, mixed> storage/config.php (shipped defaults, replaced by every update) overlaid
     *      with storage/config.local.php (the owner's overrides, never shipped): update_repository, update_branch
     */
    private readonly array $config;

    public function __construct(
        private readonly Filesystem $fs,
        private readonly SitePath $paths,
        private readonly HttpClient $http,
        string $storageDir,
    ) {
        // Read here rather than injected: keeps the service wiring in App unchanged.
        $config = [];
        foreach (['config.php', 'config.local.php'] as $name) {
            $cfgPath = rtrim($storageDir, '/') . '/' . $name;
            $cfg = is_file($cfgPath) ? require $cfgPath : [];
            $config = array_merge($config, is_array($cfg) ? $cfg : []);
        }
        $this->config = $config;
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
        return ['version' => '2.0.0', 'build' => 'dev', 'date' => '', 'is_git' => $this->isGitCheckout()];
    }

    public function isGitCheckout(): bool
    {
        return is_dir($this->paths->rootPath() . '/.git');
    }

    public function hasRollback(): bool
    {
        return $this->rollbackArchives() !== [];
    }

    /** @return array{repository: string, branch: string} environment wins over config.php, then defaults */
    public function source(): array
    {
        $repo = (string) (getenv('WYSITE_UPDATE_REPOSITORY') ?: ($this->config['update_repository'] ?? self::DEFAULT_REPO));
        $branch = (string) (getenv('WYSITE_UPDATE_BRANCH') ?: ($this->config['update_branch'] ?? self::DEFAULT_BRANCH));
        // These go straight into a URL path, so keep them to plain GitHub name characters.
        if (!preg_match('#^[A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+$#', $repo) || !preg_match('#^[A-Za-z0-9_./-]+$#', $branch) || str_contains($branch, '..')) {
            throw new RuntimeException('Invalid update repository or branch configuration.');
        }
        return ['repository' => $repo, 'branch' => $branch];
    }

    private static function major(string $version): int
    {
        return (int) $version;
    }

    /** Refuse a release from another major line: a 1.x zip over 2.x would destroy the site. */
    public function assertCompatibleVersion(string $releaseVersion): void
    {
        $installed = (string) ($this->installedInfo()['version'] ?? '2.0.0');
        if (!preg_match('/^\d+\./', $releaseVersion) || self::major($releaseVersion) !== self::major($installed)) {
            throw new RuntimeException(
                'Refusing to install release ' . ($releaseVersion === '' ? '(unknown version)' : $releaseVersion)
                . ' over installed ' . $installed . ': its major version differs, and installing it would break this site.'
            );
        }
    }

    /** @return array<string, mixed> */
    public function checkLatest(): array
    {
        ['repository' => $repo, 'branch' => $branch] = $this->source();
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
        // A site may have been installed from a newer ZIP than the configured channel.
        if (($installed['build'] ?? '') !== $latest['build'] && !empty($installed['date'])
            && strtotime((string) ($latest['date'] ?? '')) < strtotime((string) $installed['date'])) {
            throw new RuntimeException('The update channel is older than this installation. Keeping the installed build.');
        }
        $latest['update_available'] = ($installed['build'] ?? '') !== $latest['build'];
        $latest['compatible'] = preg_match('/^\d+\./', (string) ($latest['version'] ?? '')) === 1
            && self::major((string) $latest['version']) === self::major((string) ($installed['version'] ?? '2.0.0'));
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
        if ($this->isGitCheckout() && !defined('WYSITE_TEST_HARNESS')) {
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
        try {
            $this->assertReleaseZip($zip);
        } catch (RuntimeException $e) {
            $zip->close();
            throw $e;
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
        $added = [];

        try {
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $name = str_replace('\\', '/', (string) $zip->getNameIndex($i));
                if (!str_starts_with($name, 'edit/') || str_ends_with($name, '/') || str_contains($name, '..')) {
                    continue;
                }
                $rel = substr($name, 5);
                // NEVER touch owner storage runtime files or active templates!
                if (str_starts_with($rel, 'storage/') && !in_array($rel, ['storage/config.php', 'storage/.htaccess', 'storage/probe.json'], true)) {
                    continue;
                }
                if (str_starts_with($rel, 'templates/') && ($rel !== 'templates/.htaccess' || is_file($editRoot . '/' . $rel))) {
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
                } else {
                    $added[] = $rel;
                }
                $contents = $zip->getFromIndex($i);
                if (is_string($contents)) {
                    $this->fs->atomicWrite($dest, $contents);
                    $replaced++;
                }
            }
        } finally {
            // Close the backup even if a write failed midway, so a half-applied update can still be rolled back.
            $backupZip->addFromString(self::ADDED_MANIFEST, json_encode($added, JSON_UNESCAPED_SLASHES) ?: '[]');
            $backupZip->close();
            @chmod($backupPath, 0600);
            $zip->close();
        }

        // Keep only the last 3 rollback zips
        foreach (array_slice($this->rollbackArchives(), 3) as $old) {
            @unlink($old);
        }

        return ['replaced' => $replaced, 'backup_id' => $backupId];
    }

    /** @return list<string> rollback archives, newest first */
    private function rollbackArchives(): array
    {
        $zips = glob($this->backupsDir . '/*.zip') ?: [];
        rsort($zips, SORT_STRING);
        return $zips;
    }

    private function assertReleaseZip(ZipArchive $zip): void
    {
        // Without the app entry point this is not a WYSite 2.x release (the 1.x layout has none).
        if ($zip->locateName('edit/src/App.php') === false) {
            throw new RuntimeException('This archive is not a WYSite 2.x release (edit/src/App.php is missing); nothing was changed.');
        }
        $manifest = json_decode((string) $zip->getFromName('edit/src/release.json'), true);
        $this->assertCompatibleVersion(is_array($manifest) ? (string) ($manifest['version'] ?? '') : '');
        // Verify the entire inventory before writing anything, including for local CLI updates.
        $remaining = $manifest['files'] ?? null;
        if (!is_array($remaining) || !isset($remaining['edit/src/App.php'])) {
            throw new RuntimeException('Missing release checksums.');
        }
        $seen = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = (string) $zip->getNameIndex($i);
            if (!str_starts_with($name, 'edit/') || str_contains($name, '\\') || str_contains($name, '..')
                || str_contains($name, '//') || str_contains($name, '/./') || isset($seen[$name])) {
                throw new RuntimeException('Invalid or duplicate release entry.');
            }
            $seen[$name] = true;
            // Earlier 2.x builds included an explicit empty directory.
            if (in_array($name, ['edit/src/release.json', 'edit/LICENSE', 'edit/templates/'], true)) {
                continue;
            }
            $contents = $zip->getFromIndex($i);
            if (!is_string($contents) || ($remaining[$name] ?? null) !== hash('sha256', $contents)) {
                throw new RuntimeException('Release checksum mismatch for ' . $name . '.');
            }
            unset($remaining[$name]);
        }
        if ($remaining !== []) {
            throw new RuntimeException('Release is missing files listed in its manifest.');
        }
    }

    /** Roll back the newest archive; returns files restored plus files removed. */
    public function rollback(): int
    {
        $zips = $this->rollbackArchives();
        if ($zips === []) {
            throw new RuntimeException('No update rollback backups found.');
        }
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
                if ($rel === self::ADDED_MANIFEST) {
                    continue;
                }
                $raw = $zip->getFromIndex($i);
                if (is_string($raw)) {
                    $this->fs->atomicWrite($editRoot . '/' . $rel, $raw);
                    $restored++;
                }
            }
            $restored += $this->removeAddedFiles($zip, $editRoot);
        } finally {
            $zip->close();
        }
        // Consumed: the next rollback steps back to the update before this one.
        @unlink($latest);
        return $restored;
    }

    /** Delete files the rolled-back update created; returns how many were removed. */
    private function removeAddedFiles(ZipArchive $zip, string $editRoot): int
    {
        $list = json_decode((string) $zip->getFromName(self::ADDED_MANIFEST), true);
        $removed = 0;
        foreach (is_array($list) ? $list : [] as $rel) {
            if (!is_string($rel) || $rel === '' || str_contains($rel, '..') || str_starts_with($rel, '/')) {
                continue;
            }
            if (is_file($editRoot . '/' . $rel) && @unlink($editRoot . '/' . $rel)) {
                $removed++;
            }
        }
        return $removed;
    }
}
