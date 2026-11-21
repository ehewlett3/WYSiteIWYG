<?php
declare(strict_types=1);

// IMP-9: warn when the server would keep answering the home page with WordPress's
// index.php instead of the new index.html. Included by step-6.php in the go-live section.
if (isset($systemCheck, $rootPath)) {
    $wysitePrefersPhp = $systemCheck->directoryIndexPrefersPhp();
    $wysiteRootPhp = is_file($rootPath . '/index.php');
    if ($wysitePrefersPhp === true || ($wysitePrefersPhp === null && $wysiteRootPhp)) {
        echo '<div class="wysite-flash wysite-flash--error" role="alert"><p><strong>The home page may still be WordPress.</strong> '
            . ($wysitePrefersPhp === true
                ? 'This site\'s <code>.htaccess</code> lists <code>index.php</code> before <code>index.html</code> in <code>DirectoryIndex</code>.'
                : 'There is an <code>index.php</code> in the site folder, and most servers try it before <code>index.html</code>.')
            . ' Visitors to the site address would get WordPress. Put <code>DirectoryIndex index.html index.php</code> in the root <code>.htaccess</code> (Apache), or <code>index index.html index.php;</code> (nginx), or move WordPress\'s <code>index.php</code> aside when you are ready to switch.</p></div>';
    }
}
