<?php
declare(strict_types=1);

defined('WYSITE_APP') || exit;

use WYSite\Http\Flash;
use WYSite\Http\Request;
use WYSite\Http\Response;
use WYSite\Plugins\PluginContext;
use WYSite\Plugins\Registrar;
use WYSitePlugins\Calendar\AgendaView;
use WYSitePlugins\Calendar\IcsAgenda;
use function WYSite\h;

class_exists(IcsAgenda::class, false) || require __DIR__ . '/lib/IcsAgenda.php';
class_exists(AgendaView::class, false) || require __DIR__ . '/lib/AgendaView.php';

/**
 * Calendar: shows a public calendar (Google Calendar or any iCalendar feed) as a styled list of upcoming events.
 * The feed is fetched about hourly (scheduled work: page views, cron or the dashboard), expanded into occurrences
 * and stored in edit/storage/plugins/calendar/feed.json; pages that embed the calendar are rewritten only when
 * their output changes.
 *
 * Embeds of the earlier `parish-calendar` plugin render through this one when that plugin isn't enabled, and its
 * settings and stored feed are copied once (see $importLegacy).
 */
return static function (Registrar $r): void {
    $type = 'calendar';
    $legacyType = 'parish-calendar';
    $horizonWeeks = 27; // stored occurrences cover the largest window (26 weeks) plus one
    $defaultZone = static fn(): string => date_default_timezone_get() ?: 'UTC';

    $r->settings([
        ['key' => 'ics_url', 'label' => 'Calendar feed (iCal address)', 'type' => 'url', 'default' => ''],
        ['key' => 'calendar_url', 'label' => 'Full calendar link', 'type' => 'url', 'default' => ''],
        ['key' => 'heading', 'label' => 'Heading', 'type' => 'text', 'default' => 'Upcoming events'],
        ['key' => 'timezone', 'label' => 'Time zone', 'type' => 'text', 'default' => ''],
        ['key' => 'weeks', 'label' => 'Weeks to show', 'type' => 'number', 'default' => 4],
        ['key' => 'locations', 'label' => 'Locations', 'type' => 'select', 'default' => 'unusual',
            'options' => ['unusual' => 'Only when not the usual place', 'all' => 'Always', 'none' => 'Never']],
    ]);

    /**
     * One-time import from the earlier `parish-calendar` plugin: its settings (read through that plugin while it
     * is still enabled, so its defaults come too; otherwise from its settings file) and its stored feed. Runs only
     * while this plugin has no settings of its own, and never again once done.
     *
     * @return bool whether anything was imported
     */
    $importLegacy = static function (PluginContext $ctx) use ($legacyType): bool {
        $flag = $ctx->readJson('import.json', []);
        if (!empty($flag['done_at'])) {
            return false;
        }
        $storage = $ctx->app()->storageDir();
        $legacyDir = $storage . '/plugins/' . $legacyType;
        $ownSettings = $ctx->dataDir() . '/settings.local.json';
        $imported = false;
        if (is_dir($legacyDir) && !is_file($ownSettings)) {
            $old = [];
            if (in_array($legacyType, $ctx->app()->plugins()->enabledIds(), true)) {
                $old = $ctx->app()->plugins()->contextFor($legacyType)->settings();
            }
            if ($old === [] && is_file($legacyDir . '/settings.local.json')) {
                $old = $ctx->app()->jsonStore()->read($legacyDir . '/settings.local.json', []);
            }
            if ($old !== []) {
                $keep = array_intersect_key($old, array_flip(['ics_url', 'calendar_url', 'timezone', 'weeks', 'locations']));
                // The earlier plugin had no heading of its own (its pages already have one): keep them as they were.
                $ctx->saveSettings($keep + ['heading' => '']);
                $imported = true;
            }
            $feed = $ctx->app()->jsonStore()->read($legacyDir . '/feed.json', []);
            if ($feed !== [] && $ctx->readJson('feed.json', []) === []) {
                $ctx->writeJson('feed.json', $feed);
                $imported = true;
            }
        }
        $ctx->writeJson('import.json', ['done_at' => gmdate('c'), 'imported' => $imported]);
        return $imported;
    };

    $config = static function (PluginContext $ctx) use ($defaultZone): array {
        $s = $ctx->settings();
        $tz = IcsAgenda::zone((string) ($s['timezone'] ?? '')) ?? IcsAgenda::zone($defaultZone()) ?? new DateTimeZone('UTC');
        return [
            'ics_url' => trim((string) ($s['ics_url'] ?? '')),
            'calendar_url' => trim((string) ($s['calendar_url'] ?? '')),
            'heading' => trim((string) ($s['heading'] ?? '')),
            'tz' => $tz,
            'weeks' => max(1, min(26, (int) ($s['weeks'] ?? 4))),
            'locations' => in_array($s['locations'] ?? '', ['unusual', 'all', 'none'], true) ? (string) $s['locations'] : 'unusual',
        ];
    };

    // Fetch and expand the feed; keeps the last good occurrences when a fetch fails.
    $fetch = static function (PluginContext $ctx) use ($config, $horizonWeeks): array {
        $c = $config($ctx);
        $state = $ctx->readJson('feed.json', []);
        $state['checked_at'] = time();
        if ($c['ics_url'] === '') {
            $state['error'] = 'No calendar address is set yet: add one on the Calendar page.';
            $ctx->writeJson('feed.json', $state);
            return $state;
        }
        $res = $ctx->http()->request($c['ics_url'], ['timeout' => 20, 'max_bytes' => 12 * 1024 * 1024, 'headers' => ['Accept' => 'text/calendar']]);
        if (!$res['ok'] || !str_contains($res['body'], 'BEGIN:VCALENDAR')) {
            $state['error'] = $res['ok']
                ? 'The address answered, but not with a calendar.'
                : 'Could not fetch the calendar: ' . ($res['error'] !== '' ? $res['error'] : 'HTTP ' . $res['status']) . '.';
            $ctx->writeJson('feed.json', $state);
            return $state;
        }
        $parsed = IcsAgenda::parse($res['body'], $c['tz']->getName());
        $from = new DateTimeImmutable('today', $c['tz']);
        $state = [
            'checked_at' => time(),
            'ok_at' => time(),
            'error' => '',
            'name' => $parsed['name'],
            'feed_events' => count($parsed['events']),
            'from' => $from->format('Y-m-d'),
            'occurrences' => IcsAgenda::occurrences($parsed['events'], $from, $from->modify('+' . $horizonWeeks . ' weeks'), $c['tz']),
        ];
        $ctx->writeJson('feed.json', $state);
        return $state;
    };

    $refresh = static function (PluginContext $ctx) use ($fetch, $importLegacy, $type, $legacyType): array {
        $importLegacy($ctx);
        $state = $fetch($ctx);
        $state['pages_updated'] = $ctx->rerenderEmbeds($type);
        // Pages still carrying the earlier plugin's embeds, while that plugin is off.
        if (!in_array($legacyType, $ctx->app()->plugins()->enabledIds(), true)) {
            $state['pages_updated'] += $ctx->rerenderEmbeds($legacyType);
        }
        return $state;
    };

    $render = static function (PluginContext $ctx, string $embedId) use ($config, $fetch, $importLegacy): string {
        $importLegacy($ctx);
        $c = $config($ctx);
        $state = $ctx->readJson('feed.json', []);
        if (!isset($state['occurrences']) && $c['ics_url'] !== '' && time() - (int) ($state['checked_at'] ?? 0) > 600) {
            $state = $fetch($ctx); // first use: load the feed once
        }
        return AgendaView::render((array) ($state['occurrences'] ?? []), [
            'days' => $embedId === 'week' ? 7 : $c['weeks'] * 7,
            'locations' => $c['locations'],
            'calendar_url' => $c['calendar_url'],
            'ok_at' => (int) ($state['ok_at'] ?? 0),
            'heading' => $embedId === 'week' && $c['heading'] !== '' ? 'This week' : $c['heading'],
        ], new DateTimeImmutable('now', $c['tz']));
    };

    $renderer = static function (array $attrs, string $pageRelPath, PluginContext $ctx) use ($render): array {
        $id = (string) ($attrs['data-embed-id'] ?? 'main');
        return ['html' => $render($ctx, $id === 'week' ? 'week' : 'main'), 'css' => ['agenda.css'], 'js' => ['calendar.js']];
    };

    $r->embed($type, $renderer, [
        'label' => 'Calendar',
        'insertable' => true,
        'editPage' => 'settings',
        'listItems' => static function (PluginContext $ctx) use ($config): array {
            $c = $config($ctx);
            $heading = $c['heading'] !== '' ? $c['heading'] : 'Upcoming events';
            return [
                ['id' => 'main', 'label' => $heading . ' (next ' . $c['weeks'] . ' weeks)'],
                ['id' => 'week', 'label' => 'This week (next 7 days)'],
            ];
        },
    ]);
    // Alias: pages made with the earlier plugin keep working. While that plugin is enabled, its own registration wins.
    $r->embed($legacyType, $renderer, ['label' => 'Calendar', 'insertable' => false, 'editPage' => 'settings', 'alias' => true]);

    // About hourly (50 minutes, so an hourly cron run a few seconds early still counts).
    $r->schedule('refresh', static function (PluginContext $ctx) use ($refresh): void {
        $refresh($ctx);
    }, 3000);

    $r->on('plugin.enabled', static function (array $payload, PluginContext $ctx) use ($importLegacy, $type): void {
        if (($payload['plugin'] ?? '') === $type) {
            $importLegacy($ctx);
        }
    });

    $r->adminPage('settings', 'Calendar', static function (PluginContext $ctx, Request $req, array $user) use ($config, $importLegacy): string {
        $importLegacy($ctx);
        $s = $ctx->settings();
        $c = $config($ctx);
        $state = $ctx->readJson('feed.json', []);
        $occ = (array) ($state['occurrences'] ?? []);
        $now = new DateTimeImmutable('now', $c['tz']);
        $when = static fn(int $ts): string => $ts > 0 ? (new DateTimeImmutable('@' . $ts))->setTimezone($c['tz'])->format('M j, Y, g:i A') : 'never';
        $upcoming = array_values(array_filter($occ, static fn(array $o): bool => $o['a'] ? $o['de'] > $now->format('Y-m-d') : (new DateTimeImmutable($o['e'])) > $now));

        ob_start();
        ?>
        <div class="ws-grid ws-grid--2">
          <section class="ws-card">
            <div class="ws-card__head"><h2>Calendar</h2></div>
            <p class="ws-muted">Shows a public calendar on your pages as a list of upcoming events, in the site's own style. To add it to a page, choose <strong>Embed → Calendar</strong> in the editor. Pages update by themselves when the calendar changes.</p>
            <?php if ($c['ics_url'] === ''): ?>
              <p class="ws-small"><strong>First, add the calendar's iCal address</strong> under Settings.</p>
            <?php endif; ?>
            <p class="ws-small">
              <strong>Calendar:</strong> <?= h((string) ($state['name'] ?? '') ?: '—') ?><br>
              <strong>Last checked:</strong> <?= h($when((int) ($state['checked_at'] ?? 0))) ?><br>
              <strong>Last loaded:</strong> <?= h($when((int) ($state['ok_at'] ?? 0))) ?><?= isset($state['feed_events']) ? ' (' . (int) $state['feed_events'] . ' events in the feed)' : '' ?>
            </p>
            <?php if (!empty($state['error'])): ?><p class="ws-small"><strong>Problem:</strong> <?= h((string) $state['error']) ?></p><?php endif; ?>
            <form method="post" action="<?= h($ctx->actionUrl('refresh')) ?>">
              <?= $ctx->csrfField() ?>
              <button type="submit" class="ws-btn">Refresh now</button>
            </form>
            <p class="ws-muted ws-small">The calendar is checked about once an hour: from visits to the site, from <code>php edit/cli.php cron</code> if the server runs it, and when someone opens the Pages screen. Events that have ended are hidden in visitors' browsers in between.</p>
            <?php if ($upcoming !== []): ?>
              <h3>Coming up</h3>
              <ul class="ws-list">
                <?php foreach (array_slice($upcoming, 0, 12) as $o): ?>
                  <li class="ws-list__row"><div>
                    <strong><?= h((string) $o['t']) ?></strong>
                    <div class="ws-muted ws-small"><?= h($o['a']
                        ? (new DateTimeImmutable($o['d'] . ' 12:00', $c['tz']))->format('D, M j')
                            . ($o['de'] > (new DateTimeImmutable($o['d'] . ' 12:00', $c['tz']))->modify('+1 day')->format('Y-m-d')
                                ? ' – ' . (new DateTimeImmutable($o['de'] . ' 12:00', $c['tz']))->modify('-1 day')->format('D, M j') : '')
                            . ', all day'
                        : (new DateTimeImmutable($o['s']))->setTimezone($c['tz'])->format('D, M j, g:i A')) ?><?= $o['l'] !== '' ? ' · ' . h((string) $o['l']) : '' ?></div>
                  </div></li>
                <?php endforeach; ?>
              </ul>
            <?php endif; ?>
          </section>
          <section class="ws-card">
            <h2>Settings</h2>
            <form method="post" action="<?= h($ctx->actionUrl('save')) ?>" class="ws-stack">
              <?= $ctx->csrfField() ?>
              <label class="ws-field">
                <span>Calendar feed (iCal address)</span>
                <input type="url" name="ics_url" required value="<?= h((string) $s['ics_url']) ?>" placeholder="https://calendar.google.com/calendar/ical/…/public/basic.ics">
                <small class="ws-muted">In Google Calendar: Settings → the calendar → <em>Public address in iCal format</em>. <code>webcal://</code> addresses work too.</small>
              </label>
              <label class="ws-field">
                <span>Heading</span>
                <input type="text" name="heading" maxlength="80" value="<?= h((string) $s['heading']) ?>" placeholder="Upcoming events">
                <small class="ws-muted">Shown above the list, for example “Upcoming services”. Leave empty when the page already has a heading.</small>
              </label>
              <label class="ws-field">
                <span>“Full calendar” link</span>
                <input type="url" name="calendar_url" value="<?= h((string) $s['calendar_url']) ?>">
                <small class="ws-muted">Optional. Leave empty to hide the link.</small>
              </label>
              <div class="ws-grid ws-grid--2">
                <label class="ws-field">
                  <span>Weeks to show</span>
                  <input type="number" name="weeks" min="1" max="26" value="<?= (int) $c['weeks'] ?>">
                </label>
                <label class="ws-field">
                  <span>Time zone</span>
                  <input type="text" name="timezone" value="<?= h($c['tz']->getName()) ?>" placeholder="Europe/London">
                </label>
              </div>
              <label class="ws-field">
                <span>Show locations</span>
                <select name="locations">
                  <?php foreach (['unusual' => 'Only when not the usual place', 'all' => 'Always', 'none' => 'Never'] as $k => $label): ?>
                    <option value="<?= h($k) ?>" <?= $c['locations'] === $k ? 'selected' : '' ?>><?= h($label) ?></option>
                  <?php endforeach; ?>
                </select>
              </label>
              <button type="submit" class="ws-btn ws-btn--primary">Save and refresh</button>
            </form>
          </section>
        </div>
        <?php
        return (string) ob_get_clean();
    }, ['auth' => 'user', 'nav' => true]);

    $report = static function (PluginContext $ctx, array $state) use ($config): void {
        if (!empty($state['error'])) {
            Flash::error((string) $state['error']);
            return;
        }
        $c = $config($ctx);
        $until = (new DateTimeImmutable('today', $c['tz']))->modify('+' . $c['weeks'] . ' weeks')->format('Y-m-d');
        $shown = count(array_filter((array) ($state['occurrences'] ?? []), static fn(array $o): bool => $o['d'] < $until));
        $n = (int) ($state['pages_updated'] ?? 0);
        Flash::success('Calendar loaded: ' . $shown . ' event' . ($shown === 1 ? '' : 's') . ' in the next ' . $c['weeks'] . ' week' . ($c['weeks'] === 1 ? '' : 's') . '. '
            . ($n === 0 ? 'No page needed updating.' : $n . ' page' . ($n === 1 ? '' : 's') . ' updated.'));
    };

    $r->action('refresh', static function (PluginContext $ctx, Request $req) use ($refresh, $report): Response {
        $report($ctx, $refresh($ctx));
        return Response::redirect($ctx->pageUrl('settings'));
    }, ['methods' => ['POST'], 'auth' => 'user', 'csrf' => true]);

    $r->action('save', static function (PluginContext $ctx, Request $req) use ($refresh, $report, $defaultZone): Response {
        $url = trim($req->inputString('ics_url'));
        $url = preg_replace('#^webcals?://#i', 'https://', $url) ?? $url;
        $link = trim($req->inputString('calendar_url'));
        $tzId = trim($req->inputString('timezone'));
        $heading = trim(preg_replace('/\s+/u', ' ', $req->inputString('heading')) ?? '');
        $errors = [];
        if (!preg_match('#^https?://[^\s]+$#i', $url) || filter_var($url, FILTER_VALIDATE_URL) === false) {
            $errors[] = 'The calendar feed must be a web address (https://…).';
        }
        if ($link !== '' && (!preg_match('#^https?://[^\s]+$#i', $link) || filter_var($link, FILTER_VALIDATE_URL) === false)) {
            $errors[] = 'The “Full calendar” link must be a web address.';
        }
        if ($tzId !== '' && IcsAgenda::zone($tzId) === null) {
            $errors[] = 'Unknown time zone “' . $tzId . '”. Use a name such as Europe/London or America/New_York.';
        }
        if ($errors !== []) {
            Flash::error(implode(' ', $errors));
            return Response::redirect($ctx->pageUrl('settings'));
        }
        $locations = $req->inputString('locations');
        $ctx->saveSettings([
            'ics_url' => $url,
            'calendar_url' => $link,
            'heading' => mb_substr($heading, 0, 80),
            'timezone' => $tzId !== '' ? $tzId : $defaultZone(),
            'weeks' => max(1, min(26, $req->inputInt('weeks', 4))),
            'locations' => in_array($locations, ['unusual', 'all', 'none'], true) ? $locations : 'unusual',
        ]);
        $report($ctx, $refresh($ctx));
        return Response::redirect($ctx->pageUrl('settings'));
    }, ['methods' => ['POST'], 'auth' => 'user', 'csrf' => true]);
};
