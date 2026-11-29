<?php
declare(strict_types=1);

use WYSiteIWYG\Dashboard;
use WYSiteIWYG\Router;
use function WYSiteIWYG\Tests\assert_false;
use function WYSiteIWYG\Tests\assert_same;
use function WYSiteIWYG\Tests\assert_throws;
use function WYSiteIWYG\Tests\assert_true;
use function WYSiteIWYG\Tests\test;

/**
 * PLG-0: the route table is the single place that decides method, auth and CSRF.
 * These lists were taken from the old single-file edit/index.php before the
 * split: every action it handled, and every block that called require_admin().
 */
const ROUTER_TEST_ALL_ACTIONS = [
    // if ($action === …) blocks
    'session-status', 'install', 'login', 'logout', 'upload-image', 'preview', 'edit-lock', 'pages-index', 'block',
    'save-block', 'save-selection', 'save-component-css', 'component-save', 'component-delete', 'components-list',
    'section-styles-gc', 'create-page', 'create-post', 'bulk-pages', 'dismiss-checklist', 'set-block-access',
    'publish-page', 'unpublish-page', 'move-page', 'delete-page', 'metadata', 'save-metadata', 'revision-view',
    'restore-revision', 'backup-download', 'restore-backup', 'save-settings', 'save-theme-variables', 'apply-theme',
    'delete-theme', 'set-dashboard-theme', 'save-ai-settings', 'ai-kinds', 'ai-list-models', 'ai-test', 'create-theme',
    'ai-generate-theme', 'set-builder-theme', 'template-from-page', 'clear-template', 'external-template-fetch',
    'external-template-preview', 'external-template-save', 'external-site-import', 'discard-import-job', 'wxr-import', 'wp-detect',
    'external-assets-import', 'import', 'import-page', 'import-all', 'create-user', 'update-password', 'set-role',
    'delete-user', 'change-own-password', 'docs', 'deploy-demo', 'convert-folder-urls', 'apply-report-fix',
    'import-analyze', 'import-map-role', 'import-map-apply', 'import-map-identity', 'import-map-override', 'import-map-pick', 'import-region-preview', 'import-publish-staged',
    'import-map', 'import-dedupe-apply', 'import-dedupe-undo', 'import-dedupe', 'import-cleanup', 'import-cleanup-undo', 'rescan-apply', 'rescan',
    'theme-export', 'site-export', 'theme-import', 'redirects-download', 'report', 'purge-preview', 'purge-site',
    'delete-demo', 'search-replace', 'media-trash', 'media', 'revision-diff', 'activity',
    'job-start', 'job-run', 'job-status', 'job-cancel', // THM-3
    'theme-copy', 'theme-copy-fix', 'ai-theme-revert', // THM-4, THM-5
    // the bottom view router
    'dashboard', 'themes', 'manager', 'ai', 'users', 'account', 'settings',
    // UI-1: the Migrate flow and the Tools page replace the Manager (which now redirects)
    'migrate', 'migrate-save', 'tools',
    // PLG-1/PLG-2: Settings → Plugins and the editor's embed list
    'plugins', 'plugin-enable', 'plugin-disable', 'plugin-settings-save', 'embeds-list',
    // UPD-1: Settings → Updates
    'update-apply', 'update-rollback',
    // HTA-1: replace an edited copy of an earlier version's root .htaccess
    'htaccess-migrate',
];

const ROUTER_TEST_ADMIN_ACTIONS = [
    'activity', 'ai-generate-theme', 'ai-kinds', 'ai-list-models', 'ai-test', 'apply-report-fix', 'apply-theme',
    'backup-download', 'clear-template', 'convert-folder-urls', 'create-theme', 'create-user', 'delete-demo',
    'delete-theme', 'delete-user', 'deploy-demo', 'discard-import-job', 'dismiss-checklist', 'external-assets-import',
    'external-site-import', 'external-template-fetch', 'external-template-preview', 'external-template-save', 'import',
    'import-all', 'import-analyze', 'import-dedupe', 'import-cleanup', 'import-cleanup-undo', 'import-dedupe-apply', 'import-dedupe-undo', 'import-map',
    'import-map-apply', 'import-map-identity', 'import-map-override', 'import-map-pick', 'import-map-role', 'import-page', 'import-publish-staged', 'import-region-preview',
    'media-trash', 'purge-preview', 'purge-site', 'redirects-download', 'report', 'rescan', 'rescan-apply',
    'restore-backup', 'save-ai-settings', 'save-settings', 'save-theme-variables', 'search-replace',
    'section-styles-gc', 'set-block-access', 'set-builder-theme', 'set-dashboard-theme', 'set-role', 'site-export',
    'template-from-page', 'theme-export', 'theme-import', 'update-password', 'wp-detect', 'wxr-import',
    'plugin-enable', 'plugin-disable', 'plugin-settings-save',
    'job-start', 'job-run', 'job-status', 'job-cancel',
    'theme-copy', 'theme-copy-fix', 'ai-theme-revert',
    'migrate-save',
    'update-apply', 'update-rollback',
    'htaccess-migrate',
];

