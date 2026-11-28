<?php
declare(strict_types=1);

// Settings (UI-1): one page with a tab per area. Included by render_dashboard_view()
// with the dashboard variables in scope; $tab picks the tab (views/settings/<tab>.php).
if (!isset($appUrl, $user)) {
    http_response_code(404);
    exit;
}

use function WYSiteIWYG\h;

$settingsTabs = [
    'site' => 'Site',
    'users' => 'Users',
    'ai' => 'AI',
    'plugins' => 'Plugins',
    'system' => 'System status',
    'backups' => 'Backups',
    'updates' => 'Updates',
    'activity' => 'Activity',
];
$tab = isset($tab) && isset($settingsTabs[$tab]) ? $tab : 'site';
?>
<main class="wysite-dashboard">
  <nav class="wysite-page-nav wysite-tabs" aria-label="Settings sections">
    <?php foreach ($settingsTabs as $tabId => $tabLabel): ?>
      <a href="<?= h($appUrl) ?>/index.php?action=settings&amp;tab=<?= h($tabId) ?>" class="wysite-tabs__link<?= $tabId === $tab ? ' is-active' : '' ?>"<?= $tabId === $tab ? ' aria-current="page"' : '' ?>><?= h($tabLabel) ?></a>
    <?php endforeach; ?>
  </nav>
  <h2 class="wysite-visually-hidden"><?= h($settingsTabs[$tab]) ?></h2>
  <?php include __DIR__ . '/settings/' . $tab . '.php'; ?>
</main>
