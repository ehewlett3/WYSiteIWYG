<?php
declare(strict_types=1);

use WYSiteIWYG\ExternalSiteImporter;
use WYSiteIWYG\ImportMap;
use WYSiteIWYG\ThemeImporter;
use function WYSiteIWYG\Tests\assert_contains;
use function WYSiteIWYG\Tests\assert_same;
use function WYSiteIWYG\Tests\assert_true;
use function WYSiteIWYG\Tests\fake_wordpress;
use function WYSiteIWYG\Tests\make_site;
use function WYSiteIWYG\Tests\test;

require_once __DIR__ . '/fixtures/fake_wordpress.php';

/**
 * Run the migration against a fake WordPress site on a scratch site:
 * crawl -> Import map analyse -> theme -> apply -> convert.
 *
 * $options: 'wp' (fake_wordpress options), 'max_pages' (default 500), 'crawl_runs' (default 1),
 * 'stop_after' ('crawl'|'analyze'|'theme'|'convert', default 'convert'),
 * 'job_options' (startImportJob options: known_urls, seed_sitemaps), 'keep_scripts' (default false), 'image_variants' ('largest'|'all'), 'prepare' (callable receiving the fake_wordpress() array), 'clean_markup' (bool).
 *
 * @return array<string, mixed> site (make_site()) plus wp, importer, crawl, map, analysis, themeId, result, peak_mb
 */
function migrate_fake_site(array $options = []): array
{
    $stop = (string) ($options['stop_after'] ?? 'convert');
    $site = make_site();
    $wp = fake_wordpress((array) ($options['wp'] ?? []));
    if (isset($options['prepare'])) {
        ($options['prepare'])($wp); // adjust routes before the crawl
    }
    $importer = new ExternalSiteImporter($site['root'], $site['edit']);
    $importer->setTransport($wp['transport']);
    $importer->setImageVariants((string) ($options['image_variants'] ?? 'largest'));
    $out = $site + ['wp' => $wp, 'importer' => $importer];

    // The importer caps one run at 500 pages; further runs pick up the rest.
    for ($run = 0; $run < (int) ($options['crawl_runs'] ?? 1); $run++) {
        $jobId = $importer->startImportJob($wp['url'], (int) ($options['max_pages'] ?? 500), false, (bool) ($options['keep_scripts'] ?? false), (array) ($options['job_options'] ?? []));
        do {
            $step = $importer->runImportJob($jobId, 0);
        } while (!$step['done']);
        $out['crawl'] = $step['result'];
        $out['job'] = $jobId;
    }
    if ($stop === 'crawl') {
        return $out;
    }

    $map = new ImportMap($site['root'], $site['edit'], $site['repository'], $site['generator'], $importer);
    $out['map'] = $map;
    $out['analysis'] = $map->analyze();
    if ($stop === 'analyze') {
        return $out + ['peak_mb' => memory_get_peak_usage(true) / 1048576];
    }

    if ($options['identity'] ?? true) {
        $out['identity_result'] = $map->applyIdentity($site['settings'], array_keys((array) ($out['analysis']['identity'] ?? [])));
    }
    $out['themeId'] = (new ThemeImporter($site['root'], $importer, $site['themes']))->importFromPages('Example', $map->themeSources(), ['rights_confirmed' => true]);
    $site['generator']->applyTheme($out['themeId']);
    if (($menuHtml = $map->menuHtml()) !== null) {
        $site['generator']->syncMenu($site['generator']->normalizeMenuHtml($menuHtml));
    }
    if ($stop === 'theme') {
        return $out + ['peak_mb' => memory_get_peak_usage(true) / 1048576];
    }

    $out['result'] = $map->convertPages((bool) ($options['clean_markup'] ?? false));
    $out['peak_mb'] = memory_get_peak_usage(true) / 1048576;

    return $out;
}

