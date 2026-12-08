<?php
declare(strict_types=1);

use function WYSite\h;

/** @var \WYSite\App $app */
/** @var array<string, mixed> $data */
/** @var string $csrfField */
/** @var string $headerActions */

$appUrl = $app->appUrl();
$page = (array) ($data['page'] ?? []);
$key = (string) ($page['key'] ?? '');
$revId = (string) ($data['rev_id'] ?? '');
$diff = is_array($data['diff'] ?? null) ? $data['diff'] : [];

$headerActions = '<a class="ws-btn" href="' . h($appUrl . '/index.php?action=page-details&path=' . rawurlencode($key)) . '">← Back to Details</a>';
?>

<section class="ws-card ws-stack">
  <div class="ws-row ws-row--between">
    <div>
      <h2>Comparing revision <code><?= h($revId) ?></code> → Current</h2>
      <p class="ws-small ws-muted" style="margin:4px 0 0;">Green lines exist in the current file; red lines were in the older snapshot.</p>
    </div>
    <form method="post" action="<?= h($appUrl . '/index.php?action=revision-restore') ?>" data-ws-confirm="Restore revision <?= h($revId) ?>?">
      <?= $csrfField ?>
      <input type="hidden" name="path" value="<?= h($key) ?>">
      <input type="hidden" name="rev" value="<?= h($revId) ?>">
      <button type="submit" class="ws-btn ws-btn--primary">Restore This Revision</button>
    </form>
  </div>

  <div class="ws-diff">
    <?php foreach ($diff as $row): ?>
      <?php
        $t = (string) ($row['type'] ?? 'ctx');
        $prefix = $t === 'add' ? '+ ' : ($t === 'del' ? '- ' : '  ');
        $cls = $t === 'add' ? 'ws-diff__line--add' : ($t === 'del' ? 'ws-diff__line--del' : '');
      ?>
      <div class="ws-diff__line <?= $cls ?>"><?= h($prefix . (string) ($row['line'] ?? '')) ?></div>
    <?php endforeach; ?>
  </div>
</section>
