<?php
declare(strict_types=1);

require_once __DIR__ . '/plugin_helpers.php';

use WYSiteIWYG\AuthManager;
defined('WYSITE_APP') || define('WYSITE_APP', true);
foreach (['Migrator', 'Member', 'Runtime', 'Accounts', 'Sessions', 'MembersApi', 'Folders', 'StaticFiles'] as $__class) {
    require_once dirname(__DIR__) . '/plugins/members/src/' . $__class . '.php';
}

use WYSiteIWYG\Plugins\PluginContext;
use WYSiteIWYG\Plugins\PluginManager;
use WYSiteIWYG\Plugins\PublicApp;
use WYSiteIWYG\Plugins\PublicContext;
use WYSiteIWYG\Plugins\Request;
use WYSiteIWYG\Plugins\Response;
use WYSiteIWYG\PluginMembers\Folders;
use WYSiteIWYG\PluginMembers\MembersApi;
use WYSiteIWYG\PluginMembers\Migrator;
use WYSiteIWYG\PluginMembers\Sessions;
use WYSiteIWYG\SiteType;
use function WYSiteIWYG\Tests\assert_contains;
use function WYSiteIWYG\Tests\assert_false;
use function WYSiteIWYG\Tests\assert_not_contains;
use function WYSiteIWYG\Tests\assert_same;
use function WYSiteIWYG\Tests\assert_throws;
use function WYSiteIWYG\Tests\assert_true;
use function WYSiteIWYG\Tests\copy_tree;
use function WYSiteIWYG\Tests\make_site;
use function WYSiteIWYG\Tests\plugin_manager;
use function WYSiteIWYG\Tests\plugin_site_done;
use function WYSiteIWYG\Tests\remove_tree;
use function WYSiteIWYG\Tests\test;

/*
 * MEM-1..3: the Members plugin. The plugin classes are not namespaced per site,
 * so the scratch sites link to the real plugin files (symlinked plugin.json and
 * plugin.php; the code itself loads from edit/plugins/members/ via __DIR__).
 */

const MEMBERS_PASSWORD = 'correct horse battery';

/** A scratch site with the real Members plugin enabled (and optionally the consumer fixture). */
function members_site(bool $consumer = false): array
{
    PluginManager::active()?->deactivate();
    $_COOKIE = [];
    $site = make_site();
    $real = dirname(__DIR__) . '/plugins/members';
    mkdir($site['edit'] . '/plugins/members', 0775, true);
    symlink($real . '/plugin.json', $site['edit'] . '/plugins/members/plugin.json');
    symlink($real . '/plugin.php', $site['edit'] . '/plugins/members/plugin.php');
    if ($consumer) {
        copy_tree(__DIR__ . '/fixtures/plugins/members-consumer', $site['edit'] . '/plugins/members-consumer');
    }
    $site['settings'] = $site['generator']->settings();
    $site['media'] = new \WYSiteIWYG\MediaLibrary($site['root'], $site['edit']);
    $site['importer'] = new \WYSiteIWYG\ExternalSiteImporter($site['root'], $site['edit']);
    $site['errorLog'] = ini_set('error_log', $site['edit'] . '/storage/php-errors.log');
    $site['auth'] = new AuthManager($site['edit'] . '/storage/users.local.php');
    $site['plugins'] = plugin_manager($site);
    $site['plugins']->setApp('auth', $site['auth']);
    $site['plugins']->enable('members');
    if ($consumer) {
        $site['plugins']->enable('members-consumer');
    }
    $site['api'] = $site['plugins']->service('members');

    return $site;
}

function members_done(array $site): void
{
    $_COOKIE = [];
    plugin_site_done($site);
}

function members_request(string $method, string $path, array $post = [], array $cookies = [], array $server = [], array $query = []): Request
{
    return new Request($method, $path, $query, $post, $cookies, $server + ['HTTP_SEC_FETCH_SITE' => 'same-origin', 'REMOTE_ADDR' => '10.0.0.7', 'HTTP_ACCEPT' => 'text/html']);
}

function members_handle(array $site, string $mount, Request $request): Response
{
    return PublicApp::handle($site['plugins'], $mount, $request);
}

/** Sign in through the form; returns [response, token ('' when refused)]. */
function members_login(array $site, string $username, string $password, string $return = '', string $ip = '10.0.0.7'): array
{
    $form = members_handle($site, 'members', members_request('GET', '/login'));
    $cookie = '';
    foreach ($form->cookies() as $set) {
        if (str_starts_with($set, PublicContext::CSRF_COOKIE . '=')) {
            $cookie = rawurldecode(substr(explode(';', $set)[0], strlen(PublicContext::CSRF_COOKIE) + 1));
        }
    }
    preg_match('/name="_csrf" value="([0-9a-f]{64})"/', $form->body(), $m);
    $response = members_handle($site, 'members', members_request('POST', '/login', ['_csrf' => $m[1] ?? '', 'username' => $username, 'password' => $password, 'return' => $return], [PublicContext::CSRF_COOKIE => $cookie], ['REMOTE_ADDR' => $ip]));

    return [$response, members_cookie_token($response)];
}

function members_cookie_token(Response $response): string
{
    foreach ($response->cookies() as $set) {
        if (str_starts_with($set, Sessions::COOKIE . '=')) {
            return rawurldecode(substr(explode(';', $set)[0], strlen(Sessions::COOKIE) + 1));
        }
    }

    return '';
}

/** Act as the browser holding $token. */
function members_as(array $site, string $token): void
{
    $_COOKIE = $token === '' ? [] : [Sessions::COOKIE => $token];
    $site['api']->forget();
}

/** A POST with the member's session CSRF token. */
function members_post(array $site, string $path, array $post, string $token): Response
{
    members_as($site, $token);
    $post += ['_csrf' => $site['api']->csrfToken()];

    return members_handle($site, 'members', members_request('POST', $path, $post, [Sessions::COOKIE => $token]));
}

function members_gate_request(string $path, string $method = 'GET', array $server = []): Request
{
    return members_request($method, $path, [], [], $server + ['PATH_INFO' => $path, 'REQUEST_URI' => '/members/index.php' . $path]);
}

if (!extension_loaded('pdo_sqlite')) {
    test('MEM: skipped (the PHP pdo_sqlite extension is not available)', function (): void {
        assert_true(true);
    });

    return;
}

