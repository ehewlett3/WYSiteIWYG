<?php
declare(strict_types=1);

require_once __DIR__ . '/plugin_helpers.php';

use WYSiteIWYG\Filesystem;
use WYSiteIWYG\Plugins\Embeds;
use WYSiteIWYG\Plugins\PluginManager;
use function WYSiteIWYG\Tests\assert_contains;
use function WYSiteIWYG\Tests\assert_false;
use function WYSiteIWYG\Tests\assert_not_contains;
use function WYSiteIWYG\Tests\assert_same;
use function WYSiteIWYG\Tests\assert_throws;
use function WYSiteIWYG\Tests\assert_true;
use function WYSiteIWYG\Tests\make_site;
use function WYSiteIWYG\Tests\plugin_site_done;
use function WYSiteIWYG\Tests\test;

/*
 * GAL-1/GAL-2: the bundled gallery plugin. The plugin classes are loaded once
 * per process, so these tests use the real edit/plugins/ folder (with a scratch
 * storage folder and site) instead of per-site copies.
 */

/** A scratch site with the real gallery plugin enabled. @return array<string, mixed> */
function gallery_site(string $siteBaseUrl = '/'): array
{
    PluginManager::active()?->deactivate();
    $site = make_site($siteBaseUrl);
    $site['settings'] = $site['generator']->settings();
    $site['media'] = new WYSiteIWYG\MediaLibrary($site['root'], $site['edit']);
    $site['importer'] = new WYSiteIWYG\ExternalSiteImporter($site['root'], $site['edit']);
    $site['errorLog'] = ini_set('error_log', $site['edit'] . '/storage/php-errors.log');
    $site['plugins'] = gallery_manager($site);
    $site['plugins']->enable('gallery');
    $site['ctx'] = $site['plugins']->context('gallery', ['username' => 'admin', 'is_admin' => true]);
    $site['gallery'] = WYSiteIWYG\PluginGallery\GalleryService::for($site['ctx']);

    return $site;
}

function gallery_manager(array $site): PluginManager
{
    PluginManager::active()?->deactivate();
    $manager = new PluginManager(dirname(__DIR__) . '/plugins', $site['edit'] . '/storage', [
        'rootPath' => $site['root'], 'editPath' => $site['edit'], 'appUrl' => '/edit', 'siteBaseUrl' => '/',
        'repository' => $site['repository'], 'generator' => $site['generator'], 'settings' => $site['settings'],
        'media' => $site['media'], 'externalImporter' => $site['importer'],
    ]);
    $manager->boot();

    return $manager;
}

/** Write a JPEG (or a 1x1 PNG-in-disguise without GD) at a site-relative path; returns the path. */
function gallery_image(array $site, string $path, int $width = 1200, int $height = 800, int $shade = 120): string
{
    Filesystem::ensureDirectory(dirname($site['root'] . '/' . $path));
    if (function_exists('imagecreatetruecolor')) {
        $image = imagecreatetruecolor($width, $height);
        imagefilledrectangle($image, 0, 0, $width, $height, imagecolorallocate($image, $shade, 90, 200 - $shade));
        ob_start();
        imagejpeg($image, null, 80);
        file_put_contents($site['root'] . '/' . $path, (string) ob_get_clean());
    } else {
        file_put_contents($site['root'] . '/' . $path, (string) base64_decode('/9j/4AAQSkZJRgABAQEASABIAAD/2wBDAP//////////////////////////////////////////////////////////////////////////////////////wgALCAABAAEBAREA/8QAFBABAAAAAAAAAAAAAAAAAAAAAP/aAAgBAQABPxA=', true));
    }

    return $path;
}

function gallery_done(array $site): void
{
    plugin_site_done($site);
}

/** Items for create(): n images, variants generated when GD exists. */
function gallery_items(array $site, int $count = 3, int $width = 1200): array
{
    $items = [];
    for ($i = 1; $i <= $count; $i++) {
        $items[] = ['src' => gallery_image($site, 'assets/uploads/g/p' . $i . '.jpg', $width, 800, 40 * $i), 'alt' => 'Picture ' . $i, 'caption' => $i === 2 ? 'Second <b>"one"</b>' : ''];
    }

    return $items;
}

function gallery_page(array $site, string $title, string $slug, string $body): string
{
    $path = $site['generator']->createPage($title, $slug);
    $site['repository']->updateBlock($path, 'page-content', $body);

    return $path;
}

