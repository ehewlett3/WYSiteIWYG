<?php
declare(strict_types=1);

/**
 * Sign-in, first-run install, logout and the public session-status probe.
 *
 * PLG-0: route definitions for WYSiteIWYG\Router (see edit/src/Router.php for the
 * route keys). Handler bodies moved unchanged from the old edit/index.php; the
 * router has already enforced method, sign-in/admin and CSRF before they run.
 */

use WYSiteIWYG\Csrf;
use WYSiteIWYG\Filesystem;
use WYSiteIWYG\Flash;
use function WYSiteIWYG\h;
use function WYSiteIWYG\is_post;
use function WYSiteIWYG\json_response;
use function WYSiteIWYG\redirect;
use function WYSiteIWYG\request_data;

$routes = [];

$routes['session-status'] = [
    'methods' => ['GET'],
    'auth' => 'none',
    'response' => 'json',
    'handler' => static function (array $ctx): void {
        [
            'app' => $app,
            'auth' => $auth,
            'repository' => $repository,
            'appUrl' => $appUrl,
            'settings' => $settings,
            'user' => $user,
        ] = $ctx;

        // SEC-3c: public pages on another origin may ask, with credentials.
        $requestOrigin = strtolower((string) ($_SERVER['HTTP_ORIGIN'] ?? ''));
        $publicOrigin = strtolower(rtrim((string) preg_replace('#^(https?://[^/]+).*$#i', '$1', (string) $settings->get('canonical_base_url')), '/'));
        if ($app['editorOrigin'] !== '' && $requestOrigin !== '' && $requestOrigin === $publicOrigin) {
            header('Access-Control-Allow-Origin: ' . $requestOrigin);
            header('Access-Control-Allow-Credentials: true');
            header('Vary: Origin');
        }
        $user = $auth->currentUser();
        $requestPath = (string) ($_GET['path'] ?? '/');
        $relativePath = $repository->relativeFromRequestPath($requestPath);

        json_response([
            'loggedIn' => $user !== null,
            'username' => $user['username'] ?? null,
            'editUrl' => $user !== null && $relativePath !== null
                ? $app['editorOrigin'] . $appUrl . '/index.php?action=preview&path=' . rawurlencode($relativePath)
                : null,
            'dashboardUrl' => $user !== null ? $app['editorOrigin'] . $appUrl . '/index.php' : null,
        ]);
    },
];