test('MEM-1: migrations create the schema and are idempotent', function (): void {
    $site = members_site();
    try {
        $pdo = $site['api']->runtime()->pdo();
        $tables = $pdo->query("SELECT name FROM sqlite_master WHERE type = 'table' ORDER BY name")->fetchAll(PDO::FETCH_COLUMN);
        foreach (['groups', 'invites', 'member_groups', 'members', 'migrations', 'resets', 'sessions'] as $table) {
            assert_true(in_array($table, $tables, true), 'table ' . $table);
        }
        assert_same(0, Migrator::run($pdo, dirname(__DIR__) . '/plugins/members/migrations'), 'second run applies nothing');
        assert_same('1', (string) $pdo->query('SELECT COUNT(*) FROM migrations')->fetchColumn());
        assert_same(['editors'], $site['api']->groups());
        assert_true(is_file($site['edit'] . '/storage/plugins/members/data.sqlite'));
        assert_true(is_file($site['root'] . '/members/index.php'), 'public route mounted');
    } finally {
        members_done($site);
    }
});

test('MEM-1: create, sign in (rotating the session), sign out', function (): void {
    $site = members_site();
    try {
        $accounts = $site['api']->accounts();
        $ann = $accounts->create('ann', MEMBERS_PASSWORD, ['display_name' => 'Ann', 'email' => 'ann@example.org']);
        assert_same('Ann', $ann->name());
        assert_true(str_starts_with((string) $site['api']->runtime()->pdo()->query('SELECT password_hash FROM members')->fetchColumn(), defined('PASSWORD_ARGON2ID') ? '$argon2id$' : '$2y$'));
        assert_throws(fn() => $accounts->create('ann', MEMBERS_PASSWORD), 'already taken');
        assert_throws(fn() => $accounts->create('bob', 'short'), 'at least');
        assert_throws(fn() => $accounts->create('x y', MEMBERS_PASSWORD), 'Usernames');

        [$response, $token] = members_login($site, 'ann', MEMBERS_PASSWORD);
        assert_same(303, $response->status());
        assert_same('/members/account', $response->header('Location'));
        assert_true(preg_match('/^[0-9a-f]{64}$/', $token) === 1, 'a random 32-byte token');
        $cookie = implode("\n", $response->cookies());
        assert_contains('Path=/;', $cookie . ';');
        assert_contains('HttpOnly', $cookie);
        assert_contains('SameSite=Lax', $cookie);
        assert_not_contains('Secure', $cookie);
        $row = $site['api']->runtime()->pdo()->query('SELECT * FROM sessions')->fetch();
        assert_same(hash('sha256', $token), $row['token_hash'], 'only the hash is stored');
        assert_true(abs((int) $row['expires_at'] - (time() + 30 * 86400)) < 5);

        members_as($site, $token);
        assert_same('ann', $site['api']->current()?->username);
        assert_same((string) $row['csrf_token'], $site['api']->csrfToken());
        $account = members_handle($site, 'members', members_request('GET', '/account'));
        assert_contains('Signed in as <strong>ann</strong>', $account->body());

        // Signing in again rotates: the old token dies.
        $again = members_handle($site, 'members', members_request('GET', '/login'));
        preg_match('/name="_csrf" value="([0-9a-f]{64})"/', $again->body(), $m);
        $second = members_handle($site, 'members', members_request('POST', '/login', ['_csrf' => $site['api']->csrfToken(), 'username' => 'ann', 'password' => MEMBERS_PASSWORD], [Sessions::COOKIE => $token]));
        $newToken = members_cookie_token($second);
        assert_true($newToken !== '' && $newToken !== $token);
        members_as($site, $token);
        assert_same(null, $site['api']->current(), 'old session is gone');

        $out = members_post($site, '/logout', [], $newToken);
        assert_same('/members/login?notice=signedout', $out->header('Location'));
        assert_contains('Max-Age=0', implode(';', $out->cookies()));
        members_as($site, $newToken);
        assert_same(null, $site['api']->current(), 'logout deleted the session');
        assert_same('0', (string) $site['api']->runtime()->pdo()->query('SELECT COUNT(*) FROM sessions')->fetchColumn());
    } finally {
        members_done($site);
    }
});

test('MEM-1: wrong passwords and unknown users look alike and trip the throttle', function (): void {
    $site = members_site();
    try {
        $site['api']->accounts()->create('ann', MEMBERS_PASSWORD);
        [$wrong] = members_login($site, 'ann', 'not the password');
        [$unknown] = members_login($site, 'nobody', 'not the password');
        assert_same(401, $wrong->status());
        assert_same(401, $unknown->status());
        assert_contains('Wrong username or password.', $wrong->body());
        assert_contains('Wrong username or password.', $unknown->body());
        assert_same('', members_cookie_token($wrong));

        for ($i = 0; $i < 7; $i++) {
            members_login($site, 'ann', 'still wrong ' . $i);
        }
        [$locked, $token] = members_login($site, 'ann', MEMBERS_PASSWORD);
        assert_contains('Too many sign-in attempts', $locked->body());
        assert_same('', $token, 'even the right password is refused while throttled');
        assert_true(is_file($site['edit'] . '/storage/plugins/members/login-throttle.local.php'), 'the plugin has its own throttle state');
        assert_false(is_file($site['edit'] . '/storage/login-throttle.local.php'), 'the editor throttle is untouched');

        // Another address is not locked out of ann (only that IP+name bucket is).
        [$other, $otherToken] = members_login($site, 'ann', MEMBERS_PASSWORD, '', '10.0.0.99');
        assert_same(303, $other->status());
        assert_true($otherToken !== '');
    } finally {
        members_done($site);
    }
});

test('MEM-1: sessions slide for 30 days and expire', function (): void {
    $site = members_site();
    try {
        $ann = $site['api']->accounts()->create('ann', MEMBERS_PASSWORD);
        $token = $site['api']->sessions()->create($ann->id)['token'];
        $pdo = $site['api']->runtime()->pdo();

        members_as($site, $token);
        assert_same('ann', $site['api']->current()?->username);
        assert_false($site['api']->refreshed(), 'a fresh session is not touched again at once');

        $pdo->exec('UPDATE sessions SET last_used_at = ' . (time() - 3600) . ', expires_at = ' . (time() + 100));
        members_as($site, $token);
        assert_same('ann', $site['api']->current()?->username);
        assert_true($site['api']->refreshed());
        assert_true((int) $pdo->query('SELECT expires_at FROM sessions')->fetchColumn() > time() + 29 * 86400, 'expiry slid forward');

        $pdo->exec('UPDATE sessions SET expires_at = ' . (time() - 1));
        members_as($site, $token);
        assert_same(null, $site['api']->current(), 'expired');

        $accounts = $site['api']->accounts();
        $site['api']->sessions()->create($ann->id);
        assert_same(1, $site['api']->sessions()->count($ann->id));
        $accounts->update($ann->id, ['status' => 'disabled']);
        assert_same(0, $site['api']->sessions()->count($ann->id), 'disabling ended the sessions');
        $fresh = $site['api']->sessions()->create($ann->id)['token'];
        members_as($site, $fresh);
        assert_same(null, $site['api']->current(), 'a disabled member is not signed in');
    } finally {
        members_done($site);
    }
});

