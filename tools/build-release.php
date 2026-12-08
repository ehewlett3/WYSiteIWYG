#!/usr/bin/env php
<?php
declare(strict_types=1);

/**
 * Builds the drop-in installer archive `dist/wysite.zip` and manifest `dist/latest.json`.
 * Contains ONLY `edit/` (excluding tests, runtime *.local.* files, and generated templates),
 * plus `edit/LICENSE` and `edit/src/release.json` with SHA-256 checksums for every shipped file.
 */
if (PHP_SAPI !== 'cli') {
    exit(1);
}

$root = dirname(__DIR__);
$editDir = $root . '/edit';
$distDir = $root . '/dist';
if (!is_dir($distDir)) {
    mkdir($distDir, 0755, true);
}

if (!class_exists(ZipArchive::class)) {
    fwrite(STDERR, "PHP ext-zip is required.\n");
    exit(1);
}

$files = [];
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($editDir, RecursiveDirectoryIterator::SKIP_DOTS));
foreach ($it as $f) {
    if (!$f->isFile()) {
        continue;
    }
    $abs = str_replace('\\', '/', $f->getPathname());
    $rel = ltrim(substr($abs, strlen(str_replace('\\', '/', $editDir))), '/');

    // Exclude tests, runtime storage, generated active templates, and dev node_modules
    if (str_starts_with($rel, 'tests/') || str_starts_with($rel, 'templates/') || str_contains($rel, 'node_modules/')) {
        continue;
    }
    if (str_starts_with($rel, 'storage/') && $rel !== 'storage/config.php' && $rel !== 'storage/.htaccess') {
        continue;
    }
    if ($rel === 'src/release.json' || str_contains($rel, '.local.') || str_ends_with($rel, '.lock')) {
        continue;
    }
    $files['edit/' . $rel] = $abs;
}
ksort($files);

$checksums = [];
foreach ($files as $arc => $abs) {
    $checksums[$arc] = hash_file('sha256', $abs);
}

$buildId = substr(hash('sha256', json_encode($checksums) ?: ''), 0, 12);
$config = is_file($editDir . '/storage/config.php') ? (array) require $editDir . '/storage/config.php' : [];
$version = (string) ($config['version'] ?? '2.0.0');

$releaseManifest = [
    'version' => $version,
    'build' => $buildId,
    'date' => gmdate('Y-m-d\TH:i:s\Z'),
    'files' => $checksums,
];

$zipPath = $distDir . '/wysite.zip';
$zip = new ZipArchive();
if ($zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
    fwrite(STDERR, "Failed to open {$zipPath}\n");
    exit(1);
}

foreach ($files as $arc => $abs) {
    $zip->addFile($abs, $arc);
}
if (is_file($root . '/LICENSE')) {
    $zip->addFile($root . '/LICENSE', 'edit/LICENSE');
}
$zip->addFromString('edit/src/release.json', json_encode($releaseManifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
$zip->addEmptyDir('edit/templates');
$zip->close();

$latest = [
    'version' => $version,
    'build' => $buildId,
    'date' => $releaseManifest['date'],
    'size' => (int) filesize($zipPath),
    'sha256' => (string) hash_file('sha256', $zipPath),
    'file_count' => count($files) + 2,
];
file_put_contents($distDir . '/latest.json', json_encode($latest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");

echo "Built dist/wysite.zip (v{$version}, build {$buildId}, " . count($files) . " files, " . round($latest['size'] / 1024, 1) . " KB)\n";
