<?php
declare(strict_types=1);

namespace WYSiteIWYG;

use RuntimeException;
use Throwable;
use WYSiteIWYG\Plugins\HttpClient;

/**
 * UPD-1: update the app in place from the release zip in the GitHub repository
 * (dist/wysiteiwyg.zip and dist/latest.json, built by tools/build-release.php).
 *
 * What an update changes:
 * - App code in edit/ (src, actions, views, assets, docs, the bundled plugins,
 *   the entry points and their .htaccess files) is replaced by the release
 *   copy. A file the new release no longer ships is deleted, but only while it
 *   is byte-identical to a version some release shipped.
 * - edit/themes/ and edit/storage/: a missing stock file is added, a stock file
 *   is replaced, and a file changed on this site is kept and reported.
 *   Accounts, settings, plugin data and backups are never in a release.
 * - edit/templates/ (the applied theme's layout) is never touched.
 * - The root .htaccess: the stock rules are refreshed while they are unchanged,
 *   and WYSite's managed blocks (redirects, unlisted pages) are kept. A changed
 *   or missing file is left alone (the file is optional).
 * - A bundled theme or plugin whose folder was deleted here is not put back,
 *   and a folder of your own that has a bundled package's name is left alone.
 *
 * Before anything changes, every file the update overwrites or deletes is saved
 * to a zip in edit/storage/updates/backups/; a failure part-way undoes the
 * update from it, and rollback() restores it later.
 *
 * "Stock" is decided by Git blob ids: release.json lists each shipped file's
 * blob id and every earlier blob id each path had in the repository history.
 */
final class Updater
{
    public const REPOSITORY = 'ehewlett3/WYSiteIWYG';
    public const BRANCH = 'main';
    public const ZIP_PATH = 'dist/wysiteiwyg.zip';
    public const MANIFEST_PATH = 'dist/latest.json';
    public const FORMAT = 1;

    private const MAX_ZIP_BYTES = 104_857_600;
    private const MAX_UNPACKED_BYTES = 262_144_000;
    private const MAX_ENTRIES = 20_000;
    private const KEEP_BACKUPS = 3;
    /** Written last, so a request that lands mid-update still finds a consistent older entry point. */
    private const ENTRY_POINTS = ['edit/public.php', 'edit/cli.php', 'edit/bootstrap.php', 'edit/index.php'];
    private const MANAGED_BLOCK = '/# BEGIN WYSiteIWYG ([A-Za-z0-9_-]+)\n.*?# END WYSiteIWYG \1(?:\n|$)/s';

    private string $rootPath;
    private string $editPath;
    private string $repository;
    private string $branch;
    private ?HttpClient $http;

    public function __construct(string $rootPath, string $editPath, ?HttpClient $http = null, ?string $repository = null, ?string $branch = null)
    {
        $this->rootPath = rtrim($rootPath, '/');
        $this->editPath = rtrim($editPath, '/');
        $this->http = $http;
        $repository ??= (string) getenv('WYSITE_UPDATE_REPOSITORY');
        $branch ??= (string) getenv('WYSITE_UPDATE_BRANCH');
        $this->repository = preg_match('#^[A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+$#', $repository) === 1 ? $repository : self::REPOSITORY;
        $this->branch = preg_match('#^[A-Za-z0-9._-]+(?:/[A-Za-z0-9._-]+)*$#', $branch) === 1 && !str_contains($branch, '..') ? $branch : self::BRANCH;
    }

    public static function forApp(array $app): self
    {
        return new self((string) $app['rootPath'], (string) $app['editPath']);
    }

    public function repository(): string
    {
        return $this->repository;
    }

    public function branch(): string
    {
        return $this->branch;
    }

    public function sourceUrl(): string
    {
        return 'https://github.com/' . $this->repository . '/tree/' . $this->branch;
    }

    /**
     * The installed release (edit/src/release.json), or null when edit/ was not
     * installed from a release zip (a Git checkout or a manual upload).
     *
     * @return array{build:string, date:string}|null
     */
    public function installed(): ?array
    {
        $release = $this->installedRelease();

        return $release === null ? null : ['build' => $release['build'], 'date' => $release['date']];
    }

