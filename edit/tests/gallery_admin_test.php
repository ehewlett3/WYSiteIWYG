<?php
declare(strict_types=1);

// GAL-2 admin tests. The helpers (gallery_site(), gallery_image(), …) live in gallery_test.php,
// which run.php loads in the same process before any test runs.

use function WYSiteIWYG\Tests\assert_contains;
use function WYSiteIWYG\Tests\assert_false;
use function WYSiteIWYG\Tests\assert_not_contains;
use function WYSiteIWYG\Tests\assert_same;
use function WYSiteIWYG\Tests\assert_true;
use function WYSiteIWYG\Tests\test;

test('GAL-2: the admin pages and actions are registered with the right auth, nav and assets', function (): void {
    $site = gallery_site();
    try {
        $router = new WYSiteIWYG\Router(['login' => static fn(): array => ['username' => 'ed', 'is_admin' => false], 'adminDenied' => static fn(): never => throw new RuntimeException('admin')]);
        $nav = [];
        $site['plugins']->registerRoutes($router, static function (): void {
        }, static function (...$args) use (&$nav): void {
            $nav[] = $args;
        });
        assert_same([['plugin-gallery-galleries', 'Galleries', ['action' => 'plugin', 'plugin' => 'gallery', 'page' => 'galleries'], false]], $nav);
        foreach (['p--gallery--galleries' => 'GET', 'p--gallery--edit' => 'GET', 'pd--gallery--save' => 'POST', 'pd--gallery--item' => 'POST', 'pd--gallery--upload' => 'POST', 'pd--gallery--create' => 'POST', 'pd--gallery--delete' => 'POST', 'pd--gallery--media' => 'GET'] as $action => $method) {
            $route = $router->route($action);
            assert_true($route !== null, $action . ' registered');
            assert_same('user', $route['auth'], $action . ' is open to editors');
            assert_same([$method], $route['methods'], $action);
            if ($method === 'POST') {
                assert_true($route['csrf'], $action . ' checks CSRF');
            }
        }
    } finally {
        gallery_done($site);
    }
});

test('GAL-2: list and edit pages render escaped, with no inline script, and the editor carries its config', function (): void {
    $site = gallery_site();
    $get = $_GET;
    try {
        $evil = '"><script>alert(1)</script>';
        $gallery = $site['gallery']->create($evil, [['src' => gallery_image($site, 'assets/uploads/g/e.jpg', 700, 500), 'alt' => $evil, 'caption' => $evil]]);
        $list = WYSiteIWYG\PluginGallery\GalleryAdmin::listPage($site['ctx']);
        assert_not_contains('<script', $list);
        assert_contains('&lt;script&gt;', $list);
        assert_contains('Create gallery', $list);
        assert_contains('name="csrf_token"', $list);

        $_GET = ['id' => $gallery['id']];
        $edit = WYSiteIWYG\PluginGallery\GalleryAdmin::editPage($site['ctx']);
        assert_not_contains('<script', $edit);
        assert_not_contains(' onclick', $edit);
        assert_contains('data-wg-items', $edit);
        assert_contains('aria-live="polite"', $edit);
        preg_match('/data-config="([^"]*)"/', $edit, $m);
        $config = json_decode(html_entity_decode($m[1], ENT_QUOTES), true);
        assert_same($gallery['id'], $config['gallery']['id']);
        assert_same($evil, $config['gallery']['items'][0]['alt']);
        assert_contains('action=plugin-do', $config['urls']['save']);
        assert_true(is_string($config['csrf']) && $config['csrf'] !== '');

        $_GET = ['id' => 'nope'];
        assert_contains('Gallery not available', WYSiteIWYG\PluginGallery\GalleryAdmin::editPage($site['ctx']));
        $_GET = ['id' => '../x'];
        assert_contains('Gallery not available', WYSiteIWYG\PluginGallery\GalleryAdmin::editPage($site['ctx']));
    } finally {
        $_GET = $get;
        gallery_done($site);
    }
});

