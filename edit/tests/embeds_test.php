<?php
declare(strict_types=1);

require_once __DIR__ . '/plugin_helpers.php';

use WYSiteIWYG\Filesystem;
use WYSiteIWYG\Plugins\Embeds;
use WYSiteIWYG\Sanitizer;
use function WYSiteIWYG\Tests\assert_contains;
use function WYSiteIWYG\Tests\assert_false;
use function WYSiteIWYG\Tests\assert_not_contains;
use function WYSiteIWYG\Tests\assert_same;
use function WYSiteIWYG\Tests\assert_true;
use function WYSiteIWYG\Tests\plugin_manager;
use function WYSiteIWYG\Tests\plugin_site;
use function WYSiteIWYG\Tests\plugin_site_done;
use function WYSiteIWYG\Tests\test;

const EMBEDS_TEST_RENDER = '<p class="hello-embed">Hello, world</p><img src="assets/uploads/hello.png" alt="">';
const EMBEDS_TEST_HEAD = '<link rel="stylesheet" href="assets/plugins/hello/hello.css" data-wysite-asset="hello">' . "\n"
    . '<script src="assets/plugins/hello/hello.js" defer data-wysite-asset="hello"></script>' . "\n";

/** A hand-written page whose bytes a re-serializer would change (odd quoting, unclosed <b>, entities). */
function embeds_test_page(string $inner, string $prefix = ''): string
{
    return "<!DOCTYPE html>\n<html><head><meta charset=utf-8><base href=\"./\"><title>T &amp; T</title>\n</head>\n<body>\n<p class='x'>before &nbsp; <b>bold</p>\n"
        . '<div class="wysite-embed" data-wysite-embed="hello" data-embed-id="world">' . $prefix . $inner . "</div>\n<p>after {{X}}</p>\n</body></html>\n";
}

test('PLG-2: a page write renders the embed server-side and leaves every other byte alone', function (): void {
    $site = plugin_site(['hello'], ['hello']);
    try {
        $file = $site['root'] . '/odd.html';
        Filesystem::writeSitePage($file, embeds_test_page('<b>client-supplied</b><script>alert(1)</script>'));
        $expected = str_replace("</head>", EMBEDS_TEST_HEAD . '</head>', embeds_test_page(EMBEDS_TEST_RENDER));
        assert_same($expected, (string) file_get_contents($file));

        // Saving again is a no-op: same render, one copy of each asset.
        Filesystem::writeSitePage($file, (string) file_get_contents($file));
        assert_same($expected, (string) file_get_contents($file));

        // Removing the embed removes its head assets.
        Filesystem::writeSitePage($file, str_replace('data-wysite-embed="hello"', 'data-gone="hello"', $expected));
        assert_not_contains('data-wysite-asset', (string) file_get_contents($file));
    } finally {
        plugin_site_done($site);
    }
});

test('PLG-2: pages without a <base> get ../ prefixed URLs; nested embeds are handled once', function (): void {
    $site = plugin_site(['hello'], ['hello']);
    try {
        Filesystem::ensureDirectory($site['root'] . '/work');
        $file = $site['root'] . '/work/index.html';
        $html = "<html><head>\n</head><body><div data-wysite-embed=\"hello\" data-embed-id=\"a\"><div data-wysite-embed=\"hello\" data-embed-id=\"b\">x</div></div></body></html>";
        Filesystem::writeSitePage($file, $html);
        $out = (string) file_get_contents($file);
        assert_contains('<img src="../assets/uploads/hello.png"', $out);
        assert_contains('href="../assets/plugins/hello/hello.css"', $out);
        assert_contains('Hello, a', $out);
        assert_not_contains('Hello, b', $out);
        assert_same(1, substr_count($out, 'hello.js'));
    } finally {
        plugin_site_done($site);
    }
});