test('THM-1: the site identity is read from the pages and saved to Site settings', function (): void {
    $run = migrate_fake_site(['wp' => ['posts' => 6, 'pages' => 3, 'shortlinks' => false]]);
    $identity = $run['analysis']['identity'];
    assert_same('Example Parish', $identity['site_name']['value']);
    assert_same('Prayer and community', $identity['tagline']['value']);
    assert_same('en-US', $identity['language']['value']);
    assert_contains('assets/imported/example.com/wp-content/uploads/2020/01/logo.png', $identity['logo']['value']);
    assert_contains('favicon.png', $identity['favicon']['value']);
    assert_contains('Example Parish', $identity['footer_html']['value']);
    assert_true(!str_contains($identity['footer_html']['value'], '<footer'), 'only the footer content is offered');
    assert_true(isset($run['analysis']['sidebar']), 'the sidebar is reported');
    assert_same('Example Parish', $run['settings']->get('site_name'));
    assert_same('en-US', $run['settings']->get('language'));
    assert_true(str_contains((string) $run['settings']->get('footer_html'), 'Example Parish'));
    $post = (string) file_get_contents($run['root'] . '/2023/05/post-1/index.html');
    assert_true(preg_match('#<title>[^<]*\| Example Parish</title>#', $post) === 1, 'converted page title ends with the site name: ' . (preg_match('#<title>[^<]*</title>#', $post, $m) ? $m[0] : 'none'));
});

test('THM-1: a site name the owner already set is kept, and the title suffix is the fallback', function (): void {
    $run = migrate_fake_site(['wp' => ['posts' => 4, 'pages' => 2, 'shortlinks' => false], 'stop_after' => 'analyze', 'identity' => false, 'prepare' => static function (array $wp): void {
        foreach ($wp['routes']->getArrayCopy() as $key => $route) {
            if (is_array($route) && str_contains((string) $route[1], 'og:site_name')) {
                $wp['routes'][$key] = [$route[0], str_replace('<meta property="og:site_name" content="Example Parish">', '', $route[1])];
            }
        }
    }]);
    assert_same('Example Parish', $run['analysis']['identity']['site_name']['value']);
    assert_contains('title', $run['analysis']['identity']['site_name']['source']);
    $run['settings']->update(['site_name' => 'My Own Name']);
    $result = $run['map']->applyIdentity($run['settings'], ['site_name', 'tagline']);
    assert_same('kept', $result['site_name']);
    assert_same('saved', $result['tagline']);
    assert_same('My Own Name', $run['settings']->get('site_name'));
});

test('THM-2: the content class inventory counts classes and tags inside the content', function (): void {
    $run = migrate_fake_site(['wp' => ['posts' => 4, 'pages' => 3, 'blocks' => true, 'shortlinks' => false], 'stop_after' => 'analyze']);
    $inventory = $run['analysis']['inventory'];
    assert_same(3, $inventory['classes']['wp-block-columns']);
    assert_same(3, $inventory['classes']['wp-block-cover']);
    assert_true(isset($inventory['tags']['iframe'], $inventory['tags']['table']));
    assert_same($inventory, $run['map']->load()['inventory'], 'stored with the Import map');
    $css = (string) file_get_contents(dirname(__DIR__) . '/assets/content-compat.css');
    foreach (['wp-block-columns', 'wp-block-gallery', 'wp-block-buttons', 'wp-block-cover', 'wp-block-media-text', 'wp-block-table', 'wp-block-embed__wrapper', 'wp-block-separator', 'alignleft', 'wp-caption'] as $class) {
        assert_contains($class, $css, 'compat CSS covers ' . $class);
    }
    assert_true(!str_contains($css, 'background: currentColor'), 'buttons keep readable text');
});

