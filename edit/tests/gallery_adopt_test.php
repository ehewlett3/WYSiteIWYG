<?php
declare(strict_types=1);

// GAL-3 tests: adopting an existing gallery page. Helpers (gallery_site(), gallery_image(), …) come
// from gallery_test.php, which run.php loads first. The fixture page is synthetic and written here.

use WYSiteIWYG\Filesystem;
use WYSiteIWYG\PluginGallery\GalleryAdopter;
use function WYSiteIWYG\Tests\assert_contains;
use function WYSiteIWYG\Tests\assert_false;
use function WYSiteIWYG\Tests\assert_not_contains;
use function WYSiteIWYG\Tests\assert_same;
use function WYSiteIWYG\Tests\assert_throws;
use function WYSiteIWYG\Tests\assert_true;
use function WYSiteIWYG\Tests\test;

/**
 * A standalone page in folder "showcase/": noindex meta, its own css and script, an intro, a gallery
 * of $count links (responsive srcset, one with a distinct large target), a logo image outside the
 * gallery and a viewer dialog the script drives. Returns [site, page path, original bytes].
 *
 * @return array{0:array<string,mixed>, 1:string, 2:string}
 */
function adopt_fixture(int $count = 4, bool $missingOne = false, bool $noindex = true): array
{
    $site = gallery_site();
    $dir = 'showcase';
    Filesystem::ensureDirectory($site['root'] . '/' . $dir);
    $links = '';
    for ($i = 1; $i <= $count; $i++) {
        $base = 'media/work-' . $i;
        gallery_image($site, $dir . '/' . $base . '-1024x700.jpg', 1024, 700, 60 + $i);
        gallery_image($site, $dir . '/' . $base . '-300x205.jpg', 300, 205, 60 + $i);
        if ($i === 2) {
            gallery_image($site, $dir . '/' . $base . '-full.jpg', 1600, 1100, 60 + $i);
        }
        if ($missingOne && $i === 3) {
            unlink($site['root'] . '/' . $dir . '/' . $base . '-300x205.jpg');
        }
        $href = $i === 2 ? $base . '-full.jpg' : $base . '-1024x700.jpg';
        $links .= '<a class="tile" href="' . $href . '" aria-label="Enlarge ' . $i . '"><img src="' . $base . '-1024x700.jpg" srcset="'
            . $base . '-300x205.jpg 300w, ' . $base . '-1024x700.jpg 1024w" sizes="33vw" width="1024" height="700" alt="Work ' . $i . ' &amp; more" loading="lazy"></a>' . "\n";
    }
    gallery_image($site, $dir . '/media/logo.jpg', 200, 100);
    $robots = $noindex ? '<meta name="robots" content="noindex, nofollow, noarchive">' . "\n" : '';
    $html = "<!doctype html>\n<html lang=\"en\">\n<head>\n<meta charset=\"utf-8\">\n" . $robots
        . "<title>Showcase &#8212; Jane Doe</title>\n<link rel=\"stylesheet\" href=\"showcase.css\">\n<script src=\"showcase.js\" defer></script>\n</head>\n<body>\n"
        . "<header class=\"intro\"><img class=\"logo\" src=\"media/logo.jpg\" alt=\"Logo\"><div class=\"intro-copy\" style=\"padding:4px\"><h1>I&#x27;m  Jane</h1><p>Hello   there,  <b>friend</b>.</p></div></header>\n"
        . "<main id=\"work\"><h2>My work</h2>\n<div class=\"tiles\" aria-label=\"Work\">\n" . $links . "</div></main>\n"
        . "<dialog id=\"viewer\"><button type=\"button\" id=\"viewer-close\">Close</button><img id=\"viewer-image\" alt=\"\"></dialog>\n</body></html>\n";
    file_put_contents($site['root'] . '/' . $dir . '/index.html', $html);
    file_put_contents($site['root'] . '/' . $dir . '/showcase.css', ".tiles{column-count:3}\n");
    file_put_contents($site['root'] . '/' . $dir . '/showcase.js', "(()=>{const g=document.querySelector('.tiles');const t=[...g.querySelectorAll('.tile')];const v=document.getElementById('viewer');document.querySelector('#viewer-close');})();\n");
    file_put_contents($site['root'] . '/' . $dir . '/.htaccess', "<IfModule mod_headers.c>\n    Header always set X-Robots-Tag \"noindex, nofollow, noarchive\"\n</IfModule>\n");

    return [$site, $dir . '/index.html', $html];
}

