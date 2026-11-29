<?php
declare(strict_types=1);

// Settings tab (UI-1): System status. Included by views/settings.php with the dashboard variables in scope.
if (!isset($appUrl, $user)) {
    http_response_code(404);
    exit;
}

use WYSiteIWYG\Csrf;
use function WYSiteIWYG\h;

  $systemRows = $systemCheck->run();
  if (!empty($_GET['http']) && $app['siteOrigin'] !== '') {
      // Only the older "Flat files" URL style relies on rewrite rules to serve about.html at /about/.
      $flat = null;
      foreach ($generator->cleanFlatUrls() ? $repository->listPages() : [] as $candidatePage) {
          if (empty($candidatePage['redirect']) && preg_match('/\.html?$/i', $candidatePage['path']) === 1 && preg_match('#(^|/)index\.html?$#i', $candidatePage['path']) !== 1) {
              $flat = $candidatePage['path'];
              break;
          }
      }
      $probeRows = $systemCheck->probe($app['siteOrigin'] . $siteBaseUrl, $flat);
      \WYSiteIWYG\SiteType::recordStorageProbe($app['editPath'], $probeRows);
      $systemRows = array_merge($systemRows, $probeRows);
  }
?>
<section class="wysite-panel" id="manager-system">
  <div class="wysite-panel__heading">
    <div>
      <p class="wysite-kicker">System status</p>
      <h3><?= \WYSiteIWYG\SystemCheck::hasFailures($systemRows) ? 'Problems need attention' : 'Server ready' ?></h3>
    </div>
    <a class="wysite-button wysite-button--ghost" href="<?= h($appUrl) ?>/index.php?action=settings&amp;tab=system&amp;http=1">Run HTTP checks</a>
  </div>
  <details<?= \WYSiteIWYG\SystemCheck::hasFailures($systemRows) || !empty($_GET['http']) ? ' open' : '' ?>>
    <summary>Details</summary>
    <?= render_system_rows($systemRows) ?>
  </details>
</section>

