<?php
declare(strict_types=1);

/**
 * Build the installer zip and its manifest from Git:
 *
 *   dist/wysiteiwyg.zip   edit/ (without edit/tests/), edit/LICENSE and
 *                         edit/src/release.json. No root .htaccess: unzipping
 *                         must never change a site's addresses or replace the
 *                         owner's file; WYSiteIWYG writes its own marked blocks
 *                         when a site needs them (edit/src/RootHtaccess.php).
 *   dist/latest.json      build id, date, size and SHA-256 of the zip; the
 *                         updater (edit/src/Updater.php) reads this first
 *
 * Usage (from anywhere inside the repository):
 *
 *   php tools/build-release.php           rebuild from the staged tree (the index) if edit/ changed
 *   php tools/build-release.php --add     the same, then stage dist/ (the pre-commit hook runs this)
 *   php tools/build-release.php --head    build from HEAD instead of the index
 *   php tools/build-release.php --force   rebuild even when the build id is unchanged
 *   php tools/build-release.php --check   verify dist/ matches the tree; exit 1 if it is stale (CI runs --check --head)
 *
 * The build id is a hash of every shipped path and its Git blob id, so commits
 * that don't touch shipped files (docs, tests) leave the zip alone, and the zip
 * is only committed again when its contents change.
 *
 * edit/src/release.json lists each shipped file's Git blob id ("files") and every
 * other blob id each path had in the history ("known"). The updater uses these
 * to tell stock files (safe to replace or delete) from files changed on a site.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

const RELEASE_FORMAT = 1;
const ZIP_PATH = 'dist/wysiteiwyg.zip';
const MANIFEST_PATH = 'dist/latest.json';

/** Run a command (no shell) and return its stdout; throws on a non-zero exit. */
function run(array $command, ?string $stdin = null): string
{
    $process = proc_open($command, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (!is_resource($process)) {
        throw new RuntimeException('Could not run ' . $command[0] . '.');
    }
    if ($stdin !== null) {
        fwrite($pipes[0], $stdin);
    }
    fclose($pipes[0]);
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

function blob_id(string $contents): string
{
    return sha1('blob ' . strlen($contents) . "\0" . $contents);
}

/** Repository path → path inside the zip, or null when the file is not shipped. */
function shipped_path(string $path): ?string
{
    if ($path === 'LICENSE') {
        return 'edit/LICENSE';
    }
    if (str_starts_with($path, 'edit/') && !str_starts_with($path, 'edit/tests/')) {
        return $path;
    }

    return null;
}

/**
 * The shipped files of a tree: zip path => blob id, sorted.
 *
 * @return array<string, string>
 */
function shipped_files(string $tree): array
{
    $files = [];
    foreach (explode("\0", run(['git', 'ls-tree', '-r', '-z', '--full-tree', $tree])) as $line) {
        if ($line === '' || preg_match('/^(\d{6}) (\w+) ([0-9a-f]{40})\t(.+)$/s', $line, $m) !== 1) {
            continue;
        }
        $target = shipped_path($m[4]);
        if ($target === null) {
            continue;
        }
        if ($m[2] !== 'blob' || $m[1] === '120000') {
            throw new RuntimeException($m[4] . ' is a ' . ($m[1] === '120000' ? 'symlink' : $m[2]) . '; the release zip only holds regular files.');
        }
        if ($target === 'edit/src/release.json' || ($target === 'edit/LICENSE' && $m[4] !== 'LICENSE')) {
            throw new RuntimeException($m[4] . ' would clash with a file the build adds.');
        }
        $files[$target] = $m[3];
    }
    if (!isset($files['edit/index.php'], $files['edit/bootstrap.php'])) {
        throw new RuntimeException('The tree has no edit/index.php or edit/bootstrap.php.');
    }
    ksort($files, SORT_STRING);

    return $files;
}

/** @param array<string, string> $files */
function build_id(array $files): string
{
    $lines = 'wysite-release-' . RELEASE_FORMAT . "\n";
    foreach ($files as $path => $blob) {
        $lines .= $path . ' ' . $blob . "\n";
    }

    return substr(hash('sha256', $lines), 0, 12);
}

/**
 * Every other blob id each shipped path had in HEAD's history.
 *
 * @param array<string, string> $files
 * @return array<string, string[]>
 */
function known_versions(array $files): array
{
    try {
        run(['git', 'rev-parse', '--verify', '-q', 'HEAD']);
    } catch (RuntimeException) {
        return [];
    }
    $log = run(['git', 'log', '--format=', '--raw', '--no-abbrev', '--no-renames', '-z', 'HEAD', '--', 'edit', 'LICENSE']);
    $known = [];
    // -z raw records: ":old new oldsha newsha status\0path\0"
    $parts = explode("\0", $log);
    for ($i = 0; $i + 1 < count($parts); $i++) {
        if (preg_match('/^\s*:\d{6} \d{6} ([0-9a-f]{40}) ([0-9a-f]{40}) [A-Z]/', $parts[$i], $m) !== 1) {
            continue;
        }
        $target = shipped_path($parts[++$i]);
        if ($target === null) {
            continue;
        }
        foreach ([$m[1], $m[2]] as $blob) {
            if ($blob !== str_repeat('0', 40) && $blob !== ($files[$target] ?? '')) {
                $known[$target][$blob] = true;
            }
        }
    }
    ksort($known, SORT_STRING);

    return array_map(static function (array $blobs): array {
        $list = array_keys($blobs);
        sort($list, SORT_STRING);
        return $list;
    }, $known);
}

/** @return list<string> problems; empty when dist/ matches $files */
function check_dist(string $repo, array $files, string $build): array
{
    $manifest = json_decode((string) @file_get_contents($repo . '/' . MANIFEST_PATH), true);
    if (!is_array($manifest)) {
        return [MANIFEST_PATH . ' is missing or not JSON.'];
    }
    $problems = [];
    if (($manifest['build'] ?? '') !== $build) {
        $problems[] = MANIFEST_PATH . ' is for build ' . ($manifest['build'] ?? '?') . ', the tree is build ' . $build . '.';
    }
    $zipFile = $repo . '/' . ZIP_PATH;
    if (!is_file($zipFile)) {
        return [...$problems, ZIP_PATH . ' is missing.'];
    }
    if (hash_file('sha256', $zipFile) !== ($manifest['sha256'] ?? '') || filesize($zipFile) !== ($manifest['bytes'] ?? -1)) {
        $problems[] = ZIP_PATH . ' does not match the size and SHA-256 in ' . MANIFEST_PATH . '.';
    }
    $zip = new ZipArchive();
    if ($zip->open($zipFile) !== true) {
        return [...$problems, ZIP_PATH . ' is not a zip archive.'];
    }
    $release = json_decode((string) $zip->getFromName('edit/src/release.json'), true);
    if (!is_array($release) || ($release['build'] ?? '') !== $build || ($release['files'] ?? null) !== $files) {
        $problems[] = 'edit/src/release.json in the zip does not describe build ' . $build . '.';
    }
    $seen = [];
    for ($i = 0; $i < $zip->numFiles; $i++) {
        $name = (string) $zip->getNameIndex($i);
        if (str_ends_with($name, '/') || $name === 'edit/src/release.json') {
            continue;
        }
        $seen[$name] = true;
        if (!isset($files[$name])) {
            $problems[] = 'The zip holds ' . $name . ', which the tree does not ship.';
        } elseif (blob_id((string) $zip->getFromIndex($i)) !== $files[$name]) {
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
    $build = build_id($files);

    if (isset($options['--check'])) {
        $problems = check_dist($repo, $files, $build);
        if ($problems !== []) {
            fwrite(STDERR, "The release zip is out of date. Run php tools/build-release.php and commit dist/.\n  " . implode("\n  ", $problems) . "\n");
            exit(1);
        }
        fwrite(STDOUT, 'dist/ is current (build ' . $build . ', ' . count($files) . " files).\n");
        exit(0);
    }

    if (!isset($options['--force']) && check_dist($repo, $files, $build) === []) {
        if (isset($options['--add'])) {
            run(['git', 'add', '--', ZIP_PATH, MANIFEST_PATH]); // a no-op unless dist/ was built but not staged
        }
        exit(0); // unchanged: nothing to rebuild
    }

    $date = gmdate('Y-m-d\TH:i:s\Z');
    $release = [
        'app' => 'WYSiteIWYG',
        'format' => RELEASE_FORMAT,
        'build' => $build,
        'date' => $date,
        'files' => $files,
        'known' => known_versions($files),
    ];
    $releaseJson = json_encode($release, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
    $license = run(['git', 'cat-file', 'blob', $files['edit/LICENSE'] ?? throw new RuntimeException('The tree has no LICENSE.')]);

    @mkdir($repo . '/dist', 0775, true);
    $tmp = $repo . '/' . ZIP_PATH . '.' . bin2hex(random_bytes(4)) . '.tmp';
    try {
        run([
            'git', 'archive', '--format=zip', '--mtime=' . $date, '-o', $tmp,
            '--add-virtual-file=edit/LICENSE:' . $license,
            '--add-virtual-file=edit/src/release.json:' . $releaseJson,
            $tree, '--', 'edit', ':(exclude)edit/tests',
        ]);
        rename($tmp, $repo . '/' . ZIP_PATH);
    } finally {
        @unlink($tmp);
    }

    $manifest = [
        'app' => 'WYSiteIWYG',
        'format' => RELEASE_FORMAT,
        'build' => $build,
        'date' => $date,
        'file' => basename(ZIP_PATH),
        'bytes' => filesize($repo . '/' . ZIP_PATH),
        'sha256' => hash_file('sha256', $repo . '/' . ZIP_PATH),
    ];
    file_put_contents($repo . '/' . MANIFEST_PATH, json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n");

    $problems = check_dist($repo, $files, $build);
    if ($problems !== []) {
        throw new RuntimeException("The new zip failed its own check:\n  " . implode("\n  ", $problems));
    }
    if (isset($options['--add'])) {
        run(['git', 'add', '--', ZIP_PATH, MANIFEST_PATH]);
    }
    fwrite(STDOUT, sprintf("Built %s: build %s, %d files, %.1f MB.%s\n", ZIP_PATH, $build, count($files), $manifest['bytes'] / 1048576, isset($options['--add']) ? ' Staged dist/.' : ''));
} catch (Throwable $error) {
    fwrite(STDERR, 'build-release: ' . $error->getMessage() . "\n");
    exit(1);
}
