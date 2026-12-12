<?php
declare(strict_types=1);

/**
 * CAL-1: the bundled Calendar plugin.
 *
 * @var TestRunner $t
 * @var callable(): array{root: string, app: \WYSite\App} $newBox
 */

use WYSite\Import\HttpClient;
use WYSite\Security\SsrfGuard;
use WYSitePlugins\Calendar\AgendaView;
use WYSitePlugins\Calendar\IcsAgenda;

require_once dirname(__DIR__, 2) . '/plugins/calendar/lib/IcsAgenda.php';
require_once dirname(__DIR__, 2) . '/plugins/calendar/lib/AgendaView.php';

echo "\n[11] Calendar plugin\n";

$t->test('Calendar: the iCalendar reader expands repeats, exceptions, moved/cancelled dates, time zones, all-day and multi-day events, and reads nothing private', static function (): void {
    $ics = (string) file_get_contents(dirname(__DIR__) . '/fixtures/calendar/community.ics');
    $tz = new DateTimeZone('America/New_York');
    $parsed = IcsAgenda::parse($ics, 'UTC');
    TestRunner::assertSame('Example Community Calendar', $parsed['name']);
    TestRunner::assertSame('America/New_York', $parsed['timezone']);
    $occ = IcsAgenda::occurrences($parsed['events'], new DateTimeImmutable('2026-03-01', $tz), new DateTimeImmutable('2026-04-30', $tz), $tz);
    $list = array_map(static fn(array $o): string => ($o['a'] ? $o['d'] . ' all-day' : substr($o['s'], 0, 16) . substr($o['s'], 19)) . ' ' . $o['t'], $occ);
    $has = static fn(string $line): bool => in_array($line, $list, true);

    // Weekly, local time kept across the clock change (Mar 8), one EXDATE, one moved and one cancelled date.
    TestRunner::assertTrue($has('2026-03-01T10:00-05:00 Morning Gathering'), implode("\n", $list));
    TestRunner::assertTrue($has('2026-03-08T10:00-04:00 Morning Gathering'));
    TestRunner::assertFalse($has('2026-03-15T10:00-04:00 Morning Gathering'), 'EXDATE');
    TestRunner::assertTrue($has('2026-03-22T12:00-04:00 Morning Gathering (moved to noon)'), 'moved');
    TestRunner::assertFalse($has('2026-03-22T10:00-04:00 Morning Gathering'), 'the moved original is gone');
    TestRunner::assertSame(0, count(array_filter($list, static fn(string $l): bool => str_starts_with($l, '2026-03-29T10:00'))), 'cancelled');
    TestRunner::assertTrue($has('2026-04-26T10:00-04:00 Morning Gathering'));
    // Monthly "1st Wednesday" and "last Sunday" (UTC start, COUNT=3), yearly "2nd Sunday in March" (all day).
    TestRunner::assertTrue($has('2026-03-04T19:00-05:00 Book Club'));
    TestRunner::assertTrue($has('2026-04-01T19:00-04:00 Book Club'));
    TestRunner::assertTrue($has('2026-03-29T18:00-04:00 Evening Concert'));
    TestRunner::assertTrue($has('2026-04-26T18:00-04:00 Evening Concert'));
    TestRunner::assertTrue($has('2026-03-08 all-day Spring Fair'));
    // Every other Tuesday until a UTC date; the last one is included, the next is not.
    $choir = array_values(array_filter($list, static fn(string $l): bool => str_ends_with($l, 'Choir Practice')));
    TestRunner::assertSame(['2026-03-03T18:00-05:00 Choir Practice', '2026-03-17T18:00-04:00 Choir Practice', '2026-03-31T18:00-04:00 Choir Practice', '2026-04-14T18:00-04:00 Choir Practice'], $choir);
    // Multi-day season; DURATION; RDATE; a folded title.
    $season = array_values(array_filter($occ, static fn(array $o): bool => $o['t'] === 'Spring Season'));
    TestRunner::assertSame(['2026-03-10', '2026-03-20'], [$season[0]['d'], $season[0]['de']]);
    TestRunner::assertTrue($has('2026-03-07T14:00-05:00 A very long title that the feed folds across two lines'));
    TestRunner::assertTrue($has('2026-03-21T14:00-04:00 A very long title that the feed folds across two lines'), 'RDATE');
    // Private and cancelled events, descriptions and attendees never appear.
    $json = json_encode($occ);
    foreach (['Private Meeting', 'Cancelled Picnic', 'Secret notes', 'someone@example.test'] as $never) {
        TestRunner::assertNotContains($never, (string) $json);
    }
    TestRunner::assertTrue(in_array('Library, Room 2', array_column($occ, 'l'), true), 'escaped commas');
});