function adopt_adopter(array $site): GalleryAdopter
{
    return GalleryAdopter::for($site['ctx']);
}

/** The whole site tree as path => sha1, to prove a call wrote nothing. */
function adopt_snapshot_tree(string $root): array
{
    $out = [];
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
    foreach ($it as $file) {
        if ($file->isFile()) {
            $out[substr($file->getPathname(), strlen($root))] = sha1_file($file->getPathname());
        }
    }
    ksort($out);

    return $out;
}

test('GAL-3: preview extracts items in order with alt, variants and large, and writes nothing', function (): void {
    [$site, $page, $original] = adopt_fixture(4);
    try {
        $before = adopt_snapshot_tree($site['root']);
        $preview = adopt_adopter($site)->preview($page);
        assert_same($before, adopt_snapshot_tree($site['root']), 'preview wrote something');
        assert_same(4, $preview['count']);
        assert_same([], $preview['missing']);
        assert_same([], $preview['blockers']);
        assert_true($preview['can_apply']);
        assert_same('div', $preview['container']['tag']);
        assert_contains('class="tiles"', $preview['container']['description']);
        assert_same(false, $preview['managed']);
        assert_same('unlisted', $preview['visibility']['chosen'], 'noindex is kept');
        assert_contains('robots meta', $preview['visibility']['detected']);
        assert_same('showcase/media/work-1-1024x700.jpg', $preview['thumbs'][0]['src']);
        assert_same('Work 1 & more', $preview['thumbs'][0]['alt']);
        assert_contains('exclude_template="1"', (string) $preview['meta']);
        assert_contains('visibility="unlisted"', (string) $preview['meta']);
        assert_contains('title="Showcase — Jane Doe"', (string) $preview['meta']);
        assert_same(['page-content', 'page-content-2'], array_column($preview['blocks'], 'name'));
        // The script binds the old gallery and the viewer dialog only: it goes, and the preview says so.
        assert_same('remove', $preview['scripts'][0]['action']);
        assert_contains('showcase.js', $preview['scripts'][0]['tag']);
        assert_true(count($preview['changes']) >= 4);
        assert_same($original, (string) file_get_contents($site['root'] . '/' . $page));

        // A selector narrows the container; the automatic choice is the element with most image links.
        assert_same(4, adopt_adopter($site)->preview($page, '.tiles')['count']);
        assert_same(4, adopt_adopter($site)->preview($page, 'main > div')['count']);
        assert_throws(static fn() => adopt_adopter($site)->preview($page, '.nothing'));
        assert_throws(static fn() => adopt_adopter($site)->preview($page, '.intro-copy'), 'holds no images');
        assert_throws(static fn() => adopt_adopter($site)->preview('../x.html'));
        assert_throws(static fn() => adopt_adopter($site)->preview('edit/templates/page.html'));
    } finally {
        gallery_done($site);
    }
});

