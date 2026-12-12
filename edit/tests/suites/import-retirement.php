<?php
declare(strict_types=1);

/**
 * IMP-R: Import is retired after first use.
 *
 * @var TestRunner $t
 * @var callable(): array{root: string, app: \WYSite\App} $newBox
 */

echo "\n[9] Import retirement\n";

$t->test('Import: a finished import retires it; the nav moves it under Tools; another import needs the typed confirmation and is audited', static function () use ($newBox): void {
    $box = $newBox();
    $app = $box['app'];
    $root = $box['root'];
    copyDir(dirname(__DIR__, 2) . '/views', $root . '/edit/views');
    $ret = $app->importRetirement();
    TestRunner::assertFalse($ret->isRetired());

    // A WXR import (no network) runs to completion and retires Import.
    $xml = '<?xml version="1.0" encoding="UTF-8"?><rss version="2.0" xmlns:wp="http://wordpress.org/export/1.2/" xmlns:content="http://purl.org/rss/1.0/modules/content/" xmlns:dc="http://purl.org/dc/elements/1.1/"><channel><title>S</title><link>https://wxr.example</link>'
        . '<item><title>Hello</title><link>https://wxr.example/hello/</link><content:encoded><![CDATA[<p>Hi</p>]]></content:encoded><wp:post_id>1</wp:post_id><wp:post_name>hello</wp:post_name><wp:status>publish</wp:status><wp:post_type>page</wp:post_type></item>'
        . '</channel></rss>';
    $file = $root . '/edit/storage/test.xml';
    file_put_contents($file, $xml);
    $prep = $app->wxrImporter()->prepareFromXmlFile($file, true);
    $job = $app->jobs()->create('wxr', 'WXR', ['items_file' => $prep['items_file'], 'mirror_media' => false, 'overwrite' => false], 'boss');
    TestRunner::assertSame('completed', $app->jobs()->runToCompletion($job['id'])['status']);
    TestRunner::assertTrue($ret->isRetired(), 'a completed import retires Import');
    TestRunner::assertContains('job ', $ret->retiredHow());

    $router = new \WYSite\Http\Router();
    \WYSite\Controllers\ImportController::register($router, $app);
    \WYSite\Controllers\PagesController::register($router, $app);
    \WYSite\Controllers\WorkspaceController::register($router, $app);
    $routes = $router->routes();
    $admin = ['username' => 'boss', 'is_admin' => true, 'role' => 'admin'];
    $call = static fn(string $m, array $q, array $p = []): \WYSite\Http\Response => $routes[$q['action']]['handler'](new \WYSite\Http\Request($m, $q, $p, []), $admin);

    $pages = $call('GET', ['action' => 'pages']);
    TestRunner::assertNotContains('<span>Import &amp; Adopt</span>', $pages->body, 'Import left the main nav');
    TestRunner::assertContains('Import (used ' . $ret->retiredDate() . ')', $pages->body, 'it appears under Tools');
    $tools = $call('GET', ['action' => 'tools']);
    TestRunner::assertContains('Open Import…', $tools->body);
    $importPage = $call('GET', ['action' => 'import']);
    TestRunner::assertContains('name="confirm_import"', $importPage->body);

    // Starting a crawl without the confirmation shows the warning page, and starts nothing.
    $before = count($app->jobs()->listRecent(50));
    $app->pageLocks()->set('hello/', 'layout', '', 'boss');
    $warn = $call('POST', ['action' => 'import-start-crawl'], ['url' => 'https://other.example', 'overwrite' => '1']);
    TestRunner::assertSame(200, $warn->status);
    TestRunner::assertContains('Import again?', $warn->body);
    TestRunner::assertContains('https://other.example', $warn->body);
    TestRunner::assertContains('overwrite on', $warn->body);
    TestRunner::assertContains('1 locked page(s) will be skipped', $warn->body);
    TestRunner::assertContains('name="url" value="https://other.example"', $warn->body, 'the form is carried over');
    TestRunner::assertSame($before, count($app->jobs()->listRecent(50)));
    $wrong = $call('POST', ['action' => 'import-start-crawl'], ['url' => 'https://other.example', 'confirm_import' => 'yes']);
    TestRunner::assertContains("That wasn't", $wrong->body);

    $ok = $call('POST', ['action' => 'import-start-crawl'], ['url' => 'https://other.example', 'confirm_import' => 'import']);
    TestRunner::assertContains('job=', (string) ($ok->headers['Location'] ?? ''));
    TestRunner::assertSame($before + 1, count($app->jobs()->listRecent(50)));
    $audit = $app->audit()->recent(10);
    $last = array_values(array_filter($audit, static fn(array $a): bool => ($a['action'] ?? '') === 'import-start-crawl'))[0] ?? [];
    TestRunner::assertTrue(!empty($last['details']['retired_override']), 'the override is audited');

    // WXR uploads come back with the reason instead of a confirmation page.
    $wxr = $call('POST', ['action' => 'import-start-wxr'], []);
    TestRunner::assertContains('action=import', (string) ($wxr->headers['Location'] ?? ''));

    // Bulk adoption retires with Import; one page stays.
    file_put_contents($root . '/p1.html', '<!doctype html><html><head><title>P1</title></head><body><main>1</main></body></html>');
    file_put_contents($root . '/p2.html', '<!doctype html><html><head><title>P2</title></head><body><main>2</main></body></html>');
    $n = count($app->jobs()->listRecent(50));
    $call('POST', ['action' => 'adopt-start'], ['paths' => ['p1.html', 'p2.html'], 'adopt_mode' => 'in_place']);
    TestRunner::assertSame($n, count($app->jobs()->listRecent(50)), 'bulk adoption refused without confirmation');
    $call('POST', ['action' => 'adopt-start'], ['paths' => ['p1.html'], 'adopt_mode' => 'in_place']);
    TestRunner::assertSame($n + 1, count($app->jobs()->listRecent(50)), 'a single page still adopts');
    $call('POST', ['action' => 'adopt-start'], ['paths' => ['p1.html', 'p2.html'], 'adopt_mode' => 'in_place', 'confirm_import' => 'import']);
    TestRunner::assertSame($n + 2, count($app->jobs()->listRecent(50)));
});

