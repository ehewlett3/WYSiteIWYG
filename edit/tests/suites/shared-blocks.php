<?php
declare(strict_types=1);

/**
 * FTR-1…3: the footer as a shared, in-place block.
 *
 * @var TestRunner $t
 * @var callable(): array{root: string, app: \WYSite\App} $newBox
 */

use WYSite\Content\SharedBlocks;

echo "\n[8] Shared blocks (footer)\n";

$t->test('Footer: edited in place on page A, it updates every template and page B; standalone, exclude_template and locked pages are left alone', static function () use ($newBox): void {
    $box = $newBox();
    $app = $box['app'];
    $root = $box['root'];
    $a = $app->pages()->createPage(['title' => 'A', 'slug' => 'a', 'body' => '<p>A</p>']);
    $b = $app->pages()->createPage(['title' => 'B', 'slug' => 'b', 'body' => '<p>B</p>']);
    $c = $app->pages()->createPage(['title' => 'C', 'slug' => 'c', 'body' => '<p>C</p>']);
    $x = $app->pages()->createPage(['title' => 'X', 'slug' => 'x', 'body' => '<p>X</p>']);
    $app->pages()->saveMetadata($x['key'], ['title' => 'X', 'exclude_template' => true], true);
    file_put_contents($root . '/hand.html', '<!doctype html><html><head><title>Hand</title></head><body><footer>Mine</footer></body></html>');
    $app->pageLocks()->set('c/', 'full', '', 'admin');
    $cBefore = (string) file_get_contents($root . '/c/index.html');
    $xBefore = (string) file_get_contents($root . '/x/index.html');
    $handBefore = (string) file_get_contents($root . '/hand.html');

    $page = $app->pages()->readPage('a/index.html');
    $names = array_column($page['blocks'], 'type', 'name');
    TestRunner::assertSame('shared', $names[SharedBlocks::FOOTER] ?? null, 'adopted pages carry the shared footer block');
    TestRunner::assertContains('type="shared"', (string) file_get_contents($root . '/edit/templates/page.html'));
    TestRunner::assertNotContains('{{FOOTER}}', (string) file_get_contents($root . '/edit/templates/page.html'));

    $res = $app->pages()->saveBlock('a/index.html', SharedBlocks::FOOTER, '<p>St. Example · <a href="contact/">Contact</a></p>', $page['hash'], true);
    TestRunner::assertTrue($res['ok']);
    TestRunner::assertSame(1, $res['locked_pages'], 'the locked page is reported');
    TestRunner::assertTrue($res['shared_templates'] >= 3, 'every template updated');
    TestRunner::assertContains('St. Example', (string) file_get_contents($root . '/b/index.html'), 'page B got it');
    TestRunner::assertContains('St. Example', (string) file_get_contents($root . '/edit/templates/blog-post.html'));
    TestRunner::assertSame($cBefore, (string) file_get_contents($root . '/c/index.html'), 'locked page untouched');
    TestRunner::assertSame($xBefore, (string) file_get_contents($root . '/x/index.html'), 'exclude_template page untouched');
    TestRunner::assertSame($handBefore, (string) file_get_contents($root . '/hand.html'), 'standalone page untouched');

    // New pages and rebuilds take the footer from the template; the page's own copy is never used as content.
    $d = $app->pages()->createPage(['title' => 'D', 'slug' => 'd', 'body' => '<p>D</p>']);
    $dHtml = (string) file_get_contents($root . '/d/index.html');
    TestRunner::assertContains('St. Example', $dHtml);
    TestRunner::assertSame(1, substr_count($dHtml, 'St. Example'), 'footer not duplicated into the content');
    $app->pages()->rebuildAdoptedPages();
    TestRunner::assertSame(1, substr_count((string) file_get_contents($root . '/b/index.html'), 'St. Example'));

    // Switching theme keeps the footer, as it keeps the menu.
    $app->themes()->publishScaffold('nocturne');
    TestRunner::assertContains('St. Example', (string) file_get_contents($root . '/edit/templates/page.html'));
    TestRunner::assertSame('<p>St. Example · <a href="contact/">Contact</a></p>', $app->sharedBlocks()->footerHtml());
});

$t->test('Footer: only admins may save a shared block; the editor shows it read-only to editors and marks it shared for admins', static function () use ($newBox): void {
    $box = $newBox();
    $app = $box['app'];
    $app->pages()->createPage(['title' => 'A', 'slug' => 'a', 'body' => '<p>A</p>']);
    $page = $app->pages()->readPage('a/index.html');
    TestRunner::assertThrows(static fn() => $app->pages()->saveBlock('a/index.html', SharedBlocks::FOOTER, '<p>Hijack</p>', $page['hash'], false), 'editor refused');
    TestRunner::assertNotContains('Hijack', (string) file_get_contents($box['root'] . '/a/index.html'));

    $editor = $app->preview()->renderLiveEditor('a/index.html', ['username' => 'ed', 'is_admin' => false, 'role' => 'editor'], false)['html'];
    TestRunner::assertMatches('/data-ws-block="site-footer"[^>]*data-ws-shared="1"[^>]*data-ws-readonly="1"/', $editor);
    TestRunner::assertNotContains('data-ws-edit-block="site-footer"', $editor);
    $admin = $app->preview()->renderLiveEditor('a/index.html', ['username' => 'boss', 'is_admin' => true, 'role' => 'admin'], false)['html'];
    TestRunner::assertContains('data-ws-edit-block="site-footer"', $admin);
    TestRunner::assertContains('data-ws-shared-propagates="1"', $admin);
});

