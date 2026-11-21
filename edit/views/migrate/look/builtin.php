<?php
declare(strict_types=1);

// Look option: a built-in theme. Preview and Apply live on the Themes page; applying
// there rewrites the pages (a job with a backup), after which step 5 converts the imported
// pages through that theme.
use function WYSiteIWYG\h;
?>
<p class="wysite-muted">Preview the installed themes and apply one. The current theme is <strong><?= h($currentTheme['name']) ?></strong>. After you apply a theme, come back here; the convert step uses it and cleans up the old page-builder markup.</p>
<p><a class="wysite-button wysite-button--ghost" href="<?= h($appUrl) ?>/index.php?action=themes">Open Themes</a></p>
