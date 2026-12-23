# WYSite Plugin Authoring Guide (API v1)

Dashboard plugin pages and actions require an administrator, including plugins registered with the older `auth=user` option. Editors can still insert existing embeds in content.

WYSite 2.0 includes a first-class, **zero-database** plugin system designed so you can extend your static site with embeds (Substack feeds, photo galleries, calendars), Studio admin workspaces (wikis, directories), scheduled sync tasks, and lightweight public PHP endpoints (contact forms, discussion boards, access gates) without ever touching core files.

## Folder Structure

Place each plugin inside `edit/plugins/<plugin-id>/`:

```
edit/plugins/my-plugin/
├── plugin.json        # Manifest (required)
├── plugin.php         # Entrypoint returning a closure (required)
└── public/            # Optional browser assets copied to /assets/plugins/my-plugin/ on enable
    ├── widget.css
    └── widget.js
```

Plugins are **disabled by default** until an administrator enables them in **Settings → Plugins** (or `php edit/cli.php plugins enable my-plugin`).

## `plugin.json` Manifest

```json
{
  "id": "substack-feed",
  "name": "Substack Feed",
  "version": "1.0.0",
  "api": 1,
  "description": "Displays recent posts from a Substack RSS feed as static HTML.",
  "requires": {
    "php": "8.2",
    "extensions": ["curl"]
  }
}
```

## `plugin.php` Entrypoint

`plugin.php` receives a `WYSite\Plugins\Registrar` instance:

```php
<?php
declare(strict_types=1);

defined('WYSITE_APP') || exit;

use WYSite\Http\Request;
use WYSite\Http\Response;
use WYSite\Plugins\PluginContext;
use WYSite\Plugins\Registrar;
use function WYSite\h;

return static function (Registrar $r): void {
    // 1. Register an insertable ProseMirror Embed
    //    Saved in pages as: <div class="wysite-embed" data-wysite-embed="substack" data-embed-id="main">...</div>
    $r->embed('substack', static function (array $attrs, string $pageRelPath, PluginContext $ctx): array {
        $items = $ctx->readJson('feed-cache.json', ['items' => []])['items'] ?? [];
        $html = '<ul class="substack-list">';
        foreach (array_slice($items, 0, 5) as $item) {
            $html .= '<li><a href="' . h($item['url']) . '">' . h($item['title']) . '</a></li>';
        }
        $html .= '</ul>';
        return [
            'html' => $html,
            'css'  => ['widget.css'], // auto-injected into <head> on pages using this embed
            'js'   => [],             // auto-injected before </body> & allowlisted by Sanitizer
        ];
    }, [
        'label'      => 'Substack Feed',
        'insertable' => true,
        'editPage'   => 'manage',
        'listItems'  => static fn(PluginContext $ctx): array => [
            ['id' => 'main', 'label' => 'Latest Posts'],
        ],
    ]);

    // 2. Register a Studio sidebar page
    $r->adminPage('manage', 'Substack', static function (PluginContext $ctx, Request $req, array $user): string {
        return '<section class="ws-card"><h2>Substack Feed</h2>...</section>';
    }, ['auth' => 'admin', 'nav' => true]);

    // 3. Register a CSRF-protected POST action
    $r->action('sync', static function (PluginContext $ctx, Request $req, array $user): Response {
        // Use $ctx->app()->http()->get($feedUrl) for SSRF-safe HTTP fetching!
        $ctx->rerenderEmbeds('substack', 'main');
        return Response::redirect($ctx->pageUrl('manage'));
    }, ['methods' => ['POST'], 'auth' => 'admin', 'csrf' => true]);

    // 4. Register a scheduled background sync, at most once per interval (seconds, minimum 60). It runs from page
    //    views (edit/tick.php), from `edit/cli.php cron`, or when an editor opens Pages: see "Scheduled work".
    $r->schedule('refresh-feed', static function (PluginContext $ctx): void {
        // Fetch RSS, write $ctx->writeJson('feed-cache.json', ...), and $ctx->rerenderEmbeds('substack');
    }, 3600);

    // 5. Register media references so Media Cleanup never deletes plugin-used files
    $r->mediaReferences(static function (PluginContext $ctx): array {
        return []; // list of site-relative asset paths, e.g. ['assets/uploads/cover.jpg']
    });

    // 6. Optional: Register a lightweight public endpoint (served at /edit/public.php?plugin=my-plugin&route=submit)
    $r->publicRoute('submit', static function (PluginContext $ctx, Request $req): Response {
        return Response::json(['ok' => true]);
    }, ['methods' => ['POST']]);

    // 7. Optional: Subscribe to lifecycle events ('page.saved', 'page.deleted', 'site.exported')
    $r->on('page.saved', static function (array $payload, PluginContext $ctx): void {
        // React to page edits
    });
};
```