$t->test('Import: "Mark the import as done" (web, admin-only) and CLI import-done / import --confirm', static function () use ($newBox): void {
    $box = $newBox();
    $app = $box['app'];
    $router = new \WYSite\Http\Router();
    \WYSite\Controllers\ImportController::register($router, $app);
    $route = $router->routes()['import-mark-done'];
    TestRunner::assertSame('admin', $route['auth']);
    TestRunner::assertTrue($route['csrf'] === true);
    $route['handler'](new \WYSite\Http\Request('POST', ['action' => 'import-mark-done'], [], []), ['username' => 'boss', 'is_admin' => true, 'role' => 'admin']);
    TestRunner::assertTrue($app->importRetirement()->isRetired());
    TestRunner::assertContains('boss', $app->importRetirement()->retiredHow());

    $box2 = $newBox();
    $edit = $box2['root'] . '/edit';
    $repo = dirname(__DIR__, 2);
    foreach (['cli.php', 'bootstrap.php'] as $f) {
        copy($repo . '/' . $f, $edit . '/' . $f);
    }
    copyDir($repo . '/src', $edit . '/src');
    $run = static function (string $args) use ($edit): array {
        exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($edit . '/cli.php') . ' ' . $args . ' 2>&1', $out, $code);
        return [implode("\n", $out), $code];
    };
    [$out, $code] = $run('import-done');
    TestRunner::assertSame(0, $code, $out);
    [$out, $code] = $run('import https://other.invalid');
    TestRunner::assertSame(1, $code);
    TestRunner::assertContains('already used', $out);
    TestRunner::assertContains('--confirm', $out);
});