function gallery_embed(string $id): string
{
    return WYSiteIWYG\PluginGallery\GalleryService::embedMarkup($id);
}

function gallery_item_ids(array $gallery): array
{
    return array_column($gallery['items'], 'id');
}

test('GAL-1: the plugin enables, publishes its viewer assets and registers the embed', function (): void {
    $site = gallery_site();
    try {
        assert_true($site['plugins']->isLoaded('gallery'), (string) $site['plugins']->error('gallery'));
        assert_true(is_file($site['root'] . '/assets/plugins/gallery/gallery.js'));
        assert_true(is_file($site['root'] . '/assets/plugins/gallery/gallery.css'));
        $types = array_column($site['plugins']->embeds()->listForEditor(), 'type');
        assert_true(in_array('gallery', $types, true));
    } finally {
        gallery_done($site);
    }
});

test('GAL-1: add, reorder, replace and remove items keep item ids stable', function (): void {
    $site = gallery_site();
    try {
        $gallery = $site['gallery']->create('Portfolio', gallery_items($site, 3));
        assert_same('portfolio', $gallery['id']);
        $ids = gallery_item_ids($gallery);
        assert_same(3, count(array_unique($ids)));

        // Reorder: the same ids in a new order.
        $gallery['items'] = [$gallery['items'][2], $gallery['items'][0], $gallery['items'][1]];
        $saved = $site['gallery']->save($gallery)['gallery'];
        assert_same([$ids[2], $ids[0], $ids[1]], gallery_item_ids($saved));
        assert_same([$ids[2], $ids[0], $ids[1]], gallery_item_ids($site['gallery']->get('portfolio')), 'reload after save');

        // Replace: new file, same id, alt and caption kept.
        $replacement = $site['gallery']->itemFromPath(gallery_image($site, 'assets/uploads/g/new.jpg', 1000, 500));
        $middle = $saved['items'][1];
        $saved['items'][1] = ['src' => $replacement['src'], 'width' => $replacement['width'], 'height' => $replacement['height'], 'variants' => $replacement['variants']] + $middle;
        $saved = $site['gallery']->save($saved)['gallery'];
        assert_same($ids[0], $saved['items'][1]['id']);
        assert_same('assets/uploads/g/new.jpg', $saved['items'][1]['src']);
        assert_same('Picture 1', $saved['items'][1]['alt']);
        assert_same(1000, $saved['items'][1]['width']);

        // Remove.
        array_splice($saved['items'], 0, 1);
        $saved = $site['gallery']->save($saved)['gallery'];
        assert_same([$ids[0], $ids[1]], gallery_item_ids($saved));

        // Add: a fresh id that is not one of the old ones.
        $saved['items'][] = $site['gallery']->itemFromPath(gallery_image($site, 'assets/uploads/g/added.jpg', 600, 600));
        $saved = $site['gallery']->save($saved)['gallery'];
        assert_same(3, count($saved['items']));
        assert_false(in_array($saved['items'][2]['id'], $ids, true));
    } finally {
        gallery_done($site);
    }
});

test('GAL-1: the render is semantic, portable, escaped and works without JavaScript', function (): void {
    $site = gallery_site();
    try {
        $site['gallery']->create('Portfolio', gallery_items($site, 3), ['layout' => ['columns' => ['desktop' => 4, 'tablet' => 3, 'mobile' => 2], 'gap' => 24]]);
        $path = gallery_page($site, 'Work', 'work', '<p>Intro</p>' . gallery_embed('portfolio'));
        $html = (string) file_get_contents($site['root'] . '/' . $path);
        assert_contains('<div class="wysite-gallery wg-cols-4 wg-cols-md-3 wg-cols-sm-2 wg-gap-24" role="group" aria-label="Portfolio" data-wg-viewer="1">', $html);
        assert_same(3, substr_count($html, '<a class="wysite-gallery__item" href="assets/uploads/g/p'));
        assert_same(3, substr_count($html, 'loading="lazy"'));
        assert_contains('<figcaption class="wysite-gallery__caption">Second &lt;b&gt;&quot;one&quot;&lt;/b&gt;</figcaption>', $html);
        assert_contains('alt="Picture 1"', $html);
        // DOM order = author order.
        assert_true(strpos($html, 'p1.jpg') < strpos($html, 'p2.jpg') && strpos($html, 'p2.jpg') < strpos($html, 'p3.jpg'));
        // No inline styles, scripts or handlers inside the gallery; the head carries the two assets.
        $inner = substr($html, (int) strpos($html, '<div class="wysite-gallery'));
        $inner = substr($inner, 0, (int) strpos($inner, '</div>') + 6);
        assert_not_contains('style=', $inner);
        assert_not_contains('<script', $inner);
        assert_not_contains(' onclick', $inner);
        assert_contains('<link rel="stylesheet" href="assets/plugins/gallery/gallery.css" data-wysite-asset="gallery">', $html);
        assert_contains('<script src="assets/plugins/gallery/gallery.js" defer data-wysite-asset="gallery"></script>', $html);
        assert_same(1, substr_count($html, 'gallery.js'));
    } finally {
        gallery_done($site);
    }
});

