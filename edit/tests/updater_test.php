<?php
declare(strict_types=1);

use WYSiteIWYG\Plugins\HttpClient;
use WYSiteIWYG\Updater;
use function WYSiteIWYG\Tests\assert_contains;
use function WYSiteIWYG\Tests\assert_false;
use function WYSiteIWYG\Tests\assert_same;
use function WYSiteIWYG\Tests\assert_throws;
use function WYSiteIWYG\Tests\assert_true;
use function WYSiteIWYG\Tests\scratch_dir;
use function WYSiteIWYG\Tests\test;

/**
 * Write a release zip like tools/build-release.php does. $files: path => contents;
 * $known: path => earlier contents. Returns the build id.
 */
function updater_test_release(string $zipFile, array $files, array $known = []): string
{
    $blobs = array_map([Updater::class, 'blobId'], $files);
    ksort($blobs);
    $build = substr(hash('sha256', (string) json_encode($blobs)), 0, 12);
    $release = [
        'app' => 'WYSiteIWYG',
        'format' => 1,
        'build' => $build,
        'date' => '2026-11-28T00:00:00Z',
        'files' => $blobs,
        'known' => array_map(static fn(array $versions): array => array_map([Updater::class, 'blobId'], $versions), $known),
    ];
    $zip = new ZipArchive();
    $zip->open($zipFile, ZipArchive::CREATE | ZipArchive::OVERWRITE);
    foreach ($files as $path => $contents) {
        $zip->addFromString($path, $contents);
    }
    $zip->addFromString('edit/src/release.json', (string) json_encode($release));
    $zip->close();

    return $build;
}

/** @return array{root:string, edit:string, updater:Updater, zip:string} */
function updater_test_site(?HttpClient $http = null): array
{
    $root = scratch_dir('wysite-update-');
    mkdir($root . '/edit/storage', 0775, true);
    mkdir($root . '/edit/templates', 0775, true);
    mkdir($root . '/edit/themes/mine', 0775, true);
    file_put_contents($root . '/edit/storage/users.local.php', '<?php return ["admin" => "secret"];');
    file_put_contents($root . '/edit/templates/page.html', 'my applied layout');
    file_put_contents($root . '/edit/themes/mine/page.html', 'my own theme');
    file_put_contents($root . '/index.html', 'my home page');

    return ['root' => $root, 'edit' => $root . '/edit', 'updater' => new Updater($root, $root . '/edit', $http, 'example/WYSite', 'main'), 'zip' => scratch_dir('wysite-update-zip-') . '/release.zip'];
}

function updater_test_v1(): array
{
    return [
        'edit/index.php' => 'v1 index',
        'edit/bootstrap.php' => 'v1 bootstrap',
        'edit/src/A.php' => 'A1',
        'edit/src/Old.php' => 'old',
        'edit/src/Gone.php' => 'gone',
        'edit/src/old/Nested.php' => 'nested',
        'edit/themes/stock/page.html' => 'T1',
        'edit/themes/stock/site.css' => 'C1',
        'edit/templates/page.html' => 'stock layout',
        'edit/storage/config.php' => 'cfg1',
        'edit/storage/.htaccess' => 'Require all denied',
        'edit/plugins/gal/plugin.php' => 'G1',
        '.htaccess' => "R1\n",
    ];
}

