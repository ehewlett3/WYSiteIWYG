<?php
declare(strict_types=1);

// Look option: copy another site's look.
// HOOK (THM-4): replace this file with the one-step "copy a site's look" form.
use function WYSiteIWYG\h;
?>
<p class="wysite-muted">Take the menu, header and styles of a different site. Today this is done on the Themes page under Advanced: fetch a page from that site, pick its menu and content regions, and save them as templates.</p>
<p><a class="wysite-button wysite-button--ghost" href="<?= h($appUrl) ?>/index.php?action=themes#advanced">Open Themes → Advanced</a></p>
