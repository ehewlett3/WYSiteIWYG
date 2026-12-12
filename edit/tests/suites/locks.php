<?php
declare(strict_types=1);

/**
 * LCK-1…4: page locks.
 *
 * @var TestRunner $t
 * @var callable(): array{root: string, app: \WYSite\App} $newBox
 */

use WYSite\Security\LockedException;
use WYSite\Security\PageLocks;

echo "\n[7] Page locks\n";

$t->test('Locks: path normalization, nearest rule wins, "none" exceptions, site rule, drafts and areas', static function () use ($newBox): void {
    $box = $newBox();
    $locks = $box['app']->pageLocks();

    TestRunner::assertSame('', PageLocks::normalizePath('/'));
    TestRunner::assertSame('2019/', PageLocks::normalizePath('2019'));
    TestRunner::assertSame('2019/05/', PageLocks::normalizePath('/2019//05/'));
    TestRunner::assertSame('about/index.html', PageLocks::normalizePath('about/index.html'));
    TestRunner::assertThrows(static fn() => PageLocks::normalizePath('../etc/'), '.. refused');
    TestRunner::assertThrows(static fn() => PageLocks::normalizePath("a\x01b/"), 'control characters refused');
    TestRunner::assertThrows(static fn() => PageLocks::normalizePath('https://x.example/'), 'URLs refused');
    TestRunner::assertThrows(static fn() => $locks->set('x/', 'frozen'), 'unknown level refused');

    TestRunner::assertSame('none', $locks->levelFor('anything.html'));
    $locks->set('', 'layout', 'Mirrored site', 'admin');
    $locks->set('2019/', 'full', '', 'admin');
    $locks->set('2019/05/', 'none', '', 'admin');
    $locks->set('2019/keep.html', 'layout', '', 'admin');

    TestRunner::assertSame('layout', $locks->levelFor('about/index.html'), 'site rule');
    TestRunner::assertSame('full', $locks->levelFor('2019/post/index.html'), 'folder rule beats site rule');
    TestRunner::assertSame('none', $locks->levelFor('2019/05/post/index.html'), 'deeper "none" exception');
    TestRunner::assertSame('layout', $locks->levelFor('2019/keep.html'), 'page rule beats folder rule');
    TestRunner::assertSame('none', $locks->levelFor('draft:2019/post/index.html'), 'drafts are not locked');
    TestRunner::assertSame('none', $locks->levelFor('@wiki/page.html'), 'site rule does not cover member areas');
    $locks->setAreaDefault('wiki', 'layout');
    TestRunner::assertSame('layout', $locks->levelFor('@wiki/page.html'), 'area default');
    $locks->set('@wiki/open.html', 'none', '', 'admin');
    TestRunner::assertSame('none', $locks->levelFor('@wiki/open.html'), 'page rule beats area default');

    TestRunner::assertTrue($locks->allows('about/index.html', 'edit'));
    TestRunner::assertFalse($locks->allows('about/index.html', 'adopt-theme'));
    TestRunner::assertFalse($locks->allows('about/index.html', 'import-overwrite'));
    TestRunner::assertTrue($locks->allows('about/index.html', 'adopt-in-place'), 'layout allows in-place adoption');
    foreach (PageLocks::OPS as $op) {
        TestRunner::assertFalse($locks->allows('2019/post/index.html', $op), "full blocks {$op}");
    }

    $cov = $locks->coverage('2019/', ['2019/a.html', '2019/05/b.html', '2019/keep.html', 'other.html']);
    TestRunner::assertSame(3, $cov['covered']);
    TestRunner::assertSame(1, $cov['governed'], 'only 2019/a.html is governed by the folder rule');

    $removed = $locks->remove('2019/');
    TestRunner::assertSame('full', $removed['level'] ?? null);
    TestRunner::assertSame('layout', $locks->levelFor('2019/post/index.html'), 'falls back to the site rule');
    $stored = json_decode((string) file_get_contents($locks->file()), true);
    TestRunner::assertSame(4, count($stored['rules']), 'five rules set, one removed');
});

