<?php
declare(strict_types=1);

require_once __DIR__ . '/plugin_helpers.php';

use WYSiteIWYG\Filesystem;
use WYSiteIWYG\Plugins\PluginManager;
use WYSiteIWYG\Plugins\Registrar;
use WYSiteIWYG\Router;
use function WYSiteIWYG\Tests\assert_contains;
use function WYSiteIWYG\Tests\assert_false;
use function WYSiteIWYG\Tests\assert_same;
use function WYSiteIWYG\Tests\assert_throws;
use function WYSiteIWYG\Tests\assert_true;
use function WYSiteIWYG\Tests\plugin_manager;
use function WYSiteIWYG\Tests\plugin_site;
use function WYSiteIWYG\Tests\plugin_site_done;
use function WYSiteIWYG\Tests\test;

/** Statuses by id from Settings → Plugins. */
function plugins_test_statuses(PluginManager $manager): array
{
    $out = [];
    foreach ($manager->plugins() as $plugin) {
        $out[$plugin['id']] = $plugin['status'];
    }

    return $out;
}

test('PLG-1: plugins on disk are discovered and stay disabled until enabled', function (): void {
    $site = plugin_site(['hello', 'broken', 'mismatch', 'needs-ext']);
    try {
        assert_same(['broken' => 'disabled', 'hello' => 'disabled', 'mismatch' => 'invalid', 'needs-ext' => 'requirements'], plugins_test_statuses($site['plugins']));
        assert_false($site['plugins']->isLoaded('hello'));
        assert_same([], $site['plugins']->enabledIds());
        $hello = array_values(array_filter($site['plugins']->plugins(), static fn(array $p): bool => $p['id'] === 'hello'))[0];
        assert_same('Hello', $hello['name']);
        assert_same('1.0.0', $hello['version']);
    } finally {
        plugin_site_done($site);
    }
});

test('PLG-1: an invalid manifest is rejected with the reasons', function (): void {
    $site = plugin_site(['mismatch', 'needs-ext']);
    try {
        [, $errors] = PluginManager::readManifest($site['edit'] . '/plugins/mismatch');
        $all = implode(' ', $errors);
        assert_contains('does not match the folder name', $all);
        assert_contains('API version 2 is not supported', $all);
        assert_throws(fn() => $site['plugins']->enable('mismatch'), 'is invalid');
        assert_throws(fn() => $site['plugins']->enable('needs-ext'), 'wysite_no_such_extension');
        assert_throws(fn() => $site['plugins']->enable('nope'), 'There is no plugin');

        mkdir($site['edit'] . '/plugins/Bad_Name');
        file_put_contents($site['edit'] . '/plugins/Bad_Name/plugin.json', '[1, 2]');
        $found = $site['plugins']->discover(true);
        assert_contains('not a valid plugin id', implode(' ', $found['Bad_Name']['errors']));
        assert_contains('not a JSON object', implode(' ', $found['Bad_Name']['errors']));
        assert_same([], $site['plugins']->enabledIds());
    } finally {
        plugin_site_done($site);
    }
});

test('PLG-1: a plugin that throws while loading is isolated; the others still load', function (): void {
    $site = plugin_site(['hello', 'broken']);
    try {
        assert_throws(fn() => $site['plugins']->enable('broken'), 'broken on purpose');
        assert_same([], $site['plugins']->enabledIds(), 'a failed enable leaves the plugin disabled');

        // Enabled earlier (e.g. before an update broke it): the next request carries on.
        Filesystem::atomicWrite($site['edit'] . '/storage/plugins.local.php', "<?php\nreturn " . var_export(['enabled' => ['broken', 'hello']], true) . ";\n");
        $manager = plugin_manager($site);
        assert_true($manager->isLoaded('hello'));
        assert_false($manager->isLoaded('broken'));
        assert_same('failed', plugins_test_statuses($manager)['broken']);
        assert_contains('broken on purpose', (string) $manager->error('broken'));
        $state = require $site['edit'] . '/storage/plugins.local.php';
        assert_contains('broken on purpose', $state['errors']['broken'], 'the load error is recorded for Settings → Plugins');

        // Its half-registered action never reaches the router.
        $router = new Router();
        $manager->registerRoutes($router, static function (): void {
        }, static function (): void {
        });
        assert_false($router->has(PluginManager::doAction('broken', 'never')));
        assert_true($router->has(PluginManager::doAction('hello', 'wave')));
    } finally {
        plugin_site_done($site);
    }
});

