<?php
declare(strict_types=1);

/**
 * Member-area themes: a member area (PA-1) can use a theme instead of its own look. The theme's stylesheet and assets
 * are published inside the area (theme/), its templates in edit/templates/@<area>/, and the pages adopted into it
 * render without anything only public pages need (base, canonical, public CSP, inline loader).
 *
 * Uses $areaBox, $provider, $users and $boss from the member-areas suite.
 *
 * @var TestRunner $t
 * @var callable(): array{root: string, app: \WYSite\App, dir: string, fresh: \Closure(): \WYSite\App} $areaBox
 */

use WYSite\Content\MemberAreas;
use WYSite\Security\SsrfGuard;
use WYSite\Themes\ThemeContext;

echo "\n[14] Member-area themes\n";

/** A small reading theme: a shared header, a menu, a script file, an asset referenced from its stylesheet. */
$readerTheme = static function (string $root, string $id = 'reader', string $extra = ''): void {
    $dir = $root . '/edit/themes/' . $id;
    @mkdir($dir . '/assets', 0775, true);
    file_put_contents($dir . '/theme.json', json_encode([
        'name' => ucfirst($id),
        'variables' => [['name' => 'paper', 'label' => 'Paper', 'type' => 'color', 'default' => '#fffdf8']],
    ]));
    file_put_contents($dir . '/site.css', ":root{--paper:#fffdf8}\nbody{background:var(--paper) url({{THEME_ASSET_BASE}}paper.svg)}\n.wysite-page-block{max-width:40em}\n@media (max-width:600px){body{margin:0}}\n");
    file_put_contents($dir . '/assets/paper.svg', '<svg xmlns="http://www.w3.org/2000/svg" width="4" height="4"></svg>');
    file_put_contents($dir . '/assets/reader.js', 'document.documentElement.dataset.reader = "1";');
    file_put_contents($dir . '/page.html', '<!DOCTYPE html><html lang="{{SITE_LANG}}"><head><meta charset="utf-8"><title>{{TITLE}}</title>'
        . '<link rel="stylesheet" href="{{THEME_CSS_HREF}}"><script src="{{THEME_ASSET_BASE}}reader.js" defer></script>{{HEAD_META}}</head>'
        . '<body class="{{BODY_CLASS}}"><header><!-- WYSITE:BEGIN name="reader-header" type="shared" label="Library header" --><p>The library</p><!-- WYSITE:END name="reader-header" -->'
        . '<nav><!-- WYSITE:BEGIN name="main-menu" type="menu" label="Main Menu" -->{{MAIN_MENU}}<!-- WYSITE:END name="main-menu" --></nav></header>'
        . '<main><h1>{{TITLE}}</h1><div class="wysite-page-block">{{PAGE_CONTENT_BLOCK}}</div></main>' . $extra . '{{WYSITE_PUBLIC_BRIDGE}}</body></html>');
};

$t->test('Member-area themes: choices name known areas and installed themes; an area without one keeps its own look; theme/ never holds pages', static function () use ($areaBox): void {
    $v = ThemeContext::validateMemberThemes(['library' => 'atelier', 'nope' => 'atelier', 'other' => '', 'wiki' => 'missing'], ['library', 'wiki'], ['atelier', 'editorial']);
    TestRunner::assertSame(['library' => 'atelier'], $v['themes']);
    TestRunner::assertSame(2, count($v['errors']));

    $box = $areaBox();
    $app = $box['app'];
    $ctx = $app->themeContext()->forPage('@library/index.html');
    TestRunner::assertSame('', $ctx['member_area']);
    TestRunner::assertSame('', $ctx['area']);
    TestRunner::assertSame(null, $app->themeContext()->memberAreaTheme('library'));
    TestRunner::assertSame('standalone', $app->pageIndex()->inspectKey('@library/index.html')['mode']);
    @mkdir($box['dir'] . '/theme', 0775, true);
    file_put_contents($box['dir'] . '/theme/stray.html', '<!doctype html><title>x</title>');
    TestRunner::assertSame(['history/founding.html', 'index.html'], $app->memberAreas()->pages('library'), 'theme/ is not listed');
    TestRunner::assertThrows(static fn() => MemberAreas::normalizeRelative('theme/stray.html'), 'theme/ holds files, not pages');
    TestRunner::assertSame('history/theme/x.html', MemberAreas::normalizeRelative('history/theme/x.html'), 'only the top folder is reserved');
});