$t->test('Footer: a legacy {{FOOTER}} template renders the marked block; the one-time upgrade is idempotent and changes pages only by the markers', static function () use ($newBox): void {
    $box = $newBox();
    $app = $box['app'];
    $root = $box['root'];
    $legacy = '<p>Parish office: 555-0100 · <a href="contact/">Contact us</a></p>';
    $app->settings()->save(['footer_html' => $legacy], true);
    $app->pages()->createPage(['title' => 'Home', 'kind' => 'home', 'body' => '<p>Welcome.</p>']);
    $app->pages()->createPage(['title' => 'About', 'slug' => 'about', 'body' => '<p>About.</p>']);

    // Turn the site back into a pre-upgrade one: templates hold {{FOOTER}}; pages hold the bare footer HTML.
    $stripBlock = static function (string $html, string $with): string {
        return preg_replace('/<!-- WYSITE:BEGIN name="site-footer" type="shared"[^>]*-->.*?<!-- WYSITE:END name="site-footer" -->/s', $with, $html) ?? $html;
    };
    foreach (glob($root . '/edit/templates/*.html') ?: [] as $tpl) {
        file_put_contents($tpl, $stripBlock((string) file_get_contents($tpl), '{{FOOTER}}'));
    }
    foreach (['index.html', 'about/index.html'] as $p) {
        file_put_contents($root . '/' . $p, $stripBlock((string) file_get_contents($root . '/' . $p), $legacy));
    }
    $app->settings()->stateSave(['footer_migrated_at' => '']);
    $homeBefore = (string) file_get_contents($root . '/index.html');
    TestRunner::assertNotContains('name="site-footer"', $homeBefore);

    // Rendering a legacy template's {{FOOTER}} gives the marked block with the old footer.
    $rendered = $app->renderer()->render('<html><body><footer>{{FOOTER}}</footer></body></html>', ['relative_path' => 'x.html']);
    TestRunner::assertContains('type="shared"', $rendered);
    TestRunner::assertContains('Parish office', $rendered);

    $res = $app->runUpgrades();
    TestRunner::assertTrue($res !== null && !$res['already']);
    TestRunner::assertTrue($res['templates'] >= 3);
    TestRunner::assertSame(2, $res['pages']);
    TestRunner::assertSame(0, $res['rerendered']);
    TestRunner::assertTrue($res['backup_id'] !== '');
    $homeAfter = (string) file_get_contents($root . '/index.html');
    TestRunner::assertSame($homeBefore, $stripBlock($homeAfter, $legacy), 'only the markers were added');
    TestRunner::assertContains('type="shared"', (string) file_get_contents($root . '/edit/templates/page.html'));
    TestRunner::assertSame($legacy, $app->sharedBlocks()->footerHtml());

    TestRunner::assertSame(null, $app->runUpgrades(), 'a second run does nothing');
    $again = $app->runUpgrades(true);
    TestRunner::assertTrue($again !== null && $again['already'], 'forced: still nothing to do');
    TestRunner::assertSame($homeAfter, (string) file_get_contents($root . '/index.html'));

    // footer_html is kept for rollback but no longer read.
    $app->settings()->save(['footer_html' => '<p>Old setting</p>'], true);
    TestRunner::assertSame($legacy, $app->sharedBlocks()->footerHtml());
});

$t->test('Footer: Settings no longer edits it; a default footer follows a site-name change; search/replace reaches it once', static function () use ($newBox): void {
    $box = $newBox();
    $app = $box['app'];
    copyDir(dirname(__DIR__, 2) . '/views', $box['root'] . '/edit/views');
    $app->pages()->createPage(['title' => 'A', 'slug' => 'a', 'body' => '<p>A</p>']);
    $router = new \WYSite\Http\Router();
    \WYSite\Controllers\WorkspaceController::register($router, $app);
    $admin = ['username' => 'boss', 'is_admin' => true, 'role' => 'admin'];
    $view = $router->routes()['settings']['handler'](new \WYSite\Http\Request('GET', ['action' => 'settings', 'tab' => 'site'], [], []), $admin);
    TestRunner::assertNotContains('name="footer_html"', $view->body);
    TestRunner::assertContains('Edit the footer on the home page', $view->body);

    TestRunner::assertTrue(SharedBlocks::isDefaultFooter($app->sharedBlocks()->footerHtml()));
    $router->routes()['settings-save-site']['handler'](new \WYSite\Http\Request('POST', ['action' => 'settings-save-site'], ['site_name' => 'Holy Example', 'permalink_pattern' => '{slug}'], []), $admin);
    TestRunner::assertContains('Holy Example', $app->sharedBlocks()->footerHtml(), 'default footer follows the new name');

    $job = $app->jobs()->create('search-replace', 'r', ['find' => 'Holy Example', 'replace' => 'Holy Sample', 'apply' => true], 'boss');
    $done = $app->jobs()->runToCompletion($job['id']);
    TestRunner::assertSame('completed', $done['status'], (string) ($done['error'] ?? ''));
    TestRunner::assertContains('Holy Sample', $app->sharedBlocks()->footerHtml());
    TestRunner::assertContains('Holy Sample', (string) file_get_contents($box['root'] . '/a/index.html'));
});