    /**
     * Reasons this server can't update itself (empty when it can).
     *
     * @return string[]
     */
    public function blockers(): array
    {
        $problems = [];
        if (file_exists($this->rootPath . '/.git') || file_exists($this->editPath . '/.git')) {
            $problems[] = 'This site is a Git checkout. Update it with git pull instead: the updater would overwrite files Git tracks.';
        }
        if (!class_exists(\ZipArchive::class)) {
            $problems[] = 'The PHP zip extension is not installed.';
        }
        $unwritable = array_values(array_filter(
            [$this->editPath, $this->editPath . '/src', $this->editPath . '/actions', $this->editPath . '/views', $this->editPath . '/assets', $this->editPath . '/storage'],
            static fn(string $dir): bool => is_dir($dir) && !is_writable($dir)
        ));
        if ($unwritable !== []) {
            $problems[] = self::unwritableMessage(array_map(fn(string $dir): string => $this->relative($dir), $unwritable));
        }

        return $problems;
    }

    /**
     * Ask GitHub for the newest release.
     *
     * @return array{build:string, date:string, bytes:int, sha256:string, ref:string, installed:?array, update_available:bool}
     */
    public function check(): array
    {
        $ref = $this->resolveRef();
        $response = $this->http()->get($this->rawUrl($ref, self::MANIFEST_PATH), ['timeout' => 20, 'maxBytes' => 65_536]);
        if ($response['status'] === 404) {
            throw new RuntimeException('No release zip was found in ' . $this->repository . ' (' . $this->branch . ').');
        }
        if ($response['status'] !== 200) {
            throw new RuntimeException('GitHub answered HTTP ' . $response['status'] . ' for the release manifest. Try again in a few minutes.');
        }
        $manifest = json_decode($response['body'], true);
        if (!is_array($manifest)
            || ($manifest['app'] ?? '') !== 'WYSiteIWYG'
            || (int) ($manifest['format'] ?? 0) !== self::FORMAT
            || preg_match('/^[0-9a-f]{12}$/', (string) ($manifest['build'] ?? '')) !== 1
            || preg_match('/^[0-9a-f]{64}$/', (string) ($manifest['sha256'] ?? '')) !== 1
            || !is_int($manifest['bytes'] ?? null) || $manifest['bytes'] < 1 || $manifest['bytes'] > self::MAX_ZIP_BYTES) {
            throw new RuntimeException('The release manifest is not one this version understands. Update by hand (see README).');
        }
        $installed = $this->installed();

        return [
            'build' => (string) $manifest['build'],
            'date' => (string) ($manifest['date'] ?? ''),
            'bytes' => (int) $manifest['bytes'],
            'sha256' => (string) $manifest['sha256'],
            'ref' => $ref,
            'installed' => $installed,
            'update_available' => $installed === null || $installed['build'] !== $manifest['build'],
        ];
    }

    /**
     * Download the newest release (or use $zipFile, a release zip already on
     * disk) and install it.
     *
     * @return array<string, mixed> the report, also saved for lastReport()
     */
    public function apply(?string $zipFile = null): array
    {
        return $this->locked(function () use ($zipFile): array {
            $blockers = $this->blockers();
            if ($blockers !== []) {
                throw new RuntimeException(implode(' ', $blockers));
            }
            if ($zipFile !== null) {
                return $this->install($zipFile, null);
            }

            $latest = $this->check();
            $download = $this->http()->get($this->rawUrl($latest['ref'], self::ZIP_PATH), ['timeout' => 60, 'maxBytes' => self::MAX_ZIP_BYTES]);
            if ($download['status'] !== 200) {
                throw new RuntimeException('GitHub answered HTTP ' . $download['status'] . ' for the release zip. Try again in a few minutes.');
            }
            if (strlen($download['body']) !== $latest['bytes'] || hash('sha256', $download['body']) !== $latest['sha256']) {
                throw new RuntimeException('The downloaded zip does not match its manifest (GitHub may still be publishing it). Try again in a few minutes.');
            }
            $tmp = $this->updatesDir() . '/download-' . bin2hex(random_bytes(6)) . '.zip';
            Filesystem::atomicWrite($tmp, $download['body'], 0600);
            unset($download);
            try {
                return $this->install($tmp, $latest['build']);
            } finally {
                @unlink($tmp);
            }
        });
    }

    /**
     * Undo an update from its backup (the newest one when $name is null).
     *
     * @return array{backup:string, restored:int, removed:int, build:string}
     */
    public function rollback(?string $name = null): array
    {
        return $this->locked(function () use ($name): array {
            $name ??= ($this->backups()[0]['name'] ?? throw new RuntimeException('There is no update backup to restore.'));

            return $this->restoreBackup($name);
        });
    }

