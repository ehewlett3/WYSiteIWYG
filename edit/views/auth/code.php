<?php
declare(strict_types=1);

use function WYSite\h;

/** @var \WYSite\App $app */
/** @var array<string, mixed> $data */
?>
<h1>Enter your code</h1>
<p class="ws-muted" style="margin:0 0 18px;">Signing in as <strong><?= h((string) $data['username']) ?></strong>. Open your authenticator app and type the 6-digit code it shows for this site.</p>

<form method="post" action="<?= h($app->appUrl() . '/index.php?action=login-code-submit') ?>" class="ws-stack">
  <?= $csrfField ?>
  <label class="ws-field">
    <span>Code</span>
    <input type="text" name="code" required autofocus autocomplete="one-time-code" autocapitalize="off" spellcheck="false" maxlength="40">
    <small>No phone? Type one of your recovery codes instead.</small>
  </label>
  <button type="submit" class="ws-btn ws-btn--primary">Sign in</button>
</form>
<?= $app->view()->renderPartial('auth/passkey', ['passkey' => $data['passkey'] ?? null]) ?>
<p class="ws-small" style="margin:18px 0 0;"><a href="<?= h($app->appUrl() . '/index.php?action=login') ?>">Start over</a></p>
<p class="ws-small ws-muted" style="margin:8px 0 0;">Lost your phone and your recovery codes? Another administrator can let you back in under Settings → Users.</p>