test('UPD-1: an update replaces app code, keeps data and local changes, and rolls back', function (): void {
    $site = updater_test_site();
    $updater = $site['updater'];
    $edit = $site['edit'];
    $v1 = updater_test_release($site['zip'], updater_test_v1());

    // First install over a site that already has accounts, a layout and a theme of its own.
    $report = $updater->apply($site['zip']);
    assert_same($v1, $updater->installed()['build']);
    assert_same('v1 index', file_get_contents($edit . '/index.php'));
    assert_same('cfg1', file_get_contents($edit . '/storage/config.php'), 'a missing stock storage file is added');
    assert_same('<?php return ["admin" => "secret"];', file_get_contents($edit . '/storage/users.local.php'));
    assert_same('my applied layout', file_get_contents($edit . '/templates/page.html'), 'templates are never touched');
    assert_same('my own theme', file_get_contents($edit . '/themes/mine/page.html'));
    assert_false(is_file($site['root'] . '/.htaccess'), 'an older zip\'s root .htaccess is never installed');

    // Changes made on the site after installing v1.
    file_put_contents($edit . '/themes/stock/site.css', 'C1 customised');
    file_put_contents($edit . '/src/Gone.php', 'gone, patched here');
    file_put_contents($edit . '/src/User.php', 'a file of mine');
    file_put_contents($edit . '/storage/config.php', 'cfg mine');
    file_put_contents($edit . '/src/A.php', 'A1 patched');
    file_put_contents($site['root'] . '/.htaccess', "R1\n\n# BEGIN WYSiteIWYG redirects\nRedirect 301 /old /new\n# END WYSiteIWYG redirects\n");
    unlink($edit . '/plugins/gal/plugin.php');
    rmdir($edit . '/plugins/gal');

    $v2 = updater_test_release($site['zip'], [
        'edit/index.php' => 'v2 index',
        'edit/bootstrap.php' => 'v1 bootstrap',
        'edit/src/A.php' => 'A2',
        'edit/src/New.php' => 'new',
        'edit/themes/stock/page.html' => 'T2',
        'edit/themes/stock/site.css' => 'C2',
        'edit/themes/fresh/page.html' => 'F',
        'edit/templates/page.html' => 'stock layout 2',
        'edit/storage/config.php' => 'cfg2',
        'edit/storage/.htaccess' => 'Require all denied',
        'edit/plugins/gal/plugin.php' => 'G2',
        '.htaccess' => "R2\n",
    ], ['edit/src/Old.php' => ['old'], 'edit/src/Gone.php' => ['gone'], 'edit/src/old/Nested.php' => ['nested'], '.htaccess' => ["R1\n"]]);

    $report = $updater->apply($site['zip']);
    assert_same($v2, $updater->installed()['build']);
    assert_same('v2 index', file_get_contents($edit . '/index.php'));
    assert_same('A2', file_get_contents($edit . '/src/A.php'), 'app code is replaced even when patched here');
    assert_same(['edit/src/A.php'], $report['replaced_changes']);
    assert_same('new', file_get_contents($edit . '/src/New.php'));
    assert_false(is_file($edit . '/src/Old.php'), 'a stock file the release dropped is deleted');
    assert_false(is_dir($edit . '/src/old'), 'a folder the update emptied is removed');
    assert_same('gone, patched here', file_get_contents($edit . '/src/Gone.php'), 'a dropped file that was changed here is kept');
    assert_same('a file of mine', file_get_contents($edit . '/src/User.php'));
    assert_same('T2', file_get_contents($edit . '/themes/stock/page.html'), 'a stock theme file is refreshed');
    assert_same('C1 customised', file_get_contents($edit . '/themes/stock/site.css'), 'a customised theme file is kept');
    assert_same('F', file_get_contents($edit . '/themes/fresh/page.html'));
    assert_same('my own theme', file_get_contents($edit . '/themes/mine/page.html'));
    assert_same('cfg mine', file_get_contents($edit . '/storage/config.php'));
    assert_same('<?php return ["admin" => "secret"];', file_get_contents($edit . '/storage/users.local.php'));
    assert_same('my applied layout', file_get_contents($edit . '/templates/page.html'));
    assert_same('my home page', file_get_contents($site['root'] . '/index.html'));
    assert_false(is_dir($edit . '/plugins/gal'), 'a bundled plugin deleted here is not put back');
    assert_same("R1\n\n# BEGIN WYSiteIWYG redirects\nRedirect 301 /old /new\n# END WYSiteIWYG redirects\n", file_get_contents($site['root'] . '/.htaccess'), 'the root .htaccess is the site\'s own: an update never touches it');
    sort($report['kept']);
    assert_same(['edit/storage/config.php', 'edit/themes/stock/site.css'], $report['kept']);
    assert_same(['edit/src/Old.php', 'edit/src/old/Nested.php'], $report['deleted']);
    assert_contains('plugin "gal"', implode(' ', $report['notes']));
    assert_contains('Updated WYSiteIWYG to build ' . $v2, Updater::summary($report));
    assert_same($report, $updater->lastReport());

    // Installing the same release again changes nothing and takes no backup.
    $backups = count($updater->backups());
    $again = $updater->apply($site['zip']);
    assert_same([], $again['written']);
    assert_same($backups, count($updater->backups()));
    assert_contains('already up to date', Updater::summary($again));

    // Rolling back puts v1 back exactly.
    $rollback = $updater->rollback();
    assert_same('rollback', $rollback['type']);
    assert_same($v1, $updater->installed()['build']);
    assert_same('v1 index', file_get_contents($edit . '/index.php'));
    assert_same('A1 patched', file_get_contents($edit . '/src/A.php'));
    assert_same('old', file_get_contents($edit . '/src/Old.php'));
    assert_same('nested', file_get_contents($edit . '/src/old/Nested.php'));
    assert_false(is_file($edit . '/src/New.php'), 'files the update added are removed');
    assert_false(is_dir($edit . '/themes/fresh'));
    assert_same('T1', file_get_contents($edit . '/themes/stock/page.html'));
    assert_same("R1\n\n# BEGIN WYSiteIWYG redirects\nRedirect 301 /old /new\n# END WYSiteIWYG redirects\n", file_get_contents($site['root'] . '/.htaccess'));
    assert_same('<?php return ["admin" => "secret"];', file_get_contents($edit . '/storage/users.local.php'));
});

