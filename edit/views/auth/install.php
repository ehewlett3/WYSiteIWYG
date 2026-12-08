<?php
declare(strict_types=1);

use function WYSite\h;

/** @var \WYSite\App $app */
/** @var array<string, mixed> $data */
$gate = $data['gate'];
$checks = $data['checks'];
$hasExisting = !empty($data['has_existing_pages']);
$siteType = (string) ($data['site_type'] ?? 'empty');
?>
<h1>Set up WYSite</h1>
<p class="ws-muted" style="margin:0 0 18px;">
  Create the first administrator account. Zero databases required — your pages remain plain static HTML.
</p>

<div class="ws-card" style="padding:12px 14px;margin-bottom:16px;">
  <div class="ws-row ws-row--between" style="margin-bottom:8px;">
    <strong class="ws-small">Environment Check</strong>
    <span class="ws-badge <?= $checks['ok'] ? 'ws-badge--pass' : 'ws-badge--fail' ?>">
      <?= $checks['ok'] ? 'All required checks passed' : 'Action needed' ?>
    </span>
  </div>
  <ul class="ws-list">
    <?php foreach ($checks['checks'] as $c): ?>
      <li class="ws-list__row" style="padding:5px 0;">
        <span class="ws-small"><?= h((string) $c['label']) ?></span>
        <span class="ws-badge ws-badge--<?= h((string) $c['status']) ?>" title="<?= h((string) $c['detail']) ?>">
          <?= h((string) $c['status']) ?>
        </span>
      </li>
    <?php endforeach; ?>
  </ul>
</div>

<?php if ($siteType !== 'empty'): ?>
  <div class="ws-flash ws-flash--info" style="margin-bottom:16px;">
    Detected existing <strong><?= h($siteType) ?></strong> site in this folder. Your existing pages will NOT be overwritten — you can edit them in place right away or adopt them later.
  </div>
<?php endif; ?>

<form method="post" action="<?= h($app->appUrl() . '/index.php?action=install-submit') ?>" class="ws-stack">
  <?= $csrfField ?>

  <?php if (!empty($gate['requires_token'])): ?>
    <label class="ws-field">
      <span>Setup Token</span>
      <input type="text" name="setup_token" required autocomplete="off" placeholder="Paste token from <?= h((string) $gate['token_path']) ?>">
      <small>Copy the token from <code><?= h((string) $gate['token_path']) ?></code> on the server, or re-upload <code>edit/index.php</code> to reopen the 30-minute setup window.</small>
    </label>
  <?php else: ?>
    <div class="ws-flash ws-flash--success">
      30-minute fresh-upload setup window active (<?= (int) ceil(($gate['remaining_seconds'] ?? 0) / 60) ?> min remaining). No token needed right now.
    </div>
  <?php endif; ?>

  <label class="ws-field">
    <span>Site Name</span>
    <input type="text" name="site_name" value="My Site" required>
  </label>

  <label class="ws-field">
    <span>Admin Username</span>
    <input type="text" name="username" required autocomplete="username" placeholder="admin">
  </label>

  <div class="ws-grid ws-grid--2">
    <label class="ws-field">
      <span>Password (min 10 chars)</span>
      <input type="password" name="password" required minlength="10" autocomplete="new-password">
    </label>
    <label class="ws-field">
      <span>Confirm Password</span>
      <input type="password" name="password_confirm" required minlength="10" autocomplete="new-password">
    </label>
  </div>

  <label class="ws-check">
    <input type="checkbox" name="install_demo" value="1" <?= $hasExisting ? '' : 'checked' ?>>
    <span>Install starter demo pages (Welcome, About, and a sample blog post). Existing files are never overwritten.</span>
  </label>

  <button type="submit" class="ws-btn ws-btn--primary" <?= $checks['ok'] ? '' : 'disabled' ?>>Complete Setup</button>
</form>