test('THM-2: a content region picked for one page is used when converting', function (): void {
    $run = migrate_fake_site(['wp' => ['posts' => 2, 'pages' => 3, 'blocks' => true, 'shortlinks' => false], 'stop_after' => 'analyze']);
    $clusterId = '';
    foreach ($run['analysis']['clusters'] as $cluster) {
        if (in_array('page-2/index.html', $cluster['pages'], true)) {
            $clusterId = (string) $cluster['id'];
        }
    }
    $cluster = $run['map']->setOverride($clusterId, 'page-2/index.html', '.special-area');
    assert_same('.special-area', $cluster['overrides']['page-2/index.html']);
    $threw = false;
    try {
        $run['map']->setOverride($clusterId, 'page-2/index.html', 'p');
    } catch (\RuntimeException) {
        $threw = true;
    }
    assert_true($threw, 'a selector that matches several places is refused');
    $again = $run['map']->analyze();
    $kept = array_merge(...array_map(static fn(array $c): array => (array) ($c['overrides'] ?? []), $again['clusters']));
    assert_same(['page-2/index.html' => '.special-area'], $kept, 'kept when the site is analysed again');
    $out = $run['map']->convertPages();
    assert_same([], $out['failed']);
    $picked = (string) file_get_contents($run['root'] . '/page-2/index.html');
    assert_contains('Only this', $picked);
    preg_match('/WYSITE:BEGIN name="page-content".*?WYSITE:END name="page-content"/s', $picked, $block);
    assert_true(isset($block[0]) && !str_contains($block[0], 'Page body 2'), 'only the picked region became the content');
    assert_contains('Page body 3', (string) file_get_contents($run['root'] . '/page-3/index.html'));
});

test('TEST-0: the fake WordPress fixture crawls and exposes its routes', function (): void {
    $run = migrate_fake_site(['wp' => ['posts' => 5, 'pages' => 2], 'stop_after' => 'crawl']);
    assert_true(count($run['crawl']['saved']) >= 8, 'home, blog, category, pages and posts are saved');
    assert_true(count($run['wp']['log']) > 0);
    assert_true(isset($run['wp']['routes']['example.com/2023/05/post-1/']));
});

test('FIX-1: a /blog/ page on the source becomes the generated blog index', function (): void {
    $run = migrate_fake_site(['wp' => ['posts' => 8, 'pages' => 3, 'shortlinks' => false]]);
    $root = $run['root'];
    $result = $run['result'];
    assert_same([], $result['failed']);
    assert_same([], $result['tag_conflicts']);
    assert_true($result['converted'] >= 11, 'pages, posts and the home page converted');
    assert_true(in_array('blog/index.html', $result['skipped'], true), 'the source /blog/ page is skipped');
    $blog = (string) file_get_contents($root . '/blog/index.html');
    assert_contains('generated="tag-index"', $blog, 'the generated index owns /blog/');
    foreach (range(1, 8) as $n) {
        assert_contains('2023/05/post-' . $n . '/', $blog, 'index lists post ' . $n);
    }
    assert_true(is_file($root . '/blog/feed.xml'), 'feed exists');
    assert_same([], $run['repository']->listImportCandidates(), 'no unmanaged page remains');
});

test('FIX-1: a folder page that is only a list of posts is treated as an archive', function (): void {
    $run = migrate_fake_site(['wp' => ['posts' => 8, 'pages' => 2, 'blog_page' => false, 'shortlinks' => false], 'prepare' => static function (array $wp): void {
        $home = $wp['routes']['example.com/'];
        $wp['routes']['example.com/'] = [$home[0], str_replace('Welcome home', '<a href="https://example.com/news/">News</a>', $home[1])];
        $category = $wp['routes']['example.com/category/news/'];
        $wp['routes']['example.com/news/'] = $category;
    }]);
    $kinds = [];
    foreach ($run['analysis']['clusters'] as $cluster) {
        foreach ($cluster['pages'] as $path) {
            $kinds[$path] = $cluster['kind'];
        }
    }
    assert_same('blog', $kinds['news/index.html'] ?? null);
    assert_true(!is_file($run['root'] . '/news/index.html'), 'the archive is not published as a raw page');
    assert_same([], $run['repository']->listImportCandidates());
});