$t->test('Member-area themes: publishing puts the stylesheet (with customizer values), assets and content styles in the area and the templates outside the web root; templates with inline script are refused; a theme in use can\'t be deleted', static function () use ($areaBox, $readerTheme): void {
    $box = $areaBox();
    $root = $box['root'];
    $dir = $box['dir'];
    $readerTheme($root);
    $readerTheme($root, 'inline', '<script>alert(1)</script>');
    $readerTheme($root, 'handler', '<button onclick="go()">Go</button>');
    $app = ($box['fresh'])();
    $app->settings()->saveThemeVariables('reader', ['paper' => '#eeeeee']);

    $res = $app->themes()->applyMemberAreaThemes(['library' => 'reader'], $app->themeContext());
    TestRunner::assertTrue($res['backup_id'] !== '');
    TestRunner::assertSame(0, $res['pages_updated'], 'no page is adopted yet');
    $css = (string) file_get_contents($dir . '/theme/site.css');
    TestRunner::assertContains('url(assets/paper.svg)', $css, 'asset URLs relative to the stylesheet');
    TestRunner::assertContains('--paper: #eeeeee;', $css, 'customizer values');
    TestRunner::assertTrue(is_file($dir . '/theme/assets/paper.svg') && is_file($dir . '/theme/assets/reader.js'));
    TestRunner::assertTrue(is_file($dir . '/theme/wysite-content.css'), 'content styles published with the theme');
    $tpl = (string) file_get_contents($root . '/edit/templates/@library/page.html');
    TestRunner::assertContains('href="/members/library/theme/site.css"', $tpl);
    TestRunner::assertContains('src="/members/library/theme/assets/reader.js"', $tpl);
    TestRunner::assertFalse(is_file($root . '/assets/site-reader.css'), 'nothing in the public assets');
    TestRunner::assertSame([], glob($root . '/edit/templates/reader*') ?: [], 'not shared with a site folder');
    $ctx = $app->themeContext()->forPage('@library/index.html');
    TestRunner::assertSame('library', $ctx['member_area']);
    TestRunner::assertSame($root . '/edit/templates/@library', $ctx['templates_dir']);

    foreach (['inline' => 'inline <script>', 'handler' => 'event-handler'] as $bad => $why) {
        try {
            $app->themes()->applyMemberAreaThemes(['library' => $bad], $app->themeContext());
            throw new RuntimeException('expected a refusal for ' . $bad);
        } catch (RuntimeException $e) {
            TestRunner::assertContains($why, $e->getMessage());
        }
        TestRunner::assertSame(['library' => 'reader'], $app->themeContext()->memberAreaThemes(), 'nothing saved for ' . $bad);
    }
    TestRunner::assertSame([], \WYSite\Themes\ThemeChecks::inlineScriptProblems('<script src="a.js"></script><script type="application/ld+json">{"a":1}</script><!-- <script>x()</script> -->'));
    TestRunner::assertThrows(static fn() => $app->themes()->deleteTheme('reader'), 'in use by a member area');

    // The customizer republishes the area's stylesheet only.
    $app->settings()->saveThemeVariables('reader', ['paper' => '#dddddd']);
    $app->themes()->publishMemberAreaStylesheet('library', 'reader', $app->themeContext());
    TestRunner::assertContains('--paper: #dddddd;', (string) file_get_contents($dir . '/theme/site.css'));
});

