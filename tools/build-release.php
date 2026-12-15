#!/usr/bin/env php
<?php
declare(strict_types=1);

/**
 * Builds the drop-in installer archive `dist/wysite.zip` and its manifest `dist/latest.json` from Git.
 *
 * The zip holds ONLY edit/ (without tests, runtime *.local.* files, active templates, node_modules and storage
 * other than config.php, probe.json and .htaccess), plus edit/LICENSE and edit/src/release.json (SHA-256 of every shipped file).
 * It is built from a Git tree, never from the working directory, so stray or untracked files cannot leak into it
 * and every machine builds the same archive.
 *
 * Usage (from anywhere inside the repository):
 *
 *   php tools/build-release.php           rebuild from the staged tree (the index) if the shipped files changed
 *   php tools/build-release.php --add     the same, then stage dist/ (the pre-commit hook runs this)
 *   php tools/build-release.php --head    build from HEAD instead of the index
 *   php tools/build-release.php --force   rebuild even when dist/ already matches
 *   php tools/build-release.php --check   verify dist/ matches the tree; exit 1 if it is stale (CI runs --check --head)
 *
 * The build id is a hash of every shipped path and its SHA-256, so commits that touch no shipped file (docs, tests,
 * tools) leave the zip alone. A zip embeds timestamps, so --check compares the checksum of every file inside the zip
 * with the tree, not the zip's bytes. The build itself is deterministic: entries are sorted, carry a fixed
 * timestamp and mode, and the same tree and date give byte-identical output.
 */
if (PHP_SAPI !== 'cli') {
    exit(1);
}

const ZIP_PATH = 'dist/wysite.zip';
const MANIFEST_PATH = 'dist/latest.json';

