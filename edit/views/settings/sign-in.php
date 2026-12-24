<?php
declare(strict_types=1);

use function WYSite\h;

/** @var \WYSite\App $app */
/** @var array<string, mixed> $data */
$url = static fn(string $action): string => h($app->appUrl() . '/index.php?action=' . $action);
$m = $data['methods'];
$setup = $data['setup'];
$host = $data['passkey_host'];
?>
<?php if ($data['new_codes'] !== []): ?>
  <section class="ws-card ws-stack" style="max-width:520px; margin-bottom:16px;" data-ws-recovery-codes>
    <h2>Your recovery codes</h2>
    <p class="ws-small" style="margin:0;">If you lose your phone, each of these signs you in once in place of a code. Print them or save them somewhere safe, away from your phone. <strong>They won't be shown again.</strong></p>
    <pre class="ws-mono" style="margin:0; columns:2; line-height:1.9;"><?= h(implode("\n", $data['new_codes'])) ?></pre>
  </section>
<?php endif; ?>

<section class="ws-card ws-stack" style="max-width:520px; margin-bottom:16px;" id="two-step">
  <h2>Authenticator codes <span class="ws-badge <?= $m['two_step'] ? 'ws-badge--pass' : '' ?>"><?= $m['two_step'] ? 'On' : 'Off' ?></span></h2>
  <?php if ($m['two_step']): ?>
    <p class="ws-small" style="margin:0;">After your password, WYSite asks for a code from your authenticator app. You have <?= (int) $m['recovery_left'] ?> recovery code<?= $m['recovery_left'] === 1 ? '' : 's' ?> left.</p>
    <details class="ws-options">
      <summary>Get new recovery codes<?= $m['required'] ? '' : ', or turn codes off' ?></summary>
      <form method="post" action="<?= $url('account-two-step-codes') ?>" class="ws-stack">
        <?= $csrfField ?>
        <label class="ws-field">
          <span>Current Password</span>
          <input type="password" name="current_password" required autocomplete="current-password">
        </label>
        <label class="ws-field">
          <span>Code from your app, or a recovery code</span>
          <input type="text" name="code" required autocomplete="one-time-code" autocapitalize="off" spellcheck="false" maxlength="40">
        </label>
        <div class="ws-row">
          <button type="submit" class="ws-btn">Get new recovery codes</button>
          <?php if (!$m['required']): ?>
            <button type="submit" class="ws-btn ws-btn--danger-outline" formaction="<?= $url('account-two-step-off') ?>">Turn codes off</button>
          <?php endif; ?>
        </div>
      </form>
    </details>
  <?php elseif ($setup !== null): ?>
    <p class="ws-small" style="margin:0;"><strong>1.</strong> In your authenticator app, add an account and scan this. On the phone itself, <a href="<?= h($setup['uri']) ?>">open it in your app</a>.</p>
    <div style="width:240px; max-width:100%;" data-ws-qr><?= $setup['qr'] ?></div>
    <p class="ws-small" style="margin:0;">Can't scan? Type this key: <code data-ws-totp-secret><?= h($setup['secret']) ?></code></p>
    <form method="post" action="<?= $url('account-two-step-confirm') ?>" class="ws-stack">
      <?= $csrfField ?>
      <label class="ws-field">
        <span><strong>2.</strong> Type the 6-digit code the app shows</span>
        <input type="text" name="code" required inputmode="numeric" autocomplete="one-time-code" maxlength="10">
      </label>
      <div class="ws-row">
        <button type="submit" class="ws-btn ws-btn--primary">Turn on</button>
        <button type="submit" class="ws-btn" formaction="<?= $url('account-two-step-cancel') ?>" formnovalidate>Cancel</button>
      </div>
    </form>
  <?php else: ?>
    <p class="ws-small" style="margin:0;">With these on, a stolen password isn't enough to get in: WYSite also asks for a code from an app on your phone, such as Google Authenticator, Microsoft Authenticator or 1Password.</p>
    <form method="post" action="<?= $url('account-two-step-start') ?>" class="ws-stack">
      <?= $csrfField ?>
      <label class="ws-field">
        <span>Current Password</span>
        <input type="password" name="current_password" required autocomplete="current-password">
      </label>
      <div class="ws-row"><button type="submit" class="ws-btn ws-btn--primary">Set up codes</button></div>
    </form>
  <?php endif; ?>
</section>

<section class="ws-card ws-stack" style="max-width:520px; margin-bottom:16px;" id="passkeys">
  <h2>Passkeys</h2>
  <p class="ws-small" style="margin:0;">Sign in with your fingerprint, face or device PIN, with no password or code to type.<?php if (!$m['two_step']): ?> Your password keeps working too, so turn on authenticator codes as well to protect it.<?php endif; ?></p>
  <?php foreach ($m['passkeys'] as $p): ?>
    <div class="ws-row ws-row--between" data-ws-passkey>
      <span class="ws-small"><strong><?= h((string) $p['name']) ?></strong><br><span class="ws-muted">Added <?= h(substr((string) $p['created_at'], 0, 10)) ?><?= $p['last_used_at'] !== '' ? ', last used ' . h(substr((string) $p['last_used_at'], 0, 10)) : '' ?><?= $p['rp_id'] !== $host ? '. Works only at ' . h((string) $p['rp_id']) : '' ?></span></span>
      <form method="post" action="<?= $url('account-passkey-remove') ?>" data-ws-confirm="Remove this passkey? Your other browsers are signed out too.">
        <?= $csrfField ?>
        <input type="hidden" name="id" value="<?= h((string) $p['id']) ?>">
        <button type="submit" class="ws-btn ws-btn--sm">Remove</button>
      </form>
    </div>
  <?php endforeach; ?>
  <?php if ($host === null): ?>
    <p class="ws-small ws-muted" style="margin:0;">Adding a passkey needs a secure (https) address with a domain name.</p>
  <?php else: ?>
    <p class="ws-small ws-muted" style="margin:0;" data-ws-passkey-unsupported>This browser can't make passkeys.</p>
    <form method="post" action="<?= $url('account-passkey-add') ?>" class="ws-stack" hidden data-ws-passkey-create="<?= $url('account-passkey-options') ?>">
      <?= $csrfField ?>
      <input type="hidden" name="client_data">
      <input type="hidden" name="attestation">
      <label class="ws-field">
        <span>Current Password</span>
        <input type="password" required autocomplete="current-password" data-ws-passkey-password>
      </label>
      <div class="ws-row"><button type="submit" class="ws-btn">Add a passkey</button></div>
      <div class="ws-flash ws-flash--error" data-ws-passkey-error role="alert" hidden></div>
    </form>
    <script src="<?= h($app->appUrl() . '/assets/passkeys.js') ?>" defer></script>
  <?php endif; ?>
</section>
