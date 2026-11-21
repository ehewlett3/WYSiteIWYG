<?php
declare(strict_types=1);

// Settings tab (UI-1): Activity. Included by views/settings.php with the dashboard variables in scope.
if (!isset($appUrl, $user)) {
    http_response_code(404);
    exit;
}

use WYSiteIWYG\Csrf;
use function WYSiteIWYG\h;

$filters = ['user' => trim((string) ($_GET['user'] ?? '')), 'action' => trim((string) ($_GET['what'] ?? '')), 'path' => trim((string) ($_GET['page'] ?? ''))];
$entries = $app['audit']->recent(300, $filters['user'], $filters['action'], $filters['path']);
?>
<section class="wysite-panel">
  <div class="wysite-panel__heading">
    <div>
      <p class="wysite-kicker">Activity</p>
      <h3>Who changed what</h3>
    </div>
  </div>
  <form method="get" class="wysite-form wysite-grid">
    <input type="hidden" name="action" value="settings">
    <input type="hidden" name="tab" value="activity">
    <label><span>User</span><input type="text" name="user" value="<?= h($filters['user']) ?>"></label>
    <label><span>Action</span><input type="text" name="what" value="<?= h($filters['action']) ?>" placeholder="save-block"></label>
    <label><span>Page contains</span><input type="text" name="page" value="<?= h($filters['path']) ?>"></label>
    <div><button class="wysite-button wysite-button--ghost" type="submit">Filter</button></div>
  </form>
  <?php if ($entries === []): ?>
    <p class="wysite-muted">Nothing recorded yet.</p>
  <?php else: ?>
    <div class="wysite-table-wrap">
      <table class="wysite-table">
        <thead><tr><th>When (UTC)</th><th>User</th><th>Action</th><th>Details</th></tr></thead>
        <tbody>
          <?php foreach ($entries as $entry): ?>
            <tr>
              <td><?= h(str_replace(['T', '+00:00'], [' ', ''], (string) $entry['t'])) ?></td>
              <td><?= h((string) $entry['user']) ?></td>
              <td><code><?= h((string) $entry['action']) ?></code></td>
              <td><?php foreach ((array) $entry['detail'] as $key => $value): ?><span class="wysite-muted"><?= h((string) $key) ?>:</span> <?= h((string) $value) ?> <?php endforeach; ?></td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  <?php endif; ?>
</section>