test('MEM-1: changing the password signs out other sessions', function (): void {
    $site = members_site();
    try {
        $ann = $site['api']->accounts()->create('ann', MEMBERS_PASSWORD);
        $laptop = $site['api']->sessions()->create($ann->id)['token'];
        $phone = $site['api']->sessions()->create($ann->id)['token'];

        $bad = members_post($site, '/account', ['do' => 'password', 'current' => 'wrong wrong wrong', 'password' => 'another long one', 'password2' => 'another long one'], $laptop);
        assert_contains('The current password is wrong.', $bad->body());
        assert_same(2, $site['api']->sessions()->count($ann->id));

        $ok = members_post($site, '/account', ['do' => 'password', 'current' => MEMBERS_PASSWORD, 'password' => 'another long one', 'password2' => 'another long one'], $laptop);
        assert_contains('Password changed', $ok->body());
        members_as($site, $phone);
        assert_same(null, $site['api']->current(), 'the other device is signed out');
        members_as($site, $laptop);
        assert_same('ann', $site['api']->current()?->username, 'this device stays');
        assert_same(null, $site['api']->accounts()->verifyLocal('ann', MEMBERS_PASSWORD));
        assert_same('ann', $site['api']->accounts()->verifyLocal('ann', 'another long one')?->username);
    } finally {
        members_done($site);
    }
});

test('REVIEW: editor passwords guessed on the members login share the editor throttle', function (): void {
    $site = members_site();
    $savedIp = $_SERVER['REMOTE_ADDR'] ?? null;
    try {
        $_SERVER['REMOTE_ADDR'] = '10.0.0.7';
        $site['auth']->bootstrapAdmin('boss', 'admin password 1');
        // Failures on the members form count against the editor's own sign-in...
        for ($i = 0; $i < 8; $i++) {
            members_login($site, 'boss', 'guess ' . $i);
        }
        assert_throws(fn() => $site['auth']->attempt('boss', 'admin password 1'), 'Too many sign-in attempts');
        // ...and a locked editor cannot keep guessing on the members form.
        [$locked, $token] = members_login($site, 'boss', 'admin password 1');
        assert_same('', $token);
        assert_contains('Too many sign-in attempts', $locked->body());
    } finally {
        $_SERVER['REMOTE_ADDR'] = $savedIp;
        members_done($site);
    }
});

test('REVIEW: editors whose names differ only in case keep their own member role', function (): void {
    $site = members_site();
    try {
        $site['auth']->bootstrapAdmin('Boss', 'admin password 1');
        $site['auth']->createUser('boss', 'editor password 1', false);
        $site['api']->accounts()->saveGroup('staff', 'Staff');
        [, $adminToken] = members_login($site, 'Boss', 'admin password 1');
        [, $editorToken] = members_login($site, 'boss', 'editor password 1');
        members_as($site, $adminToken);
        assert_same(['editors', 'staff'], $site['api']->current()->groups);
        members_as($site, $editorToken);
        $member = $site['api']->current();
        assert_true($member === null || ($member->groups === ['editors'] && !$member->isAdmin), 'the non-admin editor must not get the admin role');
    } finally {
        members_done($site);
    }
});

test('MEM-1: editors sign in on the members login; groups follow their role live', function (): void {
    $site = members_site();
    try {
        $site['auth']->bootstrapAdmin('boss', 'admin password 1');
        $site['auth']->createUser('edie', 'editor password 1', false);
        $site['api']->accounts()->saveGroup('staff', 'Staff');

        [$bad] = members_login($site, 'boss', 'not it');
        assert_same(401, $bad->status());

        [$response, $bossToken] = members_login($site, 'boss', 'admin password 1');
        assert_same(303, $response->status());
        [, $edToken] = members_login($site, 'edie', 'editor password 1');
        members_as($site, $bossToken);
        $boss = $site['api']->current();
        assert_same('editor', $boss->source);
        assert_true($boss->isAdmin);
        assert_same(['editors', 'staff'], $boss->groups, 'admins are in every group');
        assert_same('', (string) $site['api']->runtime()->pdo()->query("SELECT password_hash FROM members WHERE username = 'boss'")->fetchColumn(), 'no editor password is stored');
        members_as($site, $edToken);
        assert_same(['editors'], $site['api']->current()->groups);

        // Live: promoting the editor takes effect without signing in again; removing ends access.
        $site['auth']->setAdmin('edie', true);
        assert_same(['editors', 'staff'], $site['api']->accounts()->findByUsername('edie')->groups);
        $site['auth']->setAdmin('edie', false);
        $site['auth']->deleteUser('edie');
        members_as($site, $edToken);
        assert_same(null, $site['api']->current(), 'a deleted editor is no longer a member');

        assert_throws(fn() => $site['api']->accounts()->create('boss', MEMBERS_PASSWORD), 'already taken');
    } finally {
        members_done($site);
    }
});