test('GAL-3: apply splices only the container; META and markers are the only other additions', function (): void {
    [$site, $page, $original] = adopt_fixture(4);
    try {
        $record = adopt_adopter($site)->apply($page);
        $adopted = (string) file_get_contents($site['root'] . '/' . $page);
        $gallery = $site['gallery']->get($record['gallery']);

        // Items: order, alt, variants and large survive; media was not copied.
        assert_same(['showcase/media/work-1-1024x700.jpg', 'showcase/media/work-2-1024x700.jpg', 'showcase/media/work-3-1024x700.jpg', 'showcase/media/work-4-1024x700.jpg'], array_column($gallery['items'], 'src'));
        assert_same(['Work 1 & more', 'Work 2 & more', 'Work 3 & more', 'Work 4 & more'], array_column($gallery['items'], 'alt'));
        assert_same('showcase/media/work-2-full.jpg', $gallery['items'][1]['large']);
        assert_same('', $gallery['items'][0]['large']);
        assert_same([['src' => 'showcase/media/work-1-300x205.jpg', 'width' => 300], ['src' => 'showcase/media/work-1-1024x700.jpg', 'width' => 1024]], $gallery['items'][0]['variants']);
        assert_same(1024, $gallery['items'][0]['width']);
        assert_same([], glob($site['root'] . '/showcase/media/*-480w.jpg') ?: [], 'no variants generated');

        // Everything outside the container, the head additions, the META, the markers and the script tag is identical.
        $expected = $original;
        $start = strpos($expected, '<div class="tiles"');
        $end = strpos($expected, '</div>', $start) + 6;
        $embed = '<div class="wysite-embed" data-wysite-embed="gallery" data-embed-id="' . $record['gallery'] . '">';
        assert_contains($embed, $adopted);
        $expected = substr($expected, 0, $start) . '@@EMBED@@' . substr($expected, $end);
        $expected = str_replace("<head>\n", "<head>\n  <!-- WYSITE:META title=\"Showcase — Jane Doe\" exclude_template=\"1\" visibility=\"unlisted\" -->\n", $expected);
        $expected = str_replace('<script src="showcase.js" defer></script>' . "\n", '', $expected);
        $expected = str_replace('<div class="intro-copy" style="padding:4px">', '<div class="intro-copy" style="padding:4px"><!-- WYSITE:BEGIN name="page-content" type="page" label="Introduction" -->', $expected);
        $expected = str_replace('</p></div></header>', '</p><!-- WYSITE:END name="page-content" --></div></header>', $expected);
        $expected = str_replace('<main id="work">', '<main id="work"><!-- WYSITE:BEGIN name="page-content-2" type="page" label="Main content" -->', $expected);
        $expected = str_replace('@@EMBED@@</main>', '@@EMBED@@<!-- WYSITE:END name="page-content-2" --></main>', $expected);
        // The server adds the embed contents and the plugin's page-relative head assets.
        $actual = preg_replace('#<div class="wysite-embed" data-wysite-embed="gallery" data-embed-id="[a-z0-9-]+">.*?</div>\n?</div>#s', '@@EMBED@@', $adopted, 1, $count);
        assert_same(1, $count);
        $actual = preg_replace('#<link rel="stylesheet" href="[^"]*" data-wysite-asset="gallery">\n#', '', $actual, -1, $css);
        $actual = preg_replace('#<script src="[^"]*" defer data-wysite-asset="gallery"></script>\n#', '', $actual, -1, $js);
        assert_same([1, 1], [$css, $js]);
        assert_same($expected, $actual, 'bytes outside the container, META, markers and script tag changed');

        assert_contains('href="../assets/plugins/gallery/gallery.css"', $adopted);
        assert_contains('src="../assets/plugins/gallery/gallery.js"', $adopted);
        assert_true(is_file($site['root'] . '/assets/plugins/gallery/gallery.css'));
        assert_contains('<link rel="stylesheet" href="showcase.css">', $adopted);
        assert_contains('<meta name="robots" content="noindex, nofollow, noarchive">', $adopted);
        assert_same(1, substr_count($adopted, 'name="robots"'));
        assert_same(4, substr_count($adopted, 'class="wysite-gallery__figure"'));
        assert_contains('media/work-1-300x205.jpg', $adopted, 'page-relative thumbnail');
        assert_not_contains('<script src="showcase.js"', $adopted);
        assert_contains('<dialog id="viewer">', $adopted, 'the page keeps everything else');
        assert_same(['<script src="showcase.js" defer></script>'], $record['scripts_removed']);
        assert_same(['page-content', 'page-content-2'], $record['blocks_added']);
        // The unmodified page's own folder rules are untouched.
        assert_contains('X-Robots-Tag', (string) file_get_contents($site['root'] . '/showcase/.htaccess'));
        assert_true(strlen($adopted) > 0 && $record['snapshot'] !== null);
        assert_same(1, count(adopt_adopter($site)->adoptions()));
    } finally {
        gallery_done($site);
    }
});

