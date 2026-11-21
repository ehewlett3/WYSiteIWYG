<?php
defined('WYSITE_APP') || exit; ?>
<section class="members-form">
  <h1>Sign in</h1>
  <?php if (($notice ?? '') !== ''): ?><p class="members-notice"><?= $h($notice) ?></p><?php endif; ?>
  <?php if (($error ?? '') !== ''): ?><p class="members-error" role="alert"><?= $h($error) ?></p><?php endif; ?>
  <form method="post" action="<?= $h($action) ?>">
    <?= $csrf ?>
    <input type="hidden" name="return" value="<?= $h($return) ?>">
    <p><label>Username<br><input type="text" name="username" value="<?= $h($username) ?>" autocomplete="username" autocapitalize="none" required autofocus></label></p>
    <p><label>Password<br><input type="password" name="password" autocomplete="current-password" required></label></p>
    <p><button type="submit">Sign in</button></p>
  </form>
  <?php if ($canRegister): ?><p><a href="<?= $h($registerUrl) ?>">Create an account</a></p><?php endif; ?>
</section>