test('UPD-1: the root .htaccess is never touched, and a folder of your own named like a bundled package is left alone', function (): void {
    $site = updater_test_site();
    updater_test_release($site['zip'], updater_test_v1());
    file_put_contents($site['root'] . '/.htaccess', "# WordPress rules\nRewriteRule . /index.php [L]\n");
    mkdir($site['edit'] . '/themes/stock', 0775, true);
    file_put_contents($site['edit'] . '/themes/stock/page.html', 'a theme I made called stock');

    $report = $site['updater']->apply($site['zip']);
    assert_same("# WordPress rules\nRewriteRule . /index.php [L]\n", file_get_contents($site['root'] . '/.htaccess'));
    assert_false(in_array('.htaccess', [...$report['kept'], ...$report['written']], true));
    assert_same('a theme I made called stock', file_get_contents($site['edit'] . '/themes/stock/page.html'));
    assert_false(is_file($site['edit'] . '/themes/stock/site.css'), 'nothing is added to it either');
    assert_contains('edit/themes/stock/ is not the bundled theme', implode(' ', $report['notes']));
});

test('UPD-1: unsafe or damaged release zips are refused before anything is written', function (): void {
    $site = updater_test_site();
    $cases = [
        'unsafe path' => static function (ZipArchive $zip): void {
            $zip->addFromString('edit/../../escape.php', 'x');
        },
        'unsafe path ' => static function (ZipArchive $zip): void {
            $zip->addFromString('elsewhere/x.php', 'x');
        },
        'symbolic link' => static function (ZipArchive $zip): void {
            $zip->addFromString('edit/src/link.php', '/etc/passwd');
            $zip->setExternalAttributesName('edit/src/link.php', ZipArchive::OPSYS_UNIX, 0120777 << 16);
        },
        'does not list' => static function (ZipArchive $zip): void {
            $zip->addFromString('edit/src/extra.php', '<?php // not in release.json');
        },
        'does not match its checksum' => static function (ZipArchive $zip): void {
            $zip->addFromString('edit/src/A.php', 'tampered');
        },
        'not a WYSiteIWYG release' => static function (ZipArchive $zip): void {
            $zip->deleteName('edit/src/release.json');
        },
    ];
    foreach ($cases as $message => $tamper) {
        updater_test_release($site['zip'], updater_test_v1());
        $zip = new ZipArchive();
        $zip->open($site['zip']);
        $tamper($zip);
        $zip->close();
        assert_throws(static fn() => $site['updater']->apply($site['zip']), trim($message));
        assert_false(is_file($site['edit'] . '/index.php'), 'nothing was installed (' . trim($message) . ')');
        assert_false(is_file($site['root'] . '/escape.php'));
    }
});

