<?php
declare(strict_types=1);

use function WYSite\h;

/** @var \WYSite\App $app */
/** @var array<string, mixed> $data */
?>
<?php if (is_array($data['passkey'] ?? null)): ?>
<form method="post" action="<?= h($app->appUrl() . '/index.php?action=login-passkey') ?>" class="ws-stack" style="margin-top:18px;" hidden
      data-ws-passkey-get="<?= h((string) json_encode($data['passkey'])) ?>">
  <?= $csrfField ?>
  <?php foreach (['credential', 'client_data', 'auth_data', 'signature', 'user_handle'] as $name): ?>
    <input type="hidden" name="<?= $name ?>">
  <?php endforeach; ?>
  <button type="button" class="ws-btn" data-ws-passkey-button>Use a passkey</button>
  <div class="ws-flash ws-flash--error" data-ws-passkey-error role="alert" hidden></div>
</form>
<script src="<?= h($app->appUrl() . '/assets/passkeys.js') ?>" defer></script>
<?php endif; ?>
