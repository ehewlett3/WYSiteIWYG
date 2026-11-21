<?php
defined('WYSITE_APP') || exit; ?>
<section class="wysite-panel">
  <div class="wysite-panel__heading"><div><p class="wysite-kicker">Members</p><h2>Protected folder: <?= $h($folder) ?></h2></div></div>
  <?php if ($result['status'] === 'fail'): ?>
    <p class="wysite-alert wysite-alert--error" role="alert"><strong>Warning.</strong> <?= $h($result['detail']) ?></p>
  <?php elseif ($result['status'] === 'warn'): ?>
    <p class="wysite-alert wysite-alert--warning"><?= $h($result['detail']) ?></p>
  <?php else: ?>
    <p class="wysite-alert wysite-alert--success"><?= $h($result['detail']) ?></p>
  <?php endif; ?>
  <?php if ($result['nginx'] !== ''): ?>
    <p>If your server is nginx, add this to the server block, reload nginx, then check again:</p>
    <pre><code><?= $h($result['nginx']) ?></code></pre>
  <?php endif; ?>
  <form method="post" action="<?= $h($ctx->actionUrl('folder-check')) ?>" class="wysite-hero-actions">
    <?= $ctx->csrfField() ?>
    <input type="hidden" name="folder" value="<?= $h($folder) ?>">
    <button class="wysite-button" type="submit">Check again</button>
    <a class="wysite-button wysite-button--ghost" href="<?= $h($back) ?>">Back to Members</a>
  </form>
</section>
