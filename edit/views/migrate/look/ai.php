<?php
declare(strict_types=1);

// Look option: design with AI.
// HOOK (THM-5): replace this file with the brief form and the "revise" loop.
use function WYSiteIWYG\h;

$aiThemeReady = $ai->isConfigured('theme');
?>
<?php if ($aiThemeReady): ?>
  <p class="wysite-muted">Describe the look you want, or name sites to imitate, and the assistant designs a complete theme for you to preview. The form is on the Themes page under Advanced.</p>
  <p><a class="wysite-button wysite-button--ghost" href="<?= h($appUrl) ?>/index.php?action=themes#design-with-ai">Open the AI designer</a></p>
<?php else: ?>
  <p class="wysite-muted">A model can design a theme from a description. It needs an API key first.</p>
  <p><a class="wysite-button wysite-button--ghost" href="<?= h($appUrl) ?>/index.php?action=settings&amp;tab=ai">Set up AI in Settings</a></p>
<?php endif; ?>