test('GAL-1: thumbnails use variants and never the full original; intrinsic size matches', function (): void {
    if (!WYSiteIWYG\PluginGallery\Variants::gdAvailable()) {
        echo "  (skipped: GD missing)\n";
        return;
    }
    $site = gallery_site();
    try {
        $gallery = $site['gallery']->create('Big', gallery_items($site, 1, 2000));
        $item = $gallery['items'][0];
        assert_same([480, 960], array_column($item['variants'], 'width'));
        assert_same('assets/uploads/g/p1-480w.jpg', $item['variants'][0]['src']);
        $info = getimagesize($site['root'] . '/assets/uploads/g/p1-960w.jpg');
        assert_same(960, $info[0]);
        assert_same(384, $info[1]);

        $path = gallery_page($site, 'Big', 'big', gallery_embed('big'));
        $html = (string) file_get_contents($site['root'] . '/' . $path);
        assert_contains('<img class="wysite-gallery__image" src="assets/uploads/g/p1-960w.jpg" srcset="assets/uploads/g/p1-480w.jpg 480w, assets/uploads/g/p1-960w.jpg 960w" sizes="', $html);
        assert_contains('width="960" height="384"', $html);
        assert_contains('href="assets/uploads/g/p1.jpg"', $html, 'the link opens the original');
        assert_not_contains('<img class="wysite-gallery__image" src="assets/uploads/g/p1.jpg"', $html);

        // Smaller originals get no variants; running it again reuses the files.
        $small = $site['gallery']->itemFromPath(gallery_image($site, 'assets/uploads/g/small.jpg', 400, 300));
        assert_same([], $small['variants']);
        $again = $site['gallery']->itemFromPath('assets/uploads/g/p1.jpg');
        assert_same([480, 960], array_column($again['variants'], 'width'));
    } finally {
        gallery_done($site);
    }
});

test('GAL-1: WordPress-style variants are used when present; no GD means no variants, still renders', function (): void {
    $site = gallery_site();
    try {
        gallery_image($site, 'assets/uploads/wp/photo.jpg', 1500, 1000);
        gallery_image($site, 'assets/uploads/wp/photo-300x200.jpg', 300, 200);
        gallery_image($site, 'assets/uploads/wp/photo-1024x683.jpg', 1024, 683);
        $item = $site['gallery']->itemFromPath('assets/uploads/wp/photo.jpg');
        assert_same([300, 1024], array_column($item['variants'], 'width'));
        assert_false(is_file($site['root'] . '/assets/uploads/wp/photo-480w.jpg'), 'existing variants are not supplemented');

        $plain = $site['gallery']->itemFromPath('assets/uploads/wp/photo-1024x683.jpg', false);
        assert_same([], $plain['variants'], 'generation off (the no-GD path)');
        $site['gallery']->create('Plain', [$plain]);
        $path = gallery_page($site, 'Plain', 'plain', gallery_embed('plain'));
        $html = (string) file_get_contents($site['root'] . '/' . $path);
        assert_contains('<img class="wysite-gallery__image" src="assets/uploads/wp/photo-1024x683.jpg" width="1024" height="683"', $html);
        assert_not_contains('srcset', $html);
    } finally {
        gallery_done($site);
    }
});

