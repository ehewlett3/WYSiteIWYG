<?php
declare(strict_types=1);

use WYSiteIWYG\RootHtaccess;
use function WYSiteIWYG\Tests\assert_contains;
use function WYSiteIWYG\Tests\assert_false;
use function WYSiteIWYG\Tests\assert_not_contains;
use function WYSiteIWYG\Tests\assert_same;
use function WYSiteIWYG\Tests\assert_true;
use function WYSiteIWYG\Tests\make_site;
use function WYSiteIWYG\Tests\test;

/** The root .htaccess releases up to 2026-11 shipped (unzipped into every site). */
function htaccess_test_legacy(): string
{
    return (string) (new ReflectionClassConstant(RootHtaccess::class, 'LEGACY_LATEST'))->getValue();
}

/** A hand-built site like hewletthill.ca: flat pages with relative asset links, not managed. */
function htaccess_test_static_site(array $site): void
{
    mkdir($site['root'] . '/assets/css', 0775, true);
    file_put_contents($site['root'] . '/assets/css/style.css', 'body{}');
    foreach (['index' => 'Home', 'about' => 'About', 'contact' => 'Contact'] as $slug => $title) {
        file_put_contents($site['root'] . '/' . $slug . '.html', '<!doctype html><html><head><title>' . $title . '</title>'
            . '<link rel="stylesheet" href="assets/css/style.css"></head><body><nav><ul><li><a href="index.html">Home</a></li>'
            . '<li><a href="about.html">About</a></li><li><a href="contact.html">Contact</a></li></ul></nav>'
            . '<main><p>' . $title . ' text.</p></main></body></html>');
    }
}

test('HTA-1: WYSiteIWYG blocks go to the top in a fixed order; the owner\'s lines are kept', function (): void {
    $site = make_site();
    $file = new RootHtaccess($site['root']);
    $wordpress = "# BEGIN WordPress\n<IfModule mod_rewrite.c>\nRewriteEngine On\nRewriteRule . /index.php [L]\n</IfModule>\n# END WordPress\n";
    file_put_contents($file->path(), $wordpress);

    assert_same('written', $file->write('redirects', 'Redirect 301 /old /new'));
    assert_same('written', $file->write('core', RootHtaccess::coreRules()));
    $contents = $file->contents();
    assert_true(strpos($contents, '# BEGIN WYSiteIWYG core') < strpos($contents, '# BEGIN WYSiteIWYG redirects'), 'core before redirects');
    assert_true(strpos($contents, '# END WYSiteIWYG redirects') < strpos($contents, '# BEGIN WordPress'), 'our rules run before a WordPress catch-all');
    assert_contains($wordpress, $contents, 'WordPress\'s block is byte-for-byte the same');

    $mtime = filemtime($file->path());
    assert_same('unchanged', $file->write('redirects', "Redirect 301 /old /new\n"));
    assert_same('unchanged', $file->write('clean-urls', ''), 'removing a block that is not there');
    clearstatcache();
    assert_same($mtime, filemtime($file->path()));

    $file->write('redirects', '');
    $file->write('core', '');
    assert_same($wordpress, $file->contents(), 'with our blocks gone, the owner\'s file is exactly as before');

    // A file holding only our blocks is removed once they all are.
    unlink($file->path());
    $file->write('core', RootHtaccess::coreRules());
    $file->write('core', '');
    assert_false(is_file($file->path()));
});

test('HTA-1: a write that turns the site into an HTTP 500 is undone; install writes only when it can check', function (): void {
    $site = make_site();
    $file = new RootHtaccess($site['root']);
    file_put_contents($file->path(), "# mine\n");
    $statuses = [200, 500];
    $file->setProbe(static function () use (&$statuses): ?int {
        return array_shift($statuses);
    });
    assert_same('reverted', $file->write('directory-index', RootHtaccess::directoryIndexRules(false)));
    assert_same("# mine\n", $file->contents());

    $file->setProbe(static fn(): ?int => 200);
    assert_same('written', $file->write('directory-index', RootHtaccess::directoryIndexRules(false)));

    // The install's core block needs a check that worked, before and after.
    $other = make_site();
    assert_same('unverified', $other['generator']->writeCoreHtaccess(), 'no probe (CLI, tests): nothing written');
    assert_false(is_file($other['root'] . '/.htaccess'));
    $other['generator']->setHtaccessProbe(static fn(): ?int => null);
    assert_same('unverified', $other['generator']->writeCoreHtaccess(), 'loopback blocked: nothing written');
    assert_false(is_file($other['root'] . '/.htaccess'));
    $other['generator']->setHtaccessProbe(static fn(): ?int => 200);
    assert_same('written', $other['generator']->writeCoreHtaccess());
    assert_contains('# BEGIN WYSiteIWYG core', (string) file_get_contents($other['root'] . '/.htaccess'));
    assert_not_contains('Options', (string) file_get_contents($other['root'] . '/.htaccess'), 'no directive that needs AllowOverride Options');
});