$t->test('Calendar: the agenda shows what is upcoming with end times for the browser, multi-day notes, and unusual places only', static function (): void {
    $ics = (string) file_get_contents(dirname(__DIR__) . '/fixtures/calendar/community.ics');
    $tz = new DateTimeZone('America/New_York');
    $parsed = IcsAgenda::parse($ics, 'UTC');
    $now = new DateTimeImmutable('2026-03-14 12:00', $tz);
    $occ = IcsAgenda::occurrences($parsed['events'], $now->setTime(0, 0), $now->modify('+27 weeks'), $tz);
    $html = AgendaView::render($occ, ['days' => 16, 'locations' => 'unusual', 'calendar_url' => 'https://cal.example.test/', 'ok_at' => $now->getTimestamp(), 'heading' => 'Upcoming events'], $now);

    TestRunner::assertContains('<h2 class="wysite-agenda__heading">Upcoming events</h2>', $html);
    TestRunner::assertNotContains('Book Club', $html, 'March 4 is past; April 1 is outside the window');
    TestRunner::assertContains('Day 5 of 10 · through Thursday, March 19', $html);
    TestRunner::assertContains('data-ends="2026-03-15T05:00:00Z"', $html, 'Night Watch ends 01:00 EDT');
    TestRunner::assertContains('data-ends="2026-03-20T04:00:00Z"', $html, 'all-day season ends at local midnight');
    TestRunner::assertNotContains('Main Hall', $html, 'the usual place is not repeated');
    TestRunner::assertContains('<a href="https://meet.example.test/concert">Online</a>', $html);
    TestRunner::assertContains('<a href="https://cal.example.test/">Full calendar</a>', $html);
    TestRunner::assertContains('<p class="wysite-agenda__empty" hidden>', $html);
    TestRunner::assertSame(substr_count($html, '<li class="wysite-agenda__event'), substr_count($html, 'data-ends="'));

    $none = AgendaView::render([], ['days' => 7, 'locations' => 'all', 'calendar_url' => '', 'ok_at' => 0, 'heading' => ''], $now);
    TestRunner::assertContains('The calendar has not been loaded yet.', $none);
    TestRunner::assertNotContains('<h2', $none);
});

/** An .ics feed with a weekly event starting next Monday, plus extra events (by days from now). */
$feed = static function (array $extraDays = []): string {
    $mon = new DateTimeImmutable('next monday 10:00', new DateTimeZone('UTC'));
    $lines = ['BEGIN:VCALENDAR', 'VERSION:2.0', 'X-WR-CALNAME:Test', 'X-WR-TIMEZONE:UTC',
        'BEGIN:VEVENT', 'UID:weekly@example.test', 'DTSTART:' . $mon->format('Ymd\THis\Z'), 'DTEND:' . $mon->modify('+1 hour')->format('Ymd\THis\Z'),
        'RRULE:FREQ=WEEKLY', 'SUMMARY:Weekly Meeting', 'END:VEVENT'];
    foreach ($extraDays as $i => $days) {
        $at = (new DateTimeImmutable('today 15:00', new DateTimeZone('UTC')))->modify('+' . $days . ' days');
        array_push($lines, 'BEGIN:VEVENT', 'UID:extra' . $i . '@example.test', 'DTSTART:' . $at->format('Ymd\THis\Z'), 'DTEND:' . $at->modify('+1 hour')->format('Ymd\THis\Z'), 'SUMMARY:Extra Event ' . $i, 'END:VEVENT');
    }
    $lines[] = 'END:VCALENDAR';
    return implode("\r\n", $lines) . "\r\n";
};

