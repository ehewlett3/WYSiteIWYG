<?php
declare(strict_types=1);

// IMP-3: clean-up of imported files no page, stylesheet, template, setting or plugin
// refers to any more (the same panel Tools shows). Included by step-6.php.
if (isset($app['importCleanup'], $appUrl)) {
    include dirname(__DIR__, 2) . '/partials/import-cleanup.php';
}
