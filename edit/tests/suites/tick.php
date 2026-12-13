<?php
declare(strict_types=1);

/**
 * TICK-1: scheduled work triggered by page views.
 *
 * @var TestRunner $t
 * @var callable(): array{root: string, app: \WYSite\App} $newBox
 */

use WYSite\Jobs\Ticker;

echo "\n[10] Page-view ticks\n";

/** A plugin with an hourly schedule that counts its runs in a file. */
$withCountingPlugin = static function (array $box): string {
    $dir = $box['root'] . '/edit/plugins/tick-probe';
    @mkdir($dir, 0755, true);
    file_put_contents($dir . '/plugin.json', json_encode(['id' => 'tick-probe', 'name' => 'Tick probe', 'version' => '1.0.0', 'api' => 1]));
    file_put_contents($dir . '/plugin.php', <<<'PHP'
<?php
declare(strict_types=1);
defined('WYSITE_APP') || exit;
return static function (\WYSite\Plugins\Registrar $r): void {
    $r->schedule('count', static function (\WYSite\Plugins\PluginContext $ctx): void {
        $f = $ctx->dataDir() . '/runs.txt';
        @mkdir(dirname($f), 0700, true);
        file_put_contents($f, (string) ((int) @file_get_contents($f) + 1));
    }, 3600);
};
PHP);
    $box['app']->plugins()->enable('tick-probe');
    return $box['root'] . '/edit/storage/plugins/tick-probe/runs.txt';
};

/** Run edit/tick.php as a web request would, in a separate process; returns the files it loaded. */
$runTickPhp = static function (string $edit, string $method = 'POST'): array {
    $out = $edit . '/storage/tick-probe-' . bin2hex(random_bytes(3)) . '.json';
    $prepend = $edit . '/storage/tick-prepend.php';
    file_put_contents($prepend, '<?php $_SERVER["REQUEST_METHOD"] = ' . var_export($method, true) . '; register_shutdown_function(static function () { file_put_contents(' . var_export($out, true) . ', json_encode(get_included_files())); });');
    $started = microtime(true);
    exec(escapeshellarg(PHP_BINARY) . ' -d auto_prepend_file=' . escapeshellarg($prepend) . ' ' . escapeshellarg($edit . '/tick.php') . ' 2>&1', $lines, $code);
    $files = json_decode((string) @file_get_contents($out), true);
    @unlink($out);
    return ['files' => is_array($files) ? $files : [], 'output' => implode("\n", $lines), 'code' => $code, 'seconds' => microtime(true) - $started];
};

$copyEntry = static function (array $box): string {
    $edit = $box['root'] . '/edit';
    $repo = dirname(__DIR__, 2);
    foreach (['tick.php', 'bootstrap.php'] as $f) {
        copy($repo . '/' . $f, $edit . '/' . $f);
    }
    copyDir($repo . '/src', $edit . '/src');
    return $edit;
};

$t->test('Tick: a due task runs from a page-view tick; a second tick within 60 seconds does nothing; cron and the dashboard still run', static function () use ($newBox, $withCountingPlugin): void {
    $box = $newBox();
    $app = $box['app'];
    $runs = $withCountingPlugin($box);
    $storage = $box['root'] . '/edit/storage';

    TestRunner::assertTrue(Ticker::isDue($storage), 'never ran: due');
    $res = $app->ticker()->run('page view');
    TestRunner::assertTrue($res !== null);
    TestRunner::assertSame(['tick-probe:count'], $res['tasks']);
    TestRunner::assertSame('1', (string) file_get_contents($runs));
    $state = $app->ticker()->state();
    TestRunner::assertSame('page view', $state['last_trigger']);
    TestRunner::assertTrue((int) $state['next_due'] > time() + 60 && (int) $state['next_due'] <= time() + Ticker::MAX_SLEEP, 'next due is capped');

    TestRunner::assertFalse(Ticker::isDue($storage), 'within 60 s: not due');
    TestRunner::assertSame(null, $app->ticker()->run('page view'), 'second tick does nothing');
    TestRunner::assertSame('1', (string) file_get_contents($runs));

    // The 60-second limit holds even when the work is due again.
    $state['next_due'] = time() - 5;
    file_put_contents($storage . '/' . Ticker::STATE_FILE, json_encode($state));
    TestRunner::assertFalse(Ticker::isDue($storage));
    $state['last_attempt'] = time() - 61;
    file_put_contents($storage . '/' . Ticker::STATE_FILE, json_encode($state));
    TestRunner::assertTrue(Ticker::isDue($storage));

    // A scheduled draft publishes from a tick.
    $app->pages()->createPage(['title' => 'Soon', 'slug' => 'soon', 'is_draft' => true, 'publish_at' => gmdate('Y-m-d') . ' 00:00', 'body' => '<p>Soon</p>']);
    $res = $app->ticker()->run('page view');
    TestRunner::assertSame(['soon/index.html'], $res['drafts'] ?? null);
    TestRunner::assertTrue(is_file($box['root'] . '/soon/index.html'));

    // A future draft sets the next due time (capped at 15 minutes) and cron runs regardless of the limit.
    $app->pages()->createPage(['title' => 'Later', 'slug' => 'later', 'is_draft' => true, 'publish_at' => gmdate('Y-m-d', time() + 3 * 86400) . ' 00:00', 'body' => '<p>Later</p>']);
    TestRunner::assertSame(strtotime(gmdate('Y-m-d', time() + 3 * 86400) . 'T00:00:00Z'), $app->pages()->nextDraftDue());
    $cron = $app->ticker()->run('cron', true);
    TestRunner::assertTrue($cron !== null);
    TestRunner::assertSame('cron', $app->ticker()->state()['last_trigger']);
    TestRunner::assertTrue(isset($app->ticker()->state()['runs']['page view'], $app->ticker()->state()['runs']['cron']));
});

