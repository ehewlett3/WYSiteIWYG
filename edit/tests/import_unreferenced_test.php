<?php
declare(strict_types=1);

use WYSiteIWYG\ImportCleanup;
use WYSiteIWYG\Plugins\MediaReferences;
use WYSiteIWYG\SiteReport;
use function WYSiteIWYG\Tests\assert_contains;
use function WYSiteIWYG\Tests\assert_false;
use function WYSiteIWYG\Tests\assert_same;
use function WYSiteIWYG\Tests\assert_true;
use function WYSiteIWYG\Tests\scratch_dir;
use function WYSiteIWYG\Tests\test;

// IMP-3. jobs_for()/jobs_drain() come from jobs_test.php, migrate_fake_site() from migration_test.php.

/** @return string[] files below assets/imported/ */
function cleanup_imported(string $root): array
{
    $files = [];
    if (!is_dir($root . '/assets/imported')) {
        return $files;
    }
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/assets/imported', FilesystemIterator::SKIP_DOTS)) as $file) {
        $files[] = substr($file->getPathname(), strlen($root) + 1);
    }
    sort($files);
    return $files;
}

function cleanup_convert(array $run): array
{
    $jobs = jobs_for($run + ['externalImporter' => $run['importer']]);
    $id = $jobs->start('convert', [
        'create_theme' => '1', 'theme_name' => 'Example', 'rights_confirmed' => '1', 'apply_theme' => '1',
        'use_menu' => '1', 'convert_pages' => '1',
    ]);
    return jobs_drain($jobs, $id);
}

test('IMP-3: after converting the fixture assets/imported holds only referenced files, and undo restores them', function (): void {
    $run = migrate_fake_site(['wp' => ['posts' => 8, 'pages' => 3, 'shortlinks' => false], 'stop_after' => 'analyze']);
    $root = $run['root'];
    $run['map']->applyIdentity($run['settings'], array_keys((array) $run['analysis']['identity']));
    $before = cleanup_imported($root);
    $theme = 'assets/imported/example.com/wp-content/themes/twentytwenty/';
    $bytes = [];
    foreach ($before as $path) {
        $bytes[$path] = (string) file_get_contents($root . '/' . $path);
    }
    // A gallery plugin references this chrome image, so it must survive.
    MediaReferences::setProvider(static fn(): array => [$theme . 'assets/images/bg.png']);
    try {
        $progress = cleanup_convert($run);
    } finally {
        MediaReferences::setProvider(null);
    }
    assert_same('done', $progress['status'], $progress['error']);
    assert_contains('Reclaimed', implode("\n", $progress['messages']));
    $cleanup = $progress['report']['cleanup'];
    assert_true($cleanup['files'] >= 3 && $cleanup['bytes'] > 0, 'reclaimed something');
    fwrite(STDERR, '  [IMP-3 fixture: reclaimed ' . $cleanup['files'] . ' of ' . count($before) . ' imported files, ' . $cleanup['bytes'] . " bytes]\n");

    $after = cleanup_imported($root);
    assert_true(in_array($theme . 'assets/images/bg.png', $after, true), 'plugin-referenced file survives');
    assert_false(in_array($theme . 'style.css', $after, true), 'the crawled theme stylesheet is gone');
assert_true(in_array('assets/imported/example.com/wp-content/uploads/2020/01/logo.png', $after, true), 'the logo stays');
    $leftover = (new ImportCleanup($root, $run['edit']))->scan();
    assert_same([$theme . 'assets/images/bg.png'], array_column($leftover['files'], 'path'), 'only the file the plugin no longer vouches for');

    // Undo (the plugin no longer references bg.png, which was never moved).
    $restored = (new ImportCleanup($root, $run['edit']))->undo($cleanup['run']);
    assert_same($cleanup['files'], $restored);
    foreach ($bytes as $path => $contents) {
        assert_same($contents, (string) file_get_contents($root . '/' . $path), $path . ' restored byte for byte');
    }
    assert_same(null, (new ImportCleanup($root, $run['edit']))->lastRun());
});