test('HTA-1: the root .htaccess earlier releases shipped is recognised, as shipped or edited', function (): void {
    $site = make_site();
    $file = new RootHtaccess($site['root']);
    $legacy = htaccess_test_legacy();
    assert_same('none', $file->legacyState(), 'no file');
    assert_true(in_array(RootHtaccess::blobId($legacy), (array) (new ReflectionClassConstant(RootHtaccess::class, 'LEGACY_BLOBS'))->getValue(), true));

    file_put_contents($file->path(), $legacy);
    assert_same('stock', $file->legacyState());
    assert_true($file->legacyRedirectsHtml());
    file_put_contents($file->path(), $legacy . "\n# BEGIN WYSiteIWYG redirects\nRedirect 301 /a /b\n# END WYSiteIWYG redirects\n");
    assert_same('stock', $file->legacyState(), 'WYSiteIWYG\'s own blocks don\'t count');

    // What the owner did on hewletthill.ca: took the .html redirect out by hand.
    $edited = str_replace("RewriteCond %{THE_REQUEST} \\s/+(.+?)\\.html(?:[\\s?]|$) [NC]\nRewriteRule ^(.+)\\.html$ %{ENV:WYBASE}$1/ [R=301,L,NE]\n", '', $legacy);
    assert_true($edited !== $legacy);
    file_put_contents($file->path(), $edited);
    assert_same('edited', $file->legacyState());
    assert_false($file->legacyRedirectsHtml());

    file_put_contents($file->path(), $legacy . "Redirect 301 /mine /yours\n");
    assert_same('none', $file->legacyState(), 'a line of the owner\'s own: never replaced');
    file_put_contents($file->path(), "RewriteEngine On\nRewriteRule . /index.php [L]\n");
    assert_same('none', $file->legacyState());
});

test('HTA-1: a hand-built .html site gets its addresses back from the old shipped file', function (): void {
    $site = make_site();
    htaccess_test_static_site($site);
    file_put_contents($site['root'] . '/.htaccess', htaccess_test_legacy());

    $note = $site['generator']->migrateLegacyHtaccess();
    assert_contains('about.html stays about.html', (string) $note);
    $contents = (string) file_get_contents($site['root'] . '/.htaccess');
    assert_contains('# BEGIN WYSiteIWYG core', $contents);
    foreach (['WYBASE', '.html$', 'DirectoryIndex', 'Options', 'HANDOFF', '^doc'] as $gone) {
        assert_not_contains($gone, $contents, $gone . ' is gone');
    }
    assert_same('folder', $site['settings']->get('url_style'));
    assert_same(htaccess_test_legacy(), file_get_contents($site['edit'] . '/storage/root-htaccess.previous'), 'the old file is kept');
    assert_same('none', $site['generator']->rootHtaccess()->legacyState());
    assert_same(null, $site['generator']->migrateLegacyHtaccess(), 'runs once');

    // The pages themselves were never touched.
    assert_contains('href="assets/css/style.css"', (string) file_get_contents($site['root'] . '/about.html'));
    assert_not_contains('<base', (string) file_get_contents($site['root'] . '/about.html'));
});