test('GAL-3: the adopted page is managed, excluded from the template and unlisted everywhere', function (): void {
    [$site, $page, $original] = adopt_fixture(3);
    try {
        $site['generator']->createPage('About', 'about');
        $record = adopt_adopter($site)->apply($page);
        $repository = $site['repository'];
        $root = $site['root'];
        $listed = array_values(array_filter($repository->listPages(), static fn(array $p): bool => $p['path'] === $page));
        assert_same(1, count($listed), 'the page is managed');
        assert_true($listed[0]['exclude_template']);
        assert_same('unlisted', $listed[0]['visibility']);
        assert_same(['page-content', 'page-content-2'], array_column($repository->getPage($page)['blocks'], 'name'));

        $site['generator']->settings()->update(['canonical_base_url' => 'https://example.org/']);
        $site['generator']->rebuildTagPages();
        $site['generator']->rebuildAllPages();
        $discovery = '';
        foreach (['sitemap.xml', 'blog/index.html', 'blog/feed.xml'] as $file) {
            $discovery .= (string) @file_get_contents($root . '/' . $file);
        }
        $discovery .= (string) file_get_contents($root . '/about/index.html'); // its menu
        assert_contains('About', $discovery, 'the menu exists, so its silence about the page means something');
        assert_not_contains('showcase', $discovery, 'sitemap, feeds, blog listing and menus mention the page');
        foreach ($repository->listBlogPosts() as $post) {
            assert_true(!str_contains((string) $post['path'], 'showcase'));
        }
        assert_contains('# BEGIN WYSiteIWYG unlisted', (string) file_get_contents($root . '/.htaccess'));
        assert_contains('showcase', (string) file_get_contents($root . '/.htaccess'));

        // Rebuild and theme application leave the page alone, apart from re-rendering the embed.
        $before = (string) file_get_contents($root . '/' . $page);
        $site['generator']->rebuildAllPages();
        $site['generator']->rebuildPage($page);
        $themes = array_column($site['generator']->availableThemes(), 'id');
        $site['generator']->applyTheme((string) end($themes));
        assert_same($before, (string) file_get_contents($root . '/' . $page), 'rebuild or theme apply changed the adopted page');
        assert_same(1, substr_count($before, 'name="robots"'));
        assert_same(1, substr_count($before, 'data-wysite-asset="gallery"') / 2);
        assert_not_contains('showcase', (string) file_get_contents($root . '/sitemap.xml'));
        assert_same($record['gallery'], $site['gallery']->get($record['gallery'])['id']);
    } finally {
        gallery_done($site);
    }
});

test('GAL-3: gallery edits re-render the adopted page', function (): void {
    [$site, $page] = adopt_fixture(3);
    try {
        $record = adopt_adopter($site)->apply($page);
        $gallery = $site['gallery']->get($record['gallery']);
        $gallery['items'][0]['alt'] = 'Fresh alt text';
        $gallery['items'] = array_reverse($gallery['items']);
        $result = $site['gallery']->save($gallery);
        assert_same(1, $result['pages']);
        $html = (string) file_get_contents($site['root'] . '/' . $page);
        assert_contains('alt="Fresh alt text"', $html);
        assert_true(strpos($html, 'work-3-') < strpos($html, 'work-1-'), 'order follows the gallery');
        assert_same([$page], $site['gallery']->pagesUsing($record['gallery']));
    } finally {
        gallery_done($site);
    }
});

test('GAL-3: undo restores the original bytes and deletes the gallery; edited pages are protected', function (): void {
    [$site, $page, $original] = adopt_fixture(3);
    try {
        $adopter = adopt_adopter($site);
        $record = $adopter->apply($page);
        $path = $site['root'] . '/' . $page;
        assert_true($original !== (string) file_get_contents($path));
        // The revision snapshot holds the original too.
        $snapshots = $site['revisions']->list($page);
        assert_true($snapshots !== [] && $site['revisions']->read($page, $record['snapshot']) === $original);

        $adopter->undo($record['id']);
        assert_same($original, (string) file_get_contents($path));
        assert_false($site['gallery']->exists($record['gallery']));
        assert_same([], $adopter->adoptions());
        assert_not_contains('showcase', (string) @file_get_contents($site['root'] . '/.htaccess'));

        // Adopt again, then edit the page text: undo refuses unless forced.
        $record = $adopter->apply($page);
        $edited = str_replace('Hello', 'Howdy', (string) file_get_contents($path));
        Filesystem::writeSitePage($path, $edited);
        assert_throws(static fn() => $adopter->undo($record['id']));
        assert_same($edited, (string) file_get_contents($path), 'a refused undo wrote something');
        assert_true($site['gallery']->exists($record['gallery']));
        $adopter->undo($record['id'], true);
        assert_same($original, (string) file_get_contents($path));
        assert_throws(static fn() => $adopter->undo('a_0000000000'));
        assert_throws(static fn() => $adopter->undo('../x'));
    } finally {
        gallery_done($site);
    }
});