test('FIX-2: a 620-page source is analysed in full and every page is accounted for', function (): void {
    $run = migrate_fake_site(['wp' => ['posts' => 600, 'pages' => 20, 'srcset' => 1, 'shortlinks' => false], 'crawl_runs' => 2]);
    $analysis = $run['analysis'];
    assert_true($analysis['pages_total'] >= 620, 'pages_total ' . $analysis['pages_total']);
    $byKind = [];
    foreach ($analysis['clusters'] as $cluster) {
        $byKind[$cluster['kind']] = $cluster;
    }
    foreach (['home', 'page', 'blog-post'] as $kind) {
        assert_true(isset($byKind[$kind]), 'layout ' . $kind);
    }
    assert_same(600, $byKind['blog-post']['roles']['blog-post-content']['matches']['1'], 'selector counted on every post, not a sample');
    assert_true($run['peak_mb'] < 128, 'peak memory ' . round($run['peak_mb']) . ' MB');

    $r = $run['result'];
    assert_same([], $r['failed']);
    assert_same([], $r['needs_attention']);
    assert_same($analysis['pages_total'], $r['converted'] + count($r['skipped']), 'every page is converted or skipped');
    assert_same(count($r['skipped']), count($r['skipped_reasons']), 'each skipped page has a reason');
    assert_same([], $run['repository']->listImportCandidates(), 'no unmanaged page remains');
    assert_same([], $run['importer']->stagedPages(), 'staging is empty');
    assert_true(is_file($run['root'] . '/blog/feed.xml'));
});

test('FIX-4: ?p=N shortlinks leave no stub files and no unmanaged pages', function (): void {
    $run = migrate_fake_site(['wp' => ['posts' => 8, 'pages' => 3, 'shortlinks' => true]]);
    assert_same([], $run['result']['failed']);
    assert_same([], glob($run['root'] . '/index-p-*.html') ?: [], 'no index-p-* stubs');
    assert_same([], $run['repository']->listImportCandidates(), 'no unmanaged page remains');
    assert_true(count($run['importer']->queryRedirects()) >= 8, 'the redirect map covers the ?p=N aliases');
});

/** @return string[] saved .js files under the scratch site's assets */
function saved_js_files(string $root): array
{
    $found = [];
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/assets', FilesystemIterator::SKIP_DOTS)) as $file) {
        if (strtolower($file->getExtension()) === 'js') {
            $found[] = $file->getPathname();
        }
    }
    return $found;
}

test('IMP-2: scripts that will be stripped are not downloaded; kept scripts are', function (): void {
    $off = migrate_fake_site(['wp' => ['posts' => 3, 'pages' => 1, 'shortlinks' => false], 'stop_after' => 'crawl']);
    assert_same([], saved_js_files($off['root']), 'no .js saved with scripts off');
    assert_same([], array_values(array_filter($off['wp']['log']->getArrayCopy(), static fn(string $u): bool => str_contains($u, '.js'))), 'no .js requested');
    $on = migrate_fake_site(['wp' => ['posts' => 3, 'pages' => 1, 'shortlinks' => false], 'stop_after' => 'crawl', 'keep_scripts' => true]);
    assert_true(count(saved_js_files($on['root'])) >= 4, 'scripts saved with scripts on');
});

/** @return string[] files under $dir (recursively) with one of $extensions */
function files_with_extension(string $dir, array $extensions): array
{
    $found = [];
    if (!is_dir($dir)) {
        return $found;
    }
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS)) as $file) {
        if (in_array(strtolower($file->getExtension()), $extensions, true)) {
            $found[] = $file->getPathname();
        }
    }
    return $found;
}