$routes['install'] = [
    'methods' => ['GET', 'POST'],
    'auth' => 'none',
    'csrf' => false, // validates its CSRF token itself, after the server check (see router_test allowlist)
    'handler' => static function (array $ctx): void {
        [
            'auth' => $auth,
            'generator' => $generator,
            'appUrl' => $appUrl,
            'rootPath' => $rootPath,
            'siteTitle' => $siteTitle,
            'installToken' => $installToken,
            'systemCheck' => $systemCheck,
            'hashSummary' => $hashSummary,
        ] = $ctx;

        if ($auth->isInstalled()) {
            redirect($appUrl . '/index.php');
        }

        // INST-1: no token inside the 30-minute window after edit/index.php landed,
        // unless WYSITE_INSTALL_TOKEN forces strict mode.
        $gate = $ctx['app']['installGate'];
        $tokenRequired = $gate->tokenRequired($installToken->usesEnvironment());
        $clientIp = (string) ($_SERVER['REMOTE_ADDR'] ?? 'unknown');

        $tokenError = '';
        if ($tokenRequired) {
            try {
                $installToken->ensure();
            } catch (Throwable $error) {
                $tokenError = $error->getMessage();
            }
        }
        $siteHasPages = (glob($rootPath . '/*.html') ?: []) !== [] || (glob($rootPath . '/*.htm') ?: []) !== [];
        $systemRows = $systemCheck->run();

        if (is_post()) {
            if (\WYSiteIWYG\SystemCheck::hasFailures($systemRows)) {
                throw new RuntimeException('Fix the problems listed under "Server check" before installing.');
            }

            $data = request_data();
            if (!Csrf::validate($data['csrf_token'] ?? null)) {
                throw new RuntimeException('Your session expired. Refresh and try again.');
            }

            $gate->ensureAllowed($clientIp);
            // INST-2: look at the folder before the demo (or anything else) adds files.
            $siteType = \WYSiteIWYG\SiteType::detect($rootPath);
            try {
                if ($tokenRequired && !$installToken->verify((string) ($data['setup_token'] ?? ''))) {
                    throw new RuntimeException('The setup token was not correct. Copy it from ' . \WYSiteIWYG\InstallToken::RELATIVE_PATH . ' on the server.');
                }

                $auth->bootstrapAdmin(trim((string) ($data['username'] ?? '')), (string) ($data['password'] ?? ''));
            } catch (Throwable $error) {
                $gate->recordFailure($clientIp);
                throw $error;
            }
            $installToken->clear();
            // First entry of the activity log: who set the site up, from where, and how.
            $ctx['app']['audit']->record(trim((string) ($data['username'] ?? '')), 'install', [
                'name' => $tokenRequired ? 'setup token' : 'install window',
            ]);
            $auth->attempt(trim((string) ($data['username'] ?? '')), (string) ($data['password'] ?? ''));
            Flash::push('success', 'WYSiteIWYG is ready. Your admin account has been created.');

            if (!empty($data['install_demo'])) {
                $deployed = $generator->deployDemoSite(require dirname(__DIR__) . '/docs/content.php');
                Flash::push('success', demo_deploy_message($deployed) . ' Delete it anytime from Tools.');
            }

            $editPath = $ctx['app']['editPath'];
            \WYSiteIWYG\SiteType::store($editPath, $siteType);
            // Nothing visitors see changes on install: the root .htaccess only gains
            // the core block (SVG/XML never run script, .git/ hidden), and only when
            // the home page still loads afterwards. No address is rewritten.
            $generator->writeCoreHtaccess();
            // Is edit/storage/ readable over HTTP (nginx, Caddy ignore .htaccess)? A
            // failure shows a blocking banner on every dashboard page until fixed.
            if ($ctx['app']['siteOrigin'] !== '') {
                \WYSiteIWYG\SiteType::recordStorageProbe($editPath, $systemCheck->probe($ctx['app']['siteOrigin'] . $ctx['siteBaseUrl']));
                if (\WYSiteIWYG\SiteType::load($editPath)['storage_exposed']) {
                    Flash::push('error', 'Private files are publicly readable. edit/storage/ can be downloaded by anyone on this server, including password hashes. Fix this before you continue; see the warning on every page.');
                }
            }

            Flash::push('success', \WYSiteIWYG\SiteType::welcome($siteType));
            redirect(\WYSiteIWYG\Dashboard::firstRunUrl($appUrl, $siteType));
        }

        ob_start();
        ?>
        <main class="wysite-auth-card">
          <div>
            <p class="wysite-kicker">First-run setup</p>
            <h2>Create the first administrator</h2>
            <p>The credentials are stored as one-way <?= h($hashSummary['algorithm']) ?> password hashes in <code>edit/storage/users.local.php</code>, so the editor can stay self-contained inside the <code>/edit/</code> folder without encouraging commits of live password data.</p>
          </div>
          <details class="wysite-system-summary"<?= \WYSiteIWYG\SystemCheck::hasFailures($systemRows) ? ' open' : '' ?>>
            <summary>Server check: <?= \WYSiteIWYG\SystemCheck::hasFailures($systemRows) ? 'problems found' : 'ready' ?></summary>
            <?= render_system_rows($systemRows) ?>
          </details>
          <form method="post" class="wysite-form">
            <input type="hidden" name="csrf_token" value="<?= h(Csrf::token()) ?>">
            <?php if ($tokenRequired): ?>
            <label>
              <span>Setup token</span>
              <input type="text" name="setup_token" required autocomplete="off" spellcheck="false">
            </label>
            <?php endif; ?>
            <?php if ($tokenError !== ''): ?>
              <p class="wysite-flash wysite-flash--error">The setup token could not be created (<?= h($tokenError) ?>). Make <code>edit/storage/</code> writable by the web server, or set the <code>WYSITE_INSTALL_TOKEN</code> environment variable, then reload.</p>
            <?php endif; ?>
            <p class="wysite-muted">
              <?php if (!$tokenRequired): ?>
                No setup token is needed for the first <?= (int) ceil($gate->windowSecondsLeft() / 60) ?> minutes after <code>edit/index.php</code> was uploaded. Create the administrator now; after that, setup asks for a token.
              <?php elseif ($installToken->usesEnvironment()): ?>
                Enter the value of the <code>WYSITE_INSTALL_TOKEN</code> environment variable.
              <?php else: ?>
                To prove you control this server, open <code><?= h(\WYSiteIWYG\InstallToken::RELATIVE_PATH) ?></code> (via SSH, SFTP, or your host's file manager) and copy the token it contains. The file is deleted once setup finishes.
                Or upload <code>edit/index.php</code> again to reopen setup for 30 minutes.
              <?php endif; ?>
            </p>
            <label>
              <span>Username</span>
              <input type="text" name="username" required minlength="3" maxlength="32">
            </label>
            <label>
              <span>Password</span>
              <input type="password" name="password" required minlength="10">
            </label>
            <label class="wysite-checkbox">
              <input type="checkbox" name="install_demo" value="1"<?= $siteHasPages ? '' : ' checked' ?>>
              <span>Also install the demo site — the built-in documentation pages, deployed to the site root as editable content. Leave unchecked if you are dropping <code>/edit/</code> into an existing site.</span>
            </label>
            <?php if ($siteHasPages): ?>
              <p class="wysite-flash wysite-flash--error">This folder already contains HTML pages, so the demo is off by default. Installing it alongside an existing site adds documentation pages next to yours; existing pages are never overwritten.</p>
            <?php endif; ?>
            <button class="wysite-button" type="submit">Create administrator</button>
          </form>
        </main>
        <?php
        layout('Install', (string) ob_get_clean(), $appUrl, $siteTitle);
        return;
    },
];

$routes['login'] = [
    'methods' => ['GET', 'POST'],
    'auth' => 'none',
    'csrf' => false, // validates its CSRF token itself (see router_test allowlist)
    'handler' => static function (array $ctx): void {
        [
            'auth' => $auth,
            'appUrl' => $appUrl,
            'siteTitle' => $siteTitle,
            'hashSummary' => $hashSummary,
        ] = $ctx;

        if ($auth->currentUser() !== null) {
            redirect($appUrl . '/index.php');
        }

        if (is_post()) {
            $data = request_data();
            if (!Csrf::validate($data['csrf_token'] ?? null)) {
                throw new RuntimeException('Your session expired. Refresh and try again.');
            }

            $ok = $auth->attempt(trim((string) ($data['username'] ?? '')), (string) ($data['password'] ?? ''));
            if (!$ok) {
                throw new RuntimeException('The username or password was not recognized.');
            }

            Flash::push('success', 'Signed in successfully.');
            redirect($appUrl . '/index.php');
        }

        ob_start();
        ?>
        <main class="wysite-auth-card">
          <div>
            <p class="wysite-kicker">Sign in</p>
            <h2>Edit the live static site</h2>
            <p>WYSiteIWYG loads the real HTML files from the site root, overlays edit controls, and saves changes directly back to disk. Passwords are checked against one-way <?= h($hashSummary['algorithm']) ?> hashes.</p>
          </div>
          <form method="post" class="wysite-form">
            <input type="hidden" name="csrf_token" value="<?= h(Csrf::token()) ?>">
            <label>
              <span>Username</span>
              <input type="text" name="username" required>
            </label>
            <label>
              <span>Password</span>
              <input type="password" name="password" required>
            </label>
            <button class="wysite-button" type="submit">Sign in</button>
          </form>
        </main>
        <?php
        layout('Login', (string) ob_get_clean(), $appUrl, $siteTitle);
        return;
    },
];

$routes['logout'] = [
    'methods' => ['POST'],
    'auth' => 'none',
    'rejectMessage' => 'The logout request was rejected.',
    'handler' => static function (array $ctx): void {
        ['auth' => $auth, 'appUrl' => $appUrl] = $ctx;

        $auth->logout();
        session_start();
        Flash::push('success', 'You have been signed out.');
        redirect($appUrl . '/index.php?action=login');
    },
];

return $routes;
