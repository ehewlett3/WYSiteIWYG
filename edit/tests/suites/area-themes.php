<?php
declare(strict_types=1);

/**
 * THM-A: a folder of the site can use another theme, with its own templates, stylesheet, menu and footer.
 *
 * @var TestRunner $t
 * @var callable(): array{root: string, app: \WYSite\App} $newBox
 */

use WYSite\Content\SharedBlocks;
use WYSite\Themes\ThemeContext;

echo "\n[13] Area themes\n";

$cssOf = static function (string $html): string {
    return preg_match('#<link[^>]+href="/?(assets/site[^"]*\.css)"#', $html, $m) ? $m[1] : '';
};

$t->test('Area themes: rules are folder paths with an existing theme other than the site\'s; no reserved folders, no overlaps', static function (): void {
    $ids = ['editorial', 'atelier', 'nocturne'];
    $v = ThemeContext::validate([
        ['path' => 'archive', 'theme' => 'atelier'],
        ['path' => 'archive/2019/', 'theme' => 'nocturne'],
        ['path' => 'blog/', 'theme' => 'atelier'],
        ['path' => 'edit/', 'theme' => 'atelier'],
        ['path' => '../up/', 'theme' => 'atelier'],
        ['path' => 'old/', 'theme' => 'editorial'],
        ['path' => 'gone/', 'theme' => 'missing'],
        ['path' => 'club/history', 'theme' => 'nocturne'],
    ], $ids, 'editorial');
    TestRunner::assertSame([['path' => 'archive/', 'theme' => 'atelier'], ['path' => 'club/history/', 'theme' => 'nocturne']], $v['areas']);
    TestRunner::assertSame(6, count($v['errors']));
    TestRunner::assertSame(null, ThemeContext::normalizeFolder('a/./b'));
    TestRunner::assertSame('a/b/', ThemeContext::normalizeFolder('/a/b'));
});

$t->test('Area themes: a site without them is unchanged (one templates folder, /assets/site.css, no new files)', static function () use ($newBox, $cssOf): void {
    $box = $newBox();
    $app = $box['app'];
    $app->pages()->createPage(['title' => 'About', 'slug' => 'about', 'body' => '<p>About</p>']);
    $ctx = $app->themeContext()->forPage('about/index.html');
    TestRunner::assertSame('', $ctx['area']);
    TestRunner::assertSame($box['root'] . '/edit/templates', $ctx['templates_dir']);
    TestRunner::assertSame([], glob($box['root'] . '/edit/templates/*', GLOB_ONLYDIR) ?: []);
    TestRunner::assertSame([], glob($box['root'] . '/assets/site-*.css') ?: []);
    $before = (string) file_get_contents($box['root'] . '/about/index.html');
    TestRunner::assertSame('assets/site.css', $cssOf($before));
    $app->pages()->rebuildAdoptedPages();
    TestRunner::assertSame($before, (string) file_get_contents($box['root'] . '/about/index.html'), 'rebuild output is identical');
});