test('IMP-1: one file per image, every img resolves locally, a re-run downloads nothing', function (): void {
    $run = migrate_fake_site(['wp' => ['posts' => 40, 'pages' => 2, 'shortlinks' => false], 'stop_after' => 'crawl']);
    $importer = $run['importer'];
    assert_same(40, count(files_with_extension($run['root'] . '/assets', ['jpg'])), 'one JPEG per photo');
    $checked = 0;
    foreach ($importer->stagedPagePaths() as $path) {
        $html = $importer->importedPageHtml($path);
        assert_true(!str_contains($html, 'srcset='), 'no srcset left in ' . $path);
        if (preg_match_all('/<img\b[^>]*\bsrc="([^"]+)"/i', $html, $m)) {
            foreach ($m[1] as $src) {
                assert_true(!preg_match('#^https?://#', $src), 'img resolves locally: ' . $src);
                $checked++;
            }
        }
    }
    assert_true($checked >= 40, 'checked ' . $checked . ' images');

    // Size variants are aliases of the kept file in the asset index.
    $canon = new \WYSiteIWYG\UrlCanonicalizer(['example.com'], [], true);
    assert_true($importer->assetIndex()->lookup($canon->asset('https://example.com/wp-content/uploads/2023/05/photo-1-300x200.jpg')) !== null, 'a size variant resolves through the asset index');

    $before = count($run['wp']['log']);
    $again = new ExternalSiteImporter($run['root'], $run['edit']);
    $again->setTransport($run['wp']['transport']);
    $job = $again->startImportJob($run['wp']['url'], 0, false, false);
    do {
        $step = $again->runImportJob($job, 0);
    } while (!$step['done']);
    $images = array_filter(array_slice($run['wp']['log']->getArrayCopy(), $before), static fn(string $u): bool => (bool) preg_match('/\.(jpe?g|png)(\?|$)/', $u));
    assert_same([], array_values($images), 'the re-run downloads no image');
});

test('IMP-1: the "all" setting keeps every size', function (): void {
    $run = migrate_fake_site(['wp' => ['posts' => 3, 'pages' => 1, 'shortlinks' => false], 'stop_after' => 'crawl', 'image_variants' => 'all']);
    assert_same(15, count(files_with_extension($run['root'] . '/assets', ['jpg'])), 'five sizes per photo');
});

test('IMP-1: a missing original falls back to the widest listed size without reporting a failure', function (): void {
    $run = migrate_fake_site(['wp' => ['posts' => 5, 'pages' => 1, 'shortlinks' => false, 'srcset' => 2], 'stop_after' => 'crawl']);
    assert_same(5, count(files_with_extension($run['root'] . '/assets', ['jpg'])), 'one JPEG per photo');
    assert_same([], $run['crawl']['assets_failed'], 'the probe for the original is not reported');
});

/** Add sitemap routes (robots.txt + a nested index) listing every post and page of the fixture. */
function add_fake_sitemaps(array $wp, string $robots = 'sitemap_index.xml'): void
{
    $site = 'https://example.com';
    $urls = [];
    foreach ($wp['routes']->getArrayCopy() as $key => $_) {
        if (preg_match('#^example\.com/(2023/05/post-\d+/|about/|page-\d+/)$#', (string) $key)) {
            $urls[] = $site . '/' . substr((string) $key, strlen('example.com/'));
        }
    }
    $set = static fn(array $list): string => '<?xml version="1.0" encoding="UTF-8"?><urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">'
        . implode('', array_map(static fn(string $u): string => '<url><loc>' . htmlspecialchars($u) . '</loc></url>', $list)) . '</urlset>';
    $chunks = array_chunk($urls, 300);
    $children = [];
    foreach ($chunks as $i => $chunk) {
        $wp['routes']['example.com/wp-sitemap-posts-' . $i . '.xml'] = ['application/xml', $set($chunk)];
        $children[] = $site . '/wp-sitemap-posts-' . $i . '.xml';
    }
    // A nested index and an off-site entry that must be ignored.
    $wp['routes']['example.com/sitemap_index.xml'] = ['application/xml', '<?xml version="1.0"?><sitemapindex xmlns="http://www.sitemaps.org/schemas/sitemap/0.9"><sitemap><loc>' . $site . '/inner-index.xml</loc></sitemap><sitemap><loc>https://elsewhere.test/sitemap.xml</loc></sitemap></sitemapindex>'];
    $wp['routes']['example.com/inner-index.xml'] = ['application/xml', '<?xml version="1.0"?><sitemapindex xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">' . implode('', array_map(static fn(string $u): string => '<sitemap><loc>' . $u . '</loc></sitemap>', $children)) . '</sitemapindex>'];
    $wp['routes']['example.com/robots.txt'] = ['text/plain', "User-agent: *\nDisallow: /wp-admin/\nSitemap: " . $site . '/' . $robots . "\n"];
}