test('GAL-1: saving re-renders every page with the embed and nothing else changes', function (): void {
    $site = gallery_site();
    try {
        $gallery = $site['gallery']->create('Portfolio', gallery_items($site, 2));
        $a = gallery_page($site, 'Work A', 'work-a', '<p>Intro A</p>' . gallery_embed('portfolio'));
        $b = gallery_page($site, 'Work B', 'work-b', '<p>Only text</p>');
        $beforeA = (string) file_get_contents($site['root'] . '/' . $a);
        $beforeB = (string) file_get_contents($site['root'] . '/' . $b);
        $gallery['items'][0]['alt'] = 'Changed alt';
        $result = $site['gallery']->save($gallery);
        assert_same(1, $result['pages'], 'only the page with the embed');

        $afterA = (string) file_get_contents($site['root'] . '/' . $a);
        assert_contains('alt="Changed alt"', $afterA);
        assert_same($beforeB, (string) file_get_contents($site['root'] . '/' . $b));
        assert_same(str_replace('alt="Picture 1"', 'alt="Changed alt"', $beforeA), $afterA, 'only the gallery markup changed');

    } finally {
        gallery_done($site);
    }
});

test('GAL-1: two galleries on one page, each with its own markup and one set of assets', function (): void {
    $site = gallery_site();
    try {
        $site['gallery']->create('First', gallery_items($site, 2));
        $second = [['src' => gallery_image($site, 'assets/uploads/g/other.jpg', 500, 500), 'alt' => 'Other']];
        $site['gallery']->create('Second', $second, ['viewer' => ['enabled' => false]]);
        $path = gallery_page($site, 'Both', 'both', gallery_embed('first') . '<p>between</p>' . gallery_embed('second'));
        $html = (string) file_get_contents($site['root'] . '/' . $path);
        assert_same(2, substr_count($html, 'class="wysite-gallery '));
        assert_contains('aria-label="First" data-wg-viewer="1"', $html);
        assert_contains('aria-label="Second" data-wg-viewer="0"', $html);
        assert_same(1, substr_count($html, 'gallery.css'));
        assert_same(1, substr_count($html, 'gallery.js'), 'one script even though only one gallery has a viewer');
        // Viewer off: a plain image, no link.
        $secondHtml = substr($html, (int) strpos($html, 'aria-label="Second"'));
        assert_not_contains('<a ', $secondHtml);
        assert_contains('alt="Other"', $secondHtml);
        // Saving one leaves the other's markup alone.
        $before = $html;
        $first = $site['gallery']->get('first');
        $first['title'] = 'First renamed';
        $site['gallery']->save($first);
        $after = (string) file_get_contents($site['root'] . '/' . $path);
        assert_contains('aria-label="First renamed"', $after);
        assert_same(str_replace('aria-label="First"', 'aria-label="First renamed"', $before), $after);
    } finally {
        gallery_done($site);
    }
});

test('GAL-1: pages without a <base> get page-relative URLs from any folder', function (): void {
    $site = gallery_site();
    try {
        $site['gallery']->create('Deep', gallery_items($site, 1));
        Filesystem::ensureDirectory($site['root'] . '/portfolio/2026');
        $file = $site['root'] . '/portfolio/2026/index.html';
        Filesystem::writeSitePage($file, "<html><head>\n</head><body><div data-wysite-embed=\"gallery\" data-embed-id=\"deep\"></div></body></html>");
        $html = (string) file_get_contents($file);
        assert_contains('href="../../assets/uploads/g/p1.jpg"', $html);
        assert_contains('src="../../assets/uploads/g/p1.jpg"', str_replace('p1-960w', 'p1', $html) );
        assert_contains('src="../../assets/plugins/gallery/gallery.js"', $html);
        assert_not_contains('"/assets', $html);
    } finally {
        gallery_done($site);
    }
});