test('PLG-1: enable and disable round trip (state, events, public assets, mount)', function (): void {
    $site = plugin_site(['hello']);
    try {
        $site['plugins']->enable('hello');
        assert_same(['hello'], $site['plugins']->enabledIds());
        assert_true(is_file($site['root'] . '/assets/plugins/hello/hello.css'), 'public/ is published');
        assert_true(is_file($site['root'] . '/assets/plugins/hello/hello.js'));
        assert_true(is_file($site['root'] . '/assets/.htaccess'));
        assert_true(is_file($site['root'] . '/hello/index.php'), 'public route mounted');
        assert_same(['id' => 'hello'], $site['plugins']->context('hello')->storage()->readJson('enabled-event'));

        $next = plugin_manager($site);
        assert_true($next->isLoaded('hello'), 'the next request loads it');
        assert_same('enabled', plugins_test_statuses($next)['hello']);
        assert_true($next->service('hello') !== null);
        assert_same('Hello, Ann', $next->context('hello')->service('hello')->greet('Ann'));

        $next->disable('hello');
        assert_same([], $next->enabledIds());
        assert_false(is_dir($site['root'] . '/assets/plugins/hello'), 'published assets removed');
        assert_false(file_exists($site['root'] . '/hello'), 'mount removed');
        assert_same(null, $next->service('hello'));
        assert_same(1, count($next->context('hello')->storage()->listJson()), 'plugin data is kept');
        assert_same('disabled', plugins_test_statuses(plugin_manager($site))['hello']);
    } finally {
        plugin_site_done($site);
    }
});

test('PLG-1: plugin actions and pages go through the router (CSRF, admin, method)', function (): void {
    $site = plugin_site(['hello'], ['hello']);
    $saved = [$_SERVER, $_POST, $_SESSION ?? null];
    try {
        $users = ['editor' => ['username' => 'ed', 'is_admin' => false], 'admin' => ['username' => 'root', 'is_admin' => true]];
        $current = 'editor';
        $router = new Router([
            'login' => static function () use (&$current, $users): array {
                return $users[$current];
            },
            'adminDenied' => static fn(): never => throw new RuntimeException('Administrator access is required for that action.'),
        ]);
        $nav = [];
        $rendered = [];
        $site['plugins']->registerRoutes($router, static function (string $title, string $body, array $ctx, ?string $active, array $assets) use (&$rendered): void {
            $rendered = [$title, $body, $active, $assets];
        }, static function (...$args) use (&$nav): void {
            $nav[] = $args;
        });

        $wave = PluginManager::doAction('hello', 'wave');
        assert_same($wave, $site['plugins']->resolveAction('plugin-do', ['plugin' => 'hello', 'do' => 'wave']));
        assert_same(PluginManager::pageAction('hello', 'greetings'), $site['plugins']->resolveAction('plugin', ['plugin' => 'hello']));
        assert_same('plugin-do', $site['plugins']->resolveAction('plugin-do', ['plugin' => 'nope', 'do' => 'wave']), 'unknown plugins stay unknown (404)');
        assert_same('admin', $router->route($wave)['auth']);
        assert_true($router->route($wave)['csrf']);
        assert_same(['POST'], $router->route($wave)['methods']);
        assert_same([['plugin-hello-greetings', 'Greetings', ['action' => 'plugin', 'plugin' => 'hello', 'page' => 'greetings'], true]], $nav);

        $_SERVER = array_merge($_SERVER, ['REQUEST_METHOD' => 'POST', 'HTTP_SEC_FETCH_SITE' => 'same-origin']);
        $_SESSION = ['wysite_csrf' => 'plugin-token'];
        $storage = $site['plugins']->context('hello')->storage();

        $current = 'admin';
        $_POST = [];
        assert_throws(fn() => $router->dispatch($wave, ['action' => $wave]), 'rejected');
        $_POST = ['csrf_token' => 'wrong'];
        assert_throws(fn() => $router->dispatch($wave, ['action' => $wave]), 'rejected');
        $current = 'editor';
        $_POST = ['csrf_token' => 'plugin-token'];
        assert_throws(fn() => $router->dispatch($wave, ['action' => $wave]), 'Administrator access');
        assert_same(null, $storage->readJson('waved'), 'the handler never ran');

        $current = 'admin';
        $router->dispatch($wave, ['action' => $wave]);
        assert_same(['by' => 'root'], $storage->readJson('waved'));

        $_SERVER['REQUEST_METHOD'] = 'GET';
        assert_throws(fn() => $router->dispatch($wave, ['action' => $wave]), 'rejected');
        $page = PluginManager::pageAction('hello', 'greetings');
        $router->dispatch($page, ['action' => $page]);
        assert_same('Greetings', $rendered[0]);
        assert_contains('<h2>Hello</h2>', $rendered[1]);
        assert_same('plugin-hello-greetings', $rendered[2]);
        assert_same([['js', '/edit/plugins/hello/assets/admin.js']], $rendered[3]);

        // The auto settings page exists because the plugin declared a schema.
        assert_same('admin', $router->route(PluginManager::pageAction('hello', 'settings'))['auth']);
    } finally {
        [$_SERVER, $_POST, $session] = $saved;
        if ($session === null) {
            unset($_SESSION);
        } else {
            $_SESSION = $session;
        }
        plugin_site_done($site);
    }
});