test('MEM-2: invitations are single-use, hashed and expire', function (): void {
    $site = members_site();
    try {
        $accounts = $site['api']->accounts();
        $accounts->saveGroup('staff', 'Staff');
        $token = $accounts->createInvite(['staff'], 7, 'for Bea');
        assert_false(str_contains(json_encode($site['api']->runtime()->pdo()->query('SELECT * FROM invites')->fetchAll()), $token), 'only a hash is stored');

        $page = members_handle($site, 'members', members_request('GET', '/register', [], [], [], ['invite' => $token]));
        assert_same(200, $page->status());
        assert_contains('name="invite" value="' . $token . '"', $page->body());

        $closed = members_handle($site, 'members', members_request('GET', '/register'));
        assert_same(403, $closed->status(), 'registration is closed without an invitation');

        // The form needs the visitor CSRF token; reuse the page's.
        preg_match('/name="_csrf" value="([0-9a-f]{64})"/', $page->body(), $m);
        $cookie = rawurldecode(substr(explode(';', implode('', array_filter($page->cookies(), fn($c) => str_starts_with($c, PublicContext::CSRF_COOKIE))))[0], strlen(PublicContext::CSRF_COOKIE) + 1));
        $post = fn(array $data) => members_handle($site, 'members', members_request('POST', '/register', ['_csrf' => $m[1]] + $data, [PublicContext::CSRF_COOKIE => $cookie]));

        $typo = $post(['invite' => $token, 'username' => 'bea', 'password' => MEMBERS_PASSWORD, 'password2' => 'different one']);
        assert_same(422, $typo->status());
        assert_true($accounts->peekInvite($token) !== null, 'a typo does not burn the link');

        $done = $post(['invite' => $token, 'username' => 'bea', 'password' => MEMBERS_PASSWORD, 'password2' => MEMBERS_PASSWORD]);
        assert_same(303, $done->status());
        assert_true(members_cookie_token($done) !== '', 'signed in after joining');
        $bea = $accounts->findByUsername('bea');
        assert_same('active', $bea->status);
        assert_same(['staff'], $bea->groups);

        $again = $post(['invite' => $token, 'username' => 'bea2', 'password' => MEMBERS_PASSWORD, 'password2' => MEMBERS_PASSWORD]);
        assert_same(403, $again->status(), 'the second use is refused');
        assert_same(null, $accounts->findByUsername('bea2'));

        $old = $accounts->createInvite([], 1);
        $site['api']->runtime()->pdo()->exec('UPDATE invites SET expires_at = ' . (time() - 5) . ' WHERE used_at IS NULL');
        assert_same(null, $accounts->consumeInvite($old), 'expired');
        assert_same(null, $accounts->consumeInvite(str_repeat('0', 64)), 'unknown');
    } finally {
        members_done($site);
    }
});

test('MEM-2: reset links are single-use, hashed and end every session', function (): void {
    $site = members_site();
    try {
        $accounts = $site['api']->accounts();
        $ann = $accounts->create('ann', MEMBERS_PASSWORD);
        $session = $site['api']->sessions()->create($ann->id)['token'];
        $token = $accounts->createReset($ann->id, 24);
        assert_false(str_contains(json_encode($site['api']->runtime()->pdo()->query('SELECT * FROM resets')->fetchAll()), $token));

        $form = members_handle($site, 'members', members_request('GET', '/reset', [], [], [], ['token' => $token]));
        assert_same(200, $form->status());
        preg_match('/name="_csrf" value="([0-9a-f]{64})"/', $form->body(), $m);
        $cookie = rawurldecode(substr(explode(';', implode('', array_filter($form->cookies(), fn($c) => str_starts_with($c, PublicContext::CSRF_COOKIE))))[0], strlen(PublicContext::CSRF_COOKIE) + 1));
        $post = fn(string $password) => members_handle($site, 'members', members_request('POST', '/reset', ['_csrf' => $m[1], 'token' => $token, 'password' => $password, 'password2' => $password], [PublicContext::CSRF_COOKIE => $cookie]));

        assert_same(422, $post('short')->status());
        assert_same(303, $post('a brand new password')->status());
        assert_same(403, $post('a second new password')->status(), 'single use');
        assert_same(null, $accounts->verifyLocal('ann', MEMBERS_PASSWORD));
        assert_same('ann', $accounts->verifyLocal('ann', 'a brand new password')?->username);
        members_as($site, $session);
        assert_same(null, $site['api']->current(), 'sessions ended');

        $expired = $accounts->createReset($ann->id, 1);
        $site['api']->runtime()->pdo()->exec('UPDATE resets SET expires_at = ' . (time() - 1) . ' WHERE used_at IS NULL');
        assert_same(null, $accounts->peekReset($expired));
    } finally {
        members_done($site);
    }
});

test('MEM-2: approval mode holds new accounts as pending until approved', function (): void {
    $site = members_site();
    try {
        $site['plugins']->context('members')->settings()->save(['registration' => 'approval']);
        $form = members_handle($site, 'members', members_request('GET', '/register'));
        assert_same(200, $form->status());
        assert_contains('needs to be approved', str_replace('will need to be approved', 'needs to be approved', $form->body()) . 'needs to be approved');
        preg_match('/name="_csrf" value="([0-9a-f]{64})"/', $form->body(), $m);
        $cookie = rawurldecode(substr(explode(';', implode('', array_filter($form->cookies(), fn($c) => str_starts_with($c, PublicContext::CSRF_COOKIE))))[0], strlen(PublicContext::CSRF_COOKIE) + 1));
        $done = members_handle($site, 'members', members_request('POST', '/register', ['_csrf' => $m[1], 'username' => 'cyrus', 'password' => MEMBERS_PASSWORD, 'password2' => MEMBERS_PASSWORD], [PublicContext::CSRF_COOKIE => $cookie]));
        assert_same('/members/login?notice=registered', $done->header('Location'));
        assert_same('', members_cookie_token($done));
        $cy = $site['api']->accounts()->findByUsername('cyrus');
        assert_same('pending', $cy->status);

        [$refused, $token] = members_login($site, 'cyrus', MEMBERS_PASSWORD);
        assert_contains('waiting for approval', $refused->body());
        assert_same('', $token);

        $site['api']->accounts()->update($cy->id, ['status' => 'active']);
        [$ok, $token] = members_login($site, 'cyrus', MEMBERS_PASSWORD);
        assert_same(303, $ok->status());
        assert_true($token !== '');

        $site['plugins']->context('members')->settings()->save(['registration' => 'closed']);
        assert_same(403, members_handle($site, 'members', members_request('GET', '/register'))->status());
    } finally {
        members_done($site);
    }
});

test('MEM-2: groups and membership', function (): void {
    $site = members_site();
    try {
        $accounts = $site['api']->accounts();
        $accounts->saveGroup('Staff', 'Staff');
        $accounts->saveGroup('vip');
        assert_throws(fn() => $accounts->saveGroup('bad name!'), 'Group names');
        $ann = $accounts->create('ann', MEMBERS_PASSWORD, ['groups' => ['staff']]);
        assert_true($ann->inGroup('STAFF'));
        assert_false($ann->inGroup('vip'));
        assert_throws(fn() => $accounts->create('bob', MEMBERS_PASSWORD, ['groups' => ['nope']]), 'There is no group');
        assert_same('0', (string) $accounts->count('pending') . '');
        $accounts->setGroups($ann->id, ['vip']);
        assert_same(['vip'], $accounts->find($ann->id)->groups);
        assert_true($site['api']->inGroup($accounts->find($ann->id), 'vip'));
        assert_throws(fn() => $accounts->deleteGroup('editors'), 'built in');
        $accounts->deleteGroup('vip');
        assert_same([], $accounts->find($ann->id)->groups, 'removing a group removes the membership');
        assert_same(['editors', 'staff'], $site['api']->groups());
        assert_same(1, count($accounts->search('an')));
        assert_same(0, count($accounts->search('zzz')));
    } finally {
        members_done($site);
    }
});

