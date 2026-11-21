<?php
defined('WYSITE_APP') || exit; ?>
<section class="members-form">
  <h1>Your account</h1>
  <?php if (($notice ?? '') !== ''): ?><p class="members-notice"><?= $h($notice) ?></p><?php endif; ?>
  <?php if (($error ?? '') !== ''): ?><p class="members-error" role="alert"><?= $h($error) ?></p><?php endif; ?>
  <p>Signed in as <strong><?= $h($member->username) ?></strong><?= $member->groups !== [] ? ' (' . $h(implode(', ', $member->groups)) . ')' : '' ?>.</p>
  <?php if ($member->source === 'local'): ?>
  <form method="post" action="<?= $h($action) ?>">
    <?= $csrf ?>
    <input type="hidden" name="do" value="profile">
    <p><label>Display name<br><input type="text" name="display_name" value="<?= $h($member->displayName) ?>"></label></p>
    <p><label>Email<br><input type="email" name="email" value="<?= $h($member->email) ?>"></label></p>
    <p><button type="submit">Save</button></p>
  </form>
  <h2>Change password</h2>
  <form method="post" action="<?= $h($action) ?>">
    <?= $csrf ?>
    <input type="hidden" name="do" value="password">
    <p><label>Current password<br><input type="password" name="current" autocomplete="current-password" required></label></p>
    <p><label>New password (at least <?= (int) $minPassword ?> characters)<br><input type="password" name="password" autocomplete="new-password" required></label></p>
    <p><label>Repeat the new password<br><input type="password" name="password2" autocomplete="new-password" required></label></p>
    <p><button type="submit">Change password</button> <small>Other devices are signed out.</small></p>
  </form>
  <?php else: ?>
  <p>You are signed in with your editor account; change its password in the editor.</p>
  <?php endif; ?>
  <form method="post" action="<?= $h($logoutAction) ?>">
    <?= $csrf ?>
    <p><button type="submit">Sign out</button></p>
  </form>
</section>