$t->test('Member-area themes: an adopted page keeps its blocks (and who edited them) and renders from the area theme without the public site\'s base, canonical, CSP or inline loader; shared blocks and the menu reach the area templates; rebuilds and new pages follow; detaching and going back to its own look keep the HTML', static function () use ($areaBox, $readerTheme, $provider, $users, $boss): void {
    SsrfGuard::allowTestLoopbackPorts([$provider['port']]);
    $box = $areaBox();
    $root = $box['root'];
    $dir = $box['dir'];
    $readerTheme($root);
    $users['alice-token']['perms'][] = 'library.edit';
    ($provider['set'])($users);
    $box['app']->auth()->setProviderLink('boss', ['link_id' => 'L-alice', 'name' => 'Alice Ames', 'email' => 'alice@example.test']);
    $book = static fn(string $title, string $text): string => '<!doctype html><html><head><!-- WYSITE:META title="' . $title . '" kind="page" --><meta charset="utf-8"><title>' . $title . '</title><link rel="stylesheet" href="book.css"></head>'
        . '<body><div class="old-chrome">Old top bar</div><main><!-- WYSITE:BEGIN name="page-content" type="page" label="Book text" edited-by="Alice Ames" edited-at="2026-12-01T10:00Z" -->'
        . '<section class="chapter" id="one"><h2>One</h2><p>' . $text . '</p></section><!-- WYSITE:END name="page-content" --></main></body></html>';
    @mkdir($dir . '/book', 0775, true);
    file_put_contents($dir . '/book/index.html', $book('A Book', 'In the beginning.'));
    file_put_contents($dir . '/other.html', $book('Another', 'Second book.'));
    file_put_contents($dir . '/plain.html', '<!doctype html><html><head><title>Plain</title></head><body><p>No blocks.</p></body></html>');
    $_SERVER['HTTP_COOKIE'] = 'portal_sid=alice-token';
    try {
        $app = ($box['fresh'])();
        $app->actAs($boss);
        TestRunner::assertThrows(static fn() => $app->pages()->adoptAreaPage('@library/book/index.html'), 'no theme yet');
        $app->themes()->applyMemberAreaThemes(['library' => 'reader'], $app->themeContext());
        TestRunner::assertThrows(static fn() => $app->pages()->adoptAreaPage('@library/plain.html'), 'nothing to keep');
        TestRunner::assertThrows(static fn() => $app->pages()->adoptPageIntoTheme('@library/other.html'), 'never the site theme');
        // The area's default layout lock rules out adoption until an administrator makes an exception for the page.
        try {
            $app->pages()->adoptAreaPage('@library/book/index.html');
            throw new RuntimeException('expected the layout lock to refuse');
        } catch (\WYSite\Security\LockedException $e) {
            TestRunner::assertContains('layout lock', $e->getMessage());
        }
        foreach (['@library/book/index.html', '@library/other.html'] as $unlock) {
            $app->pageLocks()->set($unlock, 'none', 'adopt into the area theme', 'boss');
        }

        $page = $app->pages()->adoptAreaPage('@library/book/index.html');
        TestRunner::assertSame('adopted', $page['mode']);
        $html = (string) file_get_contents($dir . '/book/index.html');
        TestRunner::assertContains('In the beginning.', $html);
        TestRunner::assertContains('<h1>A Book</h1>', $html);
        TestRunner::assertContains('href="/members/library/theme/site.css"', $html);
        TestRunner::assertContains('<p>The library</p>', $html, 'the shared header comes from the theme');
        TestRunner::assertContains('area_theme="1"', $html);
        TestRunner::assertContains('BEGIN name="page-content" type="page" label="Book text" edited-by="Alice Ames" edited-at="2026-12-01T10:00Z"', $html, 'who edited the block is kept');
        TestRunner::assertNotContains('Old top bar', $html);
        TestRunner::assertNotContains('book.css', $html);
        foreach (['<base', 'rel="canonical"', 'og:url', 'Content-Security-Policy', 'data-wysite="bridge"', 'tick.js', 'feed.xml'] as $publicOnly) {
            TestRunner::assertNotContains($publicOnly, $html, 'no ' . $publicOnly);
        }
        TestRunner::assertSame([], \WYSite\Themes\ThemeChecks::inlineScriptProblems($html), 'fits a strict CSP');
        TestRunner::assertTrue($app->revisions()->listFor('@library/book/index.html') !== [], 'the earlier page is kept as a revision');
        TestRunner::assertSame('standalone_marked', $app->pageIndex()->inspectKey('@library/other.html')['mode'], 'other pages keep their own look');

        // The preview edits it in place (no template chrome); the bar says so; template-scope edits are refused.
        $preview = $app->preview()->renderLiveEditor('@library/book/index.html', $boss)['html'];
        TestRunner::assertContains('Member area · area theme', $preview);
        TestRunner::assertNotContains('data-wysite-tid', $preview);
        TestRunner::assertThrows(static fn() => $app->pages()->saveSelection(['path' => '@library/book/index.html', 'scope' => 'template', 'html' => '<p>x</p>', 'tid' => 1], true), 'no template edits');

        // A shared block saved on an adopted page reaches the area's templates and other adopted pages.
        $app->pages()->adoptAreaPage('@library/other.html');
        $res = $app->pages()->saveBlock('@library/book/index.html', 'reader-header', '<p>Fr. Justin’s Library</p>', $app->pages()->readPage('@library/book/index.html')['hash'], true);
        TestRunner::assertSame(2, $res['shared_propagated']);
        TestRunner::assertSame(1, $res['shared_templates'], 'the area theme template');
        TestRunner::assertContains('Fr. Justin’s Library', (string) file_get_contents($root . '/edit/templates/@library/page.html'));
        TestRunner::assertContains('Fr. Justin’s Library', (string) file_get_contents($dir . '/other.html'));
        $menu = '<ul class="main-menu"><li><a href="/members/library/">All books</a></li></ul>';
        $app->pages()->saveBlock('@library/other.html', 'main-menu', $menu, $app->pages()->readPage('@library/other.html')['hash'], true);
        TestRunner::assertContains('All books', (string) file_get_contents($dir . '/book/index.html'), 'the menu is shared by the area');
        TestRunner::assertContains('All books', (string) file_get_contents($root . '/edit/templates/@library/page.html'));
        TestRunner::assertNotContains('All books', $app->navigation()->currentMenuHtml(), 'never the site menu');

        // Saving the theme again re-publishes it and re-renders the adopted pages, keeping the area's shared blocks.
        file_put_contents($root . '/edit/themes/reader/page.html', str_replace('<main>', '<main class="v2">', (string) file_get_contents($root . '/edit/themes/reader/page.html')));
        $res = $app->themes()->applyMemberAreaThemes(['library' => 'reader'], $app->themeContext());
        TestRunner::assertSame(2, $res['pages_updated']);
        TestRunner::assertSame(0, $res['pages_skipped']);
        foreach (['book/index.html', 'other.html'] as $f) {
            $html = (string) file_get_contents($dir . '/' . $f);
            TestRunner::assertContains('<main class="v2">', $html, $f);
            TestRunner::assertContains('Fr. Justin’s Library', $html, $f);
            TestRunner::assertContains('All books', $html, $f);
        }

        // A new page comes from the theme, adopted from the start.
        $new = $app->pages()->createAreaPage('library', 'notes.html', 'Reading notes');
        TestRunner::assertSame('adopted', $new['mode']);
        TestRunner::assertContains('href="/members/library/theme/site.css"', (string) file_get_contents($dir . '/notes.html'));
        TestRunner::assertContains('<h1>Reading notes</h1>', (string) file_get_contents($dir . '/notes.html'));

        // A page the portal won't let this person edit is left as it was, and counted.
        $users['alice-token']['perms'] = ['library.read'];
        ($provider['set'])($users);
        $app = ($box['fresh'])();
        $app->actAs($boss);
        $res = $app->themes()->applyMemberAreaThemes(['library' => 'reader'], $app->themeContext());
        TestRunner::assertSame(0, $res['pages_updated']);
        TestRunner::assertSame(3, $res['pages_skipped']);
        $users['alice-token']['perms'] = ['library.read', 'library.edit'];
        ($provider['set'])($users);
        $app = ($box['fresh'])();
        $app->actAs($boss);

        // Detaching keeps the HTML and leaves the page out of later re-renders.
        $app->pages()->detachAreaPage('@library/other.html');
        $kept = (string) file_get_contents($dir . '/other.html');
        TestRunner::assertSame('standalone_marked', $app->pageIndex()->inspectKey('@library/other.html')['mode']);
        TestRunner::assertContains('href="/members/library/theme/site.css"', $kept);
        $app->themes()->applyMemberAreaThemes(['library' => 'reader'], $app->themeContext());
        TestRunner::assertSame($kept, (string) file_get_contents($dir . '/other.html'), 'left alone');

        // Back to its own look: the templates go, the published theme files stay (pages still link them).
        $res = $app->themes()->applyMemberAreaThemes([], $app->themeContext());
        TestRunner::assertSame(['library'], $res['removed']);
        TestRunner::assertFalse(is_dir($root . '/edit/templates/@library'));
        TestRunner::assertTrue(is_file($dir . '/theme/site.css'));
        TestRunner::assertSame('standalone_marked', $app->pageIndex()->inspectKey('@library/book/index.html')['mode']);
        TestRunner::assertContains('Fr. Justin’s Library', (string) file_get_contents($dir . '/book/index.html'));
    } finally {
        unset($_SERVER['HTTP_COOKIE']);
        SsrfGuard::allowTestLoopbackPorts([]);
    }
});

