<?php
declare(strict_types=1);

use function WYSite\h;

/** @var \WYSite\App $app */
/** @var array<string, mixed> $data */
$appUrl = $app->appUrl();
$siteUrl = $app->siteUrl() !== '' ? ($app->siteUrl() . '/') : '/';
$activeNav = (string) ($data['active_nav'] ?? 'pages');
$user = $data['user'] ?? null;
$isAdmin = is_array($user) && !empty($user['is_admin']);
$studioTheme = (string) ($data['studio_theme'] ?? 'light');
$siteName = (string) ($data['site_name'] ?? 'My Site');
$pluginNav = is_array($data['plugin_nav'] ?? null) ? $data['plugin_nav'] : [];
$flashes = is_array($data['flashes'] ?? null) ? $data['flashes'] : [];
?>
<!DOCTYPE html>
<html lang="en" data-studio-theme="<?= h($studioTheme) ?>">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title><?= h((string) ($data['title'] ?? 'WYSite')) ?></title>
  <link rel="stylesheet" href="<?= h($appUrl . '/assets/studio.css') ?>">
  <script src="<?= h($appUrl . '/assets/studio.js') ?>" defer></script>
</head>
<body data-app-url="<?= h($appUrl) ?>" data-csrf-token="<?= h($csrf) ?>">
<div class="ws-app">
  <aside class="ws-sidebar" id="ws-sidebar" aria-label="Workspace navigation">
    <div class="ws-sidebar__brand">
      <a class="ws-brand-mark" href="<?= h($appUrl . '/index.php?action=pages') ?>">
        <span class="ws-brand-icon" aria-hidden="true">W</span>
        <span class="ws-brand-text">
          <span class="ws-brand-name"><?= h($siteName) ?></span>
          <span class="ws-brand-sub">WYSite Studio</span>
        </span>
      </a>
    </div>

    <nav class="ws-nav">
      <a class="ws-nav__link <?= $activeNav === 'pages' ? 'is-active' : '' ?>" href="<?= h($appUrl . '/index.php?action=pages') ?>">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><polyline points="14 2 14 8 20 8"/><line x1="16" y1="13" x2="8" y2="13"/><line x1="16" y1="17" x2="8" y2="17"/></svg>
        <span>Pages</span>
      </a>
      <?php if ($app->memberAreas()->areas() !== []): ?>
        <a class="ws-nav__link <?= $activeNav === 'areas' ? 'is-active' : '' ?>" href="<?= h($appUrl . '/index.php?action=areas') ?>">
          <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"><rect x="3" y="11" width="18" height="10" rx="2"/><path d="M7 11V7a5 5 0 0 1 10 0v4"/></svg>
          <span>Member areas</span>
        </a>
      <?php endif; ?>

      <a class="ws-nav__link <?= $activeNav === 'media' ? 'is-active' : '' ?>" href="<?= h($appUrl . '/index.php?action=media') ?>">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"><rect x="3" y="3" width="18" height="18" rx="2"/><circle cx="8.5" cy="8.5" r="1.5"/><polyline points="21 15 16 10 5 21"/></svg>
        <span>Media</span>
      </a>

      <?php if ($isAdmin): ?>
        <?php $importRetired = $app->importRetirement()->isRetired(); ?>
        <div class="ws-nav__section"><?= $importRetired ? 'Site Design' : 'Site Design &amp; Import' ?></div>
        <?php if (!$importRetired): ?>
        <a class="ws-nav__link <?= $activeNav === 'import' ? 'is-active' : '' ?>" href="<?= h($appUrl . '/index.php?action=import') ?>">
          <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="7 10 12 15 17 10"/><line x1="12" y1="15" x2="12" y2="3"/></svg>
          <span>Import &amp; Adopt</span>
        </a>
        <?php endif; ?>
        <a class="ws-nav__link <?= $activeNav === 'themes' ? 'is-active' : '' ?>" href="<?= h($appUrl . '/index.php?action=themes') ?>">
          <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"><circle cx="13.5" cy="6.5" r="1.5"/><circle cx="17.5" cy="10.5" r="1.5"/><circle cx="8.5" cy="7.5" r="1.5"/><circle cx="6.5" cy="12.5" r="1.5"/><path d="M12 2C6.5 2 2 6.5 2 12s4.5 10 10 10c.9 0 1.6-.7 1.6-1.6 0-.4-.2-.8-.4-1.1-.3-.3-.4-.7-.4-1.1 0-.9.7-1.6 1.6-1.6H16c3.3 0 6-2.7 6-6 0-4.9-4.5-8.6-10-8.6Z"/></svg>
          <span>Themes</span>
        </a>
        <a class="ws-nav__link <?= $activeNav === 'tools' ? 'is-active' : '' ?>" href="<?= h($appUrl . '/index.php?action=tools') ?>">
          <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"><path d="M14.7 6.3a1 1 0 0 0 0 1.4l1.6 1.6a1 1 0 0 0 1.4 0l3.77-3.77a6 6 0 0 1-7.94 7.94l-6.91 6.91a2.12 2.12 0 0 1-3-3l6.91-6.91a6 6 0 0 1 7.94-7.94l-3.76 3.76z"/></svg>
          <span>Tools</span>
        </a>
        <?php if ($importRetired): ?>
          <a class="ws-nav__link ws-nav__link--secondary <?= $activeNav === 'import' ? 'is-active' : '' ?>" href="<?= h($appUrl . '/index.php?action=import') ?>" title="Import is for setting a site up; running it again asks for confirmation">
            <span>Import (used <?= h($app->importRetirement()->retiredDate()) ?>)</span>
          </a>
        <?php endif; ?>
      <?php endif; ?>

      <a class="ws-nav__link <?= $activeNav === 'settings' ? 'is-active' : '' ?>" href="<?= h($appUrl . '/index.php?action=settings&tab=' . ($isAdmin ? 'site' : 'account')) ?>">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"><circle cx="12" cy="12" r="3"/><path d="M19.4 15a1.65 1.65 0 0 0 .33 1.82l.06.06a2 2 0 1 1-2.83 2.83l-.06-.06a1.65 1.65 0 0 0-1.82-.33 1.65 1.65 0 0 0-1 1.51V21a2 2 0 0 1-4 0v-.09A1.65 1.65 0 0 0 9 19.4a1.65 1.65 0 0 0-1.82.33l-.06.06a2 2 0 1 1-2.83-2.83l.06-.06a1.65 1.65 0 0 0 .33-1.82 1.65 1.65 0 0 0-1.51-1H3a2 2 0 0 1 0-4h.09A1.65 1.65 0 0 0 4.6 9a1.65 1.65 0 0 0-.33-1.82l-.06-.06a2 2 0 1 1 2.83-2.83l.06.06a1.65 1.65 0 0 0 1.82.33H9a1.65 1.65 0 0 0 1-1.51V3a2 2 0 0 1 4 0v.09a1.65 1.65 0 0 0 1 1.51 1.65 1.65 0 0 0 1.82-.33l.06-.06a2 2 0 1 1 2.83 2.83l-.06.06a1.65 1.65 0 0 0-.33 1.82V9c.26.6.85 1 1.51 1H21a2 2 0 0 1 0 4h-.09a1.65 1.65 0 0 0-1.51 1z"/></svg>
        <span>Settings</span>
      </a>

      <?php if ($pluginNav !== []): ?>
        <div class="ws-nav__section">Plugins</div>
        <?php foreach ($pluginNav as $p): ?>
          <?php if (($p['auth'] ?? 'admin') === 'admin' && !$isAdmin) continue; ?>
          <?php $pKey = 'plugin:' . $p['plugin'] . ':' . $p['slug']; ?>
          <a class="ws-nav__link <?= $activeNav === $pKey ? 'is-active' : '' ?>" href="<?= h($appUrl . '/index.php?action=plugin-page&plugin=' . rawurlencode((string) $p['plugin']) . '&page=' . rawurlencode((string) $p['slug'])) ?>">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"><rect x="3" y="3" width="7" height="7" rx="1"/><rect x="14" y="3" width="7" height="7" rx="1"/><rect x="14" y="14" width="7" height="7" rx="1"/><rect x="3" y="14" width="7" height="7" rx="1"/></svg>
            <span><?= h((string) $p['label']) ?></span>
          </a>
        <?php endforeach; ?>
      <?php endif; ?>
    </nav>

    <div class="ws-sidebar__foot">
      <a class="ws-sidebar__site-link" href="<?= h($siteUrl) ?>" target="_blank" rel="noopener">
        <span>Open live site</span>
        <span aria-hidden="true">↗</span>
      </a>
      <?php if (is_array($user)): ?>
        <div class="ws-sidebar__user">
          <div class="ws-sidebar__user-meta">
            <span class="ws-sidebar__user-name"><?= h((string) $user['username']) ?></span>
            <span class="ws-sidebar__user-role"><?= h((string) $user['role']) ?></span>
          </div>
          <div class="ws-sidebar__foot-btns">
            <form method="post" action="<?= h($appUrl . '/index.php?action=toggle-studio-theme') ?>">
              <?= $csrfField ?>
              <input type="hidden" name="back" value="<?= h($activeNav === 'pages' ? 'pages' : ($activeNav === 'import' ? 'import' : ($activeNav === 'themes' ? 'themes' : ($activeNav === 'tools' ? 'tools' : ($activeNav === 'media' ? 'media' : 'settings'))))) ?>">
              <button type="submit" class="ws-side-icon-btn" title="Switch Studio Light/Dark theme"><?= $studioTheme === 'dark' ? '☀' : '☾' ?></button>
            </form>
            <form method="post" action="<?= h($appUrl . '/index.php?action=logout') ?>">
              <?= $csrfField ?>
              <button type="submit" class="ws-side-icon-btn" title="Sign out">Out</button>
            </form>
          </div>
        </div>
      <?php endif; ?>
    </div>
  </aside>

  <div class="ws-main">
    <header class="ws-topbar">
      <div class="ws-topbar__left">
        <button type="button" class="ws-mobile-menu-btn" id="ws-mobile-menu" aria-label="Toggle menu">☰</button>
        <h1 class="ws-topbar__title"><?= h(preg_replace('/\s*—\s*WYSite$/', '', (string) ($data['title'] ?? 'WYSite')) ?? 'WYSite') ?></h1>
      </div>
      <div class="ws-topbar__actions">
        <?= (string) ($data['header_actions'] ?? '') ?>
      </div>
    </header>

    <main class="ws-content">
      <?php if ($flashes !== []): ?>
        <div class="ws-flash-stack" role="status">
          <?php foreach ($flashes as $f): ?>
            <div class="ws-flash ws-flash--<?= h((string) ($f['type'] ?? 'info')) ?>">
              <span><?= h((string) ($f['message'] ?? '')) ?></span>
            </div>
          <?php endforeach; ?>
        </div>
      <?php endif; ?>

      <?= (string) ($data['content'] ?? '') ?>
    </main>
  </div>
</div>

<!-- Shared accessible confirmation modal -->
<dialog class="ws-dialog" id="ws-confirm-dialog">
  <div class="ws-dialog__head">
    <h2>Confirm Action</h2>
    <button type="button" class="ws-btn ws-btn--ghost ws-btn--sm" data-ws-close-dialog>✕</button>
  </div>
  <div class="ws-dialog__body">
    <p id="ws-confirm-message" style="margin:0;"></p>
  </div>
  <div class="ws-dialog__foot">
    <button type="button" class="ws-btn" data-ws-close-dialog>Cancel</button>
    <button type="button" class="ws-btn ws-btn--danger" id="ws-confirm-ok">Confirm</button>
  </div>
</dialog>
</body>
</html>
