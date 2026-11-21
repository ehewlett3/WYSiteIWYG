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
 * $options: 'wp' (fake_wordpress options), 'max_pages' (default 700),
 * 'stop_after' ('crawl'|'analyze'|'theme'|'convert', default 'convert'),
 * 'clean_markup' (bool).
 *
 * @return array<string, mixed> site (make_site()) plus wp, importer, crawl, map, analysis, themeId, result, peak_mb
 */
function migrate_fake_site(array $options = []): array
{
    $stop = (string) ($options['stop_after'] ?? 'convert');
    $site = make_site();
    $wp = fake_wordpress((array) ($options['wp'] ?? []));
    $importer = new ExternalSiteImporter($site['root'], $site['edit']);
    $importer->setTransport($wp['transport']);
    $out = $site + ['wp' => $wp, 'importer' => $importer];

    $jobId = $importer->startImportJob($wp['url'], (int) ($options['max_pages'] ?? 700), false, false);
    do {
        $step = $importer->runImportJob($jobId, 0);
    } while (!$step['done']);
    $out['crawl'] = $step['result'];
    if ($stop === 'crawl') {
        return $out;
    }

    $map = new ImportMap($site['root'], $site['edit'], $site['repository'], $site['generator'], $importer);
    $out['map'] = $map;
    $out['analysis'] = $map->analyze();
    if ($stop === 'analyze') {
        return $out + ['peak_mb' => memory_get_peak_usage(true) / 1048576];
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

test('TEST-0: the fake WordPress fixture crawls and exposes its routes', function (): void {
    $run = migrate_fake_site(['wp' => ['posts' => 5, 'pages' => 2], 'stop_after' => 'crawl']);
    assert_true(count($run['crawl']['saved']) >= 8, 'home, blog, category, pages and posts are saved');
    assert_true(count($run['wp']['log']) > 0);
    assert_true(isset($run['wp']['routes']['example.com/2023/05/post-1/']));
});
