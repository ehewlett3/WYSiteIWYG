<?php
declare(strict_types=1);

use WYSiteIWYG\SiteType;
use function WYSiteIWYG\Tests\assert_contains;
use function WYSiteIWYG\Tests\assert_false;
use function WYSiteIWYG\Tests\assert_same;
use function WYSiteIWYG\Tests\assert_true;
use function WYSiteIWYG\Tests\make_site;
use function WYSiteIWYG\Tests\test;

function fake_wordpress_tree(string $root): void
{
    $page = '<!doctype html><html><head><title>Stray</title></head><body><p>x</p></body></html>';
    foreach (['wp-admin/help', 'wp-includes/html', 'wp-content/themes/t', 'node_modules/pkg', 'vendor/lib', 'cgi-bin'] as $dir) {
        mkdir($root . '/' . $dir, 0775, true);
        file_put_contents($root . '/' . $dir . '/stray.html', $page);
        file_put_contents($root . '/' . $dir . '/managed.html', "<!doctype html><html><head><title>M</title></head><body>\n<!-- WYSITE:BEGIN name=\"c\" type=\"page\" label=\"C\" -->\n<p>x</p>\n<!-- WYSITE:END name=\"c\" -->\n</body></html>");
    }
    file_put_contents($root . '/wp-config.php', '<?php // fake');
    file_put_contents($root . '/about.html', $page);
}

test('INST-2: site type is detected as WordPress, static or empty', function (): void {
    $site = make_site();
    assert_same(SiteType::EMPTY, SiteType::detect($site['root']));
    file_put_contents($site['root'] . '/index.html', '<html></html>');
    assert_same(SiteType::STATIC_HTML, SiteType::detect($site['root']));
    $wp = make_site();
    mkdir($wp['root'] . '/wp-content');
    assert_same(SiteType::WORDPRESS, SiteType::detect($wp['root']));
    $config = make_site();
    file_put_contents($config['root'] . '/wp-config.php', '<?php');
    assert_same(SiteType::WORDPRESS, SiteType::detect($config['root']));
    assert_contains('WordPress', SiteType::welcome(SiteType::WORDPRESS));
});

test('INST-2: WordPress, dependency and server-script folders are never scanned', function (): void {
    $site = make_site();
    fake_wordpress_tree($site['root']);
    $candidates = array_column($site['repository']->listImportCandidates(true), 'path');
    assert_same(['about.html'], $candidates, 'only the real root page is a candidate');
    assert_same([], array_column($site['repository']->listPages(), 'path'), 'managed-looking files inside skipped folders are not pages');

    $report = new \WYSiteIWYG\SiteReport($site['root'], $site['repository']);
    assert_same(['about.html'], $report->pagePaths());

    $media = new \WYSiteIWYG\MediaLibrary($site['root'], $site['edit']);
    mkdir($site['root'] . '/assets/uploads', 0775, true);
    file_put_contents($site['root'] . '/assets/uploads/pic.png', 'x');
    file_put_contents($site['root'] . '/wp-content/themes/t/page.html', '<img src="assets/uploads/pic.png">');
    file_put_contents($site['root'] . '/about.html', '<p>no images</p>');
    $items = $media->list()['items'];
    $pic = array_values(array_filter($items, static fn(array $item): bool => $item['path'] === 'assets/uploads/pic.png'));
    assert_same(1, count($pic));
    assert_same(0, $pic[0]['uses'], 'references from skipped folders do not count as usage');
});

test('INST-2: the detected type and storage probe are stored, and the first-run target lives in one helper', function (): void {
    $site = make_site();
    assert_same('', SiteType::load($site['edit'])['type']);
    SiteType::store($site['edit'], SiteType::WORDPRESS);
    assert_same(SiteType::WORDPRESS, SiteType::load($site['edit'])['type']);
    assert_false(SiteType::load($site['edit'])['storage_exposed']);

    SiteType::recordStorageProbe($site['edit'], [['status' => 'warn', 'label' => 'Private storage', 'detail' => 'unreachable']]);
    assert_false(SiteType::load($site['edit'])['storage_exposed'], 'an unreachable probe does not flag');
    SiteType::recordStorageProbe($site['edit'], [['status' => 'fail', 'label' => 'Private storage', 'detail' => 'readable']]);
    $state = SiteType::load($site['edit']);
    assert_true($state['storage_exposed']);
    assert_same(SiteType::WORDPRESS, $state['type'], 'recording a probe keeps the type');
    SiteType::recordStorageProbe($site['edit'], [['status' => 'pass', 'label' => 'Private storage', 'detail' => 'ok']]);
    assert_false(SiteType::load($site['edit'])['storage_exposed'], 'a passing re-check clears the warning');

    require_once dirname(__DIR__) . '/src/Dashboard.php';
    assert_contains('action=migrate&step=1&type=wordpress', \WYSiteIWYG\Dashboard::firstRunUrl('/edit', SiteType::WORDPRESS));
});
