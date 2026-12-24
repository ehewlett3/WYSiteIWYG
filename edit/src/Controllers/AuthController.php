<?php
declare(strict_types=1);

namespace WYSite\Controllers;

use WYSite\App;
use WYSite\Http\Flash;
use WYSite\Http\Request;
use WYSite\Http\Response;
use WYSite\Http\Router;

final class AuthController
{
    public static function register(Router $router, App $app): void
    {
        $router->add('install', static function (Request $req) use ($app): Response {
            if ($app->auth()->hasUsers()) {
                return Response::redirect($app->appUrl() . '/index.php?action=login');
            }
            $gate = $app->installGate()->status();
            $checks = $app->systemCheck()->run($app->absoluteAppUrl());
            $siteType = $app->pageIndex()->detectSiteType();
            return Response::html($app->view()->renderAuth('auth/install', [
                'gate' => $gate,
                'checks' => $checks,
                'site_type' => $siteType,
                'has_existing_pages' => $siteType !== 'empty',
            ], 'Set up WYSite'));
        }, ['methods' => ['GET'], 'auth' => 'none', 'session' => 'required']);

        $router->add('install-submit', static function (Request $req) use ($app): Response {
            if ($app->auth()->hasUsers()) {
                return Response::redirect($app->appUrl() . '/index.php?action=login');
            }
            $checks = $app->systemCheck()->run($app->absoluteAppUrl());
            if (!$checks['ok']) {
                Flash::error('Resolve failing server checks before installing.');
                return Response::redirect($app->appUrl() . '/index.php?action=install');
            }

            $verify = $app->installGate()->verify($req->inputString('setup_token'), $req->clientIp());
            if (!$verify['ok']) {
                Flash::error($verify['error'] ?? 'Setup token verification failed.');
                return Response::redirect($app->appUrl() . '/index.php?action=install');
            }

            $username = trim($req->inputString('username'));
            $password = $req->inputString('password');
            $confirm = $req->inputString('password_confirm');
            $siteName = trim($req->inputString('site_name')) ?: 'My Site';
            $installDemo = $req->inputBool('install_demo', false);

            if ($password !== $confirm) {
                Flash::error('Passwords do not match.');
                return Response::redirect($app->appUrl() . '/index.php?action=install');
            }

            try {
                $app->auth()->createUser($username, $password, true, firstOnly: true);
                $app->installGate()->consume();

                $siteType = $app->pageIndex()->detectSiteType();
                $app->settings()->save(['site_name' => $siteName], true);
                $app->settings()->stateSave(['site_type' => $siteType]);

                // Publish default theme scaffold cleanly (without modifying existing site pages!)
                $defaultTheme = $app->themes()->activeThemeId();
                $app->themes()->publishScaffold($defaultTheme);

                // Write core .htaccess protection safely (auto-reverts on HTTP 500)
                $app->rootHtaccess()->writeCoreProtection($app->absoluteSiteUrl() ? ($app->absoluteSiteUrl() . '/') : null);

                // Only install demo starter pages if explicitly ticked (and never overwrites existing pages!)
                if ($installDemo) {
                    $app->pages()->deployDemoSite();
                }

                $app->auth()->attemptLogin($username, $password, $req->clientIp());
                $app->audit()->record($username, 'install', 'system', ['site_type' => $siteType, 'demo' => $installDemo], $req->clientIp());

                Flash::success('WYSite is ready! Welcome, ' . $username . '.');
                return Response::redirect($app->appUrl() . '/index.php?action=' . ($siteType === 'wordpress' ? 'import' : 'pages'));
            } catch (\Throwable $e) {
                Flash::error($e->getMessage());
                return Response::redirect($app->appUrl() . '/index.php?action=install');
            }
        }, ['methods' => ['POST'], 'auth' => 'none', 'csrf' => true, 'session' => 'required']);

        $router->add('login', static function (Request $req, ?array $user) use ($app): Response {
            if ($user !== null) {
                return Response::redirect($app->appUrl() . '/index.php?action=pages');
            }
            return Response::html($app->view()->renderAuth('auth/login', ['passkey' => TwoStepController::passkeyOptions($app)], 'Sign in — WYSite'));
        }, ['methods' => ['GET'], 'auth' => 'none', 'session' => 'required']);

        $router->add('login-submit', static function (Request $req) use ($app): Response {
            $res = $app->auth()->attemptLogin($req->inputString('username'), $req->inputString('password'), $req->clientIp());
            if (!empty($res['needs_code'])) {
                return Response::redirect($app->appUrl() . '/index.php?action=login-code');
            }
            if (!$res['ok']) {
                Flash::error($res['error'] ?? 'Sign-in failed.');
                return Response::redirect($app->appUrl() . '/index.php?action=login');
            }
            $u = $res['user']['username'];
            $app->audit()->record($u, 'login', $u, [], $req->clientIp());
            return Response::redirect($app->appUrl() . '/index.php?action=pages');
        }, ['methods' => ['POST'], 'auth' => 'none', 'csrf' => true, 'session' => 'required']);

        $router->add('logout', static function (Request $req, ?array $user) use ($app): Response {
            if ($user !== null) {
                $app->audit()->record($user['username'], 'logout', $user['username'], [], $req->clientIp());
            }
            $app->auth()->logout();
            Flash::info('You have been signed out.');
            return Response::redirect($app->appUrl() . '/index.php?action=login');
        }, ['methods' => ['POST'], 'auth' => 'user', 'csrf' => true, 'two_step_setup' => true]);

        // Anonymous-safe session probe (lazy session: NEVER creates a session cookie for visitors!)
        $router->add('session-status', static function (Request $req, ?array $user) use ($app): Response {
            if ($user === null) {
                return Response::json(['loggedIn' => false]);
            }
            $rel = $app->paths()->relativeFromRequestPath($req->queryString('path'), $app->siteUrl());
            if ($rel !== null && !$user['is_admin'] && !$app->pages()->isEditorPage($app->pageIndex()->inspectKey($rel) ?? [])) {
                $rel = null;
            }
            return Response::json([
                'loggedIn' => true,
                'username' => $user['username'],
                'isAdmin' => $user['is_admin'],
                'dashboardUrl' => $app->appUrl() . '/index.php?action=pages',
                'editUrl' => $rel !== null ? ($app->appUrl() . '/index.php?action=preview&path=' . rawurlencode($rel)) : null,
            ]);
        }, ['methods' => ['GET'], 'auth' => 'none', 'response' => 'json', 'session' => 'lazy', 'csp' => 'none']);

        $router->add('toggle-studio-theme', static function (Request $req, ?array $user) use ($app): Response {
            $cur = (string) $app->settings()->workspaceTheme();
            $next = $cur === 'dark' ? 'light' : 'dark';
            $_SESSION['wysite_theme'] = $next;
            if ($req->expectsJson()) {
                return Response::json(['ok' => true, 'studio_theme' => $next]);
            }
            $back = $req->inputString('back', 'pages');
            return Response::redirect($app->appUrl() . '/index.php?action=' . rawurlencode($back));
        }, ['methods' => ['POST'], 'auth' => 'user', 'csrf' => true]);
    }
}