    /** @return list<array{name:string, time:int, from:string, to:string, files:int, bytes:int}> newest first */
    public function backups(): array
    {
        $list = [];
        foreach (glob($this->updatesDir(false) . '/backups/*.zip') ?: [] as $file) {
            $name = basename($file);
            if (preg_match('/^(\d{8}-\d{6})-\d{6}-([0-9a-f]{12}|unknown)-to-([0-9a-f]{12})\.zip$/', $name, $m) !== 1) {
                continue;
            }
            $time = \DateTimeImmutable::createFromFormat('!Ymd-His', $m[1], new \DateTimeZone('UTC'));
            $count = 0;
            $zip = new \ZipArchive();
            if (class_exists(\ZipArchive::class) && $zip->open($file) === true) {
                $count = max(0, $zip->numFiles - 1);
                $zip->close();
            }
            $list[] = ['name' => $name, 'time' => $time !== false ? $time->getTimestamp() : (int) filemtime($file), 'from' => $m[2], 'to' => $m[3], 'files' => $count, 'bytes' => (int) filesize($file)];
        }
        usort($list, static fn(array $a, array $b): int => strcmp($b['name'], $a['name']));

        return $list;
    }

    /** @return array<string, mixed>|null the report of the last update or rollback */
    public function lastReport(): ?array
    {
        $report = json_decode((string) @file_get_contents($this->updatesDir(false) . '/last.json'), true);

        return is_array($report) ? $report : null;
    }

    /** One line for a flash message or the CLI. */
    public static function summary(array $report): string
    {
        if (($report['type'] ?? '') === 'rollback') {
            return sprintf('Rolled back to build %s: %d file(s) restored, %d removed.', $report['build'] ?: 'unknown', $report['restored'], $report['removed']);
        }
        $changed = count($report['written']) + count($report['deleted']);
        if ($changed === 0) {
            return 'WYSiteIWYG is already up to date (build ' . $report['to'] . '). Nothing changed.';
        }
        $line = sprintf('Updated WYSiteIWYG to build %s: %d file(s) replaced, %d added, %d removed.',
            $report['to'], count($report['written']) - count($report['added']), count($report['added']), count($report['deleted']));
        if ($report['kept'] !== []) {
            $line .= ' ' . count($report['kept']) . ' file(s) changed on this site were kept as they are.';
        }
        if ($report['replaced_changes'] !== []) {
            $line .= ' ' . count($report['replaced_changes']) . ' app file(s) changed on this site were replaced; the old copies are in backup ' . $report['backup'] . '.';
        }

        return $line;
    }

    // ---------------------------------------------------------------- install

    /** @return array<string, mixed> */
    private function install(string $zipFile, ?string $expectedBuild): array
    {
        if (!class_exists(\ZipArchive::class)) {
            throw new RuntimeException('The PHP zip extension is not installed.');
        }
        $zip = new \ZipArchive();
        if ($zip->open($zipFile) !== true) {
            throw new RuntimeException('That file is not a zip archive.');
        }
        try {
            [$release, $entries] = $this->readRelease($zip, $expectedBuild);
            $old = $this->installedRelease();
            $plan = $this->plan($zip, $release, $entries, $old);
            $this->assertWritable($plan['ops']);

            $report = [
                'type' => 'update',
                'time' => time(),
                'from' => (string) ($old['build'] ?? ''),
                'to' => $release['build'],
                'date' => $release['date'],
                'written' => [],
                'added' => [],
                'deleted' => [],
                'kept' => $plan['kept'],
                'replaced_changes' => $plan['replaced_changes'],
                'notes' => $plan['notes'],
                'unchanged' => $plan['unchanged'],
                'backup' => '',
            ];
            if ($plan['ops'] === []) {
                $this->saveReport($report);
                return $report;
            }

            $backup = $this->writeBackup($plan['ops'], (string) ($old['build'] ?? ''), $release['build']);
            $report['backup'] = $backup;
            try {
                foreach ($plan['ops'] as $op) {
                    if ($op['type'] === 'write') {
                        Filesystem::atomicWrite($op['target'], $op['contents'] ?? (string) $zip->getFromIndex($op['index']));
                        if ($op['path'] === 'edit/src/release.json') {
                            continue; // bookkeeping, not part of the report
                        }
                        $report['written'][] = $op['path'];
                        if (!$op['exists']) {
                            $report['added'][] = $op['path'];
                        }
                    } else {
                        self::removeFile($op['target']);
                        $report['deleted'][] = $op['path'];
                    }
                }
                $this->removeEmptyDirectories($report['deleted']);
            } catch (Throwable $error) {
                try {
                    $this->restoreBackup($backup);
                    $undo = ' The files it had changed were put back.';
                } catch (Throwable $restoreError) {
                    $undo = ' Restoring the earlier files also failed (' . $restoreError->getMessage() . '): roll back from backup ' . $backup . '.';
                }
                throw new RuntimeException('The update stopped part-way: ' . $error->getMessage() . '.' . $undo, 0, $error);
            }
        } finally {
            $zip->close();
        }

        $this->pruneBackups();
        $this->saveReport($report);

        return $report;
    }

