<?php
declare(strict_types=1);

// Migrate step 4: pick the look. One partial per option under look/, so THM-4 (copy another
// site's look in one step), THM-5 (design and revise with AI) and THM-6 (the four-up preview)
// can each replace their own file without touching this one. Today each option explains itself
// and links to the page that already does the work.
if (!isset($appUrl, $user, $migration)) {
    http_response_code(404);
    exit;
}

use function WYSiteIWYG\h;

$lookOptions = [
    'original' => ['title' => 'Keep the original look', 'partial' => 'original.php'],
    'copy' => ['title' => 'Copy another site\'s look', 'partial' => 'copy.php'],
    'ai' => ['title' => 'Design a look with AI', 'partial' => 'ai.php'],
    'builtin' => ['title' => 'Use a built-in theme', 'partial' => 'builtin.php'],
];
?>
<section class="wysite-panel" aria-labelledby="migrate-step-title">
  <div class="wysite-panel__heading">
    <div>
      <p class="wysite-kicker">Step 4 of 6</p>
      <h2 id="migrate-step-title">Look: how should the site look?</h2>
    </div>
  </div>
  <p class="wysite-muted">Pick one. Nothing is rewritten yet: the next step converts the pages and applies the look in one job, with a backup first.<?= $migration['look'] !== '' ? ' Your current choice is marked.' : '' ?></p>
  <div class="wysite-grid">
    <?php foreach ($lookOptions as $lookId => $option): ?>
      <article class="wysite-panel wysite-look-option<?= $migration['look'] === $lookId ? ' is-chosen' : '' ?>" id="look-<?= h($lookId) ?>" aria-labelledby="look-<?= h($lookId) ?>-title">
        <h3 id="look-<?= h($lookId) ?>-title"><?= h($option['title']) ?><?= $migration['look'] === $lookId ? ' <span class="wysite-theme-chip">Chosen</span>' : '' ?></h3>
        <?php include __DIR__ . '/look/' . $option['partial']; ?>
        <?php include __DIR__ . '/look/choose.php'; ?>
      </article>
    <?php endforeach; ?>
  </div>
  <?php include __DIR__ . '/hooks/look-preview.php'; /* THM-6: four-up preview of the chosen look */ ?>
  <div class="wysite-hero-actions">
    <a class="wysite-button wysite-button--ghost" href="<?= h($appUrl) ?>/index.php?action=migrate&amp;step=3">Back</a>
    <a class="wysite-button wysite-button--ghost" href="<?= h($appUrl) ?>/index.php?action=migrate&amp;step=5">Skip to convert</a>
  </div>
</section>