test('HTA-1: an edited copy is converted only on request, and its removed redirect stays removed', function (): void {
    $site = make_site();
    $site['generator']->createPage('About', 'about');
    // A flat page built by an earlier version for the clean-URL rules.
    $site['settings']->update(['url_style' => 'flat']);
    $site['generator']->createPage('Team', 'team');
    $site['settings']->update(['url_style' => 'folder']);
    $edited = str_replace("RewriteRule ^(.+)\\.html$ %{ENV:WYBASE}$1/ [R=301,L,NE]\n", '', htaccess_test_legacy());
    file_put_contents($site['root'] . '/.htaccess', $edited);

    assert_same(null, $site['generator']->migrateLegacyHtaccess());
    assert_same($edited, file_get_contents($site['root'] . '/.htaccess'), 'left alone until the owner asks');
    assert_true($site['generator']->migrateLegacyHtaccess(true) !== null);
    assert_not_contains('clean-urls', (string) file_get_contents($site['root'] . '/.htaccess'), 'the owner had removed the redirect');
    assert_same('folder', $site['settings']->get('url_style'));
});

test('HTA-1: a site whose pages were built for clean URLs keeps them (the older "Flat files" style)', function (): void {
    $site = make_site('/sub/');
    $site['settings']->update(['url_style' => 'flat']);
    $site['generator']->createPage('About', 'about');
    $site['settings']->update(['url_style' => 'folder']); // the setting only chose new page files then
    file_put_contents($site['root'] . '/index.php', '<?php // WordPress');
    file_put_contents($site['root'] . '/.htaccess', htaccess_test_legacy());

    $note = (string) $site['generator']->migrateLegacyHtaccess();
    assert_contains('keep their clean addresses', $note);
    assert_same('flat', $site['settings']->get('url_style'));
    $contents = (string) file_get_contents($site['root'] . '/.htaccess');
    assert_contains('# BEGIN WYSiteIWYG clean-urls', $contents);
    assert_contains('RewriteRule ^(?!edit/)(.+)\.html$ %{ENV:WYBASE}$1/ [R=301,L,NE]', $contents);
    assert_contains("DirectoryIndex index.php index.html", $contents, 'WordPress keeps the home page until go-live, as before');
    assert_same('/about/', $site['repository']->publicUrlForPath('about.html'));

    // A Git checkout's file is tracked: git pull updates it, not WYSiteIWYG.
    $git = make_site();
    mkdir($git['root'] . '/.git');
    file_put_contents($git['root'] . '/.htaccess', htaccess_test_legacy());
    assert_same(null, $git['generator']->migrateLegacyHtaccess());
    assert_same(htaccess_test_legacy(), file_get_contents($git['root'] . '/.htaccess'));
});

test('HTA-2: by default a flat page is served, linked and based at its own address', function (): void {
    $site = make_site('/sub/');
    $site['settings']->update(['canonical_base_url' => 'https://example.org/sub/']);
    htaccess_test_static_site($site);
    $site['generator']->importExistingPage('about.html');
    $site['generator']->importExistingPage('contact.html');
    $site['generator']->syncMenu('<ul><li><a href="index.html">Home</a></li><li><a href="about.html">About</a></li><li><a href="contact.html">Contact</a></li></ul>');

    $about = (string) file_get_contents($site['root'] . '/about.html');
    assert_true(is_file($site['root'] . '/assets/site.css'), 'adopting a page publishes the stylesheet it links, even with no theme applied yet');
    assert_contains('<base href="./">', $about, 'served at /sub/about.html: its folder is the site root');
    assert_contains('<link rel="canonical" href="https://example.org/sub/about.html">', $about);
    assert_same('/about.html', $site['repository']->publicUrlForPath('about.html'));
    assert_contains('<a href="about.html" class="is-current" aria-current="page">About</a>', $about, 'the menu marks the page it is on');
    assert_not_contains('<a href="contact.html" class="is-current"', $about);

    $site['generator']->rebuildTagPages();
    assert_contains('https://example.org/sub/about.html', (string) file_get_contents($site['root'] . '/sitemap.xml'));
    assert_false(is_file($site['root'] . '/.htaccess'), 'nothing needed a server rule');

    $site['generator']->addMenuLink('contact.html', 'Contact again');
    assert_contains('<a href="contact.html">Contact again</a>', (string) file_get_contents($site['root'] . '/about.html'));
});