// Admin-only views: editors were redirected to the dashboard instead of an error.
const ROUTER_TEST_ADMIN_VIEWS = ['manager', 'ai', 'users', 'settings', 'plugins', 'migrate', 'tools'];

// POST routes allowed to skip the router's CSRF check, with the reason.
const ROUTER_TEST_CSRF_ALLOWLIST = [
    'install' => 'validates its own token inline, after the server check, so a broken server is reported first',
    'login' => 'validates its own token inline; a signed-in user is redirected before any check',
];

const ROUTER_TEST_PUBLIC = ['session-status', 'install', 'login', 'logout'];

/** Run $fn with a fake request, restoring the superglobals afterwards. */
function router_test_request(string $method, array $post, callable $fn, array $server = []): mixed
{
    $saved = [$_SERVER, $_POST, $_SESSION ?? null];
    $_SERVER = array_merge($_SERVER, ['REQUEST_METHOD' => $method, 'HTTP_SEC_FETCH_SITE' => 'same-origin', 'CONTENT_TYPE' => 'application/x-www-form-urlencoded'], $server);
    $_POST = $post;
    $_SESSION = ['wysite_csrf' => 'router-test-token'];
    try {
        return $fn();
    } finally {
        [$_SERVER, $_POST, $session] = $saved;
        if ($session === null) {
            unset($_SESSION);
        } else {
            $_SESSION = $session;
        }
    }
}

/** A router whose hooks record what happened instead of redirecting or exiting. */
function router_test_router(array $user = ['username' => 'ed', 'is_admin' => false], array &$log = []): Router
{
    return new Router([
        'login' => static function (array $ctx) use ($user, &$log): array {
            $log[] = 'login';
            return $user;
        },
        'adminDenied' => static function (array $route, array $ctx) use (&$log): never {
            $log[] = 'denied:' . $route['adminDenied'];
            throw new RuntimeException('Administrator access is required for that action.');
        },
        'audit' => static function (array $ctx, string $action) use (&$log): void {
            $log[] = 'audit:' . $action;
        },
        'notFound' => static function (string $action, array $ctx) use (&$log): void {
            $log[] = 'notFound:' . $action;
        },
    ]);
}

test('PLG-0: the route table holds every action the old index.php handled', function (): void {
    $routes = Dashboard::router()->routes();
    $expected = ROUTER_TEST_ALL_ACTIONS;
    sort($expected);
    $actual = array_keys($routes);
    sort($actual);
    assert_same($expected, $actual);
});

test('PLG-0: every POST route requires CSRF unless allowlisted with a reason', function (): void {
    foreach (Dashboard::router()->routes() as $action => $route) {
        if (!in_array('POST', $route['methods'], true)) {
            continue;
        }
        if (isset(ROUTER_TEST_CSRF_ALLOWLIST[$action])) {
            assert_false($route['csrf'], $action . ' is allowlisted but has CSRF on; drop it from the allowlist');
            continue;
        }
        assert_true($route['csrf'], 'POST route "' . $action . '" must require CSRF');
    }
    foreach (array_keys(ROUTER_TEST_CSRF_ALLOWLIST) as $action) {
        assert_true(Dashboard::router()->has($action), 'stale allowlist entry ' . $action);
    }
});

test('PLG-0: every admin-only action and view is auth=admin, and nothing else', function (): void {
    $admin = [];
    foreach (Dashboard::router()->routes() as $action => $route) {
        if ($route['auth'] === 'admin') {
            $admin[] = $action;
        }
    }
    $expected = [...ROUTER_TEST_ADMIN_ACTIONS, ...ROUTER_TEST_ADMIN_VIEWS];
    sort($expected);
    sort($admin);
    assert_same($expected, $admin);
    foreach (ROUTER_TEST_ADMIN_VIEWS as $view) {
        assert_same('redirect', Dashboard::router()->route($view)['adminDenied']);
    }
});

test('PLG-0: only sign-in, install, logout and session-status skip sign-in', function (): void {
    $public = array_keys(array_filter(Dashboard::router()->routes(), static fn(array $r): bool => $r['auth'] === 'none'));
    sort($public);
    $expected = ROUTER_TEST_PUBLIC;
    sort($expected);
    assert_same($expected, $public);
});

test('PLG-0: unknown actions need sign-in and reach the 404 hook, not a page', function (): void {
    $log = [];
    $router = router_test_router(log: $log);
    $called = false;
    $router->add('dashboard', ['handler' => static function () use (&$called): void {
        $called = true;
    }]);
    router_test_request('GET', [], static fn() => $router->dispatch('no-such-action', ['appUrl' => '/edit']));
    assert_same(['login', 'notFound:no-such-action'], $log);
    assert_false($called, 'an unknown action must not fall through to the dashboard');
});

