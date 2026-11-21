<?php
declare(strict_types=1);

/**
 * THM-6: a theme on the site's own home page, a page, a post and the blog index
 * side by side (iframes of the existing preview action). Expects $fourUpTheme (a
 * theme id) plus the dashboard variables. A kind the site does not have is skipped.
 */
if (!isset($appUrl, $fourUpTheme, $repository)) {
    http_response_code(404);
    exit;
}

use WYSiteIWYG\ThemePreview;
use function WYSiteIWYG\h;

$fourUpPages = ThemePreview::pick($repository->listPages());
$fourUpName = (string) ($themes->getTheme($fourUpTheme)['name'] ?? $fourUpTheme);
?>
<section class="wysite-fourup" aria-label="<?= h($fourUpName) ?> on your pages">
  <h4><?= h($fourUpName) ?> on your pages</h4>
  <?php if ($fourUpPages === []): ?>
    <p class="wysite-muted">There are no pages to preview yet.</p>
  <?php else: ?>
    <div class="wysite-fourup__grid">
      <?php foreach ($fourUpPages as $fourUpPage): ?>
        <?php $fourUpUrl = $appUrl . '/index.php?action=preview&theme=' . rawurlencode($fourUpTheme) . '&path=' . rawurlencode($fourUpPage['path']); ?>
        <figure class="wysite-fourup__item">
          <figcaption><a href="<?= h($fourUpUrl) ?>" target="_blank" rel="noopener"><?= h($fourUpPage['label']) ?></a> <span class="wysite-muted"><code><?= h($fourUpPage['path']) ?></code></span></figcaption>
          <iframe class="wysite-fourup__frame" loading="lazy" sandbox="allow-same-origin" title="<?= h($fourUpPage['label'] . ' preview of ' . $fourUpName) ?>" src="<?= h($fourUpUrl) ?>"></iframe>
        </figure>
      <?php endforeach; ?>
    </div>
  <?php endif; ?>
</section>