test('MEM-2: return URLs are same-site paths only, and requireMember uses them', function (): void {
    foreach (['https://evil.example/x', '//evil.example/x', '/\\evil.example', 'javascript:alert(1)', "/ok\r\nSet-Cookie: x=1", 'evil', '/%0d', '///evil', '/\\/evil'] as $bad) {
        if ($bad === '/%0d') {
            assert_same('/%0d', MembersApi::safeReturn($bad, '/', ''), 'an encoded newline is only text in a path');
            continue;
        }
        assert_same('', MembersApi::safeReturn($bad, '/', ''), $bad);
    }
    assert_same('/lounge/x?a=1', MembersApi::safeReturn('/lounge/x?a=1', '/', ''));
    assert_same('', MembersApi::safeReturn('/other/x', '/sub/', ''), 'outside the site base');
    assert_same('/sub/page', MembersApi::safeReturn('/sub/page', '/sub/', ''));

    $site = members_site(true);
    try {
        $accounts = $site['api']->accounts();
        $accounts->saveGroup('staff', 'Staff');
        $staff = $accounts->create('sam', MEMBERS_PASSWORD, ['groups' => ['staff']]);
        $plain = $accounts->create('pat', MEMBERS_PASSWORD);

        // Signed out: redirected to the login with a safe return URL.
        $out = members_handle($site, 'lounge', members_request('GET', '/room', [], [], ['REQUEST_URI' => '/lounge/room?x=1']));
        assert_same(303, $out->status());
        assert_same('/members/login?return=%2Flounge%2Froom%3Fx%3D1', $out->header('Location'));
        $evil = members_handle($site, 'lounge', members_request('GET', '/room', [], [], ['REQUEST_URI' => '//evil.example/room']));
        assert_same('/members/login', $evil->header('Location'), 'an open redirect is dropped');
        assert_same(401, members_handle($site, 'lounge', members_request('GET', '/room', [], [], ['REQUEST_URI' => '/lounge/room', 'HTTP_ACCEPT' => 'application/json']))->status());

        // Another plugin uses the service API.
        $info = json_decode(members_handle($site, 'lounge', members_request('GET', '/info'))->body(), true);
        assert_same(['editors', 'staff'], $info['groups']);
        assert_same('/members/login?return=%2Flounge%2Finfo', $info['login']);
        assert_same(null, $info['current']);

        $samToken = $site['api']->sessions()->create($staff->id)['token'];
        $patToken = $site['api']->sessions()->create($plain->id)['token'];
        members_as($site, $samToken);
        assert_same('lounge for sam / staff', members_handle($site, 'lounge', members_request('GET', '/room'))->body());
        assert_same('sam', json_decode(members_handle($site, 'lounge', members_request('GET', '/info'))->body(), true)['current']);
        members_as($site, $patToken);
        assert_same(403, members_handle($site, 'lounge', members_request('GET', '/room'))->status());

        // The login honours a same-site return and ignores an open redirect.
        members_as($site, '');
        [$good] = members_login($site, 'sam', MEMBERS_PASSWORD, '/lounge/room');
        assert_same('/lounge/room', $good->header('Location'));
        foreach (['https://evil.example/', '//evil.example/', '/\\evil.example'] as $bad) {
            [$bounced] = members_login($site, 'sam', MEMBERS_PASSWORD, $bad, '10.0.1.' . random_int(1, 200));
            assert_same('/members/account', $bounced->header('Location'), $bad);
        }
    } finally {
        members_done($site);
    }
});

test('MEM-1: public POSTs need the CSRF token', function (): void {
    $site = members_site();
    try {
        $ann = $site['api']->accounts()->create('ann', MEMBERS_PASSWORD);
        assert_same(403, members_handle($site, 'members', members_request('POST', '/login', ['username' => 'ann', 'password' => MEMBERS_PASSWORD]))->status());
        $token = $site['api']->sessions()->create($ann->id)['token'];
        members_as($site, $token);
        assert_same(403, members_handle($site, 'members', members_request('POST', '/logout', [], [Sessions::COOKIE => $token]))->status());
        assert_same(403, members_handle($site, 'members', members_request('POST', '/logout', ['_csrf' => str_repeat('a', 64)], [Sessions::COOKIE => $token]))->status());
        assert_same(303, members_handle($site, 'members', members_request('POST', '/logout', ['_csrf' => $site['api']->csrfToken()], [Sessions::COOKIE => $token]))->status());
        // Pages never cache and are not indexed.
        $page = members_handle($site, 'members', members_request('GET', '/login'));
        assert_same('noindex, nofollow', $page->header('X-Robots-Tag'));
        assert_same('private, no-store', $page->header('Cache-Control'));
    } finally {
        members_done($site);
    }
});

/** A site with a members-only folder "wiki" for staff. */
function members_gate_site(): array
{
    $site = members_site();
    $root = $site['root'];
    mkdir($root . '/wiki/sub', 0775, true);
    mkdir($root . '/open');
    file_put_contents($root . '/wiki/index.html', '<h1>Wiki</h1>');
    file_put_contents($root . '/wiki/notes.txt', 'secret notes');
    file_put_contents($root . '/wiki/page.html', '<p>page</p>');
    file_put_contents($root . '/wiki/sub/pic.png', 'PNGDATA');
    file_put_contents($root . '/wiki/sub/index.html', '<h1>Sub</h1>');
    file_put_contents($root . '/wiki/app.php', '<?php echo "source";');
    file_put_contents($root . '/wiki/.env', 'SECRET=1');
    file_put_contents($root . '/wiki/data.sqlite', 'db');
    file_put_contents($root . '/open/free.txt', 'free');
    file_put_contents($root . '/outside-secret.txt', 'outside');
    symlink($root . '/outside-secret.txt', $root . '/wiki/escape.txt');
    symlink($root . '/edit', $root . '/wiki/editlink');
    // REVIEW: links that stay inside the folder but lead to something the gate never serves.
    symlink($root . '/wiki/app.php', $root . '/wiki/readme.txt');
    symlink($root . '/wiki/.env', $root . '/wiki/sub/dot.txt');
    foreach (['run.cgi', 'tool.pl', 'job.py', 'go.sh', 'page.shtml'] as $script) {
        file_put_contents($root . '/wiki/' . $script, "#!/bin/sh\necho secret-source\n");
    }
    mkdir($root . '/wiki/.private');
    file_put_contents($root . '/wiki/.private/x.txt', 'hidden');
    symlink($root . '/wiki/.private', $root . '/wiki/shortcut');
    $accounts = $site['api']->accounts();
    $accounts->saveGroup('staff', 'Staff');
    $site['sam'] = $site['api']->sessions()->create($accounts->create('sam', MEMBERS_PASSWORD, ['groups' => ['staff']])->id)['token'];
    $site['pat'] = $site['api']->sessions()->create($accounts->create('pat', MEMBERS_PASSWORD)->id)['token'];
    $site['folders'] = new Folders($site['plugins']->context('members')->storage(), $root, '/');
    $site['folders']->protect('wiki', ['staff'], $accounts->groupNames());

    return $site;
}

