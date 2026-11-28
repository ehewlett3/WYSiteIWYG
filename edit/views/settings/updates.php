<?php
declare(strict_types=1);

// Settings tab (UPD-1): Updates. Included by views/settings.php with the dashboard variables in scope.
if (!isset($appUrl, $user)) {
    http_response_code(404);
    exit;
}

use WYSiteIWYG\Csrf;
use WYSiteIWYG\Updater;
use function WYSiteIWYG\h;

require_once $app['editPath'] . '/src/Updater.php';

$updater = Updater::forApp($app);
$installed = $updater->installed();
$blockers = $updater->blockers();
$latest = null;
$checkError = '';
if (!empty($_GET['check'])) {
    try {
        $latest = $updater->check();
    } catch (Throwable $error) {
        $checkError = $error->getMessage();
    }
}
$report = $updater->lastReport();
$updateBackups = $updater->backups();
$releaseDate = static function (string $iso): string {
    $time = $iso !== '' ? strtotime($iso) : false;
    return $time !== false ? gmdate('Y-m-d H:i', $time) . ' UTC' : 'an unknown date';
};
$pathList = static function (array $paths): string {
    $items = array_map(static fn(string $path): string => '<li><code>' . h($path) . '</code></li>', array_slice($paths, 0, 200));
    return '<ul>' . implode('', $items) . (count($paths) > 200 ? '<li>… and ' . (count($paths) - 200) . ' more</li>' : '') . '</ul>';
};
?>
<section class="wysite-panel" id="manager-updates">
  <div class="wysite-panel__heading">
    <div>
      <p class="wysite-kicker">Updates</p>
      <h3><?= $installed !== null ? 'Installed: build ' . h($installed['build']) : 'Installed without a release zip' ?></h3>
    </div>
    <a class="wysite-button wysite-button--ghost" href="<?= h($appUrl) ?>/index.php?action=settings&amp;tab=updates&amp;check=1">Check for updates</a>
  </div>
  <p class="wysite-muted">
    <?php if ($installed !== null): ?>
      Released <?= h($releaseDate($installed['date'])) ?>.
    <?php else: ?>
      This copy of <code>edit/</code> has no <code>edit/src/release.json</code>, so it came from Git or a manual upload. The first update installs the newest release and records its build.
    <?php endif; ?>
    Updates come from <a href="<?= h($updater->sourceUrl()) ?>" target="_blank" rel="noopener noreferrer">github.com/<?= h($updater->repository()) ?></a> (branch <code><?= h($updater->branch()) ?></code>).
  </p>

  <?php if ($blockers !== []): ?>
    <?= render_system_rows(array_map(static fn(string $problem): array => ['status' => 'fail', 'label' => 'Cannot update here', 'detail' => $problem], $blockers)) ?>
  <?php endif; ?>

  <?php if ($checkError !== ''): ?>
    <?= render_system_rows([['status' => 'fail', 'label' => 'Check failed', 'detail' => $checkError]]) ?>
  <?php elseif ($latest !== null && !$latest['update_available']): ?>
    <?= render_system_rows([['status' => 'pass', 'label' => 'Up to date', 'detail' => 'Build ' . $latest['build'] . ' (' . $releaseDate($latest['date']) . ') is the newest release.']]) ?>
  <?php elseif ($latest !== null): ?>
    <?= render_system_rows([['status' => 'warn', 'label' => 'Update available', 'detail' => 'Build ' . $latest['build'] . ', released ' . $releaseDate($latest['date']) . ' (' . number_format($latest['bytes'] / 1048576, 1) . ' MB download).']]) ?>
    <?php if ($blockers === []): ?>
      <form method="post" action="<?= h($appUrl) ?>/index.php?action=update-apply" data-wysite-confirm="Install build <?= h($latest['build']) ?> now? The app files in edit/ are replaced and backed up first. Pages, accounts, settings, uploads, plugin data, your applied layout and theme files you changed are kept.">
        <input type="hidden" name="csrf_token" value="<?= h(Csrf::token()) ?>">
        <button class="wysite-button" type="submit">Install update</button>
      </form>
    <?php endif; ?>
  <?php endif; ?>

  <details>
    <summary>What an update changes</summary>
    <ul>
      <li><strong>Replaced:</strong> the app code in <code>edit/</code> (including the bundled Gallery and Members plugins). Files a release no longer ships are removed if they were never changed.</li>
      <li><strong>Refreshed only while unchanged:</strong> the built-in themes in <code>edit/themes/</code>, the stock files in <code>edit/storage/</code> and the stock rules of the site's root <code>.htaccess</code> (WYSite's redirect and unlisted-page blocks in it are kept). A file you changed is kept and listed below.</li>
      <li><strong>Never touched:</strong> your pages and <code>/assets/</code>, accounts, settings, plugin data, backups (<code>edit/storage/</code>), the applied theme's layout (<code>edit/templates/</code>), themes and plugins of your own, and a bundled theme or plugin you deleted.</li>
      <li>Every file the update replaces or removes is saved first. If the update fails part-way it is undone, and <strong>Roll back</strong> below puts the previous version back. From the server's command line: <code>php edit/cli.php update apply</code> and <code>php edit/cli.php update rollback</code>.</li>
    </ul>
  </details>
