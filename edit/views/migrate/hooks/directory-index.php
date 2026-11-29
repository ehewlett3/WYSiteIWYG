<?php
declare(strict_types=1);

// IMP-9: warn when the server would keep answering the home page with WordPress's
// index.php instead of the new index.html, and offer to switch it (a directory-index block in
// the root .htaccess). Included by step-6.php in the go-live section.

use function WYSiteIWYG\h;

if (isset($systemCheck, $rootPath, $generator)) {
    $wysitePrefersPhp = $systemCheck->directoryIndexPrefersPhp();
    $wysiteRootPhp = is_file($rootPath . '/index.php');
    if ($wysiteRootPhp && is_file($rootPath . '/index.html') && ($wysitePrefersPhp === true || $wysitePrefersPhp === null)) {
        // Our block already puts index.html first: a DirectoryIndex line of the owner's own, further down, wins.
        $wysiteOverridden = $generator->directoryIndexWentLive();
        echo '<div class="wysite-flash wysite-flash--error" role="alert"><p><strong>The home page may still be WordPress.</strong> '
            . ($wysiteOverridden
                ? 'WYSiteIWYG\'s block in the root <code>.htaccess</code> puts <code>index.html</code> first, but a <code>DirectoryIndex</code> line of your own further down lists <code>index.php</code> first and wins. Remove or change that line.'
                : ($wysitePrefersPhp === true
                    ? 'This site\'s <code>.htaccess</code> lists <code>index.php</code> before <code>index.html</code> in <code>DirectoryIndex</code>.'
                    : 'There is an <code>index.php</code> in the site folder, and many servers try it before <code>index.html</code>.')
                  . ' Visitors to the site address get WordPress until you switch. On Apache, the button below writes <code>DirectoryIndex index.html index.php</code> into the root <code>.htaccess</code> (it is undone at once if the server refuses it). On nginx, put <code>index index.html index.php;</code> in the server block, or move WordPress\'s <code>index.php</code> aside.')
            . '</p></div>';
        if (!$wysiteOverridden) {
            echo '<form method="post" action="' . h($appUrl) . '/index.php?action=migrate-save" class="wysite-inline-form" data-wysite-confirm="Open the new site at the site address instead of WordPress? WordPress\'s files stay where they are; you can switch back by removing the directory-index block from the root .htaccess.">'
                . '<input type="hidden" name="csrf_token" value="' . h(\WYSiteIWYG\Csrf::token()) . '">'
                . '<input type="hidden" name="what" value="serve-index-html">'
                . '<button class="wysite-button" type="submit">Serve the new home page</button></form>';
        }
    }
}
