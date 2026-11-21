<?php
defined('WYSITE_APP') || exit; ?>
<section class="members-form">
  <h1>Choose a new password</h1>
  <?php if (($error ?? '') !== ''): ?><p class="members-error" role="alert"><?= $h($error) ?></p><?php endif; ?>
  <form method="post" action="<?= $h($action) ?>">
    <?= $csrf ?>
    <input type="hidden" name="token" value="<?= $h($token) ?>">
    <p><label>New password (at least <?= (int) $minPassword ?> characters)<br><input type="password" name="password" autocomplete="new-password" required autofocus></label></p>
    <p><label>Repeat the password<br><input type="password" name="password2" autocomplete="new-password" required></label></p>
    <p><button type="submit">Save password</button></p>
  </form>
</section>