</section>

<?php if ($report !== null): ?>
<section class="wysite-panel" id="manager-update-report">
  <div class="wysite-panel__heading">
    <div>
      <p class="wysite-kicker"><?= ($report['type'] ?? '') === 'rollback' ? 'Last rollback' : 'Last update' ?></p>
      <h3><?= h(Updater::summary($report)) ?></h3>
    </div>
    <p class="wysite-muted"><?= h(gmdate('Y-m-d H:i:s', (int) ($report['time'] ?? 0))) ?> UTC</p>
  </div>
  <?php if (($report['type'] ?? '') !== 'rollback'): ?>
    <?php foreach ($report['notes'] ?? [] as $note): ?>
      <p class="wysite-muted"><?= h((string) $note) ?></p>
    <?php endforeach; ?>
    <?php if (($report['kept'] ?? []) !== []): ?>
      <details open>
        <summary>Kept as changed on this site (<?= count($report['kept']) ?>)</summary>
        <p class="wysite-muted">These files differ from every released version, so the update left them alone. To take the release copy, delete or restore the file and run the update again.</p>
        <?= $pathList($report['kept']) ?>
      </details>
    <?php endif; ?>
    <?php if (($report['replaced_changes'] ?? []) !== []): ?>
      <details>
        <summary>App files that had been changed here and were replaced (<?= count($report['replaced_changes']) ?>)</summary>
        <p class="wysite-muted">The changed copies are in backup <code><?= h((string) $report['backup']) ?></code>.</p>
        <?= $pathList($report['replaced_changes']) ?>
      </details>
    <?php endif; ?>
    <?php if (($report['written'] ?? []) !== []): ?>
      <details>
        <summary>Replaced or added (<?= count($report['written']) ?>)</summary>
        <?= $pathList($report['written']) ?>
      </details>
    <?php endif; ?>
    <?php if (($report['deleted'] ?? []) !== []): ?>
      <details>
        <summary>Removed (<?= count($report['deleted']) ?>)</summary>
        <?= $pathList($report['deleted']) ?>
      </details>
    <?php endif; ?>
  <?php endif; ?>
</section>
<?php endif; ?>

<section class="wysite-panel" id="manager-update-backups">
  <div class="wysite-panel__heading">
    <div>
      <p class="wysite-kicker">Roll back</p>
      <h3>Backups taken before updates</h3>
    </div>
    <p class="wysite-muted">Each holds the files one update replaced or removed. The newest 3 are kept, in <code>edit/storage/updates/backups/</code>.</p>
  </div>
  <?php if ($updateBackups === []): ?>
    <p class="wysite-muted">No updates have been installed yet.</p>
  <?php else: ?>
    <div class="wysite-table-wrap">
      <table class="wysite-table">
        <thead><tr><th>Taken (UTC)</th><th>Update</th><th>Files</th><th></th></tr></thead>
        <tbody>
          <?php foreach ($updateBackups as $updateBackup): ?>
            <tr>
              <td><?= h(gmdate('Y-m-d H:i:s', $updateBackup['time'])) ?></td>
              <td><code><?= h($updateBackup['from']) ?></code> → <code><?= h($updateBackup['to']) ?></code></td>
              <td><?= h((string) $updateBackup['files']) ?></td>
              <td class="wysite-table__actions">
                <form method="post" action="<?= h($appUrl) ?>/index.php?action=update-rollback" data-wysite-confirm="Roll back this update? The <?= h((string) $updateBackup['files']) ?> file(s) it replaced or removed are put back and the files it added are removed. Pages and data are not affected.">
                  <input type="hidden" name="csrf_token" value="<?= h(Csrf::token()) ?>">
                  <input type="hidden" name="name" value="<?= h($updateBackup['name']) ?>">
                  <button class="wysite-button wysite-button--ghost" type="submit">Roll back</button>
                </form>
              </td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  <?php endif; ?>
</section>