$t->test('Area themes: a folder renders from its theme; menu and footer edits stay within the theme; the blog stays in the site theme; removing the rule restores the site theme', static function () use ($newBox, $cssOf): void {
    $box = $newBox();
    $app = $box['app'];
    $root = $box['root'];
    $pages = $app->pages();
    $pages->createPage(['title' => 'About', 'slug' => 'about', 'body' => '<p>About</p>', 'add_to_menu' => true]);
    $pages->createPage(['title' => 'One', 'slug' => 'archive/one', 'body' => '<p>One</p>']);
    $pages->createPage(['title' => 'Two', 'slug' => 'archive/two', 'body' => '<p>Two</p>']);
    $pages->createPage(['title' => 'News', 'slug' => 'news', 'kind' => 'blog-post', 'body' => '<p>News</p>']);
    $app->blog()->rebuildAll();
    $siteTpl = (string) file_get_contents($root . '/edit/templates/page.html');
    $siteCss = (string) file_get_contents($root . '/assets/site.css');

    $res = $app->themes()->applyAreaThemes([['path' => 'archive/', 'theme' => 'atelier']], $app->themeContext());
    TestRunner::assertTrue($res['backup_id'] !== '');
    TestRunner::assertTrue(is_file($root . '/edit/templates/atelier/page.html'));
    TestRunner::assertTrue(is_file($root . '/assets/site-atelier.css'));
    TestRunner::assertSame($siteTpl, (string) file_get_contents($root . '/edit/templates/page.html'), 'site templates untouched');
    TestRunner::assertSame($siteCss, (string) file_get_contents($root . '/assets/site.css'), 'site stylesheet untouched');
    TestRunner::assertSame('assets/site-atelier.css', $cssOf((string) file_get_contents($root . '/archive/one/index.html')));
    TestRunner::assertSame('assets/site.css', $cssOf((string) file_get_contents($root . '/about/index.html')));
    TestRunner::assertSame('assets/site.css', $cssOf((string) file_get_contents($root . '/blog/index.html')), 'blog index keeps the site theme');
    TestRunner::assertContains('About', (string) file_get_contents($root . '/archive/one/index.html'), 'the area starts with the site menu');

    // A new page in the folder uses the area theme; the editor previews it from the area templates.
    $three = $pages->createPage(['title' => 'Three', 'slug' => 'archive/three', 'body' => '<p>Three</p>']);
    TestRunner::assertSame('assets/site-atelier.css', $cssOf((string) file_get_contents($root . '/archive/three/index.html')));
    $boss = ['username' => 'boss', 'is_admin' => true, 'role' => 'admin'];
    $preview = $app->preview()->renderLiveEditor('archive/one/index.html', $boss)['html'];
    TestRunner::assertContains('site-atelier.css', $preview);

    // The menu edited on an area page reaches that theme's pages and templates only.
    $dir = $app->themeContext()->templatesDirForTheme('atelier');
    $menu = $app->navigation()->currentMenuHtml($dir);
    $newMenu = preg_replace('#</ul>\s*$#', '<li><a href="archive/">Archive index</a></li></ul>', trim($menu), 1);
    TestRunner::assertTrue(is_string($newMenu) && str_contains($newMenu, 'Archive index'), 'menu is a list: ' . $menu);
    $one = $pages->readPage('archive/one/index.html');
    $pages->saveBlock('archive/one/index.html', 'main-menu', (string) $newMenu, $one['hash'], true);
    TestRunner::assertContains('Archive index', (string) file_get_contents($root . '/archive/two/index.html'));
    TestRunner::assertContains('Archive index', (string) file_get_contents($dir . '/page.html'));
    TestRunner::assertNotContains('Archive index', (string) file_get_contents($root . '/about/index.html'));
    TestRunner::assertNotContains('Archive index', (string) file_get_contents($root . '/edit/templates/page.html'));
    TestRunner::assertNotContains('Archive index', $app->navigation()->currentMenuHtml());

    // The footer edited on a site page stays out of the area (and the other way round).
    $about = $pages->readPage('about/index.html');
    $pages->saveBlock('about/index.html', SharedBlocks::FOOTER, '<p>Site footer v2</p>', $about['hash'], true);
    TestRunner::assertContains('Site footer v2', (string) file_get_contents($root . '/edit/templates/page.html'));
    TestRunner::assertNotContains('Site footer v2', (string) file_get_contents($root . '/archive/one/index.html'));
    $two = $pages->readPage('archive/two/index.html');
    $pages->saveBlock('archive/two/index.html', SharedBlocks::FOOTER, '<p>Archive footer</p>', $two['hash'], true);
    TestRunner::assertContains('Archive footer', (string) file_get_contents($root . '/archive/one/index.html'));
    TestRunner::assertNotContains('Archive footer', (string) file_get_contents($root . '/about/index.html'));
    TestRunner::assertSame('<p>Archive footer</p>', $app->sharedBlocks()->current(SharedBlocks::FOOTER, $dir));

    // Search & Replace reaches every theme's menu and footer, each synced within its own theme.
    $app->searchReplace()->run(['find' => 'Archive footer', 'replace' => 'Archive footnote', 'apply' => true]);
    TestRunner::assertContains('Archive footnote', (string) file_get_contents($dir . '/page.html'));
    TestRunner::assertContains('Archive footnote', (string) file_get_contents($root . '/archive/two/index.html'));
    $app->searchReplace()->run(['find' => 'Archive footnote', 'replace' => 'Archive footer', 'apply' => true]);

    // Republishing keeps the area's own menu and footer.
    $app->themes()->publishAreaTheme('atelier', $app->themeContext());
    TestRunner::assertContains('Archive index', (string) file_get_contents($dir . '/page.html'));
    TestRunner::assertContains('Archive footer', (string) file_get_contents($dir . '/page.html'));

    // Backups carry the area templates and restore them.
    $id = $app->backups()->create('t');
    $zip = new ZipArchive();
    $zip->open($root . '/edit/storage/backups/' . $id . '.zip');
    TestRunner::assertTrue($zip->locateName('edit/templates/atelier/page.html') !== false);
    $zip->close();

    // Removing the rule: the area files go and the folder's pages return to the site theme.
    $res = $app->themes()->applyAreaThemes([], $app->themeContext());
    TestRunner::assertSame(['atelier'], $res['removed']);
    TestRunner::assertFalse(is_dir($dir));
    TestRunner::assertFalse(is_file($root . '/assets/site-atelier.css'));
    TestRunner::assertSame('assets/site.css', $cssOf((string) file_get_contents($root . '/archive/one/index.html')));
    TestRunner::assertContains('Site footer v2', (string) file_get_contents($root . '/archive/one/index.html'));
    $app->backups()->restore($id);
    TestRunner::assertTrue(is_file($dir . '/page.html'), 'backup restores area templates');
});

