<?php
declare(strict_types=1);

/**
 * Manual IMP-8 speed check (not part of the default run):
 *   php edit/tests/manual/import_speed.php [delay_ms=100]
 * Imports the fake WordPress fixture from a local server that waits delay_ms per
 * response, once sequentially and once with parallel downloads, and prints the times.
 */

if (PHP_SAPI !== 'cli') {
    exit;
}
define('WYSITE_TEST_HARNESS', true);
error_reporting(E_ALL);
$editPath = dirname(__DIR__, 2);
require_once $editPath . '/src/vendor/autoload.php';
foreach (glob($editPath . '/src/*.php') ?: [] as $file) {
    require_once $file;
}
require_once $editPath . '/src/Plugins/autoload.php';
require_once $editPath . '/tests/lib.php';
require_once $editPath . '/tests/fixtures/fake_wordpress.php';
require_once $editPath . '/tests/fixtures/wp_server_control.php';

use function WYSiteIWYG\Tests\crawl_fixture_site;
use function WYSiteIWYG\Tests\start_fixture_server;
use function WYSiteIWYG\Tests\stop_fixture_server;

$delay = (int) ($argv[1] ?? 100);
$server = start_fixture_server([], $delay);
if ($server === null) {
    fwrite(STDERR, "Could not start the fixture server.\n");
    exit(1);
}
try {
    $sequential = crawl_fixture_site($server['url'], false);
    $parallel = crawl_fixture_site($server['url'], true);
} finally {
    stop_fixture_server($server);
}
printf("delay %d ms: sequential %.2fs, parallel %.2fs, speed-up %.1fx, identical output: %s\n", $delay, $sequential['seconds'], $parallel['seconds'], $sequential['seconds'] / max(0.001, $parallel['seconds']), $sequential['files'] === $parallel['files'] ? 'yes' : 'NO');
exit($sequential['files'] === $parallel['files'] ? 0 : 1);
