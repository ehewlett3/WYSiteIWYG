<?php
declare(strict_types=1);

use function WYSiteIWYG\Tests\assert_same;
use function WYSiteIWYG\Tests\assert_true;
use function WYSiteIWYG\Tests\make_site;
use function WYSiteIWYG\Tests\test;

test('FIX-3: counting staged pages does not read their contents', function (): void {
    $site = make_site();
    $importer = new \WYSiteIWYG\ExternalSiteImporter($site['root'], $site['edit']);
    $dir = $importer->stagingPath() . '/sub';
    mkdir($dir, 0775, true);
    $body = str_repeat('x', 20000);
    for ($i = 0; $i < 2000; $i++) {
        file_put_contents($dir . '/p' . $i . '.html', $body);
    }
    gc_collect_cycles();
    $before = memory_get_usage();
    $count = $importer->stagedPageCount();
    $paths = $importer->stagedPagePaths();
    $held = memory_get_usage() - $before;
    assert_same(2000, $count);
    assert_same('sub/p0.html', $paths[0]);
    assert_true($held < 5 * 1024 * 1024, 'count must not hold 40 MB of page bodies (held ' . $held . ')');
    assert_same($body, $importer->importedPageHtml($paths[5]));
});