$t->test('Area themes: the save route validates and audits; a theme used by an area can\'t be deleted; the customizer republishes the area stylesheet', static function () use ($newBox): void {
    $box = $newBox();
    $app = $box['app'];
    copyDir(dirname(__DIR__, 2) . '/views', $box['root'] . '/edit/views');
    // A custom copy of a bundled theme (bundled themes can't be deleted at all).
    $src = $box['root'] . '/edit/themes/atelier';
    copyDir($src, $box['root'] . '/edit/themes/my-look');
    $json = json_decode((string) file_get_contents($src . '/theme.json'), true);
    $json['id'] = 'my-look';
    $json['name'] = 'My look';
    unset($json['bundled']);
    file_put_contents($box['root'] . '/edit/themes/my-look/theme.json', json_encode($json));
    $app = ($box['fresh'] ?? static fn() => new \WYSite\App($box['root'], $box['root'] . '/edit', '/edit', ''))();
    $router = new \WYSite\Http\Router();
    \WYSite\Controllers\ThemesController::register($router, $app);
    $routes = $router->routes();
    TestRunner::assertSame('admin', $routes['theme-areas-save']['auth']);
    TestRunner::assertTrue($routes['theme-areas-save']['csrf'] === true);
    $boss = ['username' => 'boss', 'is_admin' => true, 'role' => 'admin'];
    $post = static fn(string $action, array $p): \WYSite\Http\Response => $routes[$action]['handler'](new \WYSite\Http\Request('POST', ['action' => $action], $p, []), $boss);

    $post('theme-areas-save', ['areas' => [['path' => 'blog/', 'theme' => 'atelier']]]);
    TestRunner::assertSame([], $app->themeContext()->areas(), 'refused');
    $post('theme-areas-save', ['areas' => [['path' => 'archive/', 'theme' => 'atelier']]]);
    TestRunner::assertSame([['path' => 'archive/', 'theme' => 'atelier']], $app->themeContext()->areas());
    TestRunner::assertTrue(in_array('theme-areas-save', array_column($app->audit()->recent(5), 'action'), true));
    $page = $routes['themes']['handler'](new \WYSite\Http\Request('GET', ['action' => 'themes'], [], []), $boss)->body;
    TestRunner::assertContains('id="ws-area-themes"', $page);
    TestRunner::assertContains('value="archive/"', $page);

    // A theme used by an area can't be deleted.
    $post('theme-areas-save', ['areas' => [['path' => 'archive/', 'theme' => 'my-look']]]);
    TestRunner::assertSame('my-look', $app->themeContext()->areas()[0]['theme'] ?? null);
    TestRunner::assertThrows(static fn() => $app->themes()->deleteTheme('my-look'), 'in use by an area');

    $before = (string) file_get_contents($box['root'] . '/assets/site-my-look.css');
    $vars = [];
    foreach ((array) ($json['variables'] ?? []) as $def) {
        $vars[(string) $def['name']] = '#123456';
        break;
    }
    if ($vars !== []) {
        $post('theme-customize', ['theme_id' => 'my-look', 'vars' => $vars]);
        TestRunner::assertContains('#123456', (string) file_get_contents($box['root'] . '/assets/site-my-look.css'));
        TestRunner::assertTrue($before !== (string) file_get_contents($box['root'] . '/assets/site-my-look.css'), 'area stylesheet republished');
    }
});
