<?php
declare(strict_types=1);

use function WYSite\h;

/** @var \WYSite\App $app */
/** @var array<string, mixed> $data */
$codes = !empty($data['codes']);
$passkeyForm = $app->view()->renderPartial('auth/passkey', ['passkey' => $data['passkey'] ?? null]);
?>
<h1><?= $codes ? 'Enter your code' : 'Use your passkey' ?></h1>
<p class="ws-muted" style="margin:0 0 18px;">Signing in as <strong><?= h((string) $data['username']) ?></strong>.
  <?= $codes
      ? 'Open your authenticator app and type the 6-digit code it shows for this site.'
      : 'Your password is right. Now confirm with your fingerprint, face or device PIN.' ?></p>
<?php if (!$codes): ?>
  <?= $passkeyForm ?>
  <?php if (($data['passkey'] ?? null) === null): ?>
    <p class="ws-small">Your passkeys don't work at this address, so use a recovery code.</p>
  <?php endif; ?>
<?php endif; ?>

<form method="post" action="<?= h($app->appUrl() . '/index.php?action=login-code-submit') ?>" class="ws-stack" style="margin-top:18px;">
  <?= $csrfField ?>
  <label class="ws-field">
    <span><?= $codes ? 'Code' : 'No passkey at hand? Type a recovery code' ?></span>
    <input type="text" name="code" required <?= $codes ? 'autofocus autocomplete="one-time-code"' : 'autocomplete="off"' ?> autocapitalize="off" spellcheck="false" maxlength="40">
    <?php if ($codes): ?><small>No phone? Type one of your recovery codes instead.</small><?php endif; ?>
  </label>
  <button type="submit" class="ws-btn <?= $codes ? 'ws-btn--primary' : '' ?>">Sign in</button>
</form>
<?= $codes ? $passkeyForm : '' ?>
<p class="ws-small" style="margin:18px 0 0;"><a href="<?= h($app->appUrl() . '/index.php?action=login') ?>">Start over</a></p>
<p class="ws-small ws-muted" style="margin:8px 0 0;">Lost your device and your recovery codes? Another administrator can let you back in under Settings → Users.</p>
