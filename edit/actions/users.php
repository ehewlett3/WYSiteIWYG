<?php
declare(strict_types=1);

/**
 * Accounts: user management, own password, and the Users/Account views.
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

$routes['create-user'] = [
    'methods' => ['POST'],
    'auth' => 'admin',
    'rejectMessage' => 'The user creation request was rejected.',
    'handler' => static function (array $ctx): void {
        ['auth' => $auth, 'appUrl' => $appUrl, 'user' => $user] = $ctx;

        $makeAdmin = !empty($_POST['is_admin']);
        if ($makeAdmin) {
            require_reauth($auth, $user, $_POST);
        }

        $auth->createUser(trim((string) ($_POST['username'] ?? '')), (string) ($_POST['password'] ?? ''), $makeAdmin);
        Flash::push('success', 'Created user ' . trim((string) ($_POST['username'] ?? '')) . '.');
        redirect_to_view($appUrl, 'users');
    },
];

$routes['update-password'] = [
    'methods' => ['POST'],
    'auth' => 'admin',
    'rejectMessage' => 'The password update request was rejected.',
    'handler' => static function (array $ctx): void {
        ['auth' => $auth, 'appUrl' => $appUrl, 'user' => $user] = $ctx;

        require_reauth($auth, $user, $_POST);
        $auth->updatePassword(trim((string) ($_POST['username'] ?? '')), (string) ($_POST['password'] ?? ''));
        Flash::push('success', 'Updated the password for ' . trim((string) ($_POST['username'] ?? '')) . '.');
        redirect_to_view($appUrl, 'users');
    },
];

$routes['set-role'] = [
    'methods' => ['POST'],
    'auth' => 'admin',
    'rejectMessage' => 'The role change request was rejected.',
    'handler' => static function (array $ctx): void {
        ['auth' => $auth, 'appUrl' => $appUrl, 'user' => $user] = $ctx;

        require_reauth($auth, $user, $_POST);
        $target = trim((string) ($_POST['username'] ?? ''));
        $makeAdmin = ($_POST['role'] ?? '') === 'admin';
        $auth->setAdmin($target, $makeAdmin);
        Flash::push('success', $target . ' is now ' . ($makeAdmin ? 'an administrator.' : 'an editor.'));
        redirect_to_view($appUrl, $target === $user['username'] && !$makeAdmin ? 'dashboard' : 'users');
    },
];

$routes['delete-user'] = [
    'methods' => ['POST'],
    'auth' => 'admin',
    'rejectMessage' => 'The delete-user request was rejected.',
    'handler' => static function (array $ctx): void {
        ['auth' => $auth, 'appUrl' => $appUrl, 'user' => $user] = $ctx;

        require_reauth($auth, $user, $_POST);
        $auth->deleteUser(trim((string) ($_POST['username'] ?? '')));
        Flash::push('success', 'The account was removed.');
        redirect_to_view($appUrl, 'users');
    },
];

$routes['change-own-password'] = [
    'methods' => ['POST'],
    'auth' => 'user',
    'rejectMessage' => 'The password change request was rejected.',
    'handler' => static function (array $ctx): void {
        ['auth' => $auth, 'appUrl' => $appUrl, 'user' => $user] = $ctx;

        $new = (string) ($_POST['password'] ?? '');
        if ($new !== (string) ($_POST['password_confirm'] ?? '')) {
            throw new RuntimeException('The new passwords did not match.');
        }

        $auth->changeOwnPassword($user['username'], (string) ($_POST['current_password'] ?? ''), $new);
        Flash::push('success', 'Your password was changed.');
        redirect_to_view($appUrl, 'account');
    },
];

$routes['users'] = [
    'methods' => ['GET'],
    'auth' => 'admin',
    'adminDenied' => 'redirect', // editors are sent back to the dashboard, as before
    'handler' => static function (array $ctx): void {
        render_dashboard_view('settings', $ctx, ['tab' => 'users']);
    },
];

$routes['account'] = [
    'methods' => ['GET'],
    'auth' => 'user',
    'handler' => static function (array $ctx): void {
        render_dashboard_view('account', $ctx);
    },
];

return $routes;
