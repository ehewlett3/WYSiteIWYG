<?php
declare(strict_types=1);

/**
 * ADP-0: adoption never defaults to "every standalone page".
 * Included by run.php; uses its $t and $newBox.
 *
 * @var TestRunner $t
 * @var callable(): array{root: string, app: \WYSite\App} $newBox
 */

echo "\n[6] Adoption guard\n";

$t->test('Adopt: an empty selection fails; "all" must be explicit; the adopt screen pre-selects nothing', static function () use ($newBox): void {
    $box = $newBox();
    $app = $box['app'];
    foreach (['one', 'two', 'three'] as $name) {
        file_put_contents($box['root'] . "/{$name}.html", "<!doctype html><html><head><title>" . ucfirst($name) . "</title></head><body><main><p>{$name}</p></main></body></html>");
    }
    $app->adoption()->analyzeStandalonePages();

    $empty = $app->jobs()->create('adopt', 'Empty', ['paths' => [], 'mode' => 'in_place'], 'tester');
    $done = $app->jobs()->runToCompletion($empty['id']);
    TestRunner::assertSame('failed', $done['status']);
    TestRunner::assertContains('No pages were chosen', (string) $done['error']);
    foreach (['one', 'two', 'three'] as $name) {
        TestRunner::assertSame('standalone', $app->pages()->readPage("{$name}.html")['mode'], "{$name}.html untouched");
    }

    $some = $app->jobs()->create('adopt', 'Some', ['paths' => ['two.html'], 'mode' => 'in_place'], 'tester');
    TestRunner::assertSame('completed', $app->jobs()->runToCompletion($some['id'])['status']);
    TestRunner::assertSame('standalone_marked', $app->pages()->readPage('two.html')['mode']);
    TestRunner::assertSame('standalone', $app->pages()->readPage('one.html')['mode']);

    $all = $app->jobs()->create('adopt', 'All', ['paths' => [], 'all' => true, 'mode' => 'in_place'], 'tester');
    TestRunner::assertSame('completed', $app->jobs()->runToCompletion($all['id'])['status']);
    TestRunner::assertSame('standalone_marked', $app->pages()->readPage('one.html')['mode']);
    TestRunner::assertSame('standalone_marked', $app->pages()->readPage('three.html')['mode']);

    $view = (string) file_get_contents(dirname(__DIR__, 2) . '/views/import/adopt.php');
    TestRunner::assertContains('$checked = $preselectPath !== \'\' && $preselectPath === $pPath;', $view, 'only the page the editor came from is pre-selected');
    TestRunner::assertContains('data-ws-confirm=', $view, 'adopting asks for confirmation');
});

$t->test('CLI adopt --apply refuses without --path or --all', static function (): void {
    $cli = dirname(__DIR__, 2) . '/cli.php';
    $src = (string) file_get_contents($cli);
    TestRunner::assertContains("\$paths = \$flags('path');", $src);
    TestRunner::assertContains('Choose what to adopt', $src);
});