/** Run a command (no shell) and return its stdout; throws on a non-zero exit. */
function run(array $command, ?string $stdin = null): string
{
    // Batch input can exceed the pipe buffer while git is already waiting for us to read stdout.
    $input = tmpfile();
    if ($input === false || ($stdin !== null && fwrite($input, $stdin) !== strlen($stdin))) {
        throw new RuntimeException('Cannot prepare git input.');
    }
    rewind($input);
    $process = proc_open($command, [0 => $input, 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (!is_resource($process)) {
        throw new RuntimeException('Could not run ' . $command[0] . '.');
    }
    fclose($input);
    $out = (string) stream_get_contents($pipes[1]);
    $err = (string) stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $status = proc_close($process);
    if ($status !== 0) {
        throw new RuntimeException(implode(' ', $command) . ' failed: ' . trim($err !== '' ? $err : $out));
    }

    return $out;
}

/** Repository path to path inside the zip, or null when the file is not shipped. */
function shipped_path(string $path): ?string
{
    if ($path === 'LICENSE') {
        return 'edit/LICENSE';
    }
    if (!str_starts_with($path, 'edit/')) {
        return null;
    }
    $rel = substr($path, 5);
    if (str_starts_with($rel, 'tests/') || (str_starts_with($rel, 'templates/') && $rel !== 'templates/.htaccess') || str_contains($rel, 'node_modules/')) {
        return null;
    }
    if (str_starts_with($rel, 'storage/') && !in_array($rel, ['storage/config.php', 'storage/.htaccess', 'storage/probe.json'], true)) {
        return null;
    }
    if ($rel === 'src/release.json' || str_contains($rel, '.local.') || str_ends_with($rel, '.lock')) {
        return null;
    }

    return $path;
}

/**
 * The shipped files of a tree: zip path => [contents, executable?], sorted by path. Includes edit/LICENSE.
 *
 * @return array<string, array{0: string, 1: bool}>
 */
function shipped_files(string $tree): array
{
    $entries = [];
    foreach (explode("\0", run(['git', 'ls-tree', '-r', '-z', '--full-tree', $tree])) as $line) {
        if ($line === '' || preg_match('/^(\d{6}) (\w+) ([0-9a-f]{40,64})\t(.+)$/s', $line, $m) !== 1) {
            continue;
        }
        $target = shipped_path($m[4]);
        if ($target === null) {
            continue;
        }
        if ($m[2] !== 'blob' || $m[1] === '120000') {
            throw new RuntimeException($m[4] . ' is a ' . ($m[1] === '120000' ? 'symlink' : $m[2]) . '; the release zip only holds regular files.');
        }
        if ($target === 'edit/LICENSE' && $m[4] !== 'LICENSE') {
            throw new RuntimeException($m[4] . ' would clash with the LICENSE the build adds.');
        }
        $entries[$target] = [$m[3], $m[1] === '100755'];
    }
    foreach ([
        'edit/index.php', 'edit/bootstrap.php', 'edit/LICENSE', 'edit/src/App.php',
        'edit/.htaccess', 'edit/storage/.htaccess', 'edit/storage/config.php', 'edit/storage/probe.json',
        'edit/templates/.htaccess', 'edit/plugins/.htaccess', 'edit/src/.htaccess', 'edit/views/.htaccess',
        'edit/themes/editorial/page.html', 'edit/themes/editorial/site.css', 'edit/themes/editorial/theme.json',
    ] as $required) {
        if (!isset($entries[$required])) {
            throw new RuntimeException('The tree has no ' . ($required === 'edit/LICENSE' ? 'LICENSE' : $required) . '.');
        }
    }
    ksort($entries, SORT_STRING);

    // One `git cat-file --batch` for all blobs: ids in, "<id> blob <size>\n<contents>\n" out.
    $blobs = run(['git', 'cat-file', '--batch'], implode("\n", array_column($entries, 0)) . "\n");
    $offset = 0;
    $files = [];
    foreach ($entries as $target => [$blob, $executable]) {
        $newline = strpos($blobs, "\n", $offset);
        $header = $newline === false ? [] : explode(' ', substr($blobs, $offset, $newline - $offset));
        if (count($header) !== 3 || $header[0] !== $blob || $header[1] !== 'blob') {
            throw new RuntimeException('Unexpected output from git cat-file for ' . $target . '.');
        }
        $files[$target] = [substr($blobs, $newline + 1, (int) $header[2]), $executable];
        $offset = $newline + 1 + (int) $header[2] + 1;
    }

    return $files;
}

/**
 * SHA-256 of every shipped file except edit/LICENSE (which the build adds on top), keyed by zip path.
 *
 * @param array<string, array{0: string, 1: bool}> $files
 * @return array<string, string>
 */
function checksums(array $files): array
{
    $sums = [];
    foreach ($files as $path => [$contents]) {
        if ($path !== 'edit/LICENSE') {
            $sums[$path] = hash('sha256', $contents);
        }
    }

    return $sums;
}

/** @param array<string, string> $checksums */
function build_id(array $checksums): string
{
    return substr(hash('sha256', json_encode($checksums) ?: ''), 0, 12);
}

/**
 * Problems found when comparing dist/ with the tree; empty when they match. Compares the checksum of every file
 * in the zip, never the zip's own bytes.
 *
 * @param array<string, array{0: string, 1: bool}> $files
 * @return list<string>
 */
function check_dist(string $repo, array $files, string $build): array
{
    $manifest = json_decode((string) @file_get_contents($repo . '/' . MANIFEST_PATH), true);
    if (!is_array($manifest)) {
        return [MANIFEST_PATH . ' is missing or not JSON.'];
    }
    $sums = checksums($files);
    $problems = [];
    if (($manifest['build'] ?? '') !== $build) {
        $problems[] = MANIFEST_PATH . ' is for build ' . ($manifest['build'] ?? '?') . ', the tree is build ' . $build . '.';
    }
    if (($manifest['file_count'] ?? -1) !== count($sums) + 2) {
        $problems[] = MANIFEST_PATH . ' lists ' . ($manifest['file_count'] ?? '?') . ' files, the tree ships ' . (count($sums) + 2) . '.';
    }
    $zipFile = $repo . '/' . ZIP_PATH;
    if (!is_file($zipFile)) {
        return [...$problems, ZIP_PATH . ' is missing.'];
    }
    if (hash_file('sha256', $zipFile) !== ($manifest['sha256'] ?? '') || filesize($zipFile) !== ($manifest['size'] ?? -1)) {
        $problems[] = ZIP_PATH . ' does not match the size and SHA-256 in ' . MANIFEST_PATH . '.';
    }
    $zip = new ZipArchive();
    if ($zip->open($zipFile) !== true) {
        return [...$problems, ZIP_PATH . ' is not a zip archive.'];
    }
    $release = json_decode((string) $zip->getFromName('edit/src/release.json'), true);
    if (!is_array($release) || ($release['build'] ?? '') !== $build || ($release['files'] ?? null) !== $sums) {
        $problems[] = 'edit/src/release.json in the zip does not describe build ' . $build . '.';
    }
    if ($zip->numFiles !== count($files) + 1 || ($release['version'] ?? null) !== ($manifest['version'] ?? null)
        || ($release['date'] ?? null) !== ($manifest['date'] ?? null)) {
        $problems[] = 'Archive entry count, version or date differs from the manifest.';
    }
    $seen = [];
    for ($i = 0; $i < $zip->numFiles; $i++) {
        $name = (string) $zip->getNameIndex($i);
        if ($name === 'edit/src/release.json') {
            continue;
        }
        $seen[$name] = true;
        if (!isset($files[$name])) {
            $problems[] = 'The zip holds ' . $name . ', which the tree does not ship.';
        } elseif (hash('sha256', (string) $zip->getFromIndex($i)) !== hash('sha256', $files[$name][0])) {
            $problems[] = $name . ' in the zip differs from the tree.';
        }
    }
    $zip->close();
    foreach (array_keys(array_diff_key($files, $seen)) as $missing) {
        $problems[] = 'The zip is missing ' . $missing . '.';
    }

    return array_slice($problems, 0, 20);
}

$options = array_fill_keys(array_filter(array_slice($argv, 1), static fn(string $a): bool => str_starts_with($a, '--')), true);
$unknown = array_diff(array_keys($options), ['--add', '--head', '--force', '--check']);
if ($unknown !== [] || count($argv) - 1 !== count($options)) {
    fwrite(STDERR, "Usage: php tools/build-release.php [--add] [--head] [--force] [--check]\n");
    exit(2);
}

try {
    if (!class_exists(ZipArchive::class)) {
        throw new RuntimeException('The PHP zip extension is needed.');
    }
    $repo = rtrim(run(['git', '-C', dirname(__DIR__), 'rev-parse', '--show-toplevel']), "\n");
    chdir($repo);
    $tree = isset($options['--head'])
        ? trim(run(['git', 'rev-parse', 'HEAD^{tree}']))
        : trim(run(['git', 'write-tree']));
    $files = shipped_files($tree);
    $sums = checksums($files);
    $build = build_id($sums);

    if (isset($options['--check'])) {
        $problems = check_dist($repo, $files, $build);
        if ($problems !== []) {
            fwrite(STDERR, "The release zip is out of date. Run php tools/build-release.php and commit dist/.\n  " . implode("\n  ", $problems) . "\n");
            exit(1);
        }
        fwrite(STDOUT, 'dist/ is current (build ' . $build . ', ' . count($sums) . " files).\n");
        exit(0);
    }

    if (!isset($options['--force']) && check_dist($repo, $files, $build) === []) {
        if (isset($options['--add'])) {
            run(['git', 'add', '--', ZIP_PATH, MANIFEST_PATH]); // a no-op unless dist/ was built but not staged
        }
        exit(0); // unchanged: nothing to rebuild
    }

    // A HEAD build is dated by its commit, so rebuilding the same commit gives the same bytes.
    $date = isset($options['--head'])
        ? (new DateTimeImmutable(trim(run(['git', 'log', '-1', '--format=%cI', 'HEAD']))))->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z')
        : gmdate('Y-m-d\TH:i:s\Z');
    $config = $files['edit/storage/config.php'][0] ?? '';
    $version = preg_match("/'version'\\s*=>\\s*'([^']+)'/", $config, $vm) === 1 ? $vm[1] : '2.0.0';

    // Every entry carries the release date: deterministic (a HEAD build uses its commit date), and unpacked files
    // get a real Last-Modified. A fixed old date (it was 1980) makes browsers treat unversioned assets as fresh
    // for years (heuristic freshness is 10% of their age), so they would keep old CSS/JS after an update.
    $entryMtime = (int) strtotime($date);
    $release = ['version' => $version, 'build' => $build, 'date' => $date, 'files' => $sums];
    $releaseJson = json_encode($release, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";

    @mkdir($repo . '/dist', 0775, true);
    $tmp = $repo . '/' . ZIP_PATH . '.' . bin2hex(random_bytes(4)) . '.tmp';
    try {
        $zip = new ZipArchive();
        if ($zip->open($tmp, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('Could not create ' . $tmp . '.');
        }
        $add = static function (string $name, string $contents, bool $executable = false) use ($zip, $entryMtime): void {
            $zip->addFromString($name, $contents);
            $zip->setMtimeName($name, $entryMtime);
            $zip->setExternalAttributesName($name, ZipArchive::OPSYS_UNIX, ($executable ? 0100755 : 0100644) << 16);
        };
        foreach ($files as $name => [$contents, $executable]) {
            $add($name, $contents, $executable);
        }
        $add('edit/src/release.json', $releaseJson);
        if (!$zip->close()) {
            throw new RuntimeException('Could not write ' . $tmp . '.');
        }
        rename($tmp, $repo . '/' . ZIP_PATH);
    } finally {
        @unlink($tmp);
    }

    $manifest = [
        'version' => $version,
        'build' => $build,
        'date' => $date,
        'size' => (int) filesize($repo . '/' . ZIP_PATH),
        'sha256' => (string) hash_file('sha256', $repo . '/' . ZIP_PATH),
        'file_count' => count($sums) + 2,
    ];
    file_put_contents($repo . '/' . MANIFEST_PATH, json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n");

    $problems = check_dist($repo, $files, $build);
    if ($problems !== []) {
        throw new RuntimeException("The new zip failed its own check:\n  " . implode("\n  ", $problems));
    }
    if (isset($options['--add'])) {
        run(['git', 'add', '--', ZIP_PATH, MANIFEST_PATH]);
    }
    fwrite(STDOUT, sprintf("Built %s (v%s, build %s, %d files, %.1f KB).%s\n", ZIP_PATH, $version, $build, count($sums), $manifest['size'] / 1024, isset($options['--add']) ? ' Staged dist/.' : ''));
} catch (Throwable $error) {
    fwrite(STDERR, 'build-release: ' . $error->getMessage() . "\n");
    exit(1);
}
