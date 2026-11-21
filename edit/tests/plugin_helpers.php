<?php
declare(strict_types=1);

namespace WYSiteIWYG\Tests;

use WYSiteIWYG\Plugins\PluginManager;

/**
 * PLG-1..3 test helpers: a scratch site whose edit/plugins/ holds copies of the
 * fixture plugins in edit/tests/fixtures/plugins/, with a booted PluginManager.
 * Always pair with plugin_site_done() (in a finally) so the static hooks the
 * manager installs (page filter, media references, sanitizer) are removed.
 *
 * @param string[] $plugins fixture folder names to install
 * @param string[] $enable  ids to enable after booting
 * @return array<string, mixed> make_site() plus 'plugins', 'settings', 'media', 'importer'
 */
function plugin_site(array $plugins = ['hello'], array $enable = [], string $siteBaseUrl = '/'): array
{
    PluginManager::active()?->deactivate();
    $site = make_site($siteBaseUrl);
    foreach ($plugins as $plugin) {
        copy_tree(__DIR__ . '/fixtures/plugins/' . $plugin, $site['edit'] . '/plugins/' . $plugin);
    }
    $site['settings'] = $site['generator']->settings();
    $site['media'] = new \WYSiteIWYG\MediaLibrary($site['root'], $site['edit']);
    $site['importer'] = new \WYSiteIWYG\ExternalSiteImporter($site['root'], $site['edit']);
    // Plugin failures are logged by design; keep them out of the test output.
    $site['errorLog'] = ini_set('error_log', $site['edit'] . '/storage/php-errors.log');
    $site['plugins'] = plugin_manager($site);
    foreach ($enable as $id) {
        $site['plugins']->enable($id);
    }

    return $site;
}

/** A fresh manager for $site (as the next request would build it), booted. */
function plugin_manager(array $site): PluginManager
{
    PluginManager::active()?->deactivate();
    $manager = new PluginManager($site['edit'] . '/plugins', $site['edit'] . '/storage', [
        'rootPath' => $site['root'],
        'editPath' => $site['edit'],
        'appUrl' => '/edit',
        'siteBaseUrl' => '/',
        'repository' => $site['repository'],
        'generator' => $site['generator'],
        'settings' => $site['settings'],
        'media' => $site['media'],
        'externalImporter' => $site['importer'],
    ]);
    $manager->boot();

    return $manager;
}

function plugin_site_done(?array $site): void
{
    PluginManager::active()?->deactivate();
    \WYSiteIWYG\Filesystem::setPageHooks(null, null);
    if ($site !== null && isset($site['errorLog']) && $site['errorLog'] !== false) {
        ini_set('error_log', (string) $site['errorLog']);
    }
}