test('PLG-1: the core plugin routes are admin-only POSTs with CSRF, the embed list is a signed-in GET', function (): void {
    $routes = WYSiteIWYG\Dashboard::router()->routes();
    foreach (['plugin-enable', 'plugin-disable', 'plugin-settings-save'] as $action) {
        assert_same(['POST'], $routes[$action]['methods'], $action);
        assert_same('admin', $routes[$action]['auth'], $action);
        assert_true($routes[$action]['csrf'], $action);
    }
    assert_same('admin', $routes['plugins']['auth']);
    assert_same('user', $routes['embeds-list']['auth']);
    assert_same('json', $routes['embeds-list']['response']);
});

test('PLG-1: settings schema values are validated, saved and loaded', function (): void {
    $site = plugin_site(['hello'], ['hello']);
    try {
        $settings = $site['plugins']->settingsFor('hello');
        assert_same(['greeting' => 'Hello', 'loud' => false, 'size' => 's', 'count' => 3], $settings->all());
        $settings->save(['greeting' => "Hi\nthere", 'loud' => '1', 'size' => 'l', 'count' => '7', 'unknown' => 'x'], true);
        $next = plugin_manager($site);
        $loaded = $next->context('hello')->settings();
        assert_same(['greeting' => 'Hi there', 'loud' => true, 'size' => 'l', 'count' => 7], $loaded->all());
        $loaded->save(['greeting' => 'Yo'], true);
        assert_same(false, $loaded->get('loud'), 'an unticked checkbox is absent from the form and turns off');
        assert_throws(fn() => $loaded->save(['size' => 'xl']), 'Choose one of the listed options');
        assert_throws(fn() => $loaded->save(['count' => 'many']), 'must be a number');
        assert_true(is_file($site['edit'] . '/storage/plugins/hello/settings.local.php'));

        $form = $next->renderSettingsForm($next->context('hello'));
        assert_contains('action=plugin-settings-save&amp;plugin=hello', $form);
        assert_contains('name="settings[greeting]" value="Yo"', $form);
        assert_contains('<option value="l" selected>Large</option>', $form);
        assert_false(str_contains($form, '<script'), 'no inline script');

        assert_throws(fn() => (new Registrar('x1'))->settings([['key' => 'a', 'type' => 'color']]), 'Unknown settings type');
    } finally {
        plugin_site_done($site);
    }
});

test('PLG-1: a schedule runs at most once per interval', function (): void {
    $site = plugin_site(['hello'], ['hello']);
    try {
        $storage = $site['plugins']->context('hello')->storage();
        assert_same(['hello:tick'], $site['plugins']->runDueSchedules(1_000_000));
        assert_same([], $site['plugins']->runDueSchedules(1_000_010));
        assert_same([], plugin_manager($site)->runDueSchedules(1_003_599), 'the last run is remembered across requests');
        assert_same(['hello:tick'], plugin_manager($site)->runDueSchedules(1_003_600));
        assert_same(2, $storage->readJson('ticks'));
        assert_throws(fn() => (new Registrar('x1'))->schedule('fast', static fn() => null, 5), 'once a minute');
    } finally {
        plugin_site_done($site);
    }
});

