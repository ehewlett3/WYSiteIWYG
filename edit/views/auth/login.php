<?php
declare(strict_types=1);

use function WYSite\h;

/** @var \WYSite\App $app */
?>
<h1>Sign in</h1>
<p class="ws-muted" style="margin:0 0 18px;">Sign in to edit your site's static HTML pages in place.</p>

<form method="post" action="<?= h($app->appUrl() . '/index.php?action=login-submit') ?>" class="ws-stack">
  <?= $csrfField ?>
  <label class="ws-field">
    <span>Username</span>
    <input type="text" name="username" required autofocus autocomplete="username webauthn">
  </label>
  <label class="ws-field">
    <span>Password</span>
    <input type="password" name="password" required autocomplete="current-password">
  </label>
  <button type="submit" class="ws-btn ws-btn--primary">Sign in</button>
</form>
<?= $app->view()->renderPartial('auth/passkey', ['passkey' => $data['passkey'] ?? null]) ?>
