<?php
declare(strict_types=1);

use function WYSite\h;

/** @var \WYSite\App $app */
/** @var array<string, mixed> $data */
$appUrl = $app->appUrl();
$studioTheme = (string) ($data['studio_theme'] ?? 'light');
$flashes = is_array($data['flashes'] ?? null) ? $data['flashes'] : [];
?>
<!DOCTYPE html>
<html lang="en" data-studio-theme="<?= h($studioTheme) ?>">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title><?= h((string) ($data['title'] ?? 'WYSite')) ?></title>
  <link rel="stylesheet" href="<?= h($appUrl . '/assets/studio.css') ?>">
</head>
<body>
<div class="ws-auth-wrap">
  <div class="ws-auth-card">
    <div class="ws-row" style="margin-bottom:18px;">
      <span class="ws-brand-icon" aria-hidden="true">W</span>
      <strong>WYSite Studio</strong>
    </div>
    <?php if ($flashes !== []): ?>
      <div class="ws-flash-stack" style="margin-bottom:16px;">
        <?php foreach ($flashes as $f): ?>
          <div class="ws-flash ws-flash--<?= h((string) ($f['type'] ?? 'info')) ?>"><?= h((string) ($f['message'] ?? '')) ?></div>
        <?php endforeach; ?>
      </div>
    <?php endif; ?>
    <?= (string) ($data['content'] ?? '') ?>
  </div>
</div>
</body>
</html>
