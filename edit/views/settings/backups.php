<?php
declare(strict_types=1);

// Settings tab (UI-1): Backups. Included by views/settings.php with the dashboard variables in scope.
if (!isset($appUrl, $user)) {
    http_response_code(404);
    exit;
}

use WYSiteIWYG\Csrf;
use function WYSiteIWYG\h;

$backupList = $backups->list();
?>
<section class="wysite-panel" id="manager-backups">
  <div class="wysite-panel__heading">
    <div>
      <p class="wysite-kicker">Backups</p>
      <h3>Site snapshots</h3>
    </div>
    <p class="wysite-muted">Taken automatically before theme apply, template edits, Import All, Delete all pages, and Delete demo content (the newest 10 are kept).</p>
  </div>
  <?php if ($backupList === []): ?>
    <p class="wysite-muted">No backups yet.</p>
  <?php else: ?>
    <div class="wysite-table-wrap">
      <table class="wysite-table">
        <thead><tr><th>Taken (UTC)</th><th>Before</th><th>Files</th><th></th></tr></thead>
        <tbody>
          <?php foreach ($backupList as $backup): ?>
            <tr>
              <td><?= h(gmdate('Y-m-d H:i:s', $backup['time'])) ?></td>
              <td><?= h(str_replace('-', ' ', substr($backup['name'], 17))) ?></td>
              <td><?= h((string) $backup['files']) ?></td>
              <td class="wysite-table__actions">
                <?php if ($backup['bytes'] > 0): ?>
                  <a class="wysite-button wysite-button--ghost" href="<?= h($appUrl) ?>/index.php?action=backup-download&name=<?= rawurlencode($backup['name']) ?>">Download</a>
                <?php endif; ?>
                <form method="post" action="<?= h($appUrl) ?>/index.php?action=restore-backup" data-wysite-confirm="Restore all <?= h((string) $backup['files']) ?> file(s) from this backup? Pages and templates will be put back as they were; pages created since are kept.">
                  <input type="hidden" name="csrf_token" value="<?= h(Csrf::token()) ?>">
                  <input type="hidden" name="name" value="<?= h($backup['name']) ?>">
                  <button class="wysite-button wysite-button--ghost" type="submit">Restore</button>
                </form>
              </td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  <?php endif; ?>
</section>