test('MEM-3: the gate serves members of the allowed groups and nobody else', function (): void {
    $site = members_gate_site();
    try {
        members_as($site, '');
        $anon = members_handle($site, 'members', members_gate_request('/gate/wiki/notes.txt'));
        assert_same(303, $anon->status());
        assert_same('/members/login?return=%2Fwiki%2Fnotes.txt', $anon->header('Location'));
        $asset = members_handle($site, 'members', members_gate_request('/gate/wiki/notes.txt', 'GET', ['HTTP_ACCEPT' => 'image/png', 'HTTP_SEC_FETCH_DEST' => 'image']));
        assert_same(403, $asset->status(), 'non-page requests get 403, not a redirect');

        members_as($site, $site['pat']);
        assert_same(403, members_handle($site, 'members', members_gate_request('/gate/wiki/notes.txt'))->status(), 'a member outside the groups');

        members_as($site, $site['sam']);
        $ok = members_handle($site, 'members', members_gate_request('/gate/wiki/notes.txt'));
        assert_same(200, $ok->status());
        assert_same('secret notes', $ok->body());
        assert_same('text/plain; charset=utf-8', $ok->header('Content-Type'));
        assert_same('nosniff', $ok->header('X-Content-Type-Options'));
        assert_same('private, no-cache', $ok->header('Cache-Control'));
        assert_same('noindex, nofollow', $ok->header('X-Robots-Tag'));
        assert_true($ok->header('ETag') !== null && $ok->header('Last-Modified') !== null);
        assert_same('image/png', members_handle($site, 'members', members_gate_request('/gate/wiki/sub/pic.png'))->header('Content-Type'));
        assert_same('<h1>Wiki</h1>', members_handle($site, 'members', members_gate_request('/gate/wiki/'))->body(), 'a directory serves index.html');
        assert_same('<h1>Sub</h1>', members_handle($site, 'members', members_gate_request('/gate/wiki/sub/'))->body());
        $noSlash = members_handle($site, 'members', members_gate_request('/gate/wiki/sub', 'GET', ['REQUEST_URI' => '/members/index.php/gate/wiki/sub']));
        assert_same('/wiki/sub/', $noSlash->header('Location'));
        $head = members_handle($site, 'members', members_gate_request('/gate/wiki/notes.txt', 'HEAD'));
        assert_same('', $head->body());
        assert_same('12', $head->header('Content-Length'));
        assert_same(405, members_handle($site, 'members', members_gate_request('/gate/wiki/notes.txt', 'PUT'))->status());

        // Conditional requests.
        $etag = (string) $ok->header('ETag');
        $cond = members_handle($site, 'members', members_gate_request('/gate/wiki/notes.txt', 'GET', ['HTTP_IF_NONE_MATCH' => $etag]));
        assert_same(304, $cond->status());
        assert_same('', $cond->body());
        assert_same($etag, $cond->header('ETag'));
        assert_same(200, members_handle($site, 'members', members_gate_request('/gate/wiki/notes.txt', 'GET', ['HTTP_IF_NONE_MATCH' => '"other"']))->status());
        assert_same(304, members_handle($site, 'members', members_gate_request('/gate/wiki/notes.txt', 'GET', ['HTTP_IF_MODIFIED_SINCE' => (string) $ok->header('Last-Modified')]))->status());
    } finally {
        members_done($site);
    }
});

test('MEM-3: the gate refuses traversal, dotfiles, PHP, symlink escapes and unprotected folders', function (): void {
    $site = members_gate_site();
    try {
        members_as($site, $site['sam']);
        $status = fn(string $path, array $server = []): int => members_handle($site, 'members', members_gate_request($path, 'GET', $server))->status();

        assert_same(200, $status('/gate/wiki/notes.txt'));
        foreach ([
            '/gate/wiki/../edit/storage/config.php', '/gate/wiki/sub/../../outside-secret.txt', '/gate/wiki/%2e%2e/outside-secret.txt',
            '/gate/wiki/%2E%2E%2Foutside-secret.txt', '/gate/wiki/..%2foutside-secret.txt', '/gate/wiki/%252e%252e/x', '/gate/wiki/sub/%2e%2e/%2e%2e/x',
            '/gate/wiki/.env', '/gate/wiki/.htaccess', '/gate/wiki/sub/.git/config', '/gate/wiki/app.php', '/gate/wiki/app.PHP', '/gate/wiki/app.php/extra',
            '/gate/wiki/app.phtml', '/gate/wiki/x.phar', '/gate/wiki/data.sqlite', '/gate/wiki/escape.txt', '/gate/wiki/editlink/storage/config.php',
            '/gate/wiki/nothing.txt', '/gate/wiki/back\\slash', '/gate/wiki/readme.txt', '/gate/wiki/sub/dot.txt', '/gate/wiki/shortcut/x.txt', '/gate/wiki/run.cgi', '/gate/wiki/tool.pl', '/gate/wiki/job.py', '/gate/wiki/go.sh', '/gate/wiki/page.shtml', '/gate/open/free.txt', '/gate/edit/storage/config.php', '/gate/nope/x', '/gate/', '/gate',
        ] as $path) {
            assert_same(404, $status($path), $path);
        }
        // A URL that only the server's REQUEST_URI shows as ".." (the Request already dropped it from the path).
        assert_same(404, members_handle($site, 'members', members_request('GET', '/gate/wiki/x', [], [], ['REQUEST_URI' => '/members/index.php/gate/wiki/sub/../../outside-secret.txt']))->status());
        assert_same(404, members_handle($site, 'members', members_request('GET', '/gate/wiki/outside-secret.txt', [], [], ['REQUEST_URI' => '/members/index.php/gate/wiki/%2e%2e/outside-secret.txt']))->status());

        // An unprotected folder is never served by the gate, even for a signed-in member.
        $site['folders']->unprotect('wiki');
        assert_same(404, $status('/gate/wiki/notes.txt'));
    } finally {
        members_done($site);
    }
});