test('UPD-1: a Git checkout or an unwritable edit/ refuses to update and changes nothing', function (): void {
    $site = updater_test_site();
    updater_test_release($site['zip'], updater_test_v1());
    mkdir($site['root'] . '/.git');
    assert_contains('Git checkout', implode(' ', $site['updater']->blockers()));
    assert_throws(static fn() => $site['updater']->apply($site['zip']), 'Git checkout');
    rmdir($site['root'] . '/.git');

    if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
        return; // root can write anywhere
    }
    mkdir($site['edit'] . '/src', 0775);
    chmod($site['edit'] . '/src', 0555);
    try {
        assert_throws(static fn() => $site['updater']->apply($site['zip']), 'PHP cannot write to edit/src');
        assert_false(is_file($site['edit'] . '/index.php'), 'a permission problem is found before any write');
    } finally {
        chmod($site['edit'] . '/src', 0775);
    }
});

test('UPD-1: check and apply download the release from GitHub and verify it', function (): void {
    $zipFile = scratch_dir('wysite-update-zip-') . '/wysiteiwyg.zip';
    $build = updater_test_release($zipFile, updater_test_v1());
    $zipBytes = (string) file_get_contents($zipFile);
    $sha = str_repeat('ab', 20);
    $manifest = ['app' => 'WYSiteIWYG', 'format' => 1, 'build' => $build, 'date' => '2026-11-28T00:00:00Z', 'file' => 'wysiteiwyg.zip', 'bytes' => strlen($zipBytes), 'sha256' => hash('sha256', $zipBytes)];
    $apiStatus = 200;
    $requests = [];
    $transport = static function (string $url, array $headers) use (&$requests, &$manifest, &$apiStatus, $zipBytes, $sha): array {
        $requests[] = $url;
        return match ($url) {
            'https://api.github.com/repos/example/WYSite/commits/main' => ['status' => $apiStatus, 'headers' => [], 'body' => ($headers['accept'] ?? '') === 'application/vnd.github.sha' ? $sha : '{}'],
            'https://raw.githubusercontent.com/example/WYSite/' . $sha . '/dist/latest.json',
            'https://raw.githubusercontent.com/example/WYSite/main/dist/latest.json' => ['status' => 200, 'headers' => [], 'body' => (string) json_encode($manifest)],
            'https://raw.githubusercontent.com/example/WYSite/' . $sha . '/dist/wysiteiwyg.zip' => ['status' => 200, 'headers' => [], 'body' => $zipBytes],
            default => ['status' => 404, 'headers' => [], 'body' => ''],
        };
    };
    $site = updater_test_site(new HttpClient(static fn(): callable => $transport, 'test'));

    $latest = $site['updater']->check();
    assert_same($build, $latest['build']);
    assert_same($sha, $latest['ref'], 'the manifest and zip are read from one commit');
    assert_true($latest['update_available']);

    // A zip that doesn't match the manifest is refused.
    $manifest['sha256'] = str_repeat('0', 64);
    assert_throws(static fn() => $site['updater']->apply(), 'does not match its manifest');
    assert_false(is_file($site['edit'] . '/index.php'));
    $manifest['sha256'] = hash('sha256', $zipBytes);

    $report = $site['updater']->apply();
    assert_same($build, $report['to']);
    assert_same('v1 index', file_get_contents($site['edit'] . '/index.php'));
    assert_same([], glob($site['edit'] . '/storage/updates/download-*') ?: [], 'the download is cleaned up');
    assert_false($site['updater']->check()['update_available']);

    // Without the API, the branch is used.
    $apiStatus = 403;
    $requests = [];
    assert_same('main', $site['updater']->check()['ref']);
    assert_contains('/main/dist/latest.json', implode(' ', $requests));
});