test('GAL-2: create, save, item, upload, media and delete actions', function (): void {
    $site = gallery_site();
    try {
        $admin = WYSiteIWYG\PluginGallery\GalleryAdmin::class;
        [$ok, , $id] = $admin::create($site['ctx'], 'Holiday Photos');
        assert_true($ok);
        assert_same('holiday-photos', $id);
        assert_same([false, 'A gallery needs a title.', ''], $admin::create($site['ctx'], '  '));
        [, , $id2] = $admin::create($site['ctx'], 'Holiday Photos');
        assert_same('holiday-photos-2', $id2);

        // item: from a media-library path.
        gallery_image($site, 'assets/uploads/lib/one.jpg', 1400, 700);
        [$status, $payload] = $admin::item($site['ctx'], ['path' => 'assets/uploads/lib/one.jpg']);
        assert_same(200, $status);
        assert_same(1400, $payload['item']['width']);
        assert_true(preg_match('/^g_[a-z0-9]+$/', $payload['item']['id']) === 1);
        assert_same(400, $admin::item($site['ctx'], ['path' => '../../etc/passwd'])[0]);
        assert_same(400, $admin::item($site['ctx'], ['path' => 'assets/uploads/lib/missing.jpg'])[0]);
        // REVIEW: the editor's private files are not site media (and get no variants written next to them).
        gallery_image($site, 'edit/storage/private.jpg', 1400, 700);
        assert_same(400, $admin::item($site['ctx'], ['path' => 'edit/storage/private.jpg'])[0]);
        assert_same(400, $admin::item($site['ctx'], ['path' => 'Edit/storage/private.jpg'])[0]);
        assert_same([], glob($site['root'] . '/edit/storage/private-*') ?: []);
        gallery_image($site, '.hidden/x.jpg', 1400, 700);
        assert_same(400, $admin::item($site['ctx'], ['path' => '.hidden/x.jpg'])[0]);
        file_put_contents($site['root'] . '/assets/uploads/lib/fake.jpg', '<?php echo 1;');
        assert_same(400, $admin::item($site['ctx'], ['path' => 'assets/uploads/lib/fake.jpg'])[0], 'not an image');

        // upload: a real file through the shared upload helper.
        $tmp = tempnam(sys_get_temp_dir(), 'galup');
        file_put_contents($tmp, (string) file_get_contents($site['root'] . '/assets/uploads/lib/one.jpg'));
        [$status, $uploaded] = $admin::upload($site['ctx'], ['name' => 'a.jpg', 'tmp_name' => $tmp, 'size' => filesize($tmp), 'error' => UPLOAD_ERR_OK]);
        assert_same(200, $status, json_encode($uploaded));
        assert_true(str_starts_with($uploaded['item']['src'], 'assets/uploads/' . gmdate('Y/m') . '/'));
        assert_true(is_file($site['root'] . '/' . $uploaded['item']['src']));
        file_put_contents($tmp, 'not an image');
        assert_same(400, $admin::upload($site['ctx'], ['name' => 'a.jpg', 'tmp_name' => $tmp, 'size' => 12, 'error' => UPLOAD_ERR_OK])[0]);
        assert_same(400, $admin::upload($site['ctx'], null)[0]);
        @unlink($tmp);

        // save: valid, then invalid (reported, nothing written), unknown gallery.
        $gallery = $site['gallery']->get($id);
        $gallery['items'][] = $uploaded['item'];
        $gallery['layout']['columns']['desktop'] = 5;
        $page = gallery_page($site, 'Holiday', 'holiday', gallery_embed($id));
        [$status, $saved] = $admin::save($site['ctx'], ['gallery' => $gallery]);
        assert_same(200, $status);
        assert_same(1, $saved['pages']);
        assert_contains('1 page(s) updated', $saved['message']);
        assert_contains('wg-cols-5', (string) file_get_contents($site['root'] . '/' . $page));

        $broken = $gallery;
        $broken['items'][0]['src'] = 'http://example.com/x.jpg';
        [$status, $answer] = $admin::save($site['ctx'], ['gallery' => $broken]);
        assert_same(422, $status);
        assert_contains('Not saved', $answer['message']);
        assert_contains('wg-cols-5', (string) file_get_contents($site['root'] . '/' . $page), 'page untouched');
        assert_same(404, $admin::save($site['ctx'], ['gallery' => ['id' => 'ghost'] + $gallery])[0]);
        assert_same(400, $admin::save($site['ctx'], [])[0]);

        // media: originals only, searchable.
        gallery_image($site, 'assets/uploads/lib/one-480w.jpg', 480, 240);
        gallery_image($site, 'assets/uploads/lib/two-300x200.jpg', 300, 200);
        $paths = array_column($admin::media($site['ctx'], '')[1]['images'], 'path');
        assert_true(in_array('assets/uploads/lib/one.jpg', $paths, true));
        assert_false(in_array('assets/uploads/lib/one-480w.jpg', $paths, true));
        assert_false(in_array('assets/uploads/lib/two-300x200.jpg', $paths, true));
        assert_same(['assets/uploads/lib/one.jpg'], array_column($admin::media($site['ctx'], 'one.jpg')[1]['images'], 'path'));

        // delete: refused while a page embeds it, allowed otherwise.
        [$ok, $message] = $admin::delete($site['ctx'], $id);
        assert_false($ok);
        assert_contains($page, $message);
        assert_true($site['gallery']->exists($id));
        assert_same(true, $admin::delete($site['ctx'], $id2)[0]);
        assert_same(false, $admin::delete($site['ctx'], 'ghost')[0]);
    } finally {
        gallery_done($site);
    }
});