$t->test('Locks: each blocked page operation throws a LockedException naming the rule', static function () use ($newBox): void {
    $box = $newBox();
    $app = $box['app'];
    $root = $box['root'];
    $about = $app->pages()->createPage(['title' => 'About', 'slug' => 'about', 'body' => '<p>About.</p>']);
    file_put_contents($root . '/old.html', '<!doctype html><html><head><title>Old</title></head><body><main><p>Old page</p></main></body></html>');
    $app->pageLocks()->set('old.html', 'layout', 'Keep the old look', 'admin');
    $app->pageLocks()->set('about/', 'full', '', 'admin');

    try {
        $app->pages()->adoptPageIntoTheme('old.html');
        throw new RuntimeException('adopt-theme should be refused');
    } catch (LockedException $e) {
        TestRunner::assertSame('adopt-theme', $e->op);
        TestRunner::assertContains('the page old.html has a layout lock', $e->getMessage());
        TestRunner::assertContains('Keep the old look', $e->getMessage());
        TestRunner::assertContains('Settings → Locks', $e->getMessage());
    }
    $app->pages()->adoptPageInPlace('old.html');
    TestRunner::assertSame('standalone_marked', $app->pages()->readPage('old.html')['mode'], 'layout lock allows in-place adoption');
    $oldPage = $app->pages()->readPage('old.html');
    $app->pages()->saveBlock('old.html', 'page-content', '<p>Edited</p>', $oldPage['hash'], true);
    TestRunner::assertContains('<p>Edited</p>', (string) file_get_contents($root . '/old.html'), 'layout lock allows editing');

    $key = (string) $about['path'];
    $page = $app->pages()->readPage($key);
    $before = (string) file_get_contents($root . '/' . $key);
    $blocked = [
        'saveBlock' => static fn() => $app->pages()->saveBlock($key, 'page-content', '<p>x</p>', $page['hash'], true),
        'saveTitle' => static fn() => $app->pages()->saveTitle($key, 'New', $page['hash']),
        'saveSelection' => static fn() => $app->pages()->saveSelection(['path' => $key, 'scope' => 'page', 'domPath' => 'html>body', 'html' => 'x'], true),
        'saveMetadata' => static fn() => $app->pages()->saveMetadata($key, ['title' => 'New'], true),
        'movePage' => static fn() => $app->pages()->movePage($key, 'elsewhere'),
        'deletePage' => static fn() => $app->pages()->deletePage($key),
        'unpublishPage' => static fn() => $app->pages()->unpublishPage($key),
        'detachFromTheme' => static fn() => $app->pages()->detachFromTheme($key),
        'createPage in a locked folder' => static fn() => $app->pages()->createPage(['title' => 'Team', 'slug' => 'about/team']),
    ];
    foreach ($blocked as $what => $fn) {
        try {
            $fn();
            throw new RuntimeException($what . ' should be refused');
        } catch (LockedException) {
        }
    }
    TestRunner::assertSame($before, (string) file_get_contents($root . '/' . $key), 'fully locked page unchanged');
    TestRunner::assertFalse(is_file($root . '/about/team/index.html'));
});

$t->test('Locks: the backstop refuses a direct writeSitePage/deleteSitePage on a fully locked page; drafts and storage are exempt', static function () use ($newBox): void {
    $box = $newBox();
    $app = $box['app'];
    $root = $box['root'];
    file_put_contents($root . '/frozen.html', '<p>frozen</p>');
    $app->pageLocks()->set('frozen.html', 'full', '', 'admin');
    TestRunner::assertThrows(static fn() => $app->fs()->writeSitePage($root . '/frozen.html', '<p>changed</p>'), 'write refused');
    TestRunner::assertThrows(static fn() => $app->fs()->deleteSitePage($root . '/frozen.html'), 'delete refused');
    TestRunner::assertSame('<p>frozen</p>', (string) file_get_contents($root . '/frozen.html'));

    $app->pageLocks()->set('', 'full', '', 'admin');
    $draft = $app->pages()->createPage(['title' => 'Draft', 'slug' => 'draft-one', 'is_draft' => true]);
    TestRunner::assertTrue(is_file($app->paths()->resolvePage((string) $draft['key'])), 'drafts are not site pages');
    TestRunner::assertThrows(static fn() => $app->pages()->publishDraft((string) $draft['key']), 'publishing into a locked site is refused');
    TestRunner::assertSame('frozen.html', $app->pageKeyForAbs($root . '/frozen.html'));
    TestRunner::assertSame(null, $app->pageKeyForAbs($root . '/edit/templates/page.html'));
});