    /**
     * Validate the zip and read its edit/src/release.json.
     *
     * @return array{0: array{build:string, date:string, files:array<string,string>, known:array<string,string[]>}, 1: array<string,int>}
     */
    private function readRelease(\ZipArchive $zip, ?string $expectedBuild): array
    {
        if ($zip->numFiles > self::MAX_ENTRIES) {
            throw new RuntimeException('The release zip has too many files.');
        }
        $entries = [];
        $total = 0;
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $stat = $zip->statIndex($i);
            $name = (string) ($stat['name'] ?? '');
            if (str_ends_with($name, '/')) {
                self::safePath(rtrim($name, '/') . '/x');
                continue;
            }
            $path = self::safePath($name);
            if ($zip->getExternalAttributesIndex($i, $opsys, $attributes) && $opsys === \ZipArchive::OPSYS_UNIX && (($attributes >> 16) & 0xF000) === 0xA000) {
                throw new RuntimeException('The release zip contains a symbolic link: ' . $path);
            }
            $total += (int) ($stat['size'] ?? 0);
            if ($total > self::MAX_UNPACKED_BYTES || isset($entries[$path])) {
                throw new RuntimeException('The release zip is too large or lists a file twice.');
            }
            $entries[$path] = $i;
        }

        $release = json_decode((string) $zip->getFromName('edit/src/release.json'), true);
        if (!is_array($release)
            || ($release['app'] ?? '') !== 'WYSiteIWYG'
            || (int) ($release['format'] ?? 0) !== self::FORMAT
            || preg_match('/^[0-9a-f]{12}$/', (string) ($release['build'] ?? '')) !== 1
            || !is_array($release['files'] ?? null)) {
            throw new RuntimeException('This is not a WYSiteIWYG release zip (edit/src/release.json is missing or from an unknown format).');
        }
        if ($expectedBuild !== null && $release['build'] !== $expectedBuild) {
            throw new RuntimeException('The zip holds build ' . $release['build'] . ', not ' . $expectedBuild . '.');
        }
        $files = [];
        foreach ($release['files'] as $path => $blob) {
            if (!is_string($blob) || preg_match('/^[0-9a-f]{40}$/', $blob) !== 1) {
                throw new RuntimeException('edit/src/release.json is malformed.');
            }
            $files[self::safePath((string) $path)] = $blob;
        }
        foreach (['edit/index.php', 'edit/bootstrap.php'] as $required) {
            if (!isset($files[$required])) {
                throw new RuntimeException('The release zip has no ' . $required . '.');
            }
        }
        foreach ($entries as $path => $index) {
            if ($path === 'edit/src/release.json') {
                continue;
            }
            if (!isset($files[$path])) {
                throw new RuntimeException('The release zip holds a file its release.json does not list: ' . $path);
            }
            if (self::blobId((string) $zip->getFromIndex($index)) !== $files[$path]) {
                throw new RuntimeException('The release zip is damaged: ' . $path . ' does not match its checksum.');
            }
        }
        foreach (array_keys($files) as $path) {
            if (!isset($entries[$path])) {
                throw new RuntimeException('The release zip is missing ' . $path . '.');
            }
        }
        $known = [];
        foreach ((array) ($release['known'] ?? []) as $path => $blobs) {
            $known[(string) $path] = array_values(array_filter((array) $blobs, static fn($b): bool => is_string($b) && preg_match('/^[0-9a-f]{40}$/', $b) === 1));
        }

