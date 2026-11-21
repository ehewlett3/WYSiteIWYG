<?php
declare(strict_types=1);

/**
 * THM-4: "Copy a site's look". One form (URL, theme name, rights confirmation) and,
 * after a copy, the result: the pages that were read, the four-up preview on this
 * site's own pages, and a manual-designer link for each region that scored below
 * 0.75. Used by the Themes page and Migrate step 4. Expects $copyReturn
 * ('themes' or 'migrate') and the dashboard variables.
 */
if (!isset($appUrl, $user, $copyReturn)) {
    http_response_code(404);
    exit;
}

use WYSiteIWYG\Csrf;
use function WYSiteIWYG\h;

$copiedId = preg_match('/^[a-z0-9-]+$/', (string) ($_GET['copied'] ?? '')) === 1 ? (string) $_GET['copied'] : '';
$copiedTheme = null;
foreach ($copiedId !== '' ? $themes->listThemes() : [] as $candidateTheme) {
    if ($candidateTheme['id'] === $copiedId) {
        $copiedTheme = $candidateTheme;
    }
}
?>
<?php if (!$user['is_admin']): ?>
  <p class="wysite-muted">Only an administrator can copy another site's look.</p>
<?php else: ?>
  <form method="post" action="<?= h($appUrl) ?>/index.php?action=theme-copy" class="wysite-form">
    <input type="hidden" name="csrf_token" value="<?= h(Csrf::token()) ?>">
    <input type="hidden" name="return" value="<?= h($copyReturn) ?>">
    <label>
      <span>Address of a page on the site whose look you want</span>
      <input type="url" name="url" required placeholder="https://example.com/">
    </label>
    <label>
      <span>Theme name</span>
      <input type="text" name="name" required maxlength="80" placeholder="e.g. Parish look">
    </label>
    <label class="wysite-checkbox">
      <input type="checkbox" name="rights_confirmed" value="1" required>
      <span>I have the right to reuse this site's design and assets.</span>
    </label>
    <p class="wysite-muted">WYSite reads that page and up to four more from the same site (a post, the blog and a deeper page), works out the menu and content areas, and builds a theme from them. The theme is self-contained and does not change your site until you apply it.</p>
    <button class="wysite-button" type="submit">Copy this look</button>
  </form>

  <?php if ($copiedTheme !== null): ?>
    <?php $report = (array) (($themes->meta($copiedId)['copy_report'] ?? [])); $weak = (array) ($report['weak'] ?? []); ?>
    <div class="wysite-copy-result" id="copied">
      <p class="wysite-flash wysite-flash--success">Built the <strong><?= h($copiedTheme['name']) ?></strong> theme from <?= h((string) ($report['source'] ?? 'that site')) ?> (<?= count((array) ($report['pages'] ?? [])) ?> layout(s)). Preview it below, then apply it from the Themes page.</p>
      <?php if ($weak !== []): ?>
        <p>The analysis was unsure about these areas. Pick them by hand; the designer opens with that area selected.</p>
        <ul class="wysite-copy-weak">
          <?php foreach ($weak as $region): ?>
            <li>
              <?= h(kind_label((string) $region['kind'])) ?>: <code><?= h((string) $region['role']) ?></code>
              <form method="post" action="<?= h($appUrl) ?>/index.php?action=theme-copy-fix" class="wysite-inline-form">
                <input type="hidden" name="csrf_token" value="<?= h(Csrf::token()) ?>">
                <input type="hidden" name="theme" value="<?= h($copiedId) ?>">
                <input type="hidden" name="kind" value="<?= h((string) $region['kind']) ?>">
                <input type="hidden" name="role" value="<?= h((string) $region['role']) ?>">
                <input type="hidden" name="url" value="<?= h((string) $region['url']) ?>">
                <button class="wysite-button wysite-button--ghost" type="submit">Pick it in the designer</button>
              </form>
            </li>
          <?php endforeach; ?>
        </ul>
      <?php endif; ?>
      <?php if ($copyReturn !== 'migrate'): /* Migrate step 4 shows the four-up below the options */ ?>
        <?php $fourUpTheme = $copiedId; include __DIR__ . '/theme-fourup.php'; ?>
      <?php endif; ?>
    </div>
  <?php endif; ?>
<?php endif; ?>
