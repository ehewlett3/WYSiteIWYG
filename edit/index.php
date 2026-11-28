<?php
declare(strict_types=1);

/**
 * Front controller. Every ?action= is a route in WYSiteIWYG\Router, defined in
 * edit/actions/<area>.php; the router enforces method, sign-in/admin and CSRF
 * from that table. Shared dashboard helpers live in edit/src/Dashboard.php and
 * the dashboard pages in edit/views/.
 */

use WYSiteIWYG\Dashboard;
use function WYSiteIWYG\redirect;

require __DIR__ . '/src/php-version.php'; // explains an old PHP instead of a blank 500
$app = require __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/src/Router.php';
require_once __DIR__ . '/src/Dashboard.php';

// CSS variable overrides for the chosen dashboard theme (empty = built-in look).
$GLOBALS['WYSITE_DASHBOARD_CSS'] = $app['themes']->dashboardCssVariables();

$action = $_GET['action'] ?? 'dashboard';
$action = is_string($action) && $action !== '' ? $action : 'dashboard';

$router = Dashboard::router();

// PLG-1: plugin admin pages/actions (?action=plugin… → their router names), and
// due plugin schedules run lazily once the response has been sent.
Dashboard::registerPlugins($router, $app['plugins']);
$action = $app['plugins']->resolveAction($action, $_GET);
register_shutdown_function(static fn() => Dashboard::runPluginSchedules($app['plugins']));

// Defense in depth on top of CSRF tokens and SameSite cookies (dispatch checks it too).
$router->rejectCrossSite();

if (!$app['auth']->isInstalled() && $action !== 'install') {
    redirect($app['appUrl'] . '/index.php?action=install');
}

$router->run($action, Dashboard::context($app, $action));