$t->test('Calendar: a tick-triggered refresh re-renders only the pages whose output changed', static function () use ($newBox, $feed): void {
    $box = $newBox();
    $app = $box['app'];
    $root = $box['root'];
    $body = $feed();
    $hits = 0;
    SsrfGuard::allowTestLoopbackPorts([18997]);
    HttpClient::setTestTransport(static function (string $url) use (&$body, &$hits): array {
        $hits++;
        return ['status' => 200, 'headers' => ['content-type' => 'text/calendar'], 'body' => $body];
    });
    try {
        $app->plugins()->enable('calendar');
        TestRunner::assertTrue(is_file($root . '/assets/plugins/calendar/calendar.js'));
        $ctx = $app->plugins()->contextFor('calendar');
        $ctx->saveSettings(['ics_url' => 'http://127.0.0.1:18997/feed.ics', 'heading' => 'Upcoming events', 'timezone' => 'UTC', 'weeks' => 4, 'locations' => 'unusual', 'calendar_url' => '']);

        $app->pages()->createPage(['title' => 'Month', 'slug' => 'month', 'body' => '<div class="wysite-embed" data-wysite-embed="calendar" data-embed-id="main"></div>']);
        $app->pages()->createPage(['title' => 'Week', 'slug' => 'week', 'body' => '<div class="wysite-embed" data-wysite-embed="calendar" data-embed-id="week"></div>']);
        $app->pages()->createPage(['title' => 'Plain', 'slug' => 'plain', 'body' => '<p>No calendar</p>']);
        $month = (string) file_get_contents($root . '/month/index.html');
        TestRunner::assertContains('Weekly Meeting', $month, 'first use loads the feed');
        TestRunner::assertContains('assets/plugins/calendar/calendar.js', $month);
        TestRunner::assertContains('assets/plugins/calendar/agenda.css', $month);
        TestRunner::assertContains('>This week</h2>', (string) file_get_contents($root . '/week/index.html'));
        $hashes = static fn(): array => array_map(static fn(string $p): string => sha1_file($root . '/' . $p . '/index.html') ?: '', ['month' => 'month', 'week' => 'week', 'plain' => 'plain']);
        $before = $hashes();

        // A tick with nothing new in the feed rewrites nothing.
        $res = $app->ticker()->run('page view', true);
        TestRunner::assertSame(['calendar:refresh'], $res['tasks']);
        TestRunner::assertSame(0, (int) ($ctx->readJson('feed.json')['pages_updated'] ?? 0));
        TestRunner::assertSame($before, $hashes());

        // An event in three weeks changes only the four-week page.
        $body = $feed([21]);
        $app->jsonStore()->write($root . '/edit/storage/plugin-schedules.local.json', ['calendar:refresh' => 0]);
        $hitsBefore = $hits;
        $app->ticker()->run('page view', true);
        TestRunner::assertSame($hitsBefore + 1, $hits, 'fetched once');
        $after = $hashes();
        TestRunner::assertTrue($after['month'] !== $before['month'], 'month page updated');
        TestRunner::assertSame($before['week'], $after['week'], 'week page untouched');
        TestRunner::assertSame($before['plain'], $after['plain'], 'plain page untouched');
        TestRunner::assertContains('Extra Event 0', (string) file_get_contents($root . '/month/index.html'));

        // Not due again within the plugin's interval.
        TestRunner::assertSame([], $app->ticker()->run('page view', true)['tasks']);
    } finally {
        HttpClient::setTestTransport(null);
        SsrfGuard::allowTestLoopbackPorts([]);
    }
});