test('GAL-1: invalid gallery JSON is rejected on save and keeps the last render on disk', function (): void {
    $site = gallery_site();
    try {
        $gallery = $site['gallery']->create('Portfolio', gallery_items($site, 2));
        $path = gallery_page($site, 'Work', 'work', gallery_embed('portfolio'));
        $good = (string) file_get_contents($site['root'] . '/' . $path);
        assert_contains('Picture 1', $good);

        // Rejected on save: nothing written, pages untouched.
        $bad = $gallery;
        $bad['items'][0]['src'] = '../../etc/passwd.jpg';
        assert_throws(fn() => $site['gallery']->save($bad), 'src must be a site-relative image path', InvalidArgumentException::class);
        foreach ([
            ['src', 'https://evil.example/a.jpg'], ['src', '/abs/a.jpg'], ['src', 'assets/a.php'], ['src', 'a//b.jpg'],
            ['id', 'x y'], ['alt', ['x']], ['large', 'javascript:alert(1)'], ['variants', [['src' => 'a.jpg']]],
        ] as [$field, $value]) {
            $copy = $gallery;
            $copy['items'][0][$field] = $value;
            assert_throws(fn() => $site['gallery']->save($copy), '', InvalidArgumentException::class);
        }
        $copy = $gallery;
        $copy['items'][0] = ['src' => 'missing.jpg', 'width' => '10'] + $copy['items'][0];
        assert_throws(fn() => $site['gallery']->save($copy), 'width must be', InvalidArgumentException::class);
        foreach ([
            fn(array $g): array => ['layout' => ['columns' => ['desktop' => 9] + $g['layout']['columns']] + $g['layout']] + $g,
            fn(array $g): array => ['layout' => ['gap' => 13] + $g['layout']] + $g,
            fn(array $g): array => ['viewer' => ['enabled' => 'yes']] + $g,
            fn(array $g): array => ['id' => 'Bad Id!'] + $g,
            fn(array $g): array => ['version' => 2] + $g,
            fn(array $g): array => ['items' => [$g['items'][0], $g['items'][0]]] + $g,
        ] as $mutate) {
            assert_throws(fn() => $site['gallery']->save($mutate($gallery)), '', InvalidArgumentException::class);
        }
        assert_same($good, (string) file_get_contents($site['root'] . '/' . $path));

        // Corrupt file on disk (hand-edited): the next render fails, the page keeps its HTML, the problem is reported.
        $file = $site['edit'] . '/storage/plugins/gallery/galleries/portfolio.json';
        file_put_contents($file, '{"version":1,"id":"portfolio","title":"x","items":"nope"}');
        assert_same(0, $site['plugins']->embeds()->rerender('gallery', 'portfolio'));
        assert_same($good, (string) file_get_contents($site['root'] . '/' . $path));
        $issues = $site['plugins']->embeds()->lastIssues();
        assert_contains('is invalid', json_encode($issues));
        $entries = $site['gallery']->all();
        assert_true($entries['portfolio']['gallery'] === null && $entries['portfolio']['error'] !== '');
        file_put_contents($file, '{not json');
        assert_throws(fn() => $site['gallery']->get('portfolio'), 'does not exist or is not readable JSON');

        // A bad embed id never reaches the filesystem.
        $page = $site['root'] . '/bad-id.html';
        $html = '<html><head></head><body><div data-wysite-embed="gallery" data-embed-id="../../x">keep</div></body></html>';
        Filesystem::writeSitePage($page, $html);
        assert_same($html, (string) file_get_contents($page));
    } finally {
        gallery_done($site);
    }
});

test('GAL-1: a gallery that pages still embed cannot be deleted', function (): void {
    $site = gallery_site();
    try {
        $site['gallery']->create('Portfolio', gallery_items($site, 1));
        $path = gallery_page($site, 'Work', 'work', gallery_embed('portfolio'));
        $error = assert_throws(fn() => $site['gallery']->delete('portfolio'), 'Pages still show this gallery', RuntimeException::class);
        assert_contains($path, $error->getMessage());
        assert_true($site['gallery']->exists('portfolio'));
        assert_same([$path], $site['gallery']->pagesUsing('portfolio'));

        $site['repository']->updateBlock($path, 'page-content', '<p>No gallery any more</p>');
        $site['gallery']->delete('portfolio');
        assert_false($site['gallery']->exists('portfolio'));
    } finally {
        gallery_done($site);
    }
});