## `PluginContext` API Reference

All plugin storage is automatically scoped under `edit/storage/plugins/<id>/` with `0600` atomic writes:

- `$ctx->readJson(string $relPath, array $default = []): array`
- `$ctx->writeJson(string $relPath, array $data): void`
- `$ctx->updateJson(string $relPath, callable $mutator, array $default = []): array` (flock-safe atomic read-modify-write)
- `$ctx->appendJsonl(string $relPath, array $record): void` (append-only logs, comments, submissions)
- `$ctx->dataDir(): string`
- `$ctx->pageUrl(string $slug, array $query = []): string`
- `$ctx->actionUrl(string $actionName): string`
- `$ctx->publicAssetUrl(string $file): string`
- `$ctx->csrfField(): string` / `$ctx->csrfToken(): string`
- `$ctx->rerenderEmbeds(string $embedType, ?string $embedId = null): int` — re-renders every site page containing that embed!
- `$ctx->app(): \WYSite\App` — access SSRF-safe `http()`, `media()`, `pageIndex()`, `pages()`, etc.

## Security & CSP Rules for Plugins

1. **Zero inline `<script>` in Studio admin views** — Studio pages run under `script-src 'self'`. Use standard HTML forms, `studio.js` hooks (`data-ws-confirm`, `data-ws-open-dialog`, `data-ws-copy`), or external JS files.
2. **Escape all output** with `WYSite\h()`.
3. **Never write directly to user-supplied paths** — always sanitize IDs (`preg_replace('/[^a-z0-9-]+/', '', ...)`) and use `$ctx->writeJson()`.
4. **External HTTP requests** should go through `$ctx->app()->http()` so SSRF protection and DNS pinning apply automatically.

See `edit/plugins/gallery/plugin.php` for a complete production reference plugin, and `edit/plugins/latest-posts/` for a finished version of the feed example above.

## Scheduled work

Scheduled drafts and plugin schedules (`$r->schedule(name, task, intervalSeconds)`) need something to start them,
because public pages are static files. Three things can:

- **Page views (default, no setup).** Adopted pages load `edit/assets/tick.js`, which sends one empty beacon to
  `edit/tick.php`, at most once per browser every 15 minutes and only from a visible tab. `tick.php` answers
  `204` at once. When nothing is due it reads one small state file and stops, without loading WYSite or any
  plugin. When work is due it runs it after answering, under a lock, at most once a minute per site. Turn it off
  under Settings → Site ("Let page views run scheduled work"), then rebuild pages.
- **Server cron (optional):** `php edit/cli.php cron` runs due work at once.
- **The dashboard:** opening Pages runs due work.

Settings → System shows when scheduled work last ran and what triggered it.

**Trade-off.** The visitor whose page view starts a refresh still gets the page as it was; the next visitor sees
the refreshed page. On a quiet site the first visitor after a long gap can see an outdated page. A plugin that
shows time-sensitive content should also hide expired items in the browser (the bundled Calendar marks each event
with `data-ends` and hides past ones with a small script), or recommend cron.
