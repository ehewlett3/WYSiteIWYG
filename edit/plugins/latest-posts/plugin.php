<?php
declare(strict_types=1);

defined('WYSITE_APP') || exit;

use WYSite\Http\Flash;
use WYSite\Http\Request;
use WYSite\Http\Response;
use WYSite\Plugins\PluginContext;
use WYSite\Plugins\Registrar;
use WYSitePlugins\LatestPosts\FeedReader;
use WYSitePlugins\LatestPosts\PostsView;
use function WYSite\h;

class_exists(FeedReader::class, false) || require __DIR__ . '/lib/FeedReader.php';
class_exists(PostsView::class, false) || require __DIR__ . '/lib/PostsView.php';

/**
 * Latest Posts: shows the newest posts or episodes of an RSS or Atom feed (Substack, a blog, a podcast) as cards.
 * The feed is fetched about hourly (scheduled work: page views, cron or the dashboard) and stored in
 * edit/storage/plugins/latest-posts/feed.json; pages are rewritten only when their output changes. With nothing to
 * show, or after a failed fetch, pages keep what they have.
 */
return static function (Registrar $r): void {
    $type = 'latest-posts';
    $maxCount = 12;

    $r->settings([
        ['key' => 'feed_url', 'label' => 'Feed address', 'type' => 'url', 'default' => ''],
        ['key' => 'count', 'label' => 'Posts to show', 'type' => 'number', 'default' => 3],
        ['key' => 'show', 'label' => 'Which posts', 'type' => 'select', 'default' => 'all',
            'options' => ['all' => 'All posts', 'audio' => 'Only posts with audio']],
        ['key' => 'player', 'label' => 'Audio player', 'type' => 'select', 'default' => 'yes',
            'options' => ['yes' => 'Show', 'no' => 'Hide']],
        ['key' => 'link_text', 'label' => 'Link text', 'type' => 'text', 'default' => 'Read more'],
        ['key' => 'timezone', 'label' => 'Time zone', 'type' => 'text', 'default' => ''],
    ]);

    $zone = static function (string $id): ?DateTimeZone {
        try {
            return $id !== '' ? new DateTimeZone($id) : null;
        } catch (\Throwable) {
            return null;
        }
    };

    $config = static function (PluginContext $ctx) use ($zone, $maxCount): array {
        $s = $ctx->settings();
        return [
            'feed_url' => trim((string) $s['feed_url']),
            'count' => max(1, min($maxCount, (int) $s['count'])),
            'audio_only' => $s['show'] === 'audio',
            'player' => $s['player'] !== 'no',
            'link_text' => trim((string) $s['link_text']),
            'tz' => $zone(trim((string) $s['timezone'])) ?? $zone(date_default_timezone_get()) ?? new DateTimeZone('UTC'),
        ];
    };

    // Fetch the feed; keeps the last good posts when that fails.
    $fetch = static function (PluginContext $ctx) use ($config): array {
        $url = $config($ctx)['feed_url'];
        $state = $ctx->readJson('feed.json', []);
        $state['checked_at'] = time();
        $state['error'] = '';
        if (($state['url'] ?? $url) !== $url) {
            unset($state['items'], $state['name'], $state['ok_at']); // another feed's posts are no fallback
        }
        $state['url'] = $url;
        if ($url === '') {
            $state['error'] = 'No feed address is set yet: add one on the Latest Posts page.';
        } else {
            $res = $ctx->http()->request($url, ['timeout' => 20, 'max_bytes' => 12 * 1024 * 1024,
                'headers' => ['Accept' => 'application/rss+xml, application/atom+xml, application/xml;q=0.9, text/xml;q=0.8']]);
            $feed = $res['ok'] ? FeedReader::parse($res['body']) : null;
            if (!$res['ok']) {
                $state['error'] = 'Could not fetch the feed: ' . ($res['error'] !== '' ? $res['error'] : 'HTTP ' . $res['status']) . '.';
            } elseif ($feed === null) {
                $state['error'] = 'The address answered, but not with an RSS or Atom feed.';
            } elseif ($feed['items'] === []) {
                $state['error'] = 'The feed has no posts.';
            } else {
                $state = ['ok_at' => time(), 'name' => $feed['name'], 'items' => $feed['items']] + $state;
            }
        }
        $ctx->writeJson('feed.json', $state);
        return $state;
    };

    $refresh = static function (PluginContext $ctx) use ($fetch, $type): array {
        $state = $fetch($ctx);
        $state['pages_updated'] = $ctx->rerenderEmbeds($type);
        return $state;
    };

    $r->embed($type, static function (array $attrs, string $pageRelPath, PluginContext $ctx) use ($config, $fetch): array {
        $c = $config($ctx);
        $state = $ctx->readJson('feed.json', []);
        if (!isset($state['items']) && $c['feed_url'] !== '' && time() - (int) ($state['checked_at'] ?? 0) > 600) {
            $state = $fetch($ctx); // first use: load the feed once
        }
        $items = PostsView::pick((array) ($state['items'] ?? []), $c['count'], $c['audio_only']);
        if ($items === []) {
            return []; // no 'html': the page keeps what it has
        }
        return ['html' => PostsView::render($items, $c), 'css' => ['posts.css']];
    }, [
        'label' => 'Latest Posts',
        'insertable' => true,
        'editPage' => 'settings',
        'listItems' => static function (PluginContext $ctx) use ($config): array {
            $name = (string) ($ctx->readJson('feed.json', [])['name'] ?? '');
            return [['id' => 'main', 'label' => ($name !== '' ? $name : 'Latest posts') . ' (newest ' . $config($ctx)['count'] . ')']];
        },
    ]);

    // About hourly (50 minutes, so an hourly cron run a few seconds early still counts).
    $r->schedule('refresh', static function (PluginContext $ctx) use ($refresh): void {
        $refresh($ctx);
    }, 3000);

    $r->adminPage('settings', 'Latest Posts', static function (PluginContext $ctx, Request $req, array $user) use ($config, $maxCount): string {
        $s = $ctx->settings();
        $c = $config($ctx);
        $state = $ctx->readJson('feed.json', []);
        $shown = PostsView::pick((array) ($state['items'] ?? []), $c['count'], $c['audio_only']);
        $when = static fn(int $ts, string $format = 'M j, Y, g:i A'): string => $ts > 0 ? (new DateTimeImmutable('@' . $ts))->setTimezone($c['tz'])->format($format) : 'never';
        $options = static function (array $labels, string $current): string {
            $html = '';
            foreach ($labels as $k => $label) {
                $html .= '<option value="' . h($k) . '"' . ($current === $k ? ' selected' : '') . '>' . h($label) . '</option>';
            }
            return $html;
        };

        ob_start();
        ?>
        <div class="ws-grid ws-grid--2">
          <section class="ws-card">
            <div class="ws-card__head"><h2>Latest Posts</h2></div>
            <p class="ws-muted">Shows the newest posts or episodes from a Substack, blog or podcast on your pages, in the site's own style. To add them to a page, choose <strong>Embed → Latest Posts</strong> in the editor. Pages update by themselves when something new is published.</p>
            <?php if ($c['feed_url'] === ''): ?>
              <p class="ws-small"><strong>First, add the feed's address</strong> under Settings.</p>
            <?php endif; ?>
            <p class="ws-small">
              <strong>Feed:</strong> <?= h((string) ($state['name'] ?? '') ?: '—') ?><br>
              <strong>Last checked:</strong> <?= h($when((int) ($state['checked_at'] ?? 0))) ?><br>
              <strong>Last loaded:</strong> <?= h($when((int) ($state['ok_at'] ?? 0))) ?>
            </p>
            <?php if (!empty($state['error'])): ?><p class="ws-small"><strong>Problem:</strong> <?= h((string) $state['error']) ?></p><?php endif; ?>
            <form method="post" action="<?= h($ctx->actionUrl('refresh')) ?>">
              <?= $ctx->csrfField() ?>
              <button type="submit" class="ws-btn">Refresh now</button>
            </form>
            <p class="ws-muted ws-small">The feed is checked about once an hour: from visits to the site, from <code>php edit/cli.php cron</code> if the server runs it, and when someone opens the Pages screen.</p>
            <?php if ($shown !== []): ?>
              <h3>Showing now</h3>
              <ul class="ws-list">
                <?php foreach ($shown as $i): ?>
                  <li class="ws-list__row"><div>
                    <strong><?= h((string) $i['title']) ?></strong>
                    <div class="ws-muted ws-small"><?= h($i['at'] > 0 ? $when((int) $i['at'], 'F j, Y') : 'No date') ?><?= $i['audio'] !== '' ? ' · audio' : '' ?></div>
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
                <span>Feed address (RSS or Atom)</span>
                <input type="url" name="feed_url" required value="<?= h((string) $s['feed_url']) ?>" placeholder="https://example.substack.com/feed">
                <small class="ws-muted">For Substack, the publication's address followed by <code>/feed</code>. Most blogs and podcasts have one too.</small>
              </label>
              <div class="ws-grid ws-grid--2">
                <label class="ws-field">
                  <span>Posts to show</span>
                  <input type="number" name="count" min="1" max="<?= $maxCount ?>" value="<?= $c['count'] ?>">
                </label>
                <label class="ws-field">
                  <span>Which posts</span>
                  <select name="show"><?= $options(['all' => 'All posts', 'audio' => 'Only posts with audio'], $c['audio_only'] ? 'audio' : 'all') ?></select>
                </label>
                <label class="ws-field">
                  <span>Audio player</span>
                  <select name="player"><?= $options(['yes' => 'Show', 'no' => 'Hide'], $c['player'] ? 'yes' : 'no') ?></select>
                </label>
                <label class="ws-field">
                  <span>Time zone</span>
                  <input type="text" name="timezone" value="<?= h($c['tz']->getName()) ?>" placeholder="Europe/London">
                </label>
              </div>
              <label class="ws-field">
                <span>Link text</span>
                <input type="text" name="link_text" maxlength="80" value="<?= h((string) $s['link_text']) ?>" placeholder="Read more">
                <small class="ws-muted">Shown at the foot of each card, for example “Read and listen on Substack”. Leave empty to hide it: titles are links too.</small>
              </label>
              <button type="submit" class="ws-btn ws-btn--primary">Save and refresh</button>
            </form>
          </section>
        </div>
        <?php
        return (string) ob_get_clean();
    }, ['auth' => 'user', 'nav' => true]);

    $report = static function (array $state): void {
        if (!empty($state['error'])) {
            Flash::error((string) $state['error']);
            return;
        }
        $n = (int) ($state['pages_updated'] ?? 0);
        Flash::success('Feed loaded. ' . ($n === 0 ? 'No page needed updating.' : $n . ' page' . ($n === 1 ? '' : 's') . ' updated.'));
    };

    $r->action('refresh', static function (PluginContext $ctx, Request $req) use ($refresh, $report): Response {
        $report($refresh($ctx));
        return Response::redirect($ctx->pageUrl('settings'));
    }, ['methods' => ['POST'], 'auth' => 'user', 'csrf' => true]);

    $r->action('save', static function (PluginContext $ctx, Request $req) use ($refresh, $report, $zone, $maxCount): Response {
        $url = trim($req->inputString('feed_url'));
        $tzId = trim($req->inputString('timezone'));
        $errors = [];
        if (!preg_match('#^https?://[^\s]+$#i', $url) || filter_var($url, FILTER_VALIDATE_URL) === false) {
            $errors[] = 'The feed must be a web address (https://…).';
        }
        if ($tzId !== '' && $zone($tzId) === null) {
            $errors[] = 'Unknown time zone “' . $tzId . '”. Use a name such as Europe/London or America/New_York.';
        }
        if ($errors !== []) {
            Flash::error(implode(' ', $errors));
            return Response::redirect($ctx->pageUrl('settings'));
        }
        $ctx->saveSettings([
            'feed_url' => $url,
            'count' => max(1, min($maxCount, $req->inputInt('count', 3))),
            'show' => $req->inputString('show') === 'audio' ? 'audio' : 'all',
            'player' => $req->inputString('player') === 'no' ? 'no' : 'yes',
            'link_text' => mb_substr(trim(preg_replace('/\s+/u', ' ', $req->inputString('link_text')) ?? ''), 0, 80),
            'timezone' => $tzId,
        ]);
        $report($refresh($ctx));
        return Response::redirect($ctx->pageUrl('settings'));
    }, ['methods' => ['POST'], 'auth' => 'user', 'csrf' => true]);
};