test('GAL-3: missing media is reported and blocks the apply; nothing changes', function (): void {
    [$site, $page, $original] = adopt_fixture(4, true);
    try {
        $preview = adopt_adopter($site)->preview($page);
        assert_same(['showcase/media/work-3-300x205.jpg'], $preview['missing']);
        assert_false($preview['can_apply']);
        assert_contains('missing', implode(' ', $preview['blockers']));
        $before = adopt_snapshot_tree($site['root']);
        assert_throws(static fn() => adopt_adopter($site)->apply($page));
        assert_same($before, adopt_snapshot_tree($site['root']), 'a refused apply wrote something');
        assert_same([], $site['gallery']->all());
    } finally {
        gallery_done($site);
    }
});

test('GAL-3: other content in the container, external images and stale previews are refused', function (): void {
    [$site, $page, $original] = adopt_fixture(3);
    try {
        $path = $site['root'] . '/' . $page;
        $withText = str_replace('<a class="tile" href="media/work-2-full.jpg"', '<p>Sold out</p><a class="tile" href="media/work-2-full.jpg"', $original);
        file_put_contents($path, $withText);
        $preview = adopt_adopter($site)->preview($page);
        assert_contains('Sold out', implode(' ', $preview['blockers']));
        assert_throws(static fn() => adopt_adopter($site)->apply($page));
        assert_same($withText, (string) file_get_contents($path));

        $external = str_replace('src="media/work-1-1024x700.jpg" srcset', 'src="https://example.com/x.jpg" srcset', $original);
        file_put_contents($path, $external);
        assert_contains('outside this site', implode(' ', adopt_adopter($site)->preview($page)['blockers']));

        file_put_contents($path, $original);
        $sha = adopt_adopter($site)->preview($page)['sha1'];
        file_put_contents($path, $original . "<!-- touched -->\n");
        assert_throws(static fn() => adopt_adopter($site)->apply($page, '', ['expect_sha1' => $sha]));
    } finally {
        gallery_done($site);
    }
});

test('GAL-3: a page without noindex defaults to public, and the choice is honoured', function (): void {
    [$site, $page] = adopt_fixture(3, false, false);
    try {
        $htaccess = (string) file_get_contents($site['root'] . '/showcase/.htaccess');
        unlink($site['root'] . '/showcase/.htaccess');
        $preview = adopt_adopter($site)->preview($page);
        assert_same('public', $preview['visibility']['chosen']);
        assert_true($preview['visibility']['choice']);
        assert_not_contains('visibility=', (string) $preview['meta']);
        $chosen = adopt_adopter($site)->preview($page, '', ['visibility' => 'unlisted']);
        assert_same('unlisted', $chosen['visibility']['chosen']);
        assert_contains('visibility="unlisted"', (string) $chosen['meta']);

        // The folder's X-Robots-Tag alone also means unlisted.
        file_put_contents($site['root'] . '/showcase/.htaccess', $htaccess);
        $detected = adopt_adopter($site)->preview($page);
        assert_contains('.htaccess', $detected['visibility']['detected']);
        assert_same('unlisted', $detected['visibility']['chosen']);
        unlink($site['root'] . '/showcase/.htaccess');

        adopt_adopter($site)->apply($page);
        $html = (string) file_get_contents($site['root'] . '/' . $page);
        assert_not_contains('name="robots"', $html);
        assert_not_contains('visibility=', $html);
        assert_contains('exclude_template="1"', $html);
        $listed = array_values(array_filter($site['repository']->listPages(), static fn(array $p): bool => $p['path'] === $page));
        assert_same('', $listed[0]['visibility']);
    } finally {
        gallery_done($site);
    }
});

test('GAL-3: a script that also drives the rest of the page is kept and reported', function (): void {
    [$site, $page] = adopt_fixture(3);
    try {
        file_put_contents($site['root'] . '/showcase/showcase.js', "document.querySelectorAll('.tile').forEach(t=>t.id);document.querySelector('.intro-copy h1').title='x';\n");
        $preview = adopt_adopter($site)->preview($page);
        assert_same('keep', $preview['scripts'][0]['action']);
        assert_contains('review it by hand', implode(' ', $preview['warnings']));
        $record = adopt_adopter($site)->apply($page);
        assert_contains('<script src="showcase.js" defer></script>', (string) file_get_contents($site['root'] . '/' . $page));
        assert_same([], $record['scripts_removed']);
    } finally {
        gallery_done($site);
    }
});

