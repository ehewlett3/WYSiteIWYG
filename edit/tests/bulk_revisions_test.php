<?php
declare(strict_types=1);

use function WYSiteIWYG\Tests\assert_same;
use function WYSiteIWYG\Tests\make_site;
use function WYSiteIWYG\Tests\test;

test('IMP-4: bulk operations leave no revisions; single saves still do', function (): void {
    $site = make_site();
    $fs = \WYSiteIWYG\Filesystem::class;
    $path = $site['generator']->createPage('About', 'about');
    $revs = $site['revisions'];

    $importer = new \WYSiteIWYG\ExternalSiteImporter($site['root'], $site['edit']);
    mkdir($importer->stagingPath(), 0775, true);
    file_put_contents($importer->stagingPath() . '/old.html', '<p>one</p>');
    $importer->publishStaged();
    file_put_contents($importer->stagingPath() . '/old.html', '<p>two</p>');
    $importer->publishStaged();
    assert_same(0, count($revs->list('old.html')), 'raw crawled pages are never snapshotted');

    $site['generator']->applyTheme($site['themes']->currentThemeId());
    $site['generator']->rebuildAllPages();
    assert_same(0, count($revs->list($path)));

    try {
        $fs::withoutRevisions(function () use ($fs): void {
            $fs::withoutRevisions(fn() => null);
            throw new \RuntimeException('boom');
        });
    } catch (\RuntimeException) {
    }
    $site['repository']->updateBlock($path, 'page-content', '<p>Changed</p>');
    assert_same(1, count($revs->list($path)), 'pause state is restored after a throw');
});

test('IMP-4: search and replace apply takes no per-page revisions', function (): void {
    $site = make_site();
    $path = $site['generator']->createPage('About', 'about');
    $site['repository']->updateBlock($path, 'page-content', '<p>apple pie</p>');
    $before = count($site['revisions']->list($path));
    $search = new \WYSiteIWYG\SearchReplace($site['repository'], $site['generator']);
    $search->run(['find' => 'apple', 'replace' => 'pear', 'text' => true], true);
    assert_same($before, count($site['revisions']->list($path)));
});
