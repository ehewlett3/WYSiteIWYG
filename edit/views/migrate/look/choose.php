<?php
declare(strict_types=1);

// The "use this look" button every option shares. Expects $lookId and the dashboard variables.
use WYSiteIWYG\Csrf;
use function WYSiteIWYG\h;
?>
<form method="post" action="<?= h($appUrl) ?>/index.php?action=migrate-save" class="wysite-inline-form">
  <input type="hidden" name="csrf_token" value="<?= h(Csrf::token()) ?>">
  <input type="hidden" name="what" value="look">
  <input type="hidden" name="look" value="<?= h($lookId) ?>">
  <button class="wysite-button<?= $migration['look'] === $lookId ? ' wysite-button--ghost' : '' ?>" type="submit"><?= $migration['look'] === $lookId ? 'Keep this look and continue' : 'Use this look' ?></button>
</form>
