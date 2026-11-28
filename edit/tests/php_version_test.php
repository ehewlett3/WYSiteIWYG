<?php
declare(strict_types=1);

use function WYSiteIWYG\Tests\assert_true;
use function WYSiteIWYG\Tests\test;

test('UPD-2: every entry point checks the PHP version before it loads code that needs 8.2', function (): void {
    $edit = dirname(__DIR__);
    foreach (['index.php', 'public.php', 'cli.php'] as $entry) {
        $code = (string) file_get_contents($edit . '/' . $entry);
        $check = strpos($code, "require __DIR__ . '/src/php-version.php';");
        $bootstrap = strpos($code, "require __DIR__ . '/bootstrap.php';");
        assert_true($check !== false && $bootstrap !== false && $check < $bootstrap, 'edit/' . $entry . ' must require src/php-version.php before bootstrap.php');
    }
    // The CI job "old-php" runs these entry points on PHP 7.4 and 8.1 and expects the message.
    assert_true(str_contains((string) file_get_contents($edit . '/src/php-version.php'), 'PHP_VERSION_ID < 80200'));
});
