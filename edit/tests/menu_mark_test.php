<?php
declare(strict_types=1);

use function WYSiteIWYG\Tests\assert_same;
use function WYSiteIWYG\Tests\assert_true;
use function WYSiteIWYG\Tests\make_site;
use function WYSiteIWYG\Tests\test;

/** The menu list markup of a page (first <ul class="main-menu"> … </ul> or <nav>). */
function menu_markup_of(string $html): string
{
    preg_match('#<!--\s*WYSITE:BLOCK:main-menu.*?(?=<!--\s*/WYSITE:BLOCK:main-menu|$)#s', $html, $m);
    if (($m[0] ?? '') !== '') {
        return $m[0];
    }
    preg_match('#<(?:ul|nav)\b[^>]*menu.*?</(?:ul|nav)>#is', $html, $m);

    return $m[0] ?? '';
}

test('REVIEW-c: a rebuild keeps the same menu current-page mark as a theme apply', function (): void {
    $site = make_site();
    $g = $site['generator'];
    $g->createPage('Home', 'index');
    $about = $g->createPage('About', 'about');
    $g->syncMenu('<ul><li><a href="./">Home</a></li><li><a href="about/">About</a></li></ul>');

    $g->applyTheme('wysite-cathedral');
    $applied = [];
    foreach (['index.html', $about] as $path) {
        $applied[$path] = (string) file_get_contents($site['root'] . '/' . $path);
        assert_same(1, substr_count($applied[$path], 'aria-current="page"'), $path . ' marked after apply');
    }

    $g->rebuildAllPages();
    foreach ($applied as $path => $before) {
        $after = (string) file_get_contents($site['root'] . '/' . $path);
        assert_same(menu_markup_of($before), menu_markup_of($after), $path . ' menu identical after rebuild');
        assert_same(1, substr_count($after, 'aria-current="page"'), $path . ' still marked after rebuild');
        assert_same($before, $after, $path . ' identical after rebuild');
    }
});

test('REVIEW: a fresh install publishes assets/site.css when the first page or a plugin page renders', function (): void {
    $site = make_site();
    assert_true(!is_file($site['root'] . '/assets/site.css'));
    $site['generator']->renderVirtualPage('members/login', 'Sign in', '<p>x</p>');
    assert_true(is_file($site['root'] . '/assets/site.css'), 'virtual page publishes the stylesheet');

    $other = make_site();
    $other['generator']->createPage('Hello', 'hello');
    assert_true(is_file($other['root'] . '/assets/site.css'), 'a new page publishes the stylesheet');
});
