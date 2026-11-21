<?php
declare(strict_types=1);

use function WYSiteIWYG\Tests\assert_contains;
use function WYSiteIWYG\Tests\assert_not_contains;
use function WYSiteIWYG\Tests\assert_same;
use function WYSiteIWYG\Tests\make_site;
use function WYSiteIWYG\Tests\test;

test('REVIEW-b: setting a page to Unlisted removes its menu link once; manual re-adds stay', function (): void {
    $site = make_site();
    $g = $site['generator'];
    $r = $site['repository'];
    $g->createPage('Home', 'index');
    $about = $g->createPage('About', 'about');
    $g->createPage('Contact', 'contact');
    $g->syncMenu('<ul><li><a href="./">Home</a></li><li><a href="about/">About</a></li><li><a href="contact/">Contact</a></li></ul>');

    // Unrelated page: nothing to remove.
    assert_same(null, $g->removeMenuLinkOnUnlist('contact/index.html', '', ''));

    $r->updateMetadata($about, ['visibility' => 'unlisted']);
    assert_same('About', $g->removeMenuLinkOnUnlist($about, '', 'unlisted'));
    foreach (['index.html', 'contact/index.html', $about] as $file) {
        $html = (string) file_get_contents($site['root'] . '/' . $file);
        assert_not_contains('href="about/"', $html, $file);
        assert_contains('href="contact/"', $html, $file);
    }
    // Active templates carry the shortened menu too.
    assert_not_contains('href="about/"', (string) file_get_contents($site['root'] . '/' . $r->activeTemplateRelativePath('page')));

    // Automatic additions still skip it.
    $g->addMenuLink($about, 'About');
    assert_not_contains('href="about/"', (string) file_get_contents($site['root'] . '/index.html'));

    // The owner adds it back by hand; saving the page as unlisted again does not strip it.
    $g->syncMenu('<ul><li><a href="./">Home</a></li><li><a href="about/">About</a></li></ul>');
    assert_same(null, $g->removeMenuLinkOnUnlist($about, 'unlisted', 'unlisted'));
    assert_contains('href="about/"', (string) file_get_contents($site['root'] . '/index.html'));
    // Going public leaves the menu alone.
    assert_same(null, $g->removeMenuLinkOnUnlist($about, 'unlisted', ''));
});