test('IMP-3: stylesheets, srcset, source, poster, inline styles, lazy-load data attributes, settings and plugins keep files; wp-content is never touched', function (): void {
    $root = scratch_dir();
    mkdir($root . '/edit/storage/drafts', 0775, true);
    $put = static function (string $path, string $contents) use ($root): void {
        @mkdir(dirname($root . '/' . $path), 0775, true);
        file_put_contents($root . '/' . $path, $contents);
    };
    $base = 'assets/imported/h.example/';
    foreach (['fonts/f.woff2', 'img/bg.png', 'img/deep.png', 'srcset-480.jpg', 'srcset-960.jpg', 'v.webm', 'poster.jpg', 'inline.jpg', 'lazy.jpg', 'draft.jpg', 'logo.png', 'plugin.jpg', 'orphan.jpg', 'sub/orphan2.png'] as $file) {
        $put($base . $file, 'bytes of ' . $file);
    }
    $put($base . 'a.css', '@import "b.css"; @font-face{src:url(fonts/f.woff2?v=3) format("woff2")} body{background:url("img/bg.png")}');
    $put($base . 'b.css', '.x{background:url(img/deep.png)}');
    $put($base . 'orphan.css', '.o{background:url(sub/orphan2.png)}');
    $put('wp-content/uploads/2020/keep.jpg', 'wp upload');
    $put('about/index.html', '<html><head><link rel="stylesheet" href="../' . $base . 'a.css"></head><body>'
        . '<img src="../' . $base . 'srcset-480.jpg" srcset="../' . $base . 'srcset-480.jpg 480w, ../' . $base . 'srcset-960.jpg 960w">'
        . '<video poster="/' . $base . 'poster.jpg"><source src="/' . $base . 'v.webm"></video>'
        . '<div style="background-image:url(\'/' . $base . 'inline.jpg\')" data-bg="/' . $base . 'lazy.jpg"></div>'
        . '<img src="../wp-content/uploads/2020/keep.jpg"></body></html>');
    $put('edit/storage/drafts/d.html', '<img src="assets/imported/h.example/draft.jpg">');
    file_put_contents($root . '/edit/storage/site.local.php', "<?php return ['logo' => '/assets/imported/h.example/logo.png'];");
    MediaReferences::setProvider(static fn(): array => [$base . 'plugin.jpg']);
    try {
        $cleanup = new ImportCleanup($root, $root . '/edit');
        $scan = $cleanup->scan();
        $paths = array_column($scan['files'], 'path');
        sort($paths);
        assert_same([$base . 'orphan.css', $base . 'orphan.jpg', $base . 'sub/orphan2.png'], $paths);
        assert_true($scan['bytes'] > 0);

        $done = $cleanup->apply($scan);
        assert_same(3, $done['files_moved']);
        assert_false(is_dir($root . '/assets/imported/h.example/sub'), 'emptied folders are removed');
        assert_true(is_file($root . '/wp-content/uploads/2020/keep.jpg'));
        assert_same(0, $cleanup->scan()['count']);
        assert_same(3, $cleanup->undo($done['run']));
        assert_same('bytes of orphan.jpg', (string) file_get_contents($root . '/' . $base . 'orphan.jpg'));
        assert_same(3, $cleanup->scan()['count'], 'the same three are unreferenced again');
    } finally {
        MediaReferences::setProvider(null);
    }
});

test('IMP-3: the missing-file report lists a deleted image, with its page', function (): void {
    $run = migrate_fake_site(['wp' => ['posts' => 6, 'pages' => 3, 'shortlinks' => false]]);
    $root = $run['root'];
    $report = new SiteReport($root, $run['repository']);
    assert_same([], $report->missingAssets(), 'a fresh conversion has no missing files');
    unlink($root . '/assets/imported/example.com/wp-content/uploads/2023/05/photo-1.jpg');
    $missing = $report->missingAssets();
    assert_true($missing !== [], 'the deleted photo is reported');
    foreach ($missing as $row) {
        assert_contains('photo-1.jpg', $row['target']);
    }
    assert_true($missing[0]['page'] !== '', 'names the page');

    // srcset, <source>, poster, style backgrounds and a stylesheet's url() are checked too.
    file_put_contents($root . '/index.html', '<img srcset="gone-1.jpg 1x, gone-2.jpg 2x" src="gone-0.jpg"><picture><source srcset="gone-3.webp"></picture>'
        . '<video poster="gone-4.jpg"></video><p style="background:url(gone-5.png)"></p><a href="gone-6.png">x</a><link rel="stylesheet" href="probe.css">');
    file_put_contents($root . '/probe.css', 'a{background:url(gone-7.png)}');
    $targets = array_column($report->missingAssets(['index.html']), 'target');
    sort($targets);
    assert_same(['gone-0.jpg', 'gone-1.jpg', 'gone-2.jpg', 'gone-3.webp', 'gone-4.jpg', 'gone-5.png', 'gone-6.png', 'gone-7.png'], $targets);
});

test('IMP-3: saving theme variables writes only assets/site.css', function (): void {
    $run = migrate_fake_site(['wp' => ['posts' => 4, 'pages' => 2, 'shortlinks' => false]]);
    $root = $run['root'];
    $themeId = $run['themeId'];
    $mtimes = static function () use ($root): array {
        $out = [];
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/assets', FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file->isFile()) {
                $out[substr($file->getPathname(), strlen($root) + 1)] = $file->getMTime();
            }
        }
        ksort($out);
        return $out;
    };
    $published = array_filter(array_keys($mtimes()), static fn(string $p): bool => str_starts_with($p, 'assets/theme/'));
    assert_true($published !== [], 'the theme published assets to assets/theme/');
    foreach (array_keys($mtimes()) as $path) {
        touch($root . '/' . $path, time() - 7200);
    }
    clearstatcache();
    $run['settings']->update(['theme_variables' => [$themeId => []]]);
    $run['generator']->publishStylesheet($themeId);
    clearstatcache();
    $changed = array_keys(array_filter($mtimes(), static fn(int $t): bool => $t > time() - 3600));
    assert_same(['assets/site.css'], $changed);
});
