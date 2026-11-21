<?php
declare(strict_types=1);

/**
 * THM-5: on the card of an AI-designed theme: a feedback box ("the same, but with a darker
 * header") that writes the model's reply as a new version of the same theme, and the earlier
 * versions with a one-click revert. Expects $theme (the card's theme), $ai, $themes.
 */
if (!isset($appUrl, $theme, $ai, $themes)) {
    http_response_code(404);
    exit;
}

use WYSiteIWYG\Csrf;
use function WYSiteIWYG\h;

$reviseVersions = $themes->versions($theme['id']);
?>
<details class="wysite-theme-revise">
  <summary>Revise with AI<?= $reviseVersions !== [] ? ' (' . count($reviseVersions) . ' earlier version' . (count($reviseVersions) === 1 ? '' : 's') . ')' : '' ?></summary>
  <?php if ($ai->isConfigured('theme')): ?>
  <form method="post" action="<?= h($appUrl) ?>/index.php?action=ai-generate-theme" class="wysite-form" data-wysite-job="ai-theme">
    <input type="hidden" name="csrf_token" value="<?= h(Csrf::token()) ?>">
    <input type="hidden" name="mode" value="revise">
    <input type="hidden" name="theme" value="<?= h($theme['id']) ?>">
    <label>
      <span>What should change?</span>
      <textarea name="feedback" rows="3" maxlength="4000" required placeholder="e.g. The same, but with a darker header and larger headings."></textarea>
    </label>
    <button class="wysite-button wysite-button--ghost" type="submit">Revise theme</button>
    <?php include __DIR__ . '/job-progress.php'; ?>
  </form>
  <?php else: ?>
  <p class="wysite-muted"><a href="<?= h($appUrl) ?>/index.php?action=settings&amp;tab=ai">Set up AI assistance</a> to revise this theme.</p>
  <?php endif; ?>
  <?php if ($reviseVersions !== []): ?>
  <ul class="wysite-theme-versions">
    <?php foreach ($reviseVersions as $version): ?>
      <li>
        Version <?= (int) $version['n'] ?> <span class="wysite-muted"><?= h($version['created_at']) ?><?= $version['note'] !== '' ? ' · ' . h($version['note']) : '' ?></span>
        <form method="post" action="<?= h($appUrl) ?>/index.php?action=ai-theme-revert" class="wysite-inline-form" data-wysite-confirm="Go back to version <?= (int) $version['n'] ?>? The current design is kept as a new version.">
          <input type="hidden" name="csrf_token" value="<?= h(Csrf::token()) ?>">
          <input type="hidden" name="theme" value="<?= h($theme['id']) ?>">
          <input type="hidden" name="version" value="<?= (int) $version['n'] ?>">
          <button class="wysite-button wysite-button--ghost" type="submit">Revert to this</button>
        </form>
      </li>
    <?php endforeach; ?>
  </ul>
  <?php endif; ?>
</details>