test('IMP-7: the 620-page fixture imports in one job from its sitemaps, with no page limit', function (): void {
    $run = migrate_fake_site([
        'wp' => ['posts' => 600, 'pages' => 20, 'srcset' => 1, 'shortlinks' => false],
        'max_pages' => 0,
        'stop_after' => 'crawl',
        'prepare' => static function (array $wp): void {
            add_fake_sitemaps($wp);
            // Make the pages reachable only through the sitemap: the home page links to nothing.
            $home = $wp['routes']['example.com/'];
            $wp['routes']['example.com/'] = [$home[0], '<html><body><p>Welcome</p></body></html>'];
        },
    ]);
    $crawl = $run['crawl'];
    assert_same([], $crawl['limit_skipped'], 'nothing skipped by a limit');
    assert_true(count($crawl['saved']) >= 620, 'pages saved in one job: ' . count($crawl['saved']));
    assert_same([], $crawl['failed']);
    $inventory = $run['importer']->importJobInventory($run['job']);
    assert_same(0, $inventory['counts']['queued'] + $inventory['counts']['failed']);
    assert_true($inventory['counts']['fetched'] >= 620, 'inventory records fetched pages: ' . $inventory['counts']['fetched']);
    $statuses = array_column($inventory['sitemaps'], 'status');
    assert_true(in_array('fetched', $statuses, true) && in_array('skipped', $statuses, true), 'fetched sitemaps and skipped (off-site / missing) ones are listed');
    assert_true(!isset($inventory['sitemaps']['https://elsewhere.test/sitemap.xml']) || $inventory['sitemaps']['https://elsewhere.test/sitemap.xml']['status'] === 'skipped', 'off-site sitemap is never fetched');
    foreach ($run['wp']['log'] as $requested) {
        assert_true(!str_contains((string) $requested, 'elsewhere.test'), 'no request left the source site');
    }
});

test('IMP-7: known pages are queued first and every outcome is recorded', function (): void {
    $run = migrate_fake_site([
        'wp' => ['posts' => 2, 'pages' => 1, 'shortlinks' => false],
        'stop_after' => 'crawl',
        'job_options' => ['known_urls' => "https://example.com/hidden/\n/hidden-two/\nhttps://example.com/gone/\nhttps://other.example.org/x/\nnot a url\n# comment\n"],
        'max_pages' => 4,
        'prepare' => static function (array $wp): void {
            foreach (['hidden', 'hidden-two'] as $slug) {
                $wp['routes']['example.com/' . $slug . '/'] = ['text/html', '<!doctype html><html><head><title>' . $slug . '</title></head><body><h1>' . $slug . '</h1></body></html>'];
            }
        },
    ]);
    $rows = [];
    foreach ($run['importer']->importJobInventory($run['job'])['pages'] as $row) {
        $rows[$row['url']] = $row;
    }
    assert_same('fetched', $rows['https://example.com/hidden/']['status']);
    assert_same('fetched', $rows['https://example.com/hidden-two/']['status'], 'a relative line resolves against the site');
    assert_same('failed', $rows['https://example.com/gone/']['status']);
    assert_contains('404', $rows['https://example.com/gone/']['reason']);
    assert_same('skipped', $rows['https://other.example.org/x/']['status']);
    assert_same('skipped', $rows['not a url']['status']);
    assert_true(in_array('hidden/index.html', $run['crawl']['saved'], true), 'known pages beat the page limit');
});

test('PERF-1: converting a large site is not quadratic', function (): void {
    $run = migrate_fake_site(['wp' => ['posts' => 150, 'pages' => 5, 'srcset' => 1, 'shortlinks' => false], 'max_pages' => 0, 'stop_after' => 'theme']);
    $started = microtime(true);
    $result = $run['map']->convertPages(false);
    $elapsed = microtime(true) - $started;
    assert_same([], $result['failed']);
    assert_true($elapsed < 10, 'converted ' . $result['converted'] . ' pages in ' . round($elapsed, 1) . ' s');
    assert_same(7, $run['generator']->bulk(static fn(): int => 3 + $run['generator']->bulk(static fn(): int => 4)), 'bulk scopes nest and return the callback value');
});