$t->test('Calendar: old parish-calendar embeds render through the alias; its settings and feed are imported once (idempotent); its own plugin wins while enabled', static function () use ($newBox, $feed): void {
    $box = $newBox();
    $app = $box['app'];
    $root = $box['root'];
    $store = $app->jsonStore();

    // A predecessor plugin, enabled, with a default feed address in its schema and a stored feed.
    $old = $root . '/edit/plugins/parish-calendar';
    @mkdir($old, 0755, true);
    file_put_contents($old . '/plugin.json', json_encode(['id' => 'parish-calendar', 'name' => 'Old calendar', 'version' => '1.0.0', 'api' => 1]));
    file_put_contents($old . '/plugin.php', <<<'PHP'
<?php
declare(strict_types=1);
defined('WYSITE_APP') || exit;
return static function (\WYSite\Plugins\Registrar $r): void {
    $r->settings([
        ['key' => 'ics_url', 'label' => 'Feed', 'type' => 'url', 'default' => 'http://127.0.0.1:18996/default.ics'],
        ['key' => 'timezone', 'label' => 'TZ', 'type' => 'text', 'default' => 'America/New_York'],
        ['key' => 'weeks', 'label' => 'Weeks', 'type' => 'number', 'default' => 4],
    ]);
    $r->embed('parish-calendar', static fn(array $a, string $p, \WYSite\Plugins\PluginContext $c): array => ['html' => '<p>old plugin</p>', 'css' => [], 'js' => []], ['label' => 'Old']);
};
PHP);
    $app->plugins()->enable('parish-calendar');
    $app->plugins()->contextFor('parish-calendar')->saveSettings(['weeks' => 6, 'locations' => 'all']);
    $occ = [['s' => '2030-01-07T10:00:00+00:00', 'e' => '2030-01-07T11:00:00+00:00', 'a' => false, 'd' => '2030-01-07', 'de' => '2030-01-07', 't' => 'Imported Event', 'l' => '']];
    $store->write($root . '/edit/storage/plugins/parish-calendar/feed.json', ['ok_at' => time(), 'checked_at' => time(), 'name' => 'Old', 'occurrences' => $occ]);
    $app->pages()->createPage(['title' => 'Old', 'slug' => 'old', 'body' => '<div class="wysite-embed" data-wysite-embed="parish-calendar" data-embed-id="main"></div>']);
    TestRunner::assertContains('old plugin', (string) file_get_contents($root . '/old/index.html'));

    // Enabling Calendar imports once: settings (with the old plugin's defaults) and the stored feed.
    $app->plugins()->enable('calendar');
    TestRunner::assertSame('parish-calendar', $app->plugins()->embed('parish-calendar')['plugin'], 'the old plugin keeps its own embeds while enabled');
    $ctx = $app->plugins()->contextFor('calendar');
    $s = $ctx->settings();
    TestRunner::assertSame('http://127.0.0.1:18996/default.ics', $s['ics_url']);
    TestRunner::assertSame('America/New_York', $s['timezone']);
    TestRunner::assertSame(6, (int) $s['weeks']);
    TestRunner::assertSame('all', $s['locations']);
    TestRunner::assertSame('', $s['heading'], 'old pages keep their own heading');
    TestRunner::assertSame('Imported Event', $ctx->readJson('feed.json')['occurrences'][0]['t']);
    $import = $ctx->readJson('import.json');
    TestRunner::assertTrue(!empty($import['done_at']) && $import['imported'] === true);

    // Idempotent: later changes to the old plugin's data are not copied again, and our own settings stay.
    $app->plugins()->contextFor('parish-calendar')->saveSettings(['weeks' => 2, 'ics_url' => 'http://127.0.0.1:18996/changed.ics']);
    $ctx->saveSettings(['heading' => 'Upcoming services'] + $ctx->settings());
    $app->plugins()->disable('parish-calendar');
    $app->plugins()->disable('calendar');
    $app->plugins()->enable('calendar');
    $s = $ctx->settings();
    TestRunner::assertSame('http://127.0.0.1:18996/default.ics', $s['ics_url']);
    TestRunner::assertSame('Upcoming services', $s['heading']);
    TestRunner::assertSame($import['done_at'], $ctx->readJson('import.json')['done_at']);

    // With the old plugin off, its embeds render through Calendar.
    TestRunner::assertSame('calendar', $app->plugins()->embed('parish-calendar')['plugin']);
    TestRunner::assertSame(1, $app->embeds()->rerender('parish-calendar'));
    $html = (string) file_get_contents($root . '/old/index.html');
    TestRunner::assertContains('data-wysite-embed="parish-calendar"', $html, 'the embed marker is kept');
    TestRunner::assertContains('wysite-agenda', $html);
    TestRunner::assertNotContains('old plugin', $html);
    $catalog = array_column($app->embeds()->catalog(), 'insertable', 'type');
    TestRunner::assertTrue($catalog['calendar'] === true && $catalog['parish-calendar'] === false, 'the alias is not offered in the Insert menu');

    // A fresh site (no predecessor) starts with no feed and the site's time zone.
    $box2 = $newBox();
    $box2['app']->plugins()->enable('calendar');
    $s2 = $box2['app']->plugins()->contextFor('calendar')->settings();
    TestRunner::assertSame('', $s2['ics_url']);
    TestRunner::assertSame('', $s2['calendar_url']);
    TestRunner::assertSame('Upcoming events', $s2['heading']);
    TestRunner::assertSame(false, $box2['app']->plugins()->contextFor('calendar')->readJson('import.json')['imported']);

    // The browser-side unit test for hiding ended events.
    $node = trim((string) shell_exec('command -v node 2>/dev/null'));
    if ($node !== '') {
        exec(escapeshellarg($node) . ' --test ' . escapeshellarg(dirname(__DIR__) . '/js/calendar-ended.test.mjs') . ' 2>&1', $out, $code);
        TestRunner::assertSame(0, $code, implode("\n", array_slice($out, -20)));
    } else {
        echo "    (node not found: skipped tests/js/calendar-ended.test.mjs)\n";
    }
});
