<?php
declare(strict_types=1);

// Step header (UI-1): all six steps with their computed state; the open one carries aria-current.
if (!isset($appUrl, $steps, $step)) {
    http_response_code(404);
    exit;
}

use function WYSiteIWYG\h;
?>
<nav class="wysite-steps" aria-label="Migration steps">
  <ol class="wysite-steps__list">
    <?php foreach ($steps as $item): ?>
      <li class="wysite-steps__item<?= $item['done'] ? ' is-done' : '' ?><?= $item['number'] === $step ? ' is-current' : '' ?>">
        <a href="<?= h($appUrl) ?>/index.php?action=migrate&amp;step=<?= (int) $item['number'] ?>"<?= $item['number'] === $step ? ' aria-current="step"' : '' ?>>
          <span class="wysite-steps__number"><?= (int) $item['number'] ?></span>
          <span class="wysite-steps__title"><?= h($item['title']) ?></span>
          <span class="wysite-steps__state"><?= $item['done'] ? 'Done' : 'To do' ?> <span class="wysite-muted">· <?= h($item['summary']) ?></span></span>
        </a>
      </li>
    <?php endforeach; ?>
  </ol>
</nav>