test('PLG-2: embeds render on block save, page create and import, rebuild and theme apply', function (): void {
    $site = plugin_site(['hello'], ['hello']);
    try {
        $path = $site['generator']->createPage('Work', 'work');
        $site['repository']->updateBlock($path, 'page-content', '<p>Intro</p><div class="wysite-embed" data-wysite-embed="hello" data-embed-id="world">stale</div>');
        $html = (string) file_get_contents($site['root'] . '/' . $path);
        assert_contains('<p class="hello-embed">Hello, world</p>', $html);
        assert_not_contains('stale', $html);
        assert_same(1, substr_count($html, 'data-wysite-asset="hello"></script>'));
        $block = $site['repository']->getPage($path)['blocks'];
        assert_contains('Hello, world', implode('', array_column($block, 'content')));

        $site['plugins']->settingsFor('hello')->save(['greeting' => 'Howdy']);
        $site['generator']->rebuildAllPages();
        $html = (string) file_get_contents($site['root'] . '/' . $path);
        assert_contains('Howdy, world', $html, 'rebuild renders fresh');
        assert_same(1, substr_count($html, 'hello.css'));

        $site['plugins']->settingsFor('hello')->save(['greeting' => 'Hey']);
        $site['generator']->applyTheme($site['themes']->currentThemeId());
        $html = (string) file_get_contents($site['root'] . '/' . $path);
        assert_contains('Hey, world', $html, 'theme apply renders fresh');
        assert_same(1, substr_count($html, 'hello.js'));

        // An imported page carrying an embed placeholder is filled on import.
        file_put_contents($site['root'] . '/legacy.html', '<html><head><title>Legacy</title></head><body><main><h1>Legacy</h1><p>Text</p><div data-wysite-embed="hello" data-embed-id="old"></div></main></body></html>');
        $site['generator']->importExistingPage('legacy.html');
        assert_contains('Hey, old', (string) file_get_contents($site['root'] . '/legacy.html'));
    } finally {
        plugin_site_done($site);
    }
});

test('PLG-2: Embeds::rerender() updates every page with that embed, exclude_template pages too', function (): void {
    $site = plugin_site(['hello'], ['hello']);
    try {
        $path = $site['generator']->createPage('Gallery', 'gallery');
        $site['repository']->updateBlock($path, 'page-content', '<div data-wysite-embed="hello" data-embed-id="world"></div>');
        $site['plugins']->settingsFor('hello')->save(['greeting' => 'Bonjour']);
        assert_same(1, $site['plugins']->embeds()->rerender('hello', 'world'));
        assert_contains('Bonjour, world', (string) file_get_contents($site['root'] . '/' . $path));
        assert_same(0, $site['plugins']->embeds()->rerender('hello', 'world'), 'unchanged pages are not rewritten');
        assert_same(0, $site['plugins']->embeds()->rerender('hello', 'other'));
    } finally {
        plugin_site_done($site);
    }
});

test('REVIEW: an embed id that is not a plain slug never reaches the renderer', function (): void {
    $site = plugin_site(['hello'], ['hello']);
    try {
        $file = $site['root'] . '/ids.html';
        foreach (['../../storage/users.local', 'a/b', 'x y', str_repeat('a', 65), "a\nb"] as $bad) {
            $page = str_replace('data-embed-id="world"', 'data-embed-id="' . htmlspecialchars($bad) . '"', embeds_test_page('<p>kept</p>'));
            Filesystem::writeSitePage($file, $page);
            assert_same($page, (string) file_get_contents($file), 'not rendered: ' . $bad);
            assert_contains('invalid id', json_encode($site['plugins']->embeds()->lastIssues()));
        }
        // Plain slugs (and no id at all) still render.
        foreach (['world', 'My_Gallery-2', ''] as $good) {
            Filesystem::writeSitePage($file, str_replace('data-embed-id="world"', 'data-embed-id="' . $good . '"', embeds_test_page('')));
            assert_contains('hello-embed', (string) file_get_contents($file), 'rendered: ' . $good);
        }
    } finally {
        plugin_site_done($site);
    }
});

test('PLG-2: a missing plugin or a failing render keeps the existing inner HTML and is reported', function (): void {
    $site = plugin_site(['hello']);
    try {
        $file = $site['root'] . '/keep.html';
        $page = embeds_test_page('<p>last good render</p>');
        Filesystem::writeSitePage($file, $page);
        assert_same($page, (string) file_get_contents($file), 'disabled plugin: untouched');
        $report = (new WYSiteIWYG\SiteReport($site['root'], $site['repository']))->migrationReport([], []);
        $types = array_column($report['keep.html'] ?? [], 'type');
        assert_true(in_array('Plugin embed', $types, true), 'listed in the site report');
        assert_contains('missing or disabled', implode(' ', array_column($report['keep.html'], 'detail')));

        $site['plugins']->enable('hello');
        $failing = str_replace('data-embed-id="world"', 'data-embed-id="world" data-fail', $page);
        Filesystem::writeSitePage($file, $failing);
        assert_same($failing, (string) file_get_contents($file), 'render failure: untouched');
        assert_contains('render failed: asked to fail', implode(' ', Embeds::issuesIn($failing, 'keep.html')));

        // Disabling later: the page keeps the rendered HTML (and stops being re-rendered).
        Filesystem::writeSitePage($file, $page);
        $rendered = (string) file_get_contents($file);
        assert_contains('Hello, world', $rendered);
        $site['plugins']->disable('hello');
        Filesystem::writeSitePage($file, $rendered);
        assert_same($rendered, (string) file_get_contents($file));
    } finally {
        plugin_site_done($site);
    }
});

