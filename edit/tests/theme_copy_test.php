<?php
declare(strict_types=1);

use WYSiteIWYG\ExternalSiteImporter;
use WYSiteIWYG\ThemeCopier;
use WYSiteIWYG\ThemeImporter;
use function WYSiteIWYG\Tests\assert_contains;
use function WYSiteIWYG\Tests\assert_same;
use function WYSiteIWYG\Tests\assert_throws;
use function WYSiteIWYG\Tests\assert_true;
use function WYSiteIWYG\Tests\fake_wordpress;
use function WYSiteIWYG\Tests\make_site;
use function WYSiteIWYG\Tests\test;

require_once __DIR__ . '/fixtures/fake_wordpress.php';

function theme_copy_setup(array $wpOptions = []): array
{
    $site = make_site();
    $wp = fake_wordpress($wpOptions + ['posts' => 6, 'pages' => 3]);
    $importer = new ExternalSiteImporter($site['root'], $site['edit']);
    $importer->setTransport($wp['transport']);
    $copier = new ThemeCopier($importer, new ThemeImporter($site['root'], $importer, $site['themes']), $site['themes']);

    return $site + ['wp' => $wp, 'importer' => $importer, 'copier' => $copier];
}

test('THM-4: links are chosen for variety: blog index, post, deep page, shallow page', function (): void {
    $run = theme_copy_setup();
    $links = $run['copier']->pickLinks($run['wp']['url'], $run['wp']['routes']['example.com/'][1]);
    $kinds = array_column($links, 'kind');
    assert_true(count($links) <= 4);
    assert_true(in_array('blog', $kinds, true), 'the blog index is picked');
    assert_true(in_array('blog-post', $kinds, true), 'a post is picked');
    assert_true(in_array('page', $kinds, true), 'a page is picked');
    foreach ($links as $link) {
        assert_contains('https://example.com/', $link['url'], 'same site only');
    }
});

test('THM-4: copying a site builds a self-contained theme through the guarded fetch path', function (): void {
    $run = theme_copy_setup();
    $result = $run['copier']->copy($run['wp']['url'], 'Copied', true);
    $id = $result['theme'];
    assert_true(count($run['wp']['log']) <= 40, 'a handful of pages and their assets, not a crawl');
    assert_true(in_array('page', $result['kinds'], true) || in_array('home', $result['kinds'], true));
    $run['themes']->assertThemeIsValid($id);
    $page = (string) file_get_contents($run['edit'] . '/themes/' . $id . '/page.html');
    assert_contains('{{THEME_ASSET_BASE}}example.com/wp-content/themes/twentytwenty/style.css', $page);
    assert_true(!str_contains($page, 'https://example.com/wp-content'), 'no live references to the source');
    $meta = $run['themes']->meta($id);
    assert_same('https://example.com/', $meta['source']['url']);
    assert_true(isset($meta['copy_report']['weak']));
    // It renders on the owner's own pages.
    $path = $run['generator']->createPage('Contact', 'contact');
    $html = $run['generator']->renderPageForTheme($path, $id, 'assets/theme/' . $id . '/style.css');
    assert_contains('Contact', $html);
});

test('THM-4: the rights confirmation is required and nothing is fetched without it', function (): void {
    $run = theme_copy_setup();
    $before = count($run['themes']->listThemes());
    assert_throws(fn() => $run['copier']->copy($run['wp']['url'], 'X', false), 'right to reuse');
    assert_same($before, count($run['themes']->listThemes()));
    assert_same(0, count($run['wp']['log']), 'nothing fetched');
});

test('THM-4: a layout whose regions cannot be found is reported as weak', function (): void {
    $run = theme_copy_setup();
    $run['wp']['routes']['example.com/blog/'] = ['text/html', '<!doctype html><html><head><title>Blog</title></head><body><p>Nothing here</p></body></html>'];
    $result = $run['copier']->copy($run['wp']['url'], 'Copied', true);
    assert_true($result['weak'] !== [], 'the blog index could not be read');
    foreach ($result['weak'] as $weak) {
        assert_true($weak['confidence'] < ThemeCopier::WEAK);
        assert_contains('https://example.com/', $weak['url']);
    }
    assert_true(in_array('page', $result['kinds'], true) || in_array('home', $result['kinds'], true));
});