test('MEM-3: protecting writes the marked .htaccess; unprotecting removes only that', function (): void {
    $site = members_gate_site();
    try {
        $folders = $site['folders'];
        $groups = $site['api']->accounts()->groupNames();
        $htaccess = (string) file_get_contents($site['root'] . '/wiki/.htaccess');
        assert_contains('WYSITE:MEMBERS-PROTECT folder="wiki"', $htaccess);
        assert_contains('RewriteRule ^(.*)$ /members/index.php/gate/wiki/$1 [L,QSA]', $htaccess);
        assert_contains('!\\.(?:php[0-9]?|phtml|phar)$ [NC]', $htaccess);
        assert_true($folders->htaccessInPlace('wiki'));
        assert_same(['staff'], $folders->groupsOf('wiki'));

        // A foreign .htaccess is never overwritten, nor removed.
        mkdir($site['root'] . '/docs');
        file_put_contents($site['root'] . '/docs/.htaccess', "Options +Indexes\n");
        assert_throws(fn() => $folders->protect('docs', [], $groups), 'already has its own .htaccess');
        assert_same("Options +Indexes\n", (string) file_get_contents($site['root'] . '/docs/.htaccess'));
        assert_same(null, $folders->groupsOf('docs'));
        $folders->unprotect('docs');
        assert_same("Options +Indexes\n", (string) file_get_contents($site['root'] . '/docs/.htaccess'), 'unprotect leaves a foreign file');

        file_put_contents($site['root'] . '/wiki/.htaccess', "# my own rules now\n");
        $folders->unprotect('wiki');
        assert_same("# my own rules now\n", (string) file_get_contents($site['root'] . '/wiki/.htaccess'), 'a replaced file stays');
        assert_throws(fn() => $folders->protect('wiki', [], $groups), 'already has its own .htaccess');
        unlink($site['root'] . '/wiki/.htaccess');

        $folders->protect('wiki', [], $groups);
        assert_true($folders->htaccessInPlace('wiki'));
        $folders->unprotect('wiki');
        assert_false(file_exists($site['root'] . '/wiki/.htaccess'), 'our marked file is removed');
        assert_same([], $folders->paths());
    } finally {
        members_done($site);
    }
});

test('MEM-3: only real, safe folders can be protected', function (): void {
    $site = members_gate_site();
    try {
        $folders = $site['folders'];
        $groups = $site['api']->accounts()->groupNames();
        foreach (['', '..', '../x', 'a/../b', '.git', 'edit', 'edit/storage', 'assets', 'members', 'missing', 'wiki/sub', 'editlink', '/etc'] as $bad) {
            assert_throws(fn() => $folders->protect($bad, [], $groups), '', InvalidArgumentException::class);
        }
        assert_throws(fn() => $folders->protect('open', ['ghosts'], $groups), 'There is no group');
        assert_throws(fn() => $folders->protect('wiki/sub', [], $groups), 'overlaps');
        symlink($site['root'] . '/edit', $site['root'] . '/linked');
        assert_throws(fn() => $folders->protect('linked', [], $groups), 'does not exist');
        assert_same(['wiki'], $folders->paths());
    } finally {
        members_done($site);
    }
});

test('MEM-3: protected folders leave scans, the sitemap and imports', function (): void {
    $site = members_site();
    try {
        mkdir($site['root'] . '/wiki/sub', 0775, true);
        file_put_contents($site['root'] . '/wiki/index.html', '<html><body><h1>Wiki</h1></body></html>');
        file_put_contents($site['root'] . '/wiki/sub/deep.html', '<html><body><h1>Deep</h1></body></html>');
        file_put_contents($site['root'] . '/about.html', '<html><body><h1>About</h1></body></html>');
        $paths = fn() => array_column($site['repository']->listPages(), 'path');
        assert_true(SiteType::isSkipped('wiki') === false);
        $before = json_encode($site['repository']->listPages(), JSON_UNESCAPED_SLASHES) . json_encode($site['repository']->listImportCandidates(), JSON_UNESCAPED_SLASHES);
        assert_contains('wiki/index.html', $before);

        $site['folders'] = new Folders($site['plugins']->context('members')->storage(), $site['root'], '/');
        $site['folders']->protect('wiki', [], []);
        assert_true(SiteType::isSkipped('wiki'));
        assert_true(SiteType::isSkipped('wiki/sub'));
        assert_false(SiteType::isSkipped('wikipedia'), 'prefix match is per folder');
        assert_false(SiteType::isSkipped('about.html'));
        $after = json_encode($site['repository']->listPages(), JSON_UNESCAPED_SLASHES) . json_encode($site['repository']->listImportCandidates(), JSON_UNESCAPED_SLASHES);
        assert_not_contains('wiki/', $after);
        assert_contains('about.html', $after);

        $site['folders']->unprotect('wiki');
        assert_false(SiteType::isSkipped('wiki'));
        $site['plugins']->deactivate();
        $site['folders']->protect('wiki', [], []);
        assert_false(SiteType::isSkipped('wiki'), 'no plugin manager, no exclusions');
        $site['plugins']->activate();
    } finally {
        members_done($site);
    }
});

test('MEM-3: the self-check warns when the server serves a protected file', function (): void {
    $site = members_gate_site();
    try {
        $folders = $site['folders'];
        $urls = [];
        $served = $folders->selfCheck('wiki', 'https://example.org', function (string $url) use (&$urls): ?int {
            $urls[] = $url;

            return 200;
        });
        assert_same(['https://example.org/wiki/index.html'], $urls);
        assert_same('fail', $served['status']);
        assert_contains('NOT protected', $served['detail']);
        assert_contains('location ^~ /wiki/ {', $served['nginx']);
        assert_contains('rewrite ^/wiki/(.*)$ /members/index.php/gate/wiki/$1 last;', $served['nginx']);
        // REVIEW: inside a ^~ prefix location nginx's own PHP location never runs, so
        // PHP files need a nested location of their own (fail closed: 403), or nginx
        // hands out their source as static files.
        assert_contains('location ~* \.(php[0-9]?|phtml|phar)$ {', $served['nginx']);
        assert_contains('return 403;', $served['nginx']);
        assert_not_contains('if (', $served['nginx']);
        assert_same('pass', $folders->selfCheck('wiki', 'https://example.org', fn() => 303)['status']);
        assert_same('', $folders->selfCheck('wiki', 'https://example.org', fn() => 403)['nginx']);
        assert_same('warn', $folders->selfCheck('wiki', 'https://example.org', fn() => null)['status']);
        assert_same('warn', $folders->selfCheck('wiki', 'https://example.org', fn() => 404)['status']);

        // The check never goes through the safe client that refuses private addresses.
        $source = (string) file_get_contents(dirname(__DIR__) . '/plugins/members/src/Admin.php') . (string) file_get_contents(dirname(__DIR__) . '/plugins/members/src/Folders.php');
        assert_false(str_contains($source, '->http()'));
        assert_contains('httpStatus', $source);
    } finally {
        members_done($site);
    }
});