test('PLG-2: enabling publishes public/ to assets/plugins/<id>/, disabling removes it', function (): void {
    $site = plugin_site(['hello']);
    try {
        file_put_contents($site['edit'] . '/plugins/hello/public/evil.php', '<?php echo 1;');
        file_put_contents($site['edit'] . '/plugins/hello/public/.hidden.css', 'x');
        $site['plugins']->enable('hello');
        $dir = $site['root'] . '/assets/plugins/hello';
        assert_same((string) file_get_contents($site['edit'] . '/plugins/hello/public/hello.css'), (string) file_get_contents($dir . '/hello.css'));
        assert_false(file_exists($dir . '/evil.php'), 'only static files are published');
        assert_false(file_exists($dir . '/.hidden.css'));

        // A new version on disk republishes on the next boot.
        file_put_contents($site['edit'] . '/plugins/hello/public/hello.css', '.v2{}');
        $json = $site['edit'] . '/plugins/hello/plugin.json';
        file_put_contents($json, str_replace('"1.0.0"', '"1.1.0"', (string) file_get_contents($json)));
        $next = plugin_manager($site);
        assert_same('.v2{}', (string) file_get_contents($dir . '/hello.css'));

        $next->disable('hello');
        assert_false(is_dir($dir));
    } finally {
        plugin_site_done($site);
    }
});

test('PLG-2: the sanitizer keeps exactly the plugin asset script tags of enabled plugins', function (): void {
    $site = plugin_site(['hello'], ['hello']);
    try {
        $doc = static fn(string $head): string => Sanitizer::document('<!doctype html><html><head>' . $head . '</head><body><p>x</p></body></html>');
        $ok = '<script src="assets/plugins/hello/hello.js" defer data-wysite-asset="hello"></script>';
        assert_contains('assets/plugins/hello/hello.js', $doc($ok));
        assert_false(Sanitizer::lastRemovedActiveContent());
        assert_contains('../../assets/plugins/hello/hello.js', $doc(str_replace('"assets/', '"../../assets/', $ok)));

        foreach ([
            'other plugin id' => str_replace('data-wysite-asset="hello"', 'data-wysite-asset="gallery"', $ok),
            'path outside the plugin' => str_replace('plugins/hello/hello.js', 'plugins/hello/../../evil.js', $ok),
            'other folder' => str_replace('assets/plugins/hello/', 'assets/uploads/', $ok),
            'absolute URL' => str_replace('src="assets/', 'src="https://evil.example/assets/', $ok),
            'extra attribute' => str_replace(' defer', ' defer type="module"', $ok),
            'inline code' => str_replace('></script>', '>alert(1)</script>', $ok),
            'no defer' => str_replace(' defer', '', $ok),
            'id mismatch' => str_replace('plugins/hello/', 'plugins/gallery/', $ok),
        ] as $case => $tag) {
            assert_not_contains('<script', $doc($tag), $case);
        }

        $site['plugins']->deactivate();
        assert_not_contains('<script', $doc($ok), 'disabled plugins get nothing');
    } finally {
        plugin_site_done($site);
    }
});

test('PLG-2: the editor embed list and the site export use server renders', function (): void {
    $site = plugin_site(['hello'], ['hello']);
    try {
        assert_same([[
            'type' => 'hello',
            'plugin' => 'hello',
            'label' => 'Hello box',
            'insertable' => true,
            'editPage' => '/edit/index.php?action=plugin&plugin=hello&page=greetings',
            'items' => [['id' => 'world', 'label' => 'World']],
        ]], $site['plugins']->embeds()->listForEditor(['username' => 'ed', 'is_admin' => false]));

        if (!class_exists(ZipArchive::class)) {
            return;
        }
        // A page copied in by hand (never written through the editor) still exports rendered.
        file_put_contents($site['root'] . '/raw.html', embeds_test_page('stale'));
        $zipFile = (new WYSiteIWYG\ThemePackage($site['root'], $site['themes']))->exportSite();
        $zip = new ZipArchive();
        $zip->open($zipFile);
        $exported = (string) $zip->getFromName('raw.html');
        $zip->close();
        @unlink($zipFile);
        assert_contains('Hello, world', $exported);
        assert_contains('hello.css', $exported);
        assert_same(embeds_test_page('stale'), (string) file_get_contents($site['root'] . '/raw.html'), 'export does not write pages');
    } finally {
        plugin_site_done($site);
    }
});