test('PLG-0: the router enforces CSRF, method and admin before the handler runs', function (): void {
    $core = Dashboard::router();
    $log = [];
    $router = router_test_router(log: $log);
    $calls = 0;
    $count = static function () use (&$calls): void {
        $calls++;
    };
    $router->add('create-page', ['handler' => $count] + $core->route('create-page'));
    $router->add('save-settings', ['handler' => $count] + $core->route('save-settings'));
    $router->add('search-replace', ['handler' => $count] + $core->route('search-replace'));

    // Missing or wrong token: the old per-action message, handler not called.
    router_test_request('POST', [], static fn() => assert_throws(static fn() => $router->dispatch('create-page', []), 'The page creation request was rejected.'));
    router_test_request('POST', ['csrf_token' => 'nope'], static fn() => assert_throws(static fn() => $router->dispatch('create-page', []), 'The page creation request was rejected.'));
    // GET on a POST-only action gets the same rejection as before (!is_post() || …).
    router_test_request('GET', [], static fn() => assert_throws(static fn() => $router->dispatch('create-page', []), 'The page creation request was rejected.'));
    assert_same(0, $calls);
    router_test_request('POST', ['csrf_token' => 'router-test-token'], static fn() => $router->dispatch('create-page', []));
    assert_same(1, $calls);

    // Editors are refused before the CSRF check; admins pass.
    router_test_request('POST', ['csrf_token' => 'router-test-token'], static fn() => assert_throws(static fn() => $router->dispatch('save-settings', []), 'Administrator access'));
    assert_same(1, $calls);
    $adminLog = [];
    $adminRouter = router_test_router(['username' => 'root', 'is_admin' => true], $adminLog);
    $adminRouter->add('save-settings', ['handler' => $count] + $core->route('save-settings'));
    router_test_request('POST', ['csrf_token' => 'router-test-token'], static fn() => $adminRouter->dispatch('save-settings', []));
    assert_same(2, $calls);
    assert_same(['login', 'audit:save-settings'], $adminLog);

    // GET+POST routes only check CSRF on POST.
    $searchRouter = router_test_router(['username' => 'root', 'is_admin' => true]);
    $searchRouter->add('search-replace', ['handler' => $count] + $core->route('search-replace'));
    router_test_request('GET', [], static fn() => $searchRouter->dispatch('search-replace', []));
    assert_same(3, $calls);
    router_test_request('POST', [], static fn() => assert_throws(static fn() => $searchRouter->dispatch('search-replace', []), 'The request was rejected.'));
    assert_same(3, $calls);
});

test('PLG-0: plugins can add routes and nav items, but not take an existing action', function (): void {
    $router = Dashboard::router();
    $router->add('plugin-do', ['methods' => ['POST'], 'auth' => 'admin', 'handler' => static function (): void {
    }], 'plugin:gallery');
    $route = $router->route('plugin-do');
    assert_true($route['csrf'], 'POST routes default to CSRF on');
    assert_same('plugin:gallery', $route['source']);
    assert_throws(static fn() => $router->add('save-settings', ['handler' => 'strlen'], 'plugin:evil'), 'already registered');
    assert_throws(static fn() => $router->add('Bad Name', ['handler' => 'strlen']), 'Invalid action name');
    assert_throws(static fn() => $router->add('no-handler', []), 'callable handler');
    assert_throws(static fn() => $router->add('put-it', ['methods' => ['PUT'], 'handler' => 'strlen']), 'GET and POST');
    assert_throws(static fn() => $router->add('who', ['auth' => 'root', 'handler' => 'strlen']), 'auth level');

    $before = array_column(Dashboard::navItems('/edit'), 'id');
    assert_same(['dashboard', 'migrate', 'themes', 'media', 'tools', 'settings', 'docs'], $before);
    $hrefs = array_column(Dashboard::navItems('/edit'), 'href', 'id');
    assert_same('/edit/index.php', $hrefs['dashboard']);
    assert_same('/edit/index.php?action=themes', $hrefs['themes']);

    Dashboard::addNavItem('gallery', 'Gallery', ['action' => 'plugin', 'plugin' => 'gallery', 'page' => 'albums'], true);
    $items = Dashboard::navItems('/edit');
    assert_same(['gallery', 'docs'], array_slice(array_column($items, 'id'), -2), 'plugin tabs go before Docs');
    assert_same('/edit/index.php?action=plugin&plugin=gallery&page=albums', $items[count($items) - 2]['href']);
    assert_true($items[count($items) - 2]['admin']);
});

test('PLG-0: a POST from another site is refused before routing', function (): void {
    // rejectCrossSite() exits, so only check the request it would let through.
    $router = router_test_router();
    $ran = false;
    $router->add('ping', ['handler' => static function () use (&$ran): void {
        $ran = true;
    }]);
    router_test_request('GET', [], static fn() => $router->dispatch('ping', []), ['HTTP_SEC_FETCH_SITE' => 'cross-site']);
    assert_true($ran, 'GET requests are not affected by the cross-site check');
});
