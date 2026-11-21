<?php
declare(strict_types=1);

// Settings tab (UI-1): Plugins, moved from actions/plugins.php.
if (!isset($appUrl, $user)) {
    http_response_code(404);
    exit;
}

use WYSiteIWYG\Csrf;
use function WYSiteIWYG\h;

$plugins = $app['plugins'];
$labels = [
    'enabled' => 'Enabled',
    'disabled' => 'Disabled',
    'failed' => 'Failed',
    'requirements' => 'Requirements missing',
    'invalid' => 'Invalid',
];
$statusClass = ['enabled' => 'pass', 'disabled' => 'warn', 'failed' => 'fail', 'requirements' => 'fail', 'invalid' => 'fail'];
$list = $plugins->plugins();
?>
<section class="wysite-panel">
  <div class="wysite-panel__heading">
    <div>
      <p class="wysite-kicker">Plugins</p>
      <h3>Installed plugins</h3>
    </div>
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
                <?php if (($plugin['disableWarning'] ?? null) !== null): ?><br><span class="wysite-muted"><strong>If disabled:</strong> <?= h($plugin['disableWarning']) ?></span><?php endif; ?>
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
                    <form method="post" action="<?= h($appUrl) ?>/index.php?action=plugin-disable" data-wysite-confirm="Disable <?= h($plugin['name']) ?>? Its pages and public routes go offline; its data is kept.<?= ($plugin['disableWarning'] ?? null) !== null ? h(' ' . $plugin['disableWarning']) : '' ?>">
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