test('UPD-1: tools/build-release.php builds a zip the updater installs', function (): void {
    $script = dirname(__DIR__, 2) . '/tools/build-release.php';
    exec('git --version 2>&1', $ignored, $gitStatus);
    if (!is_file($script) || $gitStatus !== 0) {
        return; // not a full checkout (a release zip has no tools/), or no git
    }
    $repo = scratch_dir('wysite-build-');
    $git = static function (string ...$args) use ($repo): string {
        exec('git -C ' . escapeshellarg($repo) . ' -c user.name=t -c user.email=t@example.invalid -c core.hooksPath=/dev/null ' . implode(' ', array_map('escapeshellarg', $args)) . ' 2>&1', $out, $status);
        if ($status !== 0) {
            throw new RuntimeException(implode("\n", $out));
        }
        return implode("\n", $out);
    };
    $write = static function (string $path, string $contents) use ($repo): void {
        @mkdir(dirname($repo . '/' . $path), 0775, true);
        file_put_contents($repo . '/' . $path, $contents);
    };
    $git('init', '-q');
    $write('tools/build-release.php', (string) file_get_contents($script));
    $write('LICENSE', "license text\n");
    $write('.htaccess', "R1\n");
    $write('README.md', "readme\n");
    $write('edit/index.php', '<?php // v1');
    $write('edit/bootstrap.php', '<?php // boot');
    $write('edit/src/Old.php', '<?php // old');
    $write('edit/tests/x_test.php', '<?php // tests are not shipped');
    $git('add', '-A');
    $git('commit', '-q', '-m', 'v1');
    $write('edit/index.php', '<?php // v2');
    unlink($repo . '/edit/src/Old.php');
    $git('add', '-A');

    exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($repo . '/tools/build-release.php') . ' --add 2>&1', $out, $status);
    assert_same(0, $status, implode("\n", $out));
    exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($repo . '/tools/build-release.php') . ' --check 2>&1', $out, $status);
    assert_same(0, $status, implode("\n", $out));
    assert_contains('dist/wysiteiwyg.zip', $git('diff', '--cached', '--name-only'), '--add stages dist/');

    $manifest = json_decode((string) file_get_contents($repo . '/dist/latest.json'), true);
    $zip = new ZipArchive();
    $zip->open($repo . '/dist/wysiteiwyg.zip');
    assert_same(false, $zip->locateName('edit/tests/x_test.php'));
    assert_same(false, $zip->locateName('.htaccess'), 'no root .htaccess: unzipping never changes a site\'s addresses');
    assert_same("license text\n", $zip->getFromName('edit/LICENSE'));
    $release = json_decode((string) $zip->getFromName('edit/src/release.json'), true);
    $zip->close();
    assert_same($manifest['build'], $release['build']);
    assert_same([Updater::blobId('<?php // old')], $release['known']['edit/src/Old.php']);
    assert_same([Updater::blobId('<?php // v1')], $release['known']['edit/index.php']);

    // Unchanged shipped files: the next build leaves dist/ alone.
    $before = hash_file('sha256', $repo . '/dist/wysiteiwyg.zip');
    $write('README.md', "readme, edited\n");
    $git('add', '-A');
    exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($repo . '/tools/build-release.php') . ' --add 2>&1', $out, $status);
    assert_same($before, hash_file('sha256', $repo . '/dist/wysiteiwyg.zip'));

    $site = updater_test_site();
    file_put_contents($site['edit'] . '/index.php', '<?php // v1');
    mkdir($site['edit'] . '/src');
    file_put_contents($site['edit'] . '/src/Old.php', '<?php // old');
    $report = $site['updater']->apply($repo . '/dist/wysiteiwyg.zip');
    assert_same('<?php // v2', file_get_contents($site['edit'] . '/index.php'));
    assert_false(is_file($site['edit'] . '/src/Old.php'), 'history tells the updater the old file was stock');
    assert_same(['edit/src/Old.php'], $report['deleted']);
    assert_same("license text\n", file_get_contents($site['edit'] . '/LICENSE'));
});
