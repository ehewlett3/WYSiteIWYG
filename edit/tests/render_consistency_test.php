<?php
declare(strict_types=1);

use function WYSiteIWYG\Tests\assert_same;
use function WYSiteIWYG\Tests\test;

// migrate_fake_site() is defined in migration_test.php (loaded by run.php).

test('THM-3: re-applying a theme derived from the site leaves one page-content marker pair', function (): void {
    $run = migrate_fake_site(['wp' => ['posts' => 2, 'pages' => 1, 'shortlinks' => false]]);
    $theme = $run['themes']->currentThemeId();
    $run['generator']->applyTheme($theme);
    $once = (string) file_get_contents($run['root'] . '/about/index.html');
    $run['generator']->applyTheme($theme);
    $twice = (string) file_get_contents($run['root'] . '/about/index.html');
    assert_same($once, $twice, 'a second apply changes nothing');
    assert_same(1, substr_count($twice, 'WYSITE:BEGIN name="page-content"'));
    assert_same(1, substr_count($twice, 'WYSITE:END name="page-content"'));
});

test('THM-3: a converted post equals a fresh render of itself', function (): void {
    $run = migrate_fake_site(['wp' => ['posts' => 2, 'pages' => 1, 'shortlinks' => false]]);
    $path = '2023/05/post-1/index.html';
    $file = (string) file_get_contents($run['root'] . '/' . $path);
    assert_same($file, \WYSiteIWYG\PageVisibility::applyRobots($run['generator']->renderPageForActiveTemplate($path)));
});
