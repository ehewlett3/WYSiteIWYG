<?php
declare(strict_types=1);

/**
 * PLG-1/PLG-2: Settings → Plugins (list, enable, disable, plugin settings) and
 * the editor's embed list. Plugin admin pages and actions themselves are
 * registered by PluginManager::registerRoutes() (see Dashboard::registerPlugins()).
 */

use WYSiteIWYG\Csrf;
use WYSiteIWYG\Flash;
use function WYSiteIWYG\h;
use function WYSiteIWYG\json_response;
use function WYSiteIWYG\redirect;

$routes = [];

$routes['plugins'] = [
    'methods' => ['GET'],
    'auth' => 'admin',
    'adminDenied' => 'redirect',
    'handler' => static function (array $ctx): void {
        render_dashboard_view('settings', $ctx, ['tab' => 'plugins']);
    },
];

$routes['plugin-enable'] = [
    'methods' => ['POST'],
    'auth' => 'admin',
    'rejectMessage' => 'The plugin request was rejected.',
    'handler' => static function (array $ctx): void {
        $id = (string) ($_POST['plugin'] ?? '');
        $ctx['app']['plugins']->enable($id);
        Flash::push('success', 'Enabled the plugin ' . $id . '.');
        redirect($ctx['appUrl'] . '/index.php?action=settings&tab=plugins');
    },
];

$routes['plugin-disable'] = [
    'methods' => ['POST'],
    'auth' => 'admin',
    'rejectMessage' => 'The plugin request was rejected.',
    'handler' => static function (array $ctx): void {
        $id = (string) ($_POST['plugin'] ?? '');
        $ctx['app']['plugins']->disable($id);
        Flash::push('success', 'Disabled the plugin ' . $id . '. Its data is kept.');
        redirect($ctx['appUrl'] . '/index.php?action=settings&tab=plugins');
    },
];

$routes['plugin-settings-save'] = [
    'methods' => ['POST'],
    'auth' => 'admin',
    'rejectMessage' => 'The settings request was rejected.',
    'handler' => static function (array $ctx): void {
        $plugins = $ctx['app']['plugins'];
        $id = (string) ($_GET['plugin'] ?? ($_POST['plugin'] ?? ''));
        if (!$plugins->isLoaded($id)) {
            throw new RuntimeException('That plugin is not enabled.');
        }
        $input = is_array($_POST['settings'] ?? null) ? $_POST['settings'] : [];
        $plugins->settingsFor($id)->save($input, true);
        Flash::push('success', 'Saved the plugin settings.');
        redirect($ctx['appUrl'] . '/index.php?action=plugin&plugin=' . rawurlencode($id) . '&page=settings');
    },
];

// PLG-2: insertable embeds for the editor's insert menu.
$routes['embeds-list'] = [
    'methods' => ['GET'],
    'auth' => 'user',
    'response' => 'json',
    'handler' => static function (array $ctx): void {
        json_response(['ok' => true, 'embeds' => $ctx['app']['plugins']->embeds()->listForEditor($ctx['user'])]);
    },
];

return $routes;
