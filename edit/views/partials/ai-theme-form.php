<?php
declare(strict_types=1);

/**
 * THM-5: the "design a theme with AI" form. Submits as the ai-theme job (dashboard.js shows
 * progress and polls); a plain POST still works. Used by the Themes page (Advanced) and
 * Migrate step 4. Expects $ai and the dashboard variables.
 */
if (!isset($appUrl, $ai)) {
    http_response_code(404);
    exit;
}

use WYSiteIWYG\Csrf;
use function WYSiteIWYG\h;
?>
<?php if (!$ai->isConfigured('theme')): ?>
  <p class="wysite-muted">Describe the look you want, or point at sites to imitate, and a model designs a complete theme: stylesheet, page template, and optionally a home page. <a href="<?= h($appUrl) ?>/index.php?action=settings&amp;tab=ai">Set up AI assistance</a> to use it.</p>
<?php else: ?>
  <p class="wysite-muted">Uses <code><?= h($ai->modelFor('theme')) ?></code>. The designer is told what your site contains (its content styles, menu shape, whether it has a logo and one real paragraph of content), so the theme fits it. The new theme becomes the build target but isn't applied: preview it first. Sample sites are read for their layout and CSS only. It runs in the background and can take a few minutes.</p>
  <form method="post" action="<?= h($appUrl) ?>/index.php?action=ai-generate-theme" class="wysite-form" enctype="multipart/form-data" data-wysite-job="ai-theme">
    <input type="hidden" name="csrf_token" value="<?= h(Csrf::token()) ?>">
    <input type="hidden" name="mode" value="generate">
    <label>
      <span>Theme name</span>
      <input type="text" name="name" required maxlength="80" placeholder="e.g. Harbour Light">
    </label>
    <label>
      <span>Describe the look <em>(optional if you give samples or restyle your site)</em></span>
      <textarea name="brief" rows="4" maxlength="4000" placeholder="e.g. Calm and welcoming for a small parish: warm off-white background, deep navy and gold accents, a classic serif for headings, generous spacing, and a centred logo above the menu."></textarea>
    </label>
    <label class="wysite-checkbox">
      <input type="checkbox" name="restyle" value="1">
      <span>Restyle my current site: use its own layout and styles as the starting point</span>
    </label>
    <label>
      <span>Make it look like these sites <em>(optional; up to 4 URLs, one per line)</em></span>
      <textarea name="sample_urls" rows="2" placeholder="https://example.org/"></textarea>
    </label>
    <label>
      <span>Screenshots to follow <em>(optional; up to 3 PNG, JPEG, GIF, or WebP images, 3.5 MB each)</em></span>
      <input type="file" name="screenshots[]" accept="image/png,image/jpeg,image/gif,image/webp" multiple>
    </label>
    <label class="wysite-checkbox">
      <input type="checkbox" name="with_home" value="1">
      <span>Also design a distinct home page</span>
    </label>
    <button class="wysite-button" type="submit">Design theme</button>
    <?php include __DIR__ . '/job-progress.php'; ?>
  </form>
<?php endif; ?>