test('HTA-2: "Convert to clean addresses" moves pages, keeps old addresses, and writes real 301s', function (): void {
    $site = make_site('/sub/');
    $site['settings']->update(['canonical_base_url' => 'https://example.org/sub/']);
    htaccess_test_static_site($site);
    $site['generator']->importExistingPage('about.html');
    $site['generator']->syncMenu('<ul><li><a href="index.html">Home</a></li><li><a href="about.html#team">About</a></li><li><a href="https://elsewhere.example/about.html">Elsewhere</a></li></ul>');

    $result = $site['generator']->convertToFolderUrls();
    assert_same(['about.html'], $result['moved']);
    $moved = (string) file_get_contents($site['root'] . '/about/index.html');
    assert_contains('<base href="../">', $moved);
    assert_contains('<link rel="canonical" href="https://example.org/sub/about/">', $moved, 'the canonical address moves with the page');
    assert_contains('href="about/#team"', $moved, 'the menu follows the move and keeps the fragment');
    assert_contains('href="https://elsewhere.example/about.html"', $moved, 'another site\'s link is left alone');
    assert_contains('url=/sub/about/', (string) file_get_contents($site['root'] . '/about.html'));

    $contents = (string) file_get_contents($site['root'] . '/.htaccess');
    assert_contains('# BEGIN WYSiteIWYG moved-pages', $contents);
    assert_contains('RewriteRule ^about\.html$ %{ENV:WYBASE}about/ [R=301,L,NE]', $contents);
    assert_not_contains('contact', $contents, 'pages that were not moved never redirect');
    assert_same(['about.html' => 'about/index.html'], json_decode((string) file_get_contents($site['edit'] . '/storage/page-moves.json'), true));

    // Renaming it later: both old addresses still arrive.
    $target = $site['generator']->movePage('about/index.html', 'team');
    assert_same('team/index.html', $target);
    $contents = (string) file_get_contents($site['root'] . '/.htaccess');
    assert_contains('RewriteRule ^about/(?:index\.html)?$ %{ENV:WYBASE}team/ [R=301,L,NE]', $contents);
    assert_contains('RewriteRule ^about\.html$ %{ENV:WYBASE}about/ [R=301,L,NE]', $contents);

    // A real page put back at an old address is no longer redirected.
    unlink($site['root'] . '/about.html');
    $site['generator']->syncMovedPages();
    assert_not_contains('about\.html', (string) file_get_contents($site['root'] . '/.htaccess'));
});

test('HTA-2: the clean-urls block follows the URL style; feeds and go-live set DirectoryIndex', function (): void {
    $site = make_site();
    $site['settings']->update(['url_style' => 'flat']);
    $site['generator']->createPage('About', 'about');
    $site['generator']->rebuildTagPages();
    assert_contains('# BEGIN WYSiteIWYG clean-urls', (string) file_get_contents($site['root'] . '/.htaccess'));
    assert_same('/about/', $site['repository']->publicUrlForPath('about.html'));

    $site['settings']->update(['url_style' => 'folder']);
    $site['generator']->rebuildTagPages();
    assert_not_contains('clean-urls', (string) @file_get_contents($site['root'] . '/.htaccess'));
    assert_same('/about.html', $site['repository']->publicUrlForPath('about.html'));
    assert_contains('<base href="../">', (string) file_get_contents($site['root'] . '/about.html'), 'built for /about/');
    $site['generator']->rebuildPageForActiveTemplate('about.html'); // what Save settings' rebuild does
    assert_contains('<base href="./">', (string) file_get_contents($site['root'] . '/about.html'), 'rebuilt for /about.html');

    // A migrated WordPress site still in the same folder.
    file_put_contents($site['edit'] . '/storage/import-sources.local.json', '{}');
    file_put_contents($site['root'] . '/index.php', '<?php // WordPress');
    $site['generator']->createBlogPost('Hello', 'hello', 'First post', '#blog');
    $site['generator']->rebuildTagPages();
    assert_true(is_file($site['root'] . '/feed/index.xml'));
    assert_contains('DirectoryIndex index.php index.html index.htm index.xml', (string) file_get_contents($site['root'] . '/.htaccess'));
    assert_false($site['generator']->directoryIndexWentLive());

    $site['generator']->syncDirectoryIndex(true);
    assert_true($site['generator']->directoryIndexWentLive());
    $site['generator']->rebuildTagPages();
    assert_contains('DirectoryIndex index.html index.htm index.php index.xml', (string) file_get_contents($site['root'] . '/.htaccess'), 'go-live sticks');
});