test('GAL-3: an already managed page keeps its metadata and blocks', function (): void {
    $site = gallery_site();
    try {
        gallery_image($site, 'g/a.jpg', 800, 600);
        gallery_image($site, 'g/b.jpg', 800, 600);
        $html = "<!doctype html>\n<html><head><title>Managed</title>\n  <!-- WYSITE:META title=\"Managed\" -->\n</head><body>\n<!-- WYSITE:BEGIN name=\"page-content\" type=\"page\" label=\"Page\" -->\n<ul class=\"g\"><li><img src=\"g/a.jpg\" alt=\"A\"></li><li><img src=\"g/b.jpg\" alt=\"B\"></li></ul>\n<!-- WYSITE:END name=\"page-content\" -->\n</body></html>\n";
        file_put_contents($site['root'] . '/managed.html', $html);
        $preview = adopt_adopter($site)->preview('managed.html');
        assert_same(null, $preview['meta']);
        assert_same([], $preview['blocks']);
        assert_true($preview['managed']);
        assert_contains('exclude_template', implode(' ', $preview['warnings']));
        adopt_adopter($site)->apply('managed.html');
        $after = (string) file_get_contents($site['root'] . '/managed.html');
        assert_same(1, substr_count($after, 'WYSITE:BEGIN'));
        assert_same(1, substr_count($after, 'WYSITE:META'));
        assert_contains('data-wysite-embed="gallery"', $after);
        assert_not_contains('<ul', $after);
    } finally {
        gallery_done($site);
    }
});

test('GAL-3: the adopt page and its actions are admin-only with CSRF, and the page has no inline script', function (): void {
    [$site, $page] = adopt_fixture(3);
    $get = $_GET;
    try {
        $router = new WYSiteIWYG\Router(['login' => static fn(): array => ['username' => 'ed', 'is_admin' => false], 'adminDenied' => static fn(): never => throw new RuntimeException('admin')]);
        $site['plugins']->registerRoutes($router, static function (): void {
        }, static function (): void {
        });
        foreach (['p--gallery--adopt' => 'GET', 'pd--gallery--adopt-apply' => 'POST', 'pd--gallery--adopt-undo' => 'POST'] as $action => $method) {
            $route = $router->route($action);
            assert_true($route !== null, $action . ' registered');
            assert_same('admin', $route['auth'], $action . ' is admin-only');
            assert_same([$method], $route['methods']);
            if ($method === 'POST') {
                assert_true($route['csrf'], $action . ' checks CSRF');
            }
        }

        $admin = WYSiteIWYG\PluginGallery\GalleryAdmin::class;
        $_GET = [];
        $form = $admin::adoptPage($site['ctx']);
        assert_contains($page, $form);
        assert_contains('(not managed yet)', $form);
        assert_not_contains('<script', $form);

        $_GET = ['path' => $page];
        $before = adopt_snapshot_tree($site['root']);
        $previewHtml = $admin::adoptPage($site['ctx']);
        assert_same($before, adopt_snapshot_tree($site['root']), 'viewing the preview wrote something');
        assert_contains('3</strong> images found', $previewHtml);
        assert_contains('What will change in the page', $previewHtml);
        assert_contains('name="csrf_token"', $previewHtml);
        assert_contains('name="expect_sha1"', $previewHtml);
        assert_not_contains('<script', $previewHtml);
        assert_not_contains(' onclick', $previewHtml);

        $_GET = ['path' => '../etc/passwd.html'];
        assert_contains('Choose an HTML page', $admin::adoptPage($site['ctx']));

        [$ok, $message] = $admin::adoptApply($site['ctx'], ['path' => $page, 'selector' => '', 'visibility' => '', 'gallery_title' => 'My work']);
        assert_true($ok, $message);
        assert_contains('Adopted 3 images', $message);
        assert_contains('Removed script tag', $message);
        $_GET = [];
        assert_contains('Adopted galleries', $admin::adoptPage($site['ctx']));
        $record = adopt_adopter($site)->adoptions()[0];
        [$ok, $message] = $admin::adoptUndo($site['ctx'], $record['id']);
        assert_true($ok, $message);
        [$ok] = $admin::adoptUndo($site['ctx'], 'a_ffffffffff');
        assert_false($ok);
        [$ok] = $admin::adoptApply($site['ctx'], ['path' => 'nope.html']);
        assert_false($ok);
    } finally {
        $_GET = $get;
        gallery_done($site);
    }
});