test('GAL-1: media references list every src, variant and large path, so clean-up keeps them', function (): void {
    if (!WYSiteIWYG\PluginGallery\Variants::gdAvailable()) {
        echo "  (skipped: GD missing)\n";
        return;
    }
    $site = gallery_site();
    try {
        $items = gallery_items($site, 1, 2000);
        $items[0]['large'] = gallery_image($site, 'assets/uploads/g/p1-large.jpg', 3000, 2000);
        $site['gallery']->create('Portfolio', $items);
        $orphan = gallery_image($site, 'assets/uploads/g/orphan.jpg', 100, 100);

        $references = $site['plugins']->mediaReferences();
        foreach (['assets/uploads/g/p1.jpg', 'assets/uploads/g/p1-480w.jpg', 'assets/uploads/g/p1-960w.jpg', 'assets/uploads/g/p1-large.jpg'] as $path) {
            assert_true(in_array($path, $references, true), $path . ' is referenced');
        }
        assert_false(in_array($orphan, $references, true));

        // The gallery is not on any page, yet nothing it uses counts as unused; the orphan does.
        $media = new WYSiteIWYG\MediaLibrary($site['root'], $site['edit']);
        $unused = array_column($media->list('image', true)['items'], 'path');
        assert_true(in_array($orphan, $unused, true));
        foreach (['assets/uploads/g/p1.jpg', 'assets/uploads/g/p1-480w.jpg', 'assets/uploads/g/p1-large.jpg'] as $path) {
            assert_false(in_array($path, $unused, true), $path . ' must not be listed as unused');
        }
        $media->trashUnused(['assets/uploads/g/p1.jpg', 'assets/uploads/g/p1-960w.jpg', $orphan]);
        assert_true(is_file($site['root'] . '/assets/uploads/g/p1.jpg') && is_file($site['root'] . '/assets/uploads/g/p1-960w.jpg'));
        assert_false(is_file($site['root'] . '/' . $orphan));
    } finally {
        gallery_done($site);
    }
});

test('GAL-1: theme apply and rebuild keep galleries; export carries page-relative galleries and local assets', function (): void {
    $site = gallery_site();
    try {
        $site['gallery']->create('Portfolio', gallery_items($site, 2));
        $path = gallery_page($site, 'Work', 'work', '<p>Intro</p>' . gallery_embed('portfolio'));
        $before = (string) file_get_contents($site['root'] . '/' . $path);

        $site['generator']->applyTheme($site['themes']->currentThemeId());
        $site['generator']->rebuildAllPages();
        $after = (string) file_get_contents($site['root'] . '/' . $path);
        assert_contains('class="wysite-gallery wg-cols-3', $after);
        assert_same(1, substr_count($after, 'gallery.js'));
        assert_same(substr_count($before, 'wysite-gallery__item'), substr_count($after, 'wysite-gallery__item'));

        $zipFile = (new WYSiteIWYG\ThemePackage($site['root'], $site['themes']))->exportSite();
        $zip = new ZipArchive();
        assert_true($zip->open($zipFile) === true);
        $names = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $names[] = (string) $zip->getNameIndex($i);
        }
        foreach (['assets/plugins/gallery/gallery.js', 'assets/plugins/gallery/gallery.css', 'assets/uploads/g/p1.jpg', 'assets/uploads/g/p2.jpg'] as $needed) {
            assert_true(in_array($needed, $names, true), 'export contains ' . $needed);
        }
        $page = (string) $zip->getFromName($path);
        assert_contains('href="assets/uploads/g/p1.jpg"', $page);
        assert_not_contains('http://', substr($page, (int) strpos($page, 'wysite-gallery')));
        assert_not_contains('.php', substr($page, (int) strpos($page, 'wysite-gallery')));
        $zip->close();
        @unlink($zipFile);
    } finally {
        gallery_done($site);
    }
});

test('GAL-1: the embed is available to other code through the service and the placeholder helper', function (): void {
    $site = gallery_site();
    try {
        $service = $site['plugins']->service('gallery');
        assert_true($service !== null);
        $api = $service->for($site['ctx']);
        $created = $api->create('From items', [['src' => gallery_image($site, 'assets/uploads/a/adopted.jpg', 800, 600), 'alt' => 'x']], ['id' => 'adopted']);
        assert_same('adopted', $created['id']);
        assert_same('<div class="wysite-embed" data-wysite-embed="gallery" data-embed-id="adopted"></div>', $api::embedMarkup('adopted'));
        assert_throws(fn() => $api->create('Dup', [], ['id' => 'adopted']), 'already exists');
        assert_throws(fn() => $api::embedMarkup('Bad Id'), 'not valid');
        $list = $site['plugins']->embeds()->listForEditor();
        $gallery = array_values(array_filter($list, fn($e) => $e['type'] === 'gallery'))[0];
        assert_same([['id' => 'adopted', 'label' => 'From items']], $gallery['items']);
        assert_contains('page=edit', $gallery['editPage']);
    } finally {
        gallery_done($site);
    }
});
