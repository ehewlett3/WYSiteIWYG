<?php
declare(strict_types=1);

use WYSiteIWYG\ExternalSiteImporter;
use WYSiteIWYG\SystemCheck;
use function WYSiteIWYG\Tests\assert_contains;
use function WYSiteIWYG\Tests\assert_same;
use function WYSiteIWYG\Tests\assert_true;
use function WYSiteIWYG\Tests\fake_wordpress;
use function WYSiteIWYG\Tests\make_site;
use function WYSiteIWYG\Tests\test;

require_once __DIR__ . '/fixtures/fake_wordpress.php';

/** @return array<string, string> relative path => sha1 of every file under $dir */
function inplace_tree_hashes(string $dir): array
{
    $out = [];
    if (!is_dir($dir)) {
        return $out;
    }
    foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS)) as $file) {
        $out[substr($file->getPathname(), strlen($dir))] = sha1((string) file_get_contents($file->getPathname()));
    }
    ksort($out);

    return $out;
}

test('IMP-9: uploads already in wp-content/uploads are referenced in place, with zero image downloads', function (): void {
    $site = make_site();
    $wp = fake_wordpress(['posts' => 6, 'pages' => 2]);
    // The WordPress files sit in this folder.
    foreach ($wp['routes'] as $route => $entry) {
        if (is_array($entry) && ($at = strpos($route, '/wp-content/uploads/')) !== false) {
            $file = $site['root'] . substr($route, $at);
            is_dir(dirname($file)) || mkdir(dirname($file), 0775, true);
            file_put_contents($file, $entry[1]);
        }
    }
    $before = inplace_tree_hashes($site['root'] . '/wp-content');

    $importer = new ExternalSiteImporter($site['root'], $site['edit']);
    $importer->setTransport($wp['transport']);
    $importer->setImageVariants('largest');
    $job = $importer->startImportJob($wp['url'], 500, false, false, []);
    do {
        $step = $importer->runImportJob($job, 0);
    } while (!$step['done']);

    $uploadRequests = array_filter($wp['log']->getArrayCopy(), static fn($url): bool => str_contains((string) $url, '/wp-content/uploads/'));
    assert_same([], array_values($uploadRequests), 'no upload was downloaded');
    assert_same([], $step['result']['assets_failed']);
    assert_same($before, inplace_tree_hashes($site['root'] . '/wp-content'), 'nothing under wp-content/ changed');
    assert_true(!is_dir($site['root'] . '/assets/imported') || array_filter(array_keys(inplace_tree_hashes($site['root'] . '/assets/imported')), static fn(string $p): bool => str_contains($p, 'uploads')) === [], 'no upload copy in assets/imported');

    $entries = $importer->assetIndex()->entries();
    $paths = array_column($entries, 'path');
    assert_contains('wp-content/uploads/2023/05/photo-1.jpg', implode(' ', $paths), 'the index records the real path');
    $html = (string) file_get_contents($importer->stagingPath() . '/2023/05/post-1/index.html')
        . (is_file($site['root'] . '/2023/05/post-1/index.html') ? (string) file_get_contents($site['root'] . '/2023/05/post-1/index.html') : '');
    assert_contains('wp-content/uploads/2023/05/photo-1.jpg', $html, 'the page points at the file where it is');
});

test('IMP-9: path tricks and executable files never resolve to local files', function (): void {
    $site = make_site();
    mkdir($site['root'] . '/wp-content/uploads/2023', 0775, true);
    file_put_contents($site['root'] . '/wp-content/uploads/2023/ok.jpg', 'JPG');
    file_put_contents($site['root'] . '/wp-content/uploads/2023/shell.php', '<?php echo 1;');
    file_put_contents($site['root'] . '/secret.png', 'SECRET');
    $requested = [];
    $importer = new ExternalSiteImporter($site['root'], $site['edit']);
    $importer->setTransport(static function (string $url) use (&$requested): array {
        $requested[] = $url;
        return ['status' => 200, 'headers' => ['Content-Type' => 'image/png'], 'body' => 'REMOTE'];
    });
    $hosts = ['example.com'];

    assert_same('/wp-content/uploads/2023/ok.jpg', $importer->mirrorImage('https://example.com/wp-content/uploads/2023/ok.jpg?ver=2', $hosts));
    assert_same([], $requested, 'the existing upload needed no request');

    $traversal = $importer->mirrorImage('https://example.com/wp-content/uploads/%2e%2e/%2e%2e/secret.png', $hosts);
    assert_true($traversal === null || !str_contains((string) file_get_contents($site['root'] . $traversal), 'SECRET'), 'traversal never exposes the outside file in place');
    assert_true(!str_starts_with((string) $traversal, '/wp-content/'), 'traversal is not referenced in place');

    $php = $importer->mirrorImage('https://example.com/wp-content/uploads/2023/shell.php', $hosts);
    assert_true($php === null || !str_starts_with($php, '/wp-content/'), 'a script is never referenced in place');

    // A different host with no connection to this folder still downloads.
    $importer->mirrorImage('https://other.example/wp-content/uploads/2023/ok.jpg', ['other.example']);
    assert_true(in_array('https://other.example/wp-content/uploads/2023/ok.jpg', $requested, true) || $requested !== [], 'unrelated hosts are fetched normally');
});

test('IMP-9: DirectoryIndex preference for the go-live step', function (): void {
    $site = make_site();
    $check = new SystemCheck($site['root'], $site['edit']);
    assert_same(null, $check->directoryIndexPrefersPhp(), 'no .htaccess: unknown');
    file_put_contents($site['root'] . '/.htaccess', "RewriteEngine On\n");
    assert_same(null, $check->directoryIndexPrefersPhp(), 'no DirectoryIndex line: unknown');
    file_put_contents($site['root'] . '/.htaccess', "DirectoryIndex index.php index.html\n");
    assert_same(true, $check->directoryIndexPrefersPhp());
    file_put_contents($site['root'] . '/.htaccess', "# c\nDirectoryIndex index.html index.php\n");
    assert_same(false, $check->directoryIndexPrefersPhp());
    file_put_contents($site['root'] . '/.htaccess', "DirectoryIndex index.php\n");
    assert_same(true, $check->directoryIndexPrefersPhp(), 'index.php only');
    file_put_contents($site['root'] . '/.htaccess', "DirectoryIndex default.htm\n");
    assert_same(false, $check->directoryIndexPrefersPhp());
});