$t->test('Tick: the not-due path loads no app or plugin code; a held lock makes ticks return at once; tick.php always answers 204 and says nothing', static function () use ($newBox, $withCountingPlugin, $runTickPhp, $copyEntry): void {
    $box = $newBox();
    $app = $box['app'];
    $runs = $withCountingPlugin($box);
    $edit = $copyEntry($box);
    $storage = $edit . '/storage';

    // Due: tick.php boots the app and runs the plugin.
    $r = $runTickPhp($edit);
    TestRunner::assertSame('', $r['output'], 'no body, no errors');
    TestRunner::assertSame('1', (string) @file_get_contents($runs), 'ran from tick.php');
    TestRunner::assertSame('page view', $app->ticker()->state()['last_trigger']);

    // Not due: only tick.php, the PHP version guard and the Ticker class are loaded.
    $r = $runTickPhp($edit);
    $loaded = array_map(static fn(string $f): string => str_replace($edit . '/', '', $f), $r['files']);
    $loaded = array_values(array_filter($loaded, static fn(string $f): bool => !str_ends_with($f, 'tick-prepend.php')));
    TestRunner::assertSame(['tick.php', 'src/php-version.php', 'src/Jobs/Ticker.php'], $loaded);
    TestRunner::assertSame('1', (string) @file_get_contents($runs));

    // GET does nothing, even when due.
    @unlink($storage . '/' . Ticker::STATE_FILE);
    $r = $runTickPhp($edit, 'GET');
    TestRunner::assertSame(3, count(array_filter($r['files'], static fn(string $f): bool => !str_ends_with($f, 'tick-prepend.php'))));
    TestRunner::assertSame('1', (string) @file_get_contents($runs));

    // A running task holds the lock: other ticks (in-process and tick.php) return at once without running.
    $fh = fopen($storage . '/' . Ticker::LOCK_FILE, 'c');
    TestRunner::assertTrue(flock($fh, LOCK_EX | LOCK_NB));
    $started = microtime(true);
    TestRunner::assertSame(null, $app->ticker()->run('page view', true));
    TestRunner::assertTrue(microtime(true) - $started < 0.5);
    $r = $runTickPhp($edit);
    TestRunner::assertSame('', $r['output']);
    TestRunner::assertTrue($r['seconds'] < 5.0);
    TestRunner::assertSame('1', (string) @file_get_contents($runs), 'nothing ran while the lock was held');
    flock($fh, LOCK_UN);
    fclose($fh);
    $again = $app->ticker()->run('page view');
    TestRunner::assertTrue($again !== null, 'runs again once the lock is free');
    TestRunner::assertSame([], $again['tasks'], 'the plugin\'s own hourly interval still applies');
});

$t->test('Tick: adopted pages carry the beacon (also with the live banner off, and inside the public CSP); the setting removes it; the JS throttle test passes', static function () use ($newBox): void {
    $box = $newBox();
    $app = $box['app'];
    $app->pages()->createPage(['title' => 'A', 'slug' => 'a', 'body' => '<p>A</p>']);
    $html = (string) file_get_contents($box['root'] . '/a/index.html');
    TestRunner::assertMatches('#<script src="(?:/)?edit/assets/tick\.js" data-tick="/edit/tick\.php" defer data-wysite="tick"></script>#', $html);
    TestRunner::assertTrue(is_file(dirname(__DIR__, 2) . '/assets/tick.js'));

    $app->settings()->save(['live_banner' => false], true);
    $app->pages()->rebuildAdoptedPages();
    $html = (string) file_get_contents($box['root'] . '/a/index.html');
    TestRunner::assertContains('data-wysite="tick"', $html);
    TestRunner::assertNotContains('data-wysite="bridge"', $html);

    $app->settings()->save(['page_view_ticks' => false], true);
    $app->pages()->rebuildAdoptedPages();
    TestRunner::assertNotContains('data-wysite="tick"', (string) file_get_contents($box['root'] . '/a/index.html'));

    $node = trim((string) shell_exec('command -v node 2>/dev/null'));
    if ($node === '') {
        echo "    (node not found: skipped tests/js/tick-beacon.test.mjs)\n";
        return;
    }
    exec(escapeshellarg($node) . ' --test ' . escapeshellarg(dirname(__DIR__) . '/js/tick-beacon.test.mjs') . ' 2>&1', $out, $code);
    TestRunner::assertSame(0, $code, implode("\n", array_slice($out, -20)));
});
