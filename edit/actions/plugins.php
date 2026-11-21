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
        $appUrl = $ctx['appUrl'];
        $plugins = $ctx['app']['plugins'];
        $labels = [
            'enabled' => 'Enabled',
            'disabled' => 'Disabled',
            'failed' => 'Failed',
            'requirements' => 'Requirements missing',
            'invalid' => 'Invalid',
        ];
        $statusClass = ['enabled' => 'pass', 'disabled' => 'warn', 'failed' => 'fail', 'requirements' => 'fail', 'invalid' => 'fail'];
        $list = $plugins->plugins();
        ob_start();
        ?>
        <main class="wysite-dashboard">
          <section class="wysite-panel">
            <div class="wysite-panel__heading">
              <div>
                <p class="wysite-kicker">Settings</p>
                <h2>Plugins</h2>
              </div>
              <a class="wysite-button wysite-button--ghost" href="<?= h($appUrl) ?>/index.php?action=settings">Back to Settings</a>
            </div>
            <p class="wysite-muted">Plugins live in <code>edit/plugins/&lt;id&gt;/</code>. A plugin found there stays disabled until you enable it here (or with <code>php edit/cli.php plugins enable &lt;id&gt;</code>). Delete its folder to remove it; its data in <code>edit/storage/plugins/&lt;id&gt;/</code> is kept.</p>
            <?php if ($list === []): ?>
              <p>No plugins are installed.</p>
            <?php else: ?>
              <div class="wysite-table-wrap">
                <table class="wysite-table">
                  <thead><tr><th>Plugin</th><th>Version</th><th>Status</th><th></th></tr></thead>
                  <tbody>
                    <?php foreach ($list as $plugin): ?>
                      <tr>
                        <td>
                          <strong><?= h($plugin['name']) ?></strong> <code><?= h($plugin['id']) ?></code>
                          <?php if ($plugin['description'] !== ''): ?><br><span class="wysite-muted"><?= h($plugin['description']) ?></span><?php endif; ?>
                          <?php if ($plugin['error'] !== ''): ?><br><span class="wysite-muted"><?= h($plugin['error']) ?></span><?php endif; ?>
                        </td>
                        <td><?= h($plugin['version']) ?></td>
                        <td><span class="wysite-status wysite-status--<?= h($statusClass[$plugin['status']] ?? 'warn') ?>"><?= h($labels[$plugin['status']] ?? $plugin['status']) ?></span></td>
                        <td>
                          <div class="wysite-hero-actions">
                            <?php if ($plugin['status'] === 'enabled' && $plugin['hasSettings']): ?>
                              <a class="wysite-button wysite-button--ghost" href="<?= h($appUrl) ?>/index.php?action=plugin&amp;plugin=<?= rawurlencode($plugin['id']) ?>&amp;page=settings">Settings</a>
                            <?php endif; ?>
                            <?php if (in_array($plugin['status'], ['enabled', 'failed'], true)): ?>
                              <form method="post" action="<?= h($appUrl) ?>/index.php?action=plugin-disable" data-wysite-confirm="Disable <?= h($plugin['name']) ?>? Its pages and public routes go offline; its data is kept.">
                                <input type="hidden" name="csrf_token" value="<?= h(Csrf::token()) ?>">
                                <input type="hidden" name="plugin" value="<?= h($plugin['id']) ?>">
                                <button class="wysite-button wysite-button--ghost" type="submit">Disable</button>
                              </form>
                            <?php elseif ($plugin['status'] === 'disabled'): ?>
                              <form method="post" action="<?= h($appUrl) ?>/index.php?action=plugin-enable">
                                <input type="hidden" name="csrf_token" value="<?= h(Csrf::token()) ?>">
                                <input type="hidden" name="plugin" value="<?= h($plugin['id']) ?>">
                                <button class="wysite-button" type="submit">Enable</button>
                              </form>
                            <?php endif; ?>
                          </div>
                        </td>
                      </tr>
                    <?php endforeach; ?>
                  </tbody>
                </table>
              </div>
            <?php endif; ?>
          </section>
        </main>
        <?php
        layout('Plugins', (string) ob_get_clean(), $appUrl, $ctx['siteTitle'], $ctx['user'], 'settings');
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
        redirect($ctx['appUrl'] . '/index.php?action=plugins');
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
        redirect($ctx['appUrl'] . '/index.php?action=plugins');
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
