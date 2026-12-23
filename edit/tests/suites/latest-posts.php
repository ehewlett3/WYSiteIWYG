<?php
declare(strict_types=1);

/**
 * The bundled Latest Posts plugin.
 *
 * @var TestRunner $t
 * @var callable(): array{root: string, app: \WYSite\App} $newBox
 */

use WYSite\Import\HttpClient;
use WYSite\Security\SsrfGuard;
use WYSitePlugins\LatestPosts\FeedReader;

require_once dirname(__DIR__, 2) . '/plugins/latest-posts/lib/FeedReader.php';

echo "\n[15] Latest Posts plugin\n";

/** @param list<array{0: string, 1: string, 2: string, 3: bool}> $posts slug, title, pubDate, audio? */
$rss = static function (array $posts): string {
    $xml = '<?xml version="1.0" encoding="UTF-8"?><rss version="2.0" xmlns:atom="http://www.w3.org/2005/Atom" xmlns:content="http://purl.org/rss/1.0/modules/content/">'
        . '<channel><title><![CDATA[Example Talks]]></title><link>https://talks.example.test</link><atom:link href="https://talks.example.test/feed" rel="self" type="application/rss+xml"/>';
    foreach ($posts as [$slug, $title, $date, $audio]) {
        $xml .= '<item><title><![CDATA[' . $title . ']]></title><description><![CDATA[About ' . $slug . ']]></description>'
            . '<link>https://talks.example.test/p/' . $slug . '</link><pubDate>' . $date . '</pubDate>'
            . ($audio ? '<enclosure url="https://cdn.example.test/' . $slug . '.mp3" length="0" type="audio/mpeg"/>' : '')
            . '<content:encoded><![CDATA[<p>Whole body of ' . $slug . '</p>]]></content:encoded></item>';
    }
    return $xml . '</channel></rss>';
};

$t->test('Latest Posts: the reader takes RSS and Atom, sorts newest first, keeps words only, and refuses unsafe links and DOCTYPEs', static function () use ($rss): void {
    $feed = FeedReader::parse($rss([
        ['older', 'Older', 'Mon, 02 Mar 2026 10:00:00 GMT', false],
        ['newer', 'Newer &amp; <b>better</b>', 'Tue, 03 Mar 2026 10:00:00 GMT', true],
    ]));
    TestRunner::assertSame('Example Talks', $feed['name']);
    TestRunner::assertSame(['Newer & better', 'Older'], array_column($feed['items'], 'title'));
    TestRunner::assertSame(['https://cdn.example.test/newer.mp3', ''], array_column($feed['items'], 'audio'));
    TestRunner::assertSame('https://talks.example.test/p/newer', $feed['items'][0]['url']);
    TestRunner::assertNotContains('Whole body', (string) json_encode($feed));

    $atom = FeedReader::parse('<feed xmlns="http://www.w3.org/2005/Atom"><title>Notes</title><entry><title>One</title>'
        . '<link rel="enclosure" type="audio/mp4" href="https://cdn.example.test/1.m4a"/><link href="https://notes.example.test/1"/>'
        . '<updated>2026-03-05T00:00:00Z</updated><published>2026-03-04T00:00:00Z</published><summary type="html">&lt;p&gt;First&lt;/p&gt;&lt;script&gt;alert(1)&lt;/script&gt;&lt;p&gt;'
        . str_repeat('word ', 80) . '&lt;/p&gt;</summary></entry></feed>');
    $one = $atom['items'][0];
    TestRunner::assertSame(['https://notes.example.test/1', 'https://cdn.example.test/1.m4a', strtotime('2026-03-04T00:00:00Z')], [$one['url'], $one['audio'], $one['at']]);
    TestRunner::assertTrue(str_starts_with($one['summary'], 'First word') && str_ends_with($one['summary'], 'word…') && mb_strlen($one['summary']) <= 221, $one['summary']);
    TestRunner::assertNotContains('alert', $one['summary']);

    $bad = FeedReader::parse('<rss><channel><title>x</title><item><title>Bad</title><link>javascript:alert(1)</link></item></channel></rss>');
    TestRunner::assertSame([], $bad['items']);
    TestRunner::assertSame(null, FeedReader::parse('<!DOCTYPE rss [<!ENTITY a "b">]><rss><channel><title>&a;</title></channel></rss>'));
    TestRunner::assertSame(null, FeedReader::parse('<html><body>Just a moment</body></html>'));
    TestRunner::assertSame(null, FeedReader::parse('not xml'));
});

