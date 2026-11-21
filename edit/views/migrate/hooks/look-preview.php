<?php
declare(strict_types=1);

// THM-6: the four-up preview (home, a page, a post, the blog index) of a theme on this site's
// own pages, included by step-4.php after the options. Shows the theme just copied, else the
// one picked here, else the current theme.
use function WYSiteIWYG\h;

$previewIds = array_column($availableThemes, 'id');
$wanted = '';
foreach (['copied', 'preview'] as $param) {
    $candidate = (string) ($_GET[$param] ?? '');
    if ($wanted === '' && in_array($candidate, $previewIds, true)) {
        $wanted = $candidate;
    }
}
$fourUpTheme = $wanted !== '' ? $wanted : (string) $currentTheme['id'];
?>
<section class="wysite-panel" id="look-preview">
  <form method="get" action="<?= h($appUrl) ?>/index.php" class="wysite-inline-form">
    <input type="hidden" name="action" value="migrate">
    <input type="hidden" name="step" value="4">
    <label><span>Preview theme</span>
      <select name="preview" class="wysite-theme-select" aria-label="Theme to preview">
        <?php foreach ($availableThemes as $previewTheme): ?>
          <option value="<?= h($previewTheme['id']) ?>"<?= $previewTheme['id'] === $fourUpTheme ? ' selected' : '' ?>><?= h($previewTheme['name']) ?></option>
        <?php endforeach; ?>
      </select>
    </label>
    <button class="wysite-button wysite-button--ghost" type="submit">Show on my pages</button>
  </form>
  <?php include dirname(__DIR__, 2) . '/partials/theme-fourup.php'; ?>
</section>
