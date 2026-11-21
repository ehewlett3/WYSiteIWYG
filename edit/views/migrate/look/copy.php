<?php
declare(strict_types=1);

// Look option: copy another site's look in one step (THM-4). The same form is on the Themes page.
$copyReturn = 'migrate';
?>
<p class="wysite-muted">Give the address of a site whose look you like. The menu, header and styles are read from it and built into a new theme; preview it below, then apply it from the Themes page and come back for the convert step.</p>
<?php include dirname(__DIR__, 2) . '/partials/theme-copy.php'; ?>