$t->test('Member-area themes: the Themes screen lists the member areas; saving validates and audits; the Member areas screen offers adopting and detaching to admins only', static function () use ($areaBox, $readerTheme, $provider, $users, $boss, $ed): void {
    SsrfGuard::allowTestLoopbackPorts([$provider['port']]);
    $box = $areaBox();
    ($provider['set'])($users);
    foreach (['boss', 'ed'] as $name) {
        $box['app']->auth()->setProviderLink($name, ['link_id' => 'L-alice', 'name' => 'Alice Ames', 'email' => 'alice@example.test']);
    }
    $_SERVER['HTTP_COOKIE'] = 'portal_sid=alice-token';
    $root = $box['root'];
    copyDir(dirname(__DIR__, 2) . '/views', $root . '/edit/views');
    $readerTheme($root);
    file_put_contents($box['dir'] . '/book.html', '<!doctype html><html><head><title>Book</title></head><body><!-- WYSITE:BEGIN name="page-content" type="page" label="Text" --><p>Text</p><!-- WYSITE:END name="page-content" --></body></html>');
    $app = ($box['fresh'])();
    $router = new \WYSite\Http\Router();
    \WYSite\Controllers\ThemesController::register($router, $app);
    \WYSite\Controllers\AreasController::register($router, $app);
    $routes = $router->routes();
    foreach (['theme-member-areas-save', 'area-page-theme'] as $name) {
        TestRunner::assertSame('admin', $routes[$name]['auth'], $name);
        TestRunner::assertTrue($routes[$name]['csrf'] === true, $name);
    }
    $post = static fn(string $action, array $p): \WYSite\Http\Response => $routes[$action]['handler'](new \WYSite\Http\Request('POST', ['action' => $action], $p, []), $boss);

    $post('theme-member-areas-save', ['member_themes' => ['library' => 'missing']]);
    TestRunner::assertSame([], $app->themeContext()->memberAreaThemes(), 'refused');
    $post('theme-member-areas-save', ['member_themes' => ['library' => 'reader']]);
    TestRunner::assertSame(['library' => 'reader'], $app->themeContext()->memberAreaThemes());
    TestRunner::assertTrue(in_array('theme-member-areas-save', array_column($app->audit()->recent(5), 'action'), true));
    $themes = $routes['themes']['handler'](new \WYSite\Http\Request('GET', ['action' => 'themes'], [], []), $boss)->body;
    TestRunner::assertContains('id="ws-member-area-themes"', $themes);
    TestRunner::assertContains('name="member_themes[library]"', $themes);
    TestRunner::assertContains('<option value="reader" selected>', $themes);

    $screen = static fn(array $user): string => $routes['areas']['handler'](new \WYSite\Http\Request('GET', ['action' => 'areas'], [], []), $user)->body;
    TestRunner::assertContains('Theme: Reader', $screen($boss));
    TestRunner::assertContains('Use the area theme', $screen($boss));
    TestRunner::assertNotContains('Use the area theme', $screen($ed), 'editors don\'t adopt pages');
    unset($_SERVER['HTTP_COOKIE']);
    SsrfGuard::allowTestLoopbackPorts([]);
});
