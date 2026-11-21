<?php
defined('WYSITE_APP') || exit;

use WYSiteIWYG\Plugins\PluginContext;
use WYSiteIWYG\Plugins\PluginManager;
use WYSiteIWYG\Plugins\PublicContext;
use WYSiteIWYG\Plugins\Registrar;
use WYSiteIWYG\Plugins\Request;
use WYSiteIWYG\Plugins\Response;
use WYSiteIWYG\PluginMembers\Accounts;
use WYSiteIWYG\PluginMembers\Admin;
use WYSiteIWYG\PluginMembers\Controller;
use WYSiteIWYG\PluginMembers\Folders;
use WYSiteIWYG\PluginMembers\MembersApi;
use WYSiteIWYG\PluginMembers\Runtime;
use WYSiteIWYG\PluginMembers\SessionProvider;
use WYSiteIWYG\PluginMembers\Sessions;

/*
 * Members: visitor accounts on SQLite, sign-in at /members/, groups and
 * members-only folders. Paths below use __DIR__ (never PluginContext::dir()) so
 * the classes load from one place however many sites share this code.
 */
foreach (['Migrator', 'Member', 'Runtime', 'Accounts', 'Sessions', 'MembersApi', 'Login', 'StaticFiles', 'Folders', 'View', 'Controller', 'SessionProvider', 'Admin'] as $class) {
    require_once __DIR__ . '/src/' . $class . '.php';
}

return static function (Registrar $r): void {
    // Everything environment-specific is resolved lazily from the active plugin manager.
    $manager = static function (): PluginManager {
        return PluginManager::active() ?? throw new RuntimeException('The plugin system is not active.');
    };
    $context = static fn(): PluginContext => $manager()->context('members');

    $runtime = new Runtime(
        static fn(): PDO => $context()->storage()->db(),
        static fn(): string => (string) ($manager()->app('siteBaseUrl', '/') ?? '/'),
        static function () use ($manager): array {
            $auth = $manager()->app('auth');
            $editors = [];
            if (is_object($auth) && method_exists($auth, 'allUsers')) {
                foreach ($auth->allUsers() as $user) {
                    $editors[(string) $user['username']] = (bool) $user['is_admin'];
                }
            }

            return $editors;
        },
    );
    $accounts = new Accounts($runtime);
    $api = new MembersApi($accounts, new Sessions($runtime), $runtime);
    $verifyEditor = static function (string $username, string $password) use ($manager): bool {
        $auth = $manager()->app('auth');
        if (!is_object($auth) || !method_exists($auth, 'verifyPassword')) {
            return false;
        }
        // Editor passwords share the dashboard's throttle (edit/storage/login-throttle.local.php),
        // so this form is not a second budget for guessing them.
        $throttle = new \WYSiteIWYG\LoginThrottle($manager()->storageDir() . '/login-throttle.local.php');
        $ip = (string) ($_SERVER['REMOTE_ADDR'] ?? 'unknown');
        $throttle->ensureAllowed($username, $ip);
        if (!$auth->verifyPassword($username, $password)) {
            $throttle->recordFailure($username, $ip);

            return false;
        }

        return true;
    };
    $folders = static fn(): Folders => new Folders($context()->storage(), $context()->rootPath(), $runtime->baseUrl());

    $r->settings([
        ['key' => 'registration', 'label' => 'Registration', 'type' => 'select', 'default' => 'closed',
            'options' => ['closed' => 'Closed: administrators create members', 'invite' => 'By invitation: administrators make single-use links', 'approval' => 'Open: anyone may register, an administrator approves'],
            'help' => 'An invitation link made by an administrator works in every mode, including Closed.'],
        ['key' => 'invite_days', 'label' => 'Invitation links last (days)', 'type' => 'number', 'default' => 7],
        ['key' => 'reset_hours', 'label' => 'Password reset links last (hours)', 'type' => 'number', 'default' => 24],
    ]);

    $r->publicSession(new SessionProvider($api));
    $r->service('members', $api);
    $r->publicRoute('members', static function (Request $req, PublicContext $ctx) use ($api, $verifyEditor): Response {
        return (new Controller($api, $verifyEditor))->handle($req, $ctx);
    });

    // Protected folders stay out of page scans, the sitemap and imports.
    $r->excludePaths(static fn(PluginContext $ctx): array => $folders()->paths());

    $r->disableWarning(static function () use ($folders): ?string {
        $paths = $folders()->paths();
        if ($paths === []) {
            return null;
        }

        return 'Members protects ' . implode(', ', array_map(static fn(string $p): string => trim($p, '/') . '/', $paths))
            . '. While Members is disabled every protected folder answers 404 for everyone, signed in or not. The folders do not become public. They work again when Members is enabled.';
    });

    $admin = new Admin($api, $folders);
    $r->adminPage('members', 'Members', [$admin, 'render'], ['nav' => true, 'scripts' => ['admin.js']]);
    foreach ($admin->actions() as $name => $handler) {
        $r->action($name, $handler);
    }
};
