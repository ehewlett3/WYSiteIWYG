<?php
declare(strict_types=1);

use function WYSiteIWYG\Tests\assert_contains;
use function WYSiteIWYG\Tests\assert_same;
use function WYSiteIWYG\Tests\assert_true;
use function WYSiteIWYG\Tests\test;

// migrate_fake_site() comes from migration_test.php, migrate_app()/migrate_get() from migrate_test.php.

test('THM-6: the four-up picks real pages of each kind and skips kinds the site lacks', function (): void {
    $pages = [
        ['path' => 'about.html', 'kind' => 'page'],
        ['path' => 'old.html', 'kind' => 'page', 'exclude_template' => true],
        ['path' => 'index.html', 'kind' => 'home'],
        ['path' => 'blog/p/page-2.html', 'kind' => 'blog', 'paged' => '2'],
        ['path' => 'blog/a.html', 'kind' => 'blog-post'],
    ];
    $picked = \WYSiteIWYG\ThemePreview::pick($pages);
    assert_same(['home', 'page', 'blog-post'], array_keys($picked), 'fixed order; no blog index on this site');
    assert_same('about.html', $picked['page']['path']);
});

test('THM-4/THM-6: the Themes page and Migrate step 4 show the copy form and the four-up preview', function (): void {
    $run = migrate_fake_site(['wp' => ['posts' => 4, 'pages' => 2, 'shortlinks' => false], 'stop_after' => 'convert']);
    $app = migrate_app($run);
    try {
        $copied = $run['themes']->listThemes()[0]['id'];
        $themes = migrate_get($app, 'themes', ['fourup' => $copied]);
        assert_contains('action=theme-copy', $themes);
        assert_contains('name="rights_confirmed"', $themes);
        assert_contains('Preview on 4 pages', $themes);
        assert_contains('action=preview&amp;theme=' . $copied . '&amp;path=', $themes);
        assert_contains('wysite-fourup__frame', $themes);
        assert_true(preg_match('/<script(?![^>]*\bsrc=)/i', $themes) === 0, 'no inline script');

        $step = migrate_get($app, 'migrate', ['step' => '4']);
        assert_contains('action=theme-copy', $step);
        assert_contains('name="return" value="migrate"', $step);
        assert_contains('wysite-fourup__frame', $step, 'the four-up of the current theme');
    } finally {
        migrate_done($app);
    }
});
