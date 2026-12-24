<?php
declare(strict_types=1);

/**
 * PA-1 … PA-5: member areas, linked accounts, and who may edit (a stub membership provider runs on PHP's
 * built-in server).
 *
 * @var TestRunner $t
 * @var callable(): array{root: string, app: \WYSite\App} $newBox
 */

use WYSite\App;
use WYSite\Content\MemberAreas;
use WYSite\Security\SsrfGuard;

echo "\n[12] Member areas\n";

/** The stub provider: /me and /can read a JSON state file; /me-redirect answers 302. */
$provider = (static function (): array {
    $dir = sys_get_temp_dir() . '/wysite-provider-' . bin2hex(random_bytes(4));
    @mkdir($dir, 0700, true);
    $state = $dir . '/state.json';
    file_put_contents($state, json_encode(['users' => [], 'calls' => []]));
    file_put_contents($dir . '/router.php', '<?php
$state = json_decode((string) file_get_contents(' . var_export($state, true) . '), true);
$path = parse_url($_SERVER["REQUEST_URI"], PHP_URL_PATH);
$cookie = $_COOKIE["portal_sid"] ?? "";
$state["calls"][] = ["path" => $path, "cookie_header" => $_SERVER["HTTP_COOKIE"] ?? ""];
file_put_contents(' . var_export($state, true) . ', json_encode($state));
header("Content-Type: application/json");
$u = $state["users"][$cookie] ?? null;
if ($path === "/me-redirect") { header("Location: /me", true, 302); exit; }
if ($path === "/me") { echo json_encode($u === null ? ["signed_in" => false] : ["signed_in" => true, "user" => $u["user"]]); exit; }
if ($path === "/can") {
    $ok = $u !== null && in_array($_GET["permission"] ?? "", $u["perms"], true) && str_starts_with($_GET["resource"] ?? "", "/members/library/")
        && !str_contains($_GET["resource"] ?? "", "/private/");
    echo json_encode(["permission" => $_GET["permission"] ?? "", "allowed" => $ok]); exit;
}
http_response_code(404);
');
    $port = 0;
    $proc = null;
    for ($try = 0; $try < 20 && $proc === null; $try++) {
        $port = random_int(20000, 39000);
        $p = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $port, $dir . '/router.php'], [0 => ['pipe', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
        if (!is_resource($p)) {
            continue;
        }
        for ($i = 0; $i < 50; $i++) {
            $s = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.1);
            if ($s !== false) {
                fclose($s);
                $proc = $p;
                break;
            }
            usleep(50000);
        }
        if ($proc === null) {
            proc_terminate($p);
        }
    }
    register_shutdown_function(static function () use (&$proc, $dir): void {
        if (is_resource($proc)) {
            proc_terminate($proc);
        }
        exec('rm -rf ' . escapeshellarg($dir));
    });
    $set = static function (array $users) use ($state): void {
        file_put_contents($state, json_encode(['users' => $users, 'calls' => []]));
    };
    $calls = static fn(): array => (array) (json_decode((string) file_get_contents($state), true)['calls'] ?? []);
    return ['port' => $port, 'set' => $set, 'calls' => $calls, 'ok' => $proc !== null];
})();

/**
 * A site with a "library" area outside its root: pages, a template, hidden names, symlinks and media.
 *
 * @return array{root: string, app: App, dir: string, fresh: \Closure(): App}
 */
$areaBox = static function () use ($newBox, $provider): array {
    $box = $newBox();
    $root = $box['root'];
    $dir = dirname($root) . '/wysite-area-' . bin2hex(random_bytes(4)) . '/library';
    @mkdir($dir . '/history', 0775, true);
    @mkdir($dir . '/media', 0775, true);
    register_shutdown_function(static fn() => exec('rm -rf ' . escapeshellarg(dirname($dir))));
    $page = static fn(string $title, string $body): string => "<!doctype html><html><head><meta charset=\"utf-8\"><title>{$title}</title><link rel=\"stylesheet\" href=\"wiki.css\"></head><body><main>{$body}</main></body></html>";
    file_put_contents($dir . '/index.html', $page('Library', '<h1>Library</h1><p>Welcome, members.</p>'));
    file_put_contents($dir . '/history/founding.html', $page('Founding', '<h1>Founding</h1><p>The first meeting.</p>'));
    file_put_contents($dir . '/_template.html', $page('{{TITLE}}', '<h1>{{TITLE}}</h1><p>Write here.</p>'));
    file_put_contents($dir . '/.secret.html', $page('Secret', 'x'));
    file_put_contents($dir . '/_draft.html', $page('Draft', 'x'));
    file_put_contents($dir . '/media/old.png', 'PNG');
    file_put_contents($root . '/outside.html', $page('Outside', 'site page'));
    @symlink($root . '/outside.html', $dir . '/escape.html');
    @symlink($root, $dir . '/linked');

    $settings = [
        'member_areas' => [['id' => 'library', 'label' => 'Library', 'dir' => $dir, 'url_prefix' => '/members/library/', 'edit_permission' => 'library.edit', 'default_lock' => 'layout']],
        'membership_provider' => ['me_url' => 'http://127.0.0.1:' . $provider['port'] . '/me', 'can_url' => 'http://127.0.0.1:' . $provider['port'] . '/can', 'cookie_name' => 'portal_sid', 'timeout_s' => 3],
    ];
    $box['app']->settings()->save($settings, true);
    $box['app']->auth()->createUser('boss', 'Str0ngPassphrase!', true);
    $box['app']->auth()->createUser('ed', 'Ed1torPassphrase!', false);
    // Each request gets a new App: provider answers are never kept across requests.
    $fresh = static fn(): App => new App($root, $root . '/edit', '/edit', '');
    return ['root' => $root, 'app' => $box['app'], 'dir' => realpath($dir) ?: $dir, 'fresh' => $fresh];
};

$users = [
    'alice-token' => ['user' => ['link_id' => 'L-alice', 'given_name' => 'Alice', 'family_name' => 'Ames', 'email' => 'alice@example.test', 'status' => 'active'], 'perms' => ['library.read', 'library.edit']],
    'bob-token' => ['user' => ['link_id' => 'L-bob', 'given_name' => 'Bob', 'family_name' => 'Burr', 'email' => 'bob@example.test', 'status' => 'active'], 'perms' => ['library.read']],
];
$ed = ['username' => 'ed', 'is_admin' => false, 'role' => 'editor'];
$boss = ['username' => 'boss', 'is_admin' => true, 'role' => 'admin'];

$t->test('Areas: keys stay inside the area folder (no symlinks, "..", dot or underscore names, media/); only real pages are listed; folders must be outside the web root', static function () use ($areaBox): void {
    $box = $areaBox();
    $areas = $box['app']->memberAreas();
    TestRunner::assertSame(['history/founding.html', 'index.html'], $areas->pages('library'));
    TestRunner::assertSame($box['dir'] . '/history/founding.html', $areas->resolve('@library/history/founding.html'));
    TestRunner::assertSame('/members/library/history/founding.html', $areas->urlFor('@library/history/founding.html'));
    TestRunner::assertSame('/members/library/', $areas->urlFor('@library/index.html'));
    foreach (['@library/../outside.html', '@library/.secret.html', '@library/_draft.html', '@library/_template.html', '@library/media/x.html',
        '@library/escape.html', '@library/linked/outside.html', "@library/a\x01.html", '@library/history/../../x.html', '@nope/index.html', '@library/notes.php'] as $bad) {
        TestRunner::assertThrows(static fn() => $areas->resolve($bad), 'refused: ' . $bad);
    }
    TestRunner::assertThrows(static fn() => $areas->resolve('@library/linked/new.html', false), 'no new files through a symlinked folder');
    TestRunner::assertSame('@library/history/founding.html', $box['app']->pageKeyForAbs($box['dir'] . '/history/founding.html'));
    TestRunner::assertSame(null, $box['app']->pageKeyForAbs($box['dir'] . '/_template.html'));

    $page = $box['app']->pages()->readPage('@library/history/founding.html');
    TestRunner::assertSame('library', $page['area']);
    TestRunner::assertSame('/members/library/history/founding.html', $page['url']);
    TestRunner::assertSame('Founding', $page['title']);

    $v = MemberAreas::validate([
        ['id' => 'in-root', 'dir' => $box['root'] . '/members', 'url_prefix' => '/m/', 'edit_permission' => 'x.edit'],
        ['id' => 'in-edit', 'dir' => $box['root'] . '/edit/storage', 'url_prefix' => '/m/', 'edit_permission' => 'x.edit'],
        ['id' => 'missing', 'dir' => '/nonexistent/wysite', 'url_prefix' => '/m/', 'edit_permission' => 'x.edit'],
        ['id' => 'relative', 'dir' => 'members', 'url_prefix' => '/m/', 'edit_permission' => 'x.edit'],
        ['id' => 'Bad Id', 'dir' => $box['dir'], 'url_prefix' => '/m/', 'edit_permission' => 'x.edit'],
        ['id' => 'ok', 'dir' => $box['dir'], 'url_prefix' => 'members/ok', 'edit_permission' => 'x.edit'],
    ], $box['root'], $box['root'] . '/edit');
    @mkdir($box['root'] . '/members');
    TestRunner::assertSame(['ok'], array_keys($v['areas']));
    TestRunner::assertSame('/members/ok/', $v['areas']['ok']['url_prefix']);
    TestRunner::assertSame(5, count($v['errors']));
});

$t->test('Areas: never public: not in the page list, sitemap, feeds, menus, export, site report or AI context; backups include them', static function () use ($areaBox): void {
    $box = $areaBox();
    $app = $box['app'];
    $app->pages()->createPage(['title' => 'About', 'slug' => 'about', 'body' => '<p>About</p>', 'add_to_menu' => true]);
    $app->pages()->createPage(['title' => 'News', 'slug' => 'news', 'kind' => 'blog-post', 'body' => '<p>News</p>', 'hashtags' => '#news']);
    $app->blog()->rebuildAll();
    foreach ($app->pageIndex()->all(true) as $p) {
        TestRunner::assertFalse(MemberAreas::isAreaKey((string) $p['key']), 'all() never lists area pages');
    }
    TestRunner::assertSame(2, count($app->pageIndex()->areaPages('library')));
    $needles = ['members/library', 'Welcome, members', 'The first meeting', 'Founding'];
    $public = '';
    foreach (['sitemap.xml', 'blog/feed.xml', 'blog/index.html', 'about/index.html'] as $f) {
        $public .= (string) @file_get_contents($box['root'] . '/' . $f);
    }
    $public .= $app->navigation()->currentMenuHtml();
    foreach ($needles as $n) {
        TestRunner::assertNotContains($n, $public);
    }
    $zipPath = $app->themePackage()->exportStaticSiteZip();
    $zip = new ZipArchive();
    $zip->open($zipPath);
    for ($i = 0; $i < $zip->numFiles; $i++) {
        TestRunner::assertFalse(str_contains((string) $zip->getNameIndex($i), 'library') || str_contains((string) $zip->getFromIndex($i), 'Welcome, members'), 'export has no area files');
    }
    $zip->close();
    @unlink($zipPath);
    $report = json_encode($app->siteReport()->scan());
    foreach ($needles as $n) {
        TestRunner::assertNotContains($n, (string) $report);
    }
    $ctx = (new ReflectionMethod($app->ai(), 'buildSiteContext'))->invoke($app->ai());
    TestRunner::assertSame(count($app->pageIndex()->allPublicPages(false)), $ctx['pages_count']);

    // Backups include area pages, under their keys, and restore them into the area.
    $id = $app->backups()->create('areas');
    $zip = new ZipArchive();
    $zip->open($box['root'] . '/edit/storage/backups/' . $id . '.zip');
    TestRunner::assertTrue($zip->locateName('@library/history/founding.html') !== false);
    TestRunner::assertTrue($zip->locateName('@library/_template.html') === false, 'hidden files are not pages');
    $zip->close();
    file_put_contents($box['dir'] . '/history/founding.html', 'clobbered');
    $app->backups()->restore($id);
    TestRunner::assertContains('The first meeting', (string) file_get_contents($box['dir'] . '/history/founding.html'));
});

$t->test('Areas: a backup with member pages is downloaded only by people who may open the areas in it', static function () use ($areaBox, $provider, $users, $boss): void {
    SsrfGuard::allowTestLoopbackPorts([$provider['port']]);
    $box = $areaBox();
    ($provider['set'])($users);
    $id = $box['app']->backups()->create('areas');
    TestRunner::assertSame(['library'], $box['app']->backups()->memberAreasIn($id));
    $zip = new ZipArchive();
    $zip->open($box['root'] . '/edit/storage/backups/20260101-000000-abcdef-site.zip', ZipArchive::CREATE);
    $zip->addFromString('index.html', '<p>Public</p>');
    $zip->close();
    $status = static function (string $id) use ($box, $boss): int {
        $router = new \WYSite\Http\Router();
        \WYSite\Controllers\WorkspaceController::register($router, ($box['fresh'])());
        return $router->routes()['tools-backup-download']['handler'](new \WYSite\Http\Request('GET', ['action' => 'tools-backup-download', 'id' => $id], [], []), $boss)->status;
    };
    try {
        unset($_SERVER['HTTP_COOKIE']);
        TestRunner::assertSame(303, $status($id), 'an administrator without a linked account');
        TestRunner::assertSame(200, $status('20260101-000000-abcdef-site'), 'a backup without member pages');
        $box['app']->auth()->setProviderLink('boss', ['link_id' => 'L-bob', 'name' => 'Bob Burr', 'email' => 'bob@example.test']);
        $_SERVER['HTTP_COOKIE'] = 'portal_sid=bob-token';
        TestRunner::assertSame(303, $status($id), 'linked, but may only read');
        $box['app']->auth()->setProviderLink('boss', ['link_id' => 'L-alice', 'name' => 'Alice Ames', 'email' => 'alice@example.test']);
        $_SERVER['HTTP_COOKIE'] = 'portal_sid=alice-token';
        TestRunner::assertSame(200, $status($id), 'may edit the area');
    } finally {
        unset($_SERVER['HTTP_COOKIE']);
        SsrfGuard::allowTestLoopbackPorts([]);
    }
});

$t->test('Areas: linking and unlinking a portal account against the stub provider (cookie forwarded, never stored; no redirects)', static function () use ($areaBox, $provider, $users): void {
    TestRunner::assertTrue($provider['ok'], 'stub provider started');
    SsrfGuard::allowTestLoopbackPorts([$provider['port']]);
    $box = $areaBox();
    ($provider['set'])($users);
    try {
        unset($_SERVER['HTTP_COOKIE']);
        TestRunner::assertThrows(static fn() => ($box['fresh'])()->areaAccess()->link('ed'), 'no portal session: refused');

        $_SERVER['HTTP_COOKIE'] = 'wysite_sid=abc; portal_sid=alice-token; other=1';
        $link = ($box['fresh'])()->areaAccess()->link('ed');
        TestRunner::assertSame('L-alice', $link['link_id']);
        TestRunner::assertSame('L-alice', $box['app']->auth()->providerLink('ed')['link_id'] ?? null);
        TestRunner::assertSame('Alice Ames', $box['app']->auth()->providerLink('ed')['name'] ?? null);
        $calls = ($provider['calls'])();
        TestRunner::assertSame('portal_sid=alice-token', $calls[0]['cookie_header'] ?? null, 'only the provider cookie is forwarded');
        $storage = '';
        foreach (glob($box['root'] . '/edit/storage/*.json') ?: [] as $f) {
            $storage .= (string) file_get_contents($f);
        }
        TestRunner::assertNotContains('alice-token', $storage, 'the cookie value is never stored');

        // The routes: link (any user), unlink (self), admin unlink (anyone); all audited, CSRF and auth enforced.
        $router = new \WYSite\Http\Router();
        \WYSite\Controllers\AreasController::register($router, ($box['fresh'])());
        $routes = $router->routes();
        TestRunner::assertSame('admin', $routes['settings-user-provider-unlink']['auth']);
        TestRunner::assertSame('user', $routes['account-provider-link']['auth']);
        $routes['account-provider-unlink']['handler'](new \WYSite\Http\Request('POST', ['action' => 'account-provider-unlink'], [], []), ['username' => 'ed', 'is_admin' => false, 'role' => 'editor']);
        TestRunner::assertSame(null, ($box['fresh'])()->auth()->providerLink('ed'));
        $routes['account-provider-link']['handler'](new \WYSite\Http\Request('POST', ['action' => 'account-provider-link'], [], []), ['username' => 'ed', 'is_admin' => false, 'role' => 'editor']);
        TestRunner::assertSame('L-alice', ($box['fresh'])()->auth()->providerLink('ed')['link_id'] ?? null);
        $routes['settings-user-provider-unlink']['handler'](new \WYSite\Http\Request('POST', ['action' => 'settings-user-provider-unlink'], ['username' => 'ed'], []), ['username' => 'boss', 'is_admin' => true, 'role' => 'admin']);
        TestRunner::assertSame(null, ($box['fresh'])()->auth()->providerLink('ed'));
        $actions = array_column($box['app']->audit()->recent(10), 'action');
        TestRunner::assertSame(3, count(array_filter($actions, static fn(string $a): bool => in_array($a, ['provider-link', 'provider-unlink'], true))));
        TestRunner::assertNotContains('alice-token', (string) json_encode($box['app']->audit()->recent(10)));

        // A provider that redirects is not followed.
        $box['app']->settings()->save(['membership_provider' => ['me_url' => 'http://127.0.0.1:' . $provider['port'] . '/me-redirect', 'can_url' => 'http://127.0.0.1:' . $provider['port'] . '/can', 'cookie_name' => 'portal_sid']], true);
        ($provider['set'])($users);
        $me = ($box['fresh'])()->areaAccess()->me();
        TestRunner::assertFalse($me['reachable'], 'redirects are not followed');
        TestRunner::assertSame(['/me-redirect'], array_column(($provider['calls'])(), 'path'), 'no request followed the redirect');
    } finally {
        unset($_SERVER['HTTP_COOKIE']);
        SsrfGuard::allowTestLoopbackPorts([]);
    }
});

$t->test('Areas: read-only with the reason when unlinked, signed in as someone else, not allowed, or the portal is down; admin status grants nothing; every save re-checks', static function () use ($areaBox, $provider, $users, $ed, $boss): void {
    SsrfGuard::allowTestLoopbackPorts([$provider['port']]);
    $box = $areaBox();
    copyDir(dirname(__DIR__, 2) . '/views', $box['root'] . '/edit/views');
    ($provider['set'])($users);
    $key = '@library/history/founding.html';
    $check = static function (array $user, ?string $cookie) use ($box, $key): array {
        if ($cookie === null) {
            unset($_SERVER['HTTP_COOKIE']);
        } else {
            $_SERVER['HTTP_COOKIE'] = 'portal_sid=' . $cookie;
        }
        return ($box['fresh'])()->areaAccess()->editCheck($user, $key);
    };
    try {
        TestRunner::assertSame('not-linked', $check($ed, 'alice-token')['code']);
        TestRunner::assertSame('not-linked', $check($boss, 'alice-token')['code'], 'being a WYSite admin grants nothing');
        $box['app']->auth()->setProviderLink('ed', ['link_id' => 'L-alice', 'name' => 'Alice Ames', 'email' => 'alice@example.test']);
        $box['app']->auth()->setProviderLink('boss', ['link_id' => 'L-bob', 'name' => 'Bob Burr', 'email' => 'bob@example.test']);
        TestRunner::assertSame('provider-signed-out', $check($ed, null)['code']);
        $other = $check($ed, 'bob-token');
        TestRunner::assertSame('other-account', $other['code']);
        TestRunner::assertContains("You're signed in to the portal as someone else", $other['reason']);
        TestRunner::assertContains("can't edit this area", $check($boss, 'bob-token')['reason'], 'linked admin without the permission');
        TestRunner::assertTrue($check($ed, 'alice-token')['ok']);

        // Refused people are told why and see nothing of the page: not in the editor, its details or a revision.
        $open = static function (array $user, ?string $cookie) use ($box, $key): string {
            unset($_SERVER['HTTP_COOKIE']);
            if ($cookie !== null) {
                $_SERVER['HTTP_COOKIE'] = 'portal_sid=' . $cookie;
            }
            $app = ($box['fresh'])();
            $app->actAs($user);
            $said = '';
            foreach ([
                static fn(): string => $app->preview()->renderLiveEditor($key, $user)['html'],
                static fn(): string => (string) $app->pages()->readForEditing($key, !empty($user['is_admin']))['html'],
            ] as $try) {
                try {
                    $said .= $try();
                } catch (\RuntimeException $e) {
                    $said .= '[refused] ' . $e->getMessage();
                }
            }
            return $said;
        };
        foreach ([[$boss, 'bob-token', "can't edit this area"], [$ed, null, 'Sign in to the portal'], [$ed, 'bob-token', 'as someone else']] as [$who, $cookie, $why]) {
            $said = $open($who, $cookie);
            TestRunner::assertSame(2, substr_count($said, '[refused] '), $why);
            TestRunner::assertContains($why, $said);
            TestRunner::assertNotContains('The first meeting', $said, 'nothing of the page itself');
        }
        $html = $open($ed, 'alice-token');
        TestRunner::assertContains('The first meeting', $html);
        TestRunner::assertContains('"readOnly":false', $html);
        TestRunner::assertNotContains('import-adopt', $html, 'no adoption into the theme');
        TestRunner::assertContains('<base href="/members/library/history/">', $html, 'assets load from the area URL');

        // Allowed: saves go through; then the permission is withdrawn and the next save is refused.
        $_SERVER['HTTP_COOKIE'] = 'portal_sid=alice-token';
        $app = ($box['fresh'])();
        $app->actAs($ed);
        $page = $app->pages()->adoptPageInPlace($key);
        TestRunner::assertSame('standalone_marked', $page['mode']);
        $page = $app->pages()->readPage($key);
        $app->pages()->saveBlock($key, 'page-content', '<h1>Founding</h1><p>Edited by Alice.</p>', $page['hash'], false);
        TestRunner::assertContains('Edited by Alice.', (string) file_get_contents($box['dir'] . '/history/founding.html'));
        TestRunner::assertContains('wiki.css', (string) file_get_contents($box['dir'] . '/history/founding.html'), 'its own look is kept');
        $app->pages()->saveTitle($key, 'The Founding', null);
        TestRunner::assertContains('<title>The Founding</title>', (string) file_get_contents($box['dir'] . '/history/founding.html'));
        TestRunner::assertTrue($app->revisions()->listFor($key) !== [], 'revisions are kept for area pages');

        $withdrawn = $users;
        $withdrawn['alice-token']['perms'] = ['library.read'];
        ($provider['set'])($withdrawn);
        $app2 = ($box['fresh'])();
        $app2->actAs($ed);
        $page = $app2->pages()->readPage($key);
        $err = '';
        try {
            $app2->pages()->saveBlock($key, 'page-content', '<p>Sneaky</p>', $page['hash'], false);
        } catch (\Throwable $e) {
            $err = $e->getMessage();
        }
        TestRunner::assertContains("Your portal account can't edit this area", $err);
        TestRunner::assertNotContains('Sneaky', (string) file_get_contents($box['dir'] . '/history/founding.html'));

        // The portal is down.
        ($provider['set'])($users);
        $box['app']->settings()->save(['membership_provider' => ['me_url' => 'http://127.0.0.1:9/me', 'can_url' => 'http://127.0.0.1:9/can', 'cookie_name' => 'portal_sid']], true);
        SsrfGuard::allowTestLoopbackPorts([$provider['port'], 9]);
        $down = $check($ed, 'alice-token');
        TestRunner::assertSame('unreachable', $down['code']);
        TestRunner::assertContains("The portal isn't answering", $down['reason']);
        $app3 = ($box['fresh'])();
        $app3->actAs($ed);
        TestRunner::assertThrows(static fn() => $app3->pages()->saveTitle($key, 'Nope', null), 'no saves while the portal is down');
        // Site-only operations are refused for area pages whatever the provider says.
        TestRunner::assertThrows(static fn() => $app3->pages()->adoptPageIntoTheme($key), 'adopt into theme');
        TestRunner::assertThrows(static fn() => $app3->pages()->movePage($key, 'elsewhere'), 'move');
    } finally {
        unset($_SERVER['HTTP_COOKIE']);
        SsrfGuard::allowTestLoopbackPorts([]);
    }
});

$t->test('Areas: uploads stay in the area media folder (relative URLs; the site library never sees them); new pages come from _template.html; locks apply inside areas', static function () use ($areaBox, $provider, $users, $ed): void {
    SsrfGuard::allowTestLoopbackPorts([$provider['port']]);
    $box = $areaBox();
    ($provider['set'])($users);
    $box['app']->auth()->setProviderLink('ed', ['link_id' => 'L-alice', 'name' => 'Alice Ames', 'email' => 'alice@example.test']);
    $_SERVER['HTTP_COOKIE'] = 'portal_sid=alice-token';
    try {
        $app = ($box['fresh'])();
        $router = new \WYSite\Http\Router();
        \WYSite\Controllers\EditorController::register($router, $app);
        \WYSite\Controllers\AreasController::register($router, $app);
        $routes = $router->routes();
        $png = $box['root'] . '/edit/storage/up.png';
        file_put_contents($png, (string) base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII='));
        $files = ['image' => ['name' => 'Map of the Hall.png', 'tmp_name' => $png, 'error' => UPLOAD_ERR_OK, 'size' => filesize($png)]];
        $res = $routes['upload-image']['handler'](new \WYSite\Http\Request('POST', ['action' => 'upload-image'], ['path' => '@library/history/founding.html'], [], $files), $ed);
        $json = json_decode($res->body, true);
        TestRunner::assertTrue(!empty($json['ok']), (string) $res->body);
        TestRunner::assertSame('../media/Map-of-the-Hall.png', $json['url']);
        TestRunner::assertTrue(is_file($box['dir'] . '/media/Map-of-the-Hall.png'));
        TestRunner::assertFalse(is_dir($box['root'] . '/assets/uploads') && glob($box['root'] . '/assets/uploads/*/*/*') !== [], 'nothing in the site library');
        TestRunner::assertSame([], array_values(array_filter($app->media()->listMedia(false), static fn(array $m): bool => str_contains((string) $m['path'], 'Map-of-the-Hall'))));
        $idx = json_decode($routes['media-index']['handler'](new \WYSite\Http\Request('GET', ['action' => 'media-index', 'path' => '@library/index.html'], [], []), $ed)->body, true);
        TestRunner::assertSame(['media/Map-of-the-Hall.png', 'media/old.png'], array_column($idx['media'], 'url'), 'only this area, relative to the page');
        // Someone who may not edit can't upload into the area either.
        $_SERVER['HTTP_COOKIE'] = 'portal_sid=bob-token';
        $router = new \WYSite\Http\Router();
        \WYSite\Controllers\EditorController::register($router, ($box['fresh'])()); // a new request
        $routes = $router->routes();
        TestRunner::assertSame(403, $routes['media-index']['handler'](new \WYSite\Http\Request('GET', ['action' => 'media-index', 'path' => '@library/index.html'], [], []), $ed)->status, 'nor list its images');
        $res = $routes['upload-image']['handler'](new \WYSite\Http\Request('POST', ['action' => 'upload-image'], ['path' => '@library/index.html'], [], $files), $ed);
        TestRunner::assertSame(400, $res->status);
        $_SERVER['HTTP_COOKIE'] = 'portal_sid=alice-token';

        // New page from the template, title escaped.
        $app = ($box['fresh'])();
        $app->actAs($ed);
        $new = $app->pages()->createAreaPage('library', 'notes/meeting', 'Notes <& minutes>');
        TestRunner::assertSame('@library/notes/meeting.html', $new['key']);
        $html = (string) file_get_contents($box['dir'] . '/notes/meeting.html');
        TestRunner::assertContains('<title>Notes &lt;&amp; minutes&gt;</title>', $html);
        TestRunner::assertContains('<h1>Notes &lt;&amp; minutes&gt;</h1>', $html);
        TestRunner::assertThrows(static fn() => $app->pages()->createAreaPage('library', 'notes/meeting', 'Again'), 'no overwrite');
        TestRunner::assertThrows(static fn() => $app->pages()->createAreaPage('library', '../escape', 'Out'), 'stays inside');
        rename($box['dir'] . '/_template.html', $box['dir'] . '/_template.off');
        $err = '';
        try {
            $app->pages()->createAreaPage('library', 'x', 'X');
        } catch (\Throwable $e) {
            $err = $e->getMessage();
        }
        TestRunner::assertContains('_template.html', $err);

        // Locks: the area default (layout) applies; a full lock on a folder makes it read-only even when the portal allows;
        // the site-wide rule does not cover areas.
        TestRunner::assertSame('layout', $app->pageLocks()->levelFor('@library/index.html'));
        $app->pageLocks()->set('', 'full', '', 'boss');
        TestRunner::assertSame('layout', ($box['fresh'])()->pageLocks()->levelFor('@library/index.html'));
        $app->pageLocks()->set('@library/history/', 'full', 'archive', 'boss');
        $app4 = ($box['fresh'])();
        $app4->actAs($ed);
        $page = $app4->pages()->readPage('@library/history/founding.html');
        TestRunner::assertThrows(static fn() => $app4->pages()->saveTitle('@library/history/founding.html', 'Locked?', $page['hash']), 'full lock wins');
        $html = $app4->preview()->renderLiveEditor('@library/history/founding.html', $ed)['html'];
        TestRunner::assertContains('"readOnly":true', $html);
    } finally {
        unset($_SERVER['HTTP_COOKIE']);
        SsrfGuard::allowTestLoopbackPorts([]);
    }
});

$t->test('Areas: the Member areas screen, the settings tab (with validation), the account card and the users column render; saving settings validates', static function () use ($areaBox, $provider, $users, $ed, $boss): void {
    SsrfGuard::allowTestLoopbackPorts([$provider['port']]);
    $box = $areaBox();
    copyDir(dirname(__DIR__, 2) . '/views', $box['root'] . '/edit/views');
    ($provider['set'])($users);
    $box['app']->auth()->setProviderLink('ed', ['link_id' => 'L-alice', 'name' => 'Alice Ames', 'email' => 'alice@example.test']);
    $_SERVER['HTTP_COOKIE'] = 'portal_sid=bob-token';
    try {
        $app = ($box['fresh'])();
        $router = new \WYSite\Http\Router();
        \WYSite\Controllers\WorkspaceController::register($router, $app);
        \WYSite\Controllers\AreasController::register($router, $app);
        $routes = $router->routes();
        $get = static fn(string $action, array $q, array $user): string => $routes[$action]['handler'](new \WYSite\Http\Request('GET', ['action' => $action] + $q, [], []), $user)->body;

        $screen = $get('areas', [], $ed);
        TestRunner::assertContains('data-ws-area="library"', $screen);
        TestRunner::assertNotContains('Founding', $screen, 'titles only for people the provider lets in');
        TestRunner::assertContains('area-page-create', $screen);
        TestRunner::assertContains("signed in to the portal as someone else", $screen);
        TestRunner::assertContains('Member areas', $get('settings', ['tab' => 'account'], $ed), 'nav entry');
        $account = $get('settings', ['tab' => 'account'], $ed);
        TestRunner::assertContains('data-ws-provider-link', $account);
        TestRunner::assertContains('Unlink portal account', $account);
        TestRunner::assertNotContains('bob-token', $account . $screen);
        $tab = $get('settings', ['tab' => 'areas'], $boss);
        TestRunner::assertContains('settings-save-areas', $tab);
        TestRunner::assertContains('value="library"', $tab);
        TestRunner::assertNotContains('settings-save-areas', $get('settings', ['tab' => 'areas'], $ed), 'editors never see the areas tab');
        TestRunner::assertContains('Alice Ames', $get('settings', ['tab' => 'users'], $boss));

        // Saving: an area inside the web root is refused and nothing changes.
        $post = static fn(array $p): \WYSite\Http\Response => $routes['settings-save-areas']['handler'](new \WYSite\Http\Request('POST', ['action' => 'settings-save-areas'], $p, []), $boss);
        $before = $app->settings()->get('member_areas');
        $post(['areas' => [['id' => 'bad', 'label' => 'Bad', 'dir' => $box['root'], 'url_prefix' => '/m/', 'edit_permission' => 'x.edit']], 'me_url' => 'http://127.0.0.1:1/me', 'can_url' => 'http://127.0.0.1:1/can', 'cookie_name' => 'portal_sid']);
        TestRunner::assertSame($before, ($box['fresh'])()->settings()->get('member_areas'));
        $post(['areas' => [['id' => 'library', 'label' => 'Library', 'dir' => $box['dir'], 'url_prefix' => '/members/library/', 'edit_permission' => 'library.edit', 'default_lock' => 'full']], 'me_url' => 'not a url', 'can_url' => '', 'cookie_name' => 'portal_sid']);
        TestRunner::assertSame($before, ($box['fresh'])()->settings()->get('member_areas'), 'a bad provider address refuses the whole save');
        $post(['areas' => [['id' => 'library', 'label' => 'Library', 'dir' => $box['dir'], 'url_prefix' => '/members/library/', 'edit_permission' => 'library.edit', 'default_lock' => 'full']], 'me_url' => 'http://127.0.0.1:' . $provider['port'] . '/me', 'can_url' => 'http://127.0.0.1:' . $provider['port'] . '/can', 'cookie_name' => 'portal_sid']);
        TestRunner::assertSame('full', ($box['fresh'])()->settings()->get('member_areas')[0]['default_lock'] ?? null);
        TestRunner::assertSame('full', ($box['fresh'])()->pageLocks()->levelFor('@library/index.html'));
        TestRunner::assertSame('member-areas', ($box['fresh'])()->settings()->get('edit_attribution'), 'attribution defaults to member areas');
        TestRunner::assertContains('name="edit_attribution"', $get('settings', ['tab' => 'areas'], $boss));
        $post(['areas' => [['id' => 'library', 'label' => 'Library', 'dir' => $box['dir'], 'url_prefix' => '/members/library/', 'edit_permission' => 'library.edit']], 'me_url' => 'http://127.0.0.1:' . $provider['port'] . '/me', 'can_url' => 'http://127.0.0.1:' . $provider['port'] . '/can', 'cookie_name' => 'portal_sid', 'edit_attribution' => 'bogus']);
        TestRunner::assertSame('member-areas', ($box['fresh'])()->settings()->get('edit_attribution'), 'unknown values fall back');
        $post(['areas' => [['id' => 'library', 'label' => 'Library', 'dir' => $box['dir'], 'url_prefix' => '/members/library/', 'edit_permission' => 'library.edit']], 'me_url' => 'http://127.0.0.1:' . $provider['port'] . '/me', 'can_url' => 'http://127.0.0.1:' . $provider['port'] . '/can', 'cookie_name' => 'portal_sid', 'edit_attribution' => 'off']);
        TestRunner::assertSame('off', ($box['fresh'])()->settings()->get('edit_attribution'));

        // The provider gets people's portal cookies: changing it takes the password, and a pinned one can't be changed.
        $areas = ['areas' => [['id' => 'library', 'label' => 'Library', 'dir' => $box['dir'], 'url_prefix' => '/members/library/', 'edit_permission' => 'library.edit']], 'cookie_name' => 'portal_sid'];
        $evil = $areas + ['me_url' => 'https://evil.example/me', 'can_url' => 'https://evil.example/can'];
        $me = static fn(): string => (string) ((($box['fresh'])()->memberAreas()->provider() ?? [])['me_url'] ?? '');
        $good = $me();
        $post($evil);
        TestRunner::assertSame($good, $me(), 'no password');
        $post($evil + ['current_password' => 'wrong']);
        TestRunner::assertSame($good, $me(), 'wrong password');
        file_put_contents($box['root'] . '/edit/storage/config.local.php', '<?php return ' . var_export(['membership_provider' => ['me_url' => $good, 'can_url' => $good, 'cookie_name' => 'portal_sid', 'timeout_s' => 3]], true) . ';');
        $app = ($box['fresh'])();
        $router = new \WYSite\Http\Router();
        \WYSite\Controllers\WorkspaceController::register($router, $app);
        \WYSite\Controllers\AreasController::register($router, $app);
        $routes = $router->routes();
        $routes['settings-save-areas']['handler'](new \WYSite\Http\Request('POST', ['action' => 'settings-save-areas'], $evil + ['current_password' => 'Str0ngPassphrase!'], []), $boss);
        TestRunner::assertSame($good, $me(), 'pinned');
        TestRunner::assertNotContains('evil.example', (string) file_get_contents($box['root'] . '/edit/storage/site.local.json'));
        // The areas can be fixed the same way: else a new folder or permission would decide who gets in.
        $mine = ['id' => 'library', 'label' => 'Library', 'dir' => $box['dir'], 'url_prefix' => '/members/library/', 'edit_permission' => 'library.edit'];
        file_put_contents($box['root'] . '/edit/storage/config.local.php', '<?php return ' . var_export(['member_areas' => [$mine], 'membership_provider' => ['me_url' => $good, 'can_url' => $good, 'cookie_name' => 'portal_sid', 'timeout_s' => 3]], true) . ';');
        $post(['areas' => [['edit_permission' => 'library.read', 'url_prefix' => '/elsewhere/'] + $mine], 'cookie_name' => 'portal_sid', 'current_password' => 'Str0ngPassphrase!']);
        $kept = ($box['fresh'])()->memberAreas()->get('library');
        TestRunner::assertSame(['library.edit', '/members/library/'], [$kept['edit_permission'], $kept['url_prefix']], 'pinned areas');
        TestRunner::assertContains('Set on the server', $routes['settings']['handler'](new \WYSite\Http\Request('GET', ['action' => 'settings', 'tab' => 'areas'], [], []), $boss)->body);
    } finally {
        unset($_SERVER['HTTP_COOKIE']);
        SsrfGuard::allowTestLoopbackPorts([]);
    }
});

$t->test('Areas: edits record who made them (edited-by, edited-at) on the blocks that changed; a shared block saved on an area page goes to the whole area and its template; the link picker lists the area pages the editor may edit', static function () use ($areaBox, $provider, $users, $ed, $boss): void {
    SsrfGuard::allowTestLoopbackPorts([$provider['port']]);
    $box = $areaBox();
    $dir = $box['dir'];
    $users['alice-token']['perms'][] = 'library.edit';
    ($provider['set'])($users);
    $box['app']->auth()->setProviderLink('ed', ['link_id' => 'L-alice', 'name' => 'Alice Ames', 'email' => 'alice@example.test']);
    $box['app']->auth()->setProviderLink('boss', ['link_id' => 'L-alice', 'name' => 'Alice Ames', 'email' => 'alice@example.test']);
    $page = static fn(string $title, string $body, string $footer = '<p>Old footer</p>'): string => "<!doctype html><html><head><meta charset=\"utf-8\"><title>{$title}</title></head><body>"
        . "<main><!-- WYSITE:BEGIN name=\"intro\" type=\"page\" label=\"Intro\" edited-by=\"ai:build\" edited-at=\"2026-12-01\" ai-hash=\"abc\" -->\n<p>{$body}</p>\n<!-- WYSITE:END name=\"intro\" -->"
        . "<!-- WYSITE:BEGIN name=\"notes\" type=\"page\" label=\"Notes\" edited-by=\"ai:build\" -->\n<p>Notes.</p>\n<!-- WYSITE:END name=\"notes\" --></main>"
        . "<!-- WYSITE:BEGIN name=\"area-footer\" type=\"shared\" label=\"Footer\" edited-by=\"ai:build\" -->\n{$footer}\n<!-- WYSITE:END name=\"area-footer\" -->"
        . "</body></html>";
    @mkdir($dir . '/private', 0775, true);
    file_put_contents($dir . '/index.html', $page('Library', 'Welcome.'));
    file_put_contents($dir . '/history/founding.html', $page('Founding', 'The first meeting.'));
    file_put_contents($dir . '/history/frozen.html', $page('Frozen', 'Locked away.'));
    file_put_contents($dir . '/private/minutes.html', $page('Minutes', 'Board only.'));
    file_put_contents($dir . '/plain.html', '<!doctype html><html><head><title>Plain &amp; simple</title></head><body><p>No blocks.</p></body></html>');
    file_put_contents($dir . '/_template.html', $page('{{TITLE}}', 'Write here.'));
    $_SERVER['HTTP_COOKIE'] = 'portal_sid=alice-token';
    try {
        // Attribution: only the changed block is stamped, with the portal name; its other attributes stay.
        $app = ($box['fresh'])();
        $app->actAs($ed);
        $key = '@library/history/founding.html';
        $app->pages()->saveBlock($key, 'intro', '<p>The first meeting, in 1972.</p>', $app->pages()->readPage($key)['hash'], false);
        $html = (string) file_get_contents($dir . '/history/founding.html');
        TestRunner::assertTrue((bool) preg_match('/BEGIN name="intro" type="page" label="Intro" edited-by="Alice Ames" edited-at="\d{4}-\d\d-\d\dT\d\d:\d\dZ" ai-hash="abc" -->/', $html), 'stamped: ' . $html);
        TestRunner::assertContains('BEGIN name="notes" type="page" label="Notes" edited-by="ai:build" -->', $html, 'an unchanged block keeps its marker');
        TestRunner::assertSame('Ada', \WYSite\Html\EditAttribution::cleanName("ai: ai:Ada\n"), 'nobody is recorded as a tool');

        // Off, and site pages: nothing is recorded unless asked for ("all").
        $box['app']->settings()->save(['edit_attribution' => 'off'], true);
        $app = ($box['fresh'])();
        $app->actAs($ed);
        $app->pages()->saveBlock($key, 'notes', '<p>More notes.</p>', $app->pages()->readPage($key)['hash'], false);
        TestRunner::assertContains('BEGIN name="notes" type="page" label="Notes" edited-by="ai:build" -->', (string) file_get_contents($dir . '/history/founding.html'));
        file_put_contents($box['root'] . '/site.html', '<!doctype html><html><head><title>Site</title></head><body><!-- WYSITE:BEGIN name="body" type="page" label="Body" -->' . "\n<p>Hi</p>\n" . '<!-- WYSITE:END name="body" --></body></html>');
        foreach (['member-areas' => false, 'all' => true] as $mode => $stamped) {
            $box['app']->settings()->save(['edit_attribution' => $mode], true);
            $app = ($box['fresh'])();
            $app->actAs($boss);
            $app->pages()->saveBlock('site.html', 'body', '<p>Hi, ' . $mode . '</p>', $app->pages()->readPage('site.html')['hash'], true);
            TestRunner::assertSame($stamped, str_contains((string) file_get_contents($box['root'] . '/site.html'), 'edited-by="boss"'), 'site page, ' . $mode);
        }
        $box['app']->settings()->save(['edit_attribution' => 'member-areas'], true);

        // Shared blocks: editors can't; an admin's save reaches every page in the area that the lock and the portal
        // allow, and the template, each stamped; site pages are untouched.
        $app = ($box['fresh'])();
        $app->actAs($ed);
        TestRunner::assertThrows(static fn() => $app->pages()->saveBlock('@library/index.html', 'area-footer', '<p>New</p>', null, false), 'editors cannot change a shared block');
        $app->pageLocks()->set('@library/history/frozen.html', 'full', '', 'boss');
        $app = ($box['fresh'])();
        $app->actAs($boss);
        $res = $app->pages()->saveBlock('@library/index.html', 'area-footer', '<p>New footer</p>', $app->pages()->readPage('@library/index.html')['hash'], true);
        TestRunner::assertSame(2, $res['shared_propagated'], 'this page and founding');
        TestRunner::assertSame(1, $res['shared_templates']);
        TestRunner::assertSame(2, $res['locked_pages'], 'the locked page and the one the portal refuses');
        foreach (['index.html', 'history/founding.html', '_template.html'] as $f) {
            $html = (string) file_get_contents($dir . '/' . $f);
            TestRunner::assertContains("<p>New footer</p>", $html, $f);
            TestRunner::assertContains('BEGIN name="area-footer" type="shared" label="Footer" edited-by="Alice Ames"', $html, $f);
        }
        foreach (['history/frozen.html', 'private/minutes.html'] as $f) {
            TestRunner::assertContains('<p>Old footer</p>', (string) file_get_contents($dir . '/' . $f), $f . ' left as it was');
        }
        TestRunner::assertTrue($app->revisions()->listFor('@library/history/founding.html') !== [], 'each page keeps a revision');
        $app = ($box['fresh'])();
        $app->actAs($boss);
        $html = $app->preview()->renderLiveEditor('@library/index.html', $boss)['html'];
        TestRunner::assertContains('data-ws-shared-propagates="1" data-ws-shared-scope="area"', $html);
        TestRunner::assertContains('Shared: updates every page in the area', $html);

        // Link picker: the area's pages (folders the portal allows), with titles and served URLs, then site pages.
        $index = static function (string $path, array $user) use ($box): array {
            $router = new \WYSite\Http\Router(); // a new App for each request, as on a server
            \WYSite\Controllers\EditorController::register($router, ($box['fresh'])());
            return json_decode($router->routes()['pages-index']['handler'](new \WYSite\Http\Request('GET', ['action' => 'pages-index', 'path' => $path], [], []), $user)->body, true)['pages'];
        };
        $area = array_values(array_filter($index('@library/index.html', $ed), static fn(array $p): bool => $p['kind'] === 'area'));
        TestRunner::assertSame(['/members/library/history/founding.html', '/members/library/history/frozen.html', '/members/library/', '/members/library/plain.html'], array_column($area, 'url'));
        TestRunner::assertSame('Plain & simple', $area[3]['title']);
        TestRunner::assertContains('site.html', implode(' ', array_column($index('@library/index.html', $ed), 'url')), 'site pages follow');
        $_SERVER['HTTP_COOKIE'] = 'portal_sid=bob-token';
        TestRunner::assertSame([], array_values(array_filter($index('@library/index.html', $ed), static fn(array $p): bool => $p['kind'] === 'area')), 'not for someone who may not edit the area');
    } finally {
        unset($_SERVER['HTTP_COOKIE']);
        SsrfGuard::allowTestLoopbackPorts([]);
    }
});