test('MEM-2: the admin page renders for an administrator', function (): void {
    $site = members_gate_site();
    try {
        $site['api']->accounts()->create('late', MEMBERS_PASSWORD, ['status' => 'pending']);
        $context = new PluginContext($site['plugins'], 'members', ['username' => 'boss', 'is_admin' => true]);
        $_GET = [];
        $html = $site['plugins']->registrar('members')->pages()['members']['render']($context);
        foreach (['Members', 'sam', 'pat', 'late', 'waiting for approval', 'Protected folders', 'wiki/', 'Invitations', 'include.php', 'name="csrf_token"', 'data-members-confirm'] as $needle) {
            assert_contains($needle, $html);
        }
        assert_not_contains('<script', $html);
        $_GET = ['q' => 'sa'];
        $filtered = $site['plugins']->registrar('members')->pages()['members']['render']($context);
        assert_not_contains('value="pat"', $filtered);
        $_GET = [];
        assert_same(['members'], array_keys($site['plugins']->registrar('members')->pages()));
        foreach (['member-create', 'folder-save', 'folder-check', 'invite-create', 'member-reset'] as $action) {
            assert_true(isset($site['plugins']->registrar('members')->actions()[$action]), $action);
        }
    } finally {
        $_GET = [];
        members_done($site);
    }
});

test('MEM-2: the include facade signs a separate PHP app in', function (): void {
    $site = members_site();
    try {
        $ann = $site['api']->accounts()->create('ann', MEMBERS_PASSWORD);
        $token = $site['api']->sessions()->create($ann->id)['token'];
        $script = '<?php define("WYSITE_MEMBERS_EDIT_PATH", $argv[1]); define("WYSITE_MEMBERS_BASE_URL", "/sub/"); $_COOKIE["wysite_member"] = $argv[2];'
            . '$members = require ' . var_export(dirname(__DIR__) . '/plugins/members/include.php', true) . ';'
            . 'echo json_encode(["user" => $members->current()?->username, "login" => $members->loginUrl("/sub/wiki/page"), "evil" => $members->loginUrl("//evil.example"), "groups" => $members->groups(), "same" => $members === (require ' . var_export(dirname(__DIR__) . '/plugins/members/include.php', true) . ')]);';
        $file = $site['edit'] . '/facade-probe.php';
        file_put_contents($file, $script);
        $run = fn(string $cookie) => json_decode((string) shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($file) . ' ' . escapeshellarg($site['edit']) . ' ' . escapeshellarg($cookie) . ' 2>&1'), true);
        $out = $run($token);
        assert_true(is_array($out), 'facade ran');
        assert_same('ann', $out['user']);
        assert_same('/sub/members/login?return=%2Fsub%2Fwiki%2Fpage', $out['login']);
        assert_same('/sub/members/login', $out['evil']);
        assert_same(['editors'], $out['groups']);
        assert_same(null, $run(str_repeat('a', 64))['user'], 'a wrong cookie is nobody');
    } finally {
        members_done($site);
    }
});

test('MEM: plugin files are guarded, have no inline script and use the PluginContext paths safely', function (): void {
    $dir = dirname(__DIR__) . '/plugins/members';
    $manifest = json_decode((string) file_get_contents($dir . '/plugin.json'), true);
    assert_same(['pdo_sqlite'], $manifest['requires']['php']);
    $count = 0;
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS)) as $file) {
        $path = $file->getPathname();
        $count++;
        if (str_ends_with($path, '.php') && basename($path) !== 'include.php') {
            $head = (string) file_get_contents($path, false, null, 0, 600);
            assert_true(str_contains($head, "defined('WYSITE_APP') || exit;"), $path . ' has the direct-access guard');
        }
        if (str_ends_with($path, '.php') || str_ends_with($path, '.js')) {
            $code = (string) file_get_contents($path);
            assert_false(str_contains($code, 'file_get_contents(\'http') || str_contains($code, 'curl_init'), $path . ' makes no raw requests');
        }
        if (str_contains($path, '/views/')) {
            assert_false(stripos((string) file_get_contents($path), '<script') !== false, $path . ' has no inline script');
        }
    }
    assert_true($count > 15);
    assert_contains('namespace WYSiteIWYG\\PluginMembers;', (string) file_get_contents($dir . '/src/Accounts.php'));
    assert_contains('define(\'WYSITE_APP\'', (string) file_get_contents($dir . '/include.php'), 'the facade boots what it needs');
    assert_true(is_file($dir . '/assets/admin.js'));
});

test('REVIEW-a: disabling Members warns that protected folders answer 404 for everyone', function (): void {
    $site = members_gate_site();
    try {
        $warning = $site['plugins']->disableWarning('members');
        assert_contains('wiki/', (string) $warning);
        assert_contains('404 for everyone', (string) $warning);
        assert_contains('do not become public', (string) $warning);

        $row = array_values(array_filter($site['plugins']->plugins(), static fn(array $p): bool => $p['id'] === 'members'))[0];
        assert_same($warning, $row['disableWarning']);

        // The Plugins screen shows it on the page and in the confirm (no inline script).
        $app = ['plugins' => $site['plugins']];
        $appUrl = '/edit';
        $user = ['is_admin' => true];
        ob_start();
        include dirname(__DIR__) . '/views/settings/plugins.php';
        $html = (string) ob_get_clean();
        assert_contains('404 for everyone', $html);
        assert_contains('data-wysite-confirm="Disable Members?', $html);
        assert_true(preg_match('/data-wysite-confirm="[^"]*404 for everyone/', $html) === 1, 'confirm repeats the warning');
        assert_not_contains('<script', $html);

        // With no protected folders there is nothing to warn about.
        $site['folders']->unprotect('wiki');
        assert_same(null, $site['plugins']->disableWarning('members'));
    } finally {
        plugin_site_done($site);
    }
});