$t->test('Locks: menu sync, rebuilds, search/replace, embeds and adoption skip locked pages and report them', static function () use ($newBox): void {
    $box = $newBox();
    $app = $box['app'];
    $root = $box['root'];
    foreach (['a', 'b', 'c'] as $n) {
        $app->pages()->createPage(['title' => 'Page ' . $n, 'slug' => 'p-' . $n, 'body' => '<p>foo ' . $n . '</p>']);
    }
    $app->pageLocks()->set('p-b/', 'full', '', 'admin');
    $bBefore = (string) file_get_contents($root . '/p-b/index.html');

    $sync = $app->navigation()->syncMenu('<a href="./">Home</a> <a href="p-a/">A</a> <a href="contact/">Contact</a>');
    TestRunner::assertSame(1, $sync['locked_pages']);
    TestRunner::assertContains('contact/', (string) file_get_contents($root . '/p-a/index.html'));
    TestRunner::assertSame($bBefore, (string) file_get_contents($root . '/p-b/index.html'), 'menu sync skipped the locked page');

    $app->pageLocks()->takeSkipped();
    $n = $app->pages()->rebuildAdoptedPages();
    TestRunner::assertTrue($n >= 2);
    $skipped = $app->pageLocks()->takeSkipped();
    TestRunner::assertSame(['p-b/index.html'], $skipped['paths']);

    $job = $app->jobs()->create('search-replace', 'Replace foo', ['find' => 'foo', 'replace' => 'bar', 'apply' => true], 'tester');
    $done = $app->jobs()->runToCompletion($job['id']);
    TestRunner::assertSame('completed', $done['status'], (string) ($done['error'] ?? ''));
    TestRunner::assertContains('bar a', (string) file_get_contents($root . '/p-a/index.html'));
    TestRunner::assertSame($bBefore, (string) file_get_contents($root . '/p-b/index.html'), 'search/replace skipped the locked page');
    TestRunner::assertContains('Skipped 1 locked page(s)', (string) $done['summary']);
    TestRunner::assertContains('p-b/index.html', implode("\n", (array) $done['log']));

    // Adoption: a layout lock skips adopt-into-theme and the job says so.
    file_put_contents($root . '/legacy.html', '<!doctype html><html><head><title>Legacy</title></head><body><main><p>L</p></main></body></html>');
    file_put_contents($root . '/legacy2.html', '<!doctype html><html><head><title>Legacy 2</title></head><body><main><p>L2</p></main></body></html>');
    $app->pageLocks()->set('legacy.html', 'layout', '', 'admin');
    $app->adoption()->analyzeStandalonePages();
    $adopt = $app->jobs()->create('adopt', 'Adopt', ['paths' => ['legacy.html', 'legacy2.html'], 'mode' => 'theme', 'theme_id' => 'editorial'], 'tester');
    $adopted = $app->jobs()->runToCompletion($adopt['id']);
    TestRunner::assertSame('completed', $adopted['status'], (string) ($adopted['error'] ?? ''));
    TestRunner::assertSame('standalone', $app->pages()->readPage('legacy.html')['mode']);
    TestRunner::assertSame('adopted', $app->pages()->readPage('legacy2.html')['mode']);
    TestRunner::assertContains('Skipped 1 locked page(s)', (string) $adopted['summary']);
});

$t->test('Locks: imports never overwrite a locked page, even with overwrite on', static function () use ($newBox): void {
    $box = $newBox();
    $app = $box['app'];
    $root = $box['root'];
    $first = $app->pages()->createPage(['title' => 'Kept', 'slug' => 'kept', 'body' => '<p>Mine</p>']);
    $app->pageLocks()->set('kept/', 'layout', '', 'admin');
    $before = (string) file_get_contents($root . '/kept/index.html');
    TestRunner::assertFalse($app->fs()->permitsImportWrite($root . '/kept/index.html'), 'layout lock blocks import overwrite');
    TestRunner::assertTrue($app->fs()->permitsImportWrite($root . '/kept/new/index.html'), 'a layout lock allows new files');
    TestRunner::assertThrows(static fn() => $app->pages()->createPage(['title' => 'Kept', 'slug' => 'kept', 'overwrite' => true, 'body' => '<p>Theirs</p>']));
    TestRunner::assertSame($before, (string) file_get_contents($root . '/kept/index.html'));
    $app->pageLocks()->set('kept/', 'full', '', 'admin');
    TestRunner::assertFalse($app->fs()->permitsImportWrite($root . '/kept/new/index.html'), 'a full lock blocks new files in its folder');
    unset($first);
});
