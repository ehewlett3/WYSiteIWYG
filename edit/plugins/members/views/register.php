<?php
defined('WYSITE_APP') || exit; ?>
<section class="members-form">
  <h1>Create an account</h1>
  <?php if ($pendingNote): ?><p class="members-notice">Your account will need to be approved before you can sign in.</p><?php endif; ?>
  <?php if (($error ?? '') !== ''): ?><p class="members-error" role="alert"><?= $h($error) ?></p><?php endif; ?>
  <form method="post" action="<?= $h($action) ?>">
    <?= $csrf ?>
    <input type="hidden" name="invite" value="<?= $h($invite) ?>">
    <p><label>Username<br><input type="text" name="username" value="<?= $h($username) ?>" autocomplete="username" autocapitalize="none" required></label></p>
    <p><label>Display name (optional)<br><input type="text" name="display_name" value="<?= $h($displayName) ?>" autocomplete="name"></label></p>
    <p><label>Email (optional)<br><input type="email" name="email" value="<?= $h($email) ?>" autocomplete="email"></label></p>
    <p><label>Password (at least <?= (int) $minPassword ?> characters)<br><input type="password" name="password" autocomplete="new-password" required></label></p>
    <p><label>Repeat the password<br><input type="password" name="password2" autocomplete="new-password" required></label></p>
    <p><button type="submit">Create account</button></p>
  </form>
  <p><a href="<?= $h($loginUrl) ?>">Already have an account? Sign in</a></p>
</section>
