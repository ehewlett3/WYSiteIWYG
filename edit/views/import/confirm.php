<?php
declare(strict_types=1);

use function WYSite\h;

/** @var \WYSite\App $app */
/** @var array<string, mixed> $data */
/** @var string $csrfField */

$appUrl = $app->appUrl();
$carry = is_array($data['carry'] ?? null) ? $data['carry'] : [];
$pf = is_array($data['preflight'] ?? null) ? $data['preflight'] : ['pages' => 0, 'could_overwrite' => 0, 'locked' => 0];
$word = \WYSite\Import\ImportRetirement::CONFIRM_WORD;
?>
<section class="ws-card ws-card--danger ws-stack" style="max-width:760px;">
  <h2>Import again?</h2>
  <p><?= h((string) ($data['warning'] ?? '')) ?></p>
  <dl class="ws-small" style="display:grid; grid-template-columns:max-content 1fr; gap:4px 16px; margin:0;">
    <dt class="ws-faint">Source</dt><dd style="margin:0;"><code><?= h((string) ($data['source'] ?? '')) ?></code></dd>
    <dt class="ws-faint">Mode</dt><dd style="margin:0;"><?= h((string) ($data['mode'] ?? '')) ?></dd>
    <dt class="ws-faint">Overwrite</dt><dd style="margin:0;"><?= !empty($data['overwrite']) ? '<strong>on</strong>: existing pages at the same addresses are replaced' : 'off: existing pages are kept' ?></dd>
    <dt class="ws-faint">Pages it could replace</dt><dd style="margin:0;"><?= (int) $pf['could_overwrite'] ?> of <?= (int) $pf['pages'] ?></dd>
    <dt class="ws-faint">Locked pages skipped</dt><dd style="margin:0;"><?= (int) $pf['locked'] ?></dd>
  </dl>
  <p class="ws-small ws-muted">A backup is not taken automatically by imports; consider Tools → Backups first.</p>
  <form method="post" action="<?= h($appUrl . '/index.php?action=' . rawurlencode((string) ($data['action'] ?? 'import'))) ?>" class="ws-stack">
    <?= $csrfField ?>
    <?php foreach ($carry as $k => $v): ?>
      <input type="hidden" name="<?= h((string) $k) ?>" value="<?= h((string) $v) ?>">
    <?php endforeach; ?>
    <label class="ws-field">
      <span>Type <code><?= h($word) ?></code> to confirm</span>
      <input type="text" name="confirm_import" autocomplete="off" required autofocus>
      <?php if (!empty($data['typed_wrong'])): ?><small style="color:#b91c1c;">That wasn't "<?= h($word) ?>".</small><?php endif; ?>
    </label>
    <div class="ws-row">
      <button type="submit" class="ws-btn ws-btn--danger">Start the import</button>
      <a class="ws-btn" href="<?= h($appUrl . '/index.php?action=tools') ?>">Cancel</a>
    </div>
  </form>
</section>