test('PLG-1: http() refuses private addresses and honours the importer test transport', function (): void {
    $site = plugin_site(['hello'], ['hello']);
    try {
        $http = $site['plugins']->context('hello')->http();
        assert_throws(fn() => $http->get('http://127.0.0.1/admin'), 'private or reserved');
        assert_throws(fn() => $http->get('http://169.254.169.254/latest/meta-data/'), 'private or reserved');
        assert_throws(fn() => $http->get('http://[::1]/'), 'private or reserved');
        assert_throws(fn() => $http->get('file:///etc/passwd'), 'Only http and https');

        $seen = [];
        $site['importer']->setTransport(static function (string $url, array $headers) use (&$seen): array {
            $seen[] = [$url, $headers['method'] ?? ''];
            return match ($url) {
                'https://pub.example.test/feed' => ['status' => 200, 'headers' => ['Content-Type' => 'application/rss+xml'], 'body' => '<rss/>'],
                'https://pub.example.test/moved' => ['status' => 302, 'headers' => ['Location' => '/feed'], 'body' => ''],
                'https://pub.example.test/evil' => ['status' => 302, 'headers' => ['Location' => 'http://10.0.0.5/'], 'body' => ''],
                default => ['status' => 404, 'headers' => [], 'body' => ''],
            };
        });
        $response = $http->get('https://pub.example.test/moved');
        assert_same(200, $response['status']);
        assert_same('<rss/>', $response['body']);
        assert_same('application/rss+xml', $response['headers']['content-type']);
        assert_same([['https://pub.example.test/moved', 'GET'], ['https://pub.example.test/feed', 'GET']], $seen);
        assert_throws(fn() => $http->get('https://pub.example.test/evil'), 'private or reserved', RuntimeException::class);
        assert_same(404, $http->post('https://pub.example.test/form', ['a' => 'b'])['status']);
    } finally {
        plugin_site_done($site);
    }
});

test('PLG-1: media a plugin references counts as used in the media library and the duplicate clean-up', function (): void {
    $site = plugin_site(['hello'], ['hello']);
    try {
        Filesystem::ensureDirectory($site['root'] . '/assets/uploads');
        file_put_contents($site['root'] . '/assets/uploads/hello-gallery.jpg', 'jpeg');
        file_put_contents($site['root'] . '/assets/uploads/unused.jpg', 'jpeg2');
        $uses = $site['media']->usageIndex();
        assert_same(1, $uses['assets/uploads/hello-gallery.jpg'] ?? 0);
        assert_same(1, $site['media']->trashUnused(['assets/uploads/hello-gallery.jpg', 'assets/uploads/unused.jpg']));
        assert_true(is_file($site['root'] . '/assets/uploads/hello-gallery.jpg'), 'a plugin-referenced file is never trashed');
        assert_same(['assets/uploads/hello-gallery.jpg'], WYSiteIWYG\Plugins\MediaReferences::paths());

        $site['plugins']->deactivate();
        assert_same([], WYSiteIWYG\Plugins\MediaReferences::paths());
    } finally {
        plugin_site_done($site);
    }
});

test('PLG-1: page.saved reaches plugin listeners for interactive saves, not rebuilds', function (): void {
    $site = plugin_site(['hello'], ['hello']);
    try {
        $path = $site['generator']->createPage('About', 'about');
        $site['repository']->updateBlock($path, 'page-content', '<p>Changed</p>');
        $site['generator']->rebuildAllPages();
        $saved = $site['plugins']->context('hello')->storage()->readJson('saved', []);
        assert_same([$path, $path], $saved, 'create + block save; the rebuild is not a save');
    } finally {
        plugin_site_done($site);
    }
});

test('PLG-1: every plugin PHP file and the plugins folder are protected from direct requests', function (): void {
    $edit = dirname(__DIR__);
    $files = array_merge(glob($edit . '/plugins/*/*.php') ?: [], glob($edit . '/plugins/*/*/*.php') ?: [], glob(__DIR__ . '/fixtures/plugins/*/*.php') ?: []);
    foreach ($files as $file) {
        if (basename($file) === 'include.php') {
            // An include facade is required by separate PHP apps, so it defines WYSITE_APP instead of exiting
            // (it is still unreachable from the web through plugins/.htaccess).
            assert_contains("defined('WYSITE_APP') || define('WYSITE_APP', true);", (string) file_get_contents($file), $file);
            continue;
        }
        // The guard is the first statement; PHP only allows declare()/namespace before it.
        assert_true(preg_match('/\A<\?php\n(?:declare\(strict_types=1\);\n\n)?(?:namespace [A-Za-z0-9_\\\\]+;\n\n)?defined\(\'WYSITE_APP\'\) \|\| exit;/', (string) file_get_contents($file)) === 1, $file);
    }
    $htaccess = (string) file_get_contents($edit . '/plugins/.htaccess');
    assert_contains('RewriteRule ^ - [F]', $htaccess);
    assert_contains('Require all denied', $htaccess);
    assert_true(defined('WYSITE_APP'));
});