        return [['build' => $release['build'], 'date' => (string) ($release['date'] ?? ''), 'files' => $files, 'known' => $known], $entries];
    }

    /**
     * Work out every write and delete without touching the disk.
     *
     * @return array{ops: list<array<string,mixed>>, kept: string[], replaced_changes: string[], notes: string[], unchanged: int}
     */
    private function plan(\ZipArchive $zip, array $release, array $entries, ?array $old): array
    {
        $isStock = static function (string $path, string $blob) use ($release, $old): bool {
            return $blob === ($release['files'][$path] ?? '')
                || in_array($blob, $release['known'][$path] ?? [], true)
                || $blob === ($old['files'][$path] ?? '')
                || in_array($blob, $old['known'][$path] ?? [], true);
        };
        $ops = [];
        $kept = [];
        $replacedChanges = [];
        $notes = [];
        $unchanged = 0;
        $skippedPackages = $this->skippedPackages($release, $old, $isStock, $notes);

        foreach ($release['files'] as $path => $blob) {
            $area = self::area($path);
            $package = self::package($path);
            if ($area === 'templates' || ($package !== null && isset($skippedPackages[$package]))) {
                continue;
            }
            $target = $this->target($path);
            if (is_link($target)) {
                $kept[] = $path; // a symlink is the site's own arrangement
                continue;
            }
            if (is_dir($target)) {
                throw new RuntimeException($path . ' is a folder on this site; move it away and run the update again. Nothing was changed.');
            }
            $exists = is_file($target);

            if ($area === 'root-htaccess') {
                $op = $this->planRootHtaccess($target, (string) $zip->getFromIndex($entries[$path]), $isStock, $kept, $notes);
                if ($op === null) {
                    $unchanged++;
                } else {
                    $ops[] = $op;
                }
                continue;
            }

            $local = $exists ? self::blobId((string) file_get_contents($target)) : '';
            if ($local === $blob) {
                $unchanged++;
                continue;
            }
            if ($exists && in_array($area, ['merge', 'storage'], true) && !$isStock($path, $local)) {
                $kept[] = $path;
                continue;
            }
            if ($exists && !$isStock($path, $local)) {
                $replacedChanges[] = $path; // app code changed here: replaced, but saved in the backup
            }
            $ops[] = ['type' => 'write', 'path' => $path, 'target' => $target, 'index' => $entries[$path], 'exists' => $exists];
        }

        // Files an earlier version shipped that this one doesn't: delete stock copies only.
        $shippedBefore = array_keys(($release['known'] ?? []) + ($old['files'] ?? []) + ($old['known'] ?? []));
        foreach ($shippedBefore as $path) {
            if (isset($release['files'][$path]) || !str_starts_with($path, 'edit/') || in_array(self::area($path), ['templates', 'storage', 'tests'], true) || $path === 'edit/src/release.json') {
                continue;
            }
            $target = $this->target($path);
            if (is_file($target) && !is_link($target) && $isStock($path, self::blobId((string) file_get_contents($target)))) {
                $ops[] = ['type' => 'delete', 'path' => $path, 'target' => $target, 'exists' => true];
            }
        }

        if ($ops !== [] || $old === null || $old['build'] !== $release['build']) {
            $releaseTarget = $this->target('edit/src/release.json');
            $ops[] = ['type' => 'write', 'path' => 'edit/src/release.json', 'target' => $releaseTarget, 'index' => $entries['edit/src/release.json'], 'exists' => is_file($releaseTarget)];
        }

        // Entry points and release.json last; deletions after every write.
        $rank = static function (array $op): int {
            if ($op['type'] === 'delete') {
                return 3;
            }
            if ($op['path'] === 'edit/src/release.json') {
                return 2;
            }

            return in_array($op['path'], self::ENTRY_POINTS, true) ? 1 : 0;
        };
        usort($ops, static fn(array $a, array $b): int => [$rank($a), array_search($a['path'], self::ENTRY_POINTS, true), $a['path']] <=> [$rank($b), array_search($b['path'], self::ENTRY_POINTS, true), $b['path']]);

        return ['ops' => $ops, 'kept' => $kept, 'replaced_changes' => $replacedChanges, 'notes' => $notes, 'unchanged' => $unchanged];
    }

    /**
     * Bundled themes and plugins to leave out: ones deleted on this site, and
     * folders of the site's own that happen to share a bundled package's name.
     *
     * @return array<string, true>
     */
    private function skippedPackages(array $release, ?array $old, callable $isStock, array &$notes): array
    {
        $packages = [];
        foreach (array_keys($release['files']) as $path) {
            $package = self::package($path);
            if ($package !== null) {
                $packages[$package][] = $path;
            }
        }
        $oldPackages = [];
        foreach (array_keys($old['files'] ?? []) as $path) {
            $package = self::package($path);
            if ($package !== null) {
                $oldPackages[$package] = true;
            }
        }

        $skipped = [];
        foreach ($packages as $package => $paths) {
            [, $kind, $id] = explode('/', $package);
            $label = ($kind === 'themes' ? 'theme' : 'plugin') . ' "' . $id . '"';
            $dir = $this->target($package);
            if (!is_dir($dir)) {
                if (isset($oldPackages[$package])) {
                    $skipped[$package] = true;
                    $notes[] = 'The bundled ' . $label . ' was deleted on this site, so it was not put back.';
                }
                continue;
            }
            if (isset($oldPackages[$package])) {
                continue;
            }
            $ours = false;
            foreach ($paths as $path) {
                $target = $this->target($path);
                if (is_file($target) && $isStock($path, self::blobId((string) file_get_contents($target)))) {
                    $ours = true;
                    break;
                }
            }
            if (!$ours) {
                $skipped[$package] = true;
                $notes[] = 'edit/' . $kind . '/' . $id . '/ is not the bundled ' . $label . ' (none of its files match), so it was left alone.';
            }
        }

        return $skipped;
    }

    /** @return array<string, mixed>|null the write for the root .htaccess, or null to leave it */
    private function planRootHtaccess(string $target, string $stock, callable $isStock, array &$kept, array &$notes): ?array
    {
        if (!is_file($target)) {
            $notes[] = 'The optional root .htaccess (clean URLs, hidden private paths) is not installed. Copy it from the release zip if your server is Apache.';
            return null;
        }
        $current = (string) file_get_contents($target);
        $blocks = [];
        $base = (string) preg_replace_callback(self::MANAGED_BLOCK, static function (array $m) use (&$blocks): string {
            $blocks[] = rtrim($m[0], "\n") . "\n";
            return '';
        }, $current);
        if (trim($base) === '') {
            return null; // only WYSite's managed blocks: the stock rules were never installed here
        }
        if (!$isStock('.htaccess', self::blobId(rtrim($base) . "\n")) && !$isStock('.htaccess', self::blobId($base))) {
            $kept[] = '.htaccess';
            return null;
        }
        $next = $stock;
        foreach ($blocks as $block) {
            $next = rtrim($next) . "\n\n" . $block;
        }

        return $next === $current ? null : ['type' => 'write', 'path' => '.htaccess', 'target' => $target, 'contents' => $next, 'exists' => true];
    }

    /** @param list<array<string,mixed>> $ops */
    private function assertWritable(array $ops): void
    {
        $dirs = [$this->updatesDir(false)];
        foreach ($ops as $op) {
            $dirs[] = dirname($op['target']);
        }
        $bad = [];
        foreach (array_unique($dirs) as $dir) {
            $probe = $dir;
            while (!is_dir($probe) && $probe !== dirname($probe)) {
                $probe = dirname($probe); // a new folder is created inside its nearest existing parent
            }
            if (!is_writable($probe)) {
                $bad[$probe] = $this->relative($probe);
            }
        }
        if ($bad !== []) {
            throw new RuntimeException(self::unwritableMessage(array_values($bad)));
        }
    }

    /** @param string[] $paths */
    private static function unwritableMessage(array $paths): string
    {
        return 'PHP cannot write to ' . implode(', ', array_slice($paths, 0, 8)) . (count($paths) > 8 ? ' and ' . (count($paths) - 8) . ' more' : '')
            . '. Nothing was changed. Give the web server\'s PHP user write access to edit/ (see DEPLOYMENT.md), or run "php edit/cli.php update apply" on the server as a user who can write there (often the web server\'s user: sudo -u www-data php edit/cli.php update apply).';
    }

    // ---------------------------------------------------------------- backups

    /** @param list<array<string,mixed>> $ops */
    private function writeBackup(array $ops, string $from, string $to): string
    {
        $dir = $this->updatesDir() . '/backups';
        Filesystem::ensureDirectory($dir);
        // Microseconds keep names unique and in order when two updates run in one second.
        $name = (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format('Ymd-His-u') . '-' . ($from !== '' ? $from : 'unknown') . '-to-' . $to . '.zip';
        $file = $dir . '/' . $name;
        $zip = new \ZipArchive();
        if ($zip->open($file, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('Unable to create the update backup. Nothing was changed.');
        }
        $created = [];
        foreach ($ops as $op) {
            if ($op['exists']) {
                $zip->addFile($op['target'], 'files/' . $op['path']);
            } else {
                $created[] = $op['path'];
            }
        }
        $zip->addFromString('rollback.json', (string) json_encode(['from' => $from, 'to' => $to, 'time' => time(), 'created' => $created], JSON_UNESCAPED_SLASHES));
        if (!$zip->close()) {
            @unlink($file);
            throw new RuntimeException('Unable to write the update backup. Nothing was changed.');
        }
        @chmod($file, 0600);

        return $name;
    }

    /** @return array{type:string, time:int, backup:string, restored:int, removed:int, build:string} */
    private function restoreBackup(string $name): array
    {
        if (preg_match('/^\d{8}-\d{6}-\d{6}-(?:[0-9a-f]{12}|unknown)-to-[0-9a-f]{12}\.zip$/', $name) !== 1 || !is_file($file = $this->updatesDir(false) . '/backups/' . $name)) {
            throw new RuntimeException('Unknown update backup.');
        }
        $zip = new \ZipArchive();
        if ($zip->open($file) !== true) {
            throw new RuntimeException('The update backup could not be opened.');
        }
        try {
            $meta = json_decode((string) $zip->getFromName('rollback.json'), true);
            if (!is_array($meta)) {
                throw new RuntimeException('The update backup has no rollback.json.');
            }
            $files = [];
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $entry = (string) $zip->getNameIndex($i);
                if (str_starts_with($entry, 'files/')) {
                    $files[self::safePath(substr($entry, 6))] = $i;
                }
            }
            $created = array_map(static fn($p): string => self::safePath((string) $p), (array) ($meta['created'] ?? []));
            $this->assertWritable(array_map(fn(string $p): array => ['target' => $this->target($p)], [...array_keys($files), ...$created]));

            foreach ($files as $path => $index) {
                Filesystem::atomicWrite($this->target($path), (string) $zip->getFromIndex($index));
            }
            $removed = [];
            foreach ($created as $path) {
                if (is_file($target = $this->target($path)) && !isset($files[$path])) {
                    self::removeFile($target);
                    $removed[] = $path;
                }
            }
            $this->removeEmptyDirectories($removed);
        } finally {
            $zip->close();
        }
        $report = ['type' => 'rollback', 'time' => time(), 'backup' => $name, 'restored' => count($files), 'removed' => count($removed), 'build' => (string) ($meta['from'] ?? '')];
        $this->saveReport($report);

        return $report;
    }

    private function pruneBackups(): void
    {
        foreach (array_slice($this->backups(), self::KEEP_BACKUPS) as $old) {
            @unlink($this->updatesDir(false) . '/backups/' . $old['name']);
        }
    }

    // ---------------------------------------------------------------- helpers

    /** @return array{build:string, date:string, files:array<string,string>, known:array<string,string[]>}|null */
    private function installedRelease(): ?array
    {
        $release = json_decode((string) @file_get_contents($this->editPath . '/src/release.json'), true);
        if (!is_array($release) || preg_match('/^[0-9a-f]{12}$/', (string) ($release['build'] ?? '')) !== 1) {
            return null;
        }

        return [
            'build' => (string) $release['build'],
            'date' => (string) ($release['date'] ?? ''),
            'files' => array_filter((array) ($release['files'] ?? []), 'is_string'),
            'known' => array_map(static fn($b): array => array_values(array_filter((array) $b, 'is_string')), (array) ($release['known'] ?? [])),
        ];
    }

    private function resolveRef(): string
    {
        // A commit id keeps the manifest and the zip from one push together
        // (branch URLs are cached for a few minutes). Fall back to the branch.
        try {
            $response = $this->http()->get('https://api.github.com/repos/' . $this->repository . '/commits/' . $this->branch, [
                'headers' => ['Accept' => 'application/vnd.github.sha'],
                'timeout' => 15,
                'maxBytes' => 4096,
            ]);
            $sha = trim($response['body']);
            if ($response['status'] === 200 && preg_match('/^[0-9a-f]{40}$/', $sha) === 1) {
                return $sha;
            }
        } catch (RuntimeException) {
        }

        return $this->branch;
    }

    private function rawUrl(string $ref, string $path): string
    {
        return 'https://raw.githubusercontent.com/' . $this->repository . '/' . $ref . '/' . $path;
    }

    private function http(): HttpClient
    {
        return $this->http ??= new HttpClient(null, 'WYSiteIWYG Updater');
    }

    /** @template T @param callable(): T $fn @return T */
    private function locked(callable $fn): mixed
    {
        $handle = @fopen($this->updatesDir() . '/update.lock', 'c');
        if ($handle === false) {
            throw new RuntimeException(self::unwritableMessage(['edit/storage/updates']));
        }
        try {
            if (!flock($handle, LOCK_EX | LOCK_NB)) {
                throw new RuntimeException('An update is already running. Wait a minute and reload.');
            }
            @ignore_user_abort(true); // a closed browser tab must not stop an update half-way
            @set_time_limit(300);
            return $fn();
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }

    private function updatesDir(bool $create = true): string
    {
        $dir = $this->editPath . '/storage/updates';
        if ($create) {
            Filesystem::ensureDirectory($dir);
        }

        return $dir;
    }

    private function saveReport(array $report): void
    {
        Filesystem::atomicWrite($this->updatesDir() . '/last.json', (string) json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), 0600);
    }

    /** Remove folders an update or rollback left empty (never edit/ or its top-level data folders). @param string[] $deleted */
    private function removeEmptyDirectories(array $deleted): void
    {
        foreach ($deleted as $path) {
            $dir = dirname($path);
            while (substr_count($dir, '/') >= 2 && !in_array(self::area($dir . '/'), ['storage', 'templates'], true)) {
                $entries = @scandir($this->target($dir));
                if ($entries === false || count($entries) > 2 || !@rmdir($this->target($dir))) {
                    break;
                }
                $dir = dirname($dir);
            }
        }
    }

    private static function removeFile(string $target): void
    {
        if (str_ends_with($target, '.php') && function_exists('opcache_invalidate')) {
            @opcache_invalidate($target, true);
        }
        if (!@unlink($target) && is_file($target)) {
            throw new RuntimeException('Unable to delete ' . Filesystem::displayPath($target));
        }
    }

    private function target(string $path): string
    {
        return $this->rootPath . '/' . $path;
    }

    private function relative(string $path): string
    {
        $path = rtrim($path, '/');
        if ($path === $this->rootPath) {
            return 'the site folder';
        }

        return str_starts_with($path, $this->rootPath . '/') ? substr($path, strlen($this->rootPath) + 1) : $path;
    }

    /** 'root-htaccess' | 'templates' | 'storage' | 'merge' (themes) | 'tests' | 'code' */
    private static function area(string $path): string
    {
        return match (true) {
            $path === '.htaccess' => 'root-htaccess',
            str_starts_with($path, 'edit/templates/') => 'templates',
            str_starts_with($path, 'edit/storage/') => 'storage',
            str_starts_with($path, 'edit/themes/') => 'merge',
            str_starts_with($path, 'edit/tests/') => 'tests',
            default => 'code',
        };
    }

    /** "edit/themes/<id>" or "edit/plugins/<id>" for a file inside a bundled package, else null. */
    private static function package(string $path): ?string
    {
        return preg_match('#^(edit/(?:themes|plugins)/[^/]+)/.+#', $path, $m) === 1 ? $m[1] : null;
    }

    /** A release path: "edit/…" or ".htaccess", no traversal, no odd characters. */
    private static function safePath(string $path): string
    {
        if ($path === '' || strlen($path) > 400 || preg_match('/[\x00-\x1f\x7f\\\\]/', $path) === 1
            || str_starts_with($path, '/') || str_contains($path, '//') || preg_match('#(^|/)\.{1,2}(/|$)#', $path) === 1
            || ($path !== '.htaccess' && !str_starts_with($path, 'edit/'))) {
            throw new RuntimeException('The release zip contains an unsafe path: ' . substr($path, 0, 120));
        }

        return $path;
    }

    public static function blobId(string $contents): string
    {
        return sha1('blob ' . strlen($contents) . "\0" . $contents);
    }
}