$t->test('Latest Posts: a page view brings a new post in; an unchanged feed writes nothing; a failed or empty feed leaves the page as it was', static function () use ($newBox, $rss): void {
    $box = $newBox();
    $app = $box['app'];
    $page = $box['root'] . '/talks/index.html';
    $posts = [
        ['three', 'Three', 'Wed, 04 Mar 2026 03:00:00 GMT', true],
        ['text', 'Text only', 'Tue, 03 Mar 2026 20:00:00 GMT', false],
        ['two', 'Two "quoted" <i>', 'Tue, 03 Mar 2026 10:00:00 GMT', true],
        ['one', 'One', 'Mon, 02 Mar 2026 10:00:00 GMT', true],
    ];
    $reply = ['status' => 200, 'headers' => ['content-type' => 'application/xml'], 'body' => $rss($posts)];
    $tick = static function () use ($app, $box): array {
        $app->jsonStore()->write($box['root'] . '/edit/storage/plugin-schedules.local.json', ['latest-posts:refresh' => 0]);
        return $app->ticker()->run('page view', true)['tasks'];
    };
    SsrfGuard::allowTestLoopbackPorts([18996]);
    HttpClient::setTestTransport(static function (string $url) use (&$reply): array {
        return $reply;
    });
    try {
        $app->plugins()->enable('latest-posts');
        $ctx = $app->plugins()->contextFor('latest-posts');
        // Until a feed is set, the page keeps the cards someone put there by hand.
        $app->pages()->createPage(['title' => 'Talks', 'slug' => 'talks', 'body' => '<div class="wysite-embed" data-wysite-embed="latest-posts" data-embed-id="main"><p>By hand</p></div>']);
        TestRunner::assertContains('<p>By hand</p>', (string) file_get_contents($page));

        $ctx->saveSettings(['feed_url' => 'http://127.0.0.1:18996/feed', 'count' => 2, 'show' => 'audio', 'link_text' => 'Listen & read', 'timezone' => 'America/Vancouver']);
        TestRunner::assertSame(['latest-posts:refresh'], $tick());
        $html = (string) file_get_contents($page);
        TestRunner::assertNotContains('<p>By hand</p>', $html);
        TestRunner::assertContains('<time class="wysite-latest__date" datetime="2026-03-03">March 3, 2026</time>', $html, 'the date in the site\'s zone');
        TestRunner::assertContains('https://cdn.example.test/three.mp3', $html);
        TestRunner::assertContains('preload="none"', $html);
        TestRunner::assertContains('Listen &amp; read', $html);
        TestRunner::assertContains('assets/plugins/latest-posts/posts.css', $html);
        TestRunner::assertNotContains('Text only', $html, 'audio only');
        TestRunner::assertNotContains('/p/one"', $html, 'two posts');

        $tick();
        TestRunner::assertSame($html, (string) file_get_contents($page), 'nothing new, nothing written');

        array_unshift($posts, ['four', 'Four', 'Thu, 05 Mar 2026 10:00:00 GMT', true]);
        $reply['body'] = $rss($posts);
        $tick();
        $html = (string) file_get_contents($page);
        TestRunner::assertContains('/p/four"', $html);
        TestRunner::assertNotContains('/p/two"', $html, 'the oldest card made room');

        foreach ([['status' => 503, 'body' => 'busy'], ['status' => 200, 'body' => '<html><body>Just a moment</body></html>'], ['status' => 200, 'body' => $rss([])]] as $failure) {
            $reply = $failure + $reply;
            $tick();
            TestRunner::assertTrue(($ctx->readJson('feed.json')['error'] ?? '') !== '', 'the problem is recorded');
            TestRunner::assertSame($html, (string) file_get_contents($page), 'the page keeps the last good posts');
        }
    } finally {
        HttpClient::setTestTransport(null);
        SsrfGuard::allowTestLoopbackPorts([]);
    }
});
