# Writing a WYSiteIWYG plugin

A plugin adds a feature in its own folder, `edit/plugins/<id>/`. It can add dashboard pages and actions, embeds that pages can contain, public routes under the site (such as `/members/`), settings, scheduled tasks and event hooks. Core files are never edited.

The bundled plugins are the reference: `edit/plugins/gallery/` (admin pages, actions, embeds, public assets, media references, a service) and `edit/plugins/members/` (public routes, SQLite, a service, protected folders). Read them alongside this guide.

## Folder layout

```text
edit/plugins/<id>/
  plugin.json       manifest (required)
  plugin.php        returns function (Registrar $r): void (required)
  assets/           dashboard-side CSS and JS, web-readable
  public/           files published to <site>/assets/plugins/<id>/ when enabled
  src/, views/      anything else; not web-readable
```

The folder name is the plugin id. It must be 2 to 40 lowercase letters, digits or single hyphens. Web servers serve only each plugin's `assets/` folder (see the README's nginx rules and `edit/plugins/.htaccess`), so PHP code and views belong in `src/` or `views/`.

A plugin on disk is **disabled** until an administrator enables it (**Settings → Plugins**, or `php edit/cli.php plugins enable <id>`). Enabling publishes its `public/` files and any public route. Disabling removes the public route stub and the published assets again. To delete a plugin, disable it first, then delete its folder.

## plugin.json

```json
{
  "id": "substack",
  "name": "Substack latest post",
  "version": "1.0.0",
  "api": 1,
  "description": "Shows the newest post from a Substack publication.",
  "requires": { "php": ["json"], "plugins": [] }
}
```

- `id` must equal the folder name.
- `name` and `version` are required strings.
- `api` must be `1` (the only supported version).
- `requires.php` lists PHP extensions the plugin needs, such as `pdo_sqlite`. A missing one is shown on the Plugins screen with the missing names, and the plugin does not load.
- `requires.plugins` lists other plugin ids that must be enabled first.

## plugin.php and the guard

Every PHP file in a plugin starts with the guard:

```php
<?php
defined('WYSITE_APP') || exit;
```

nginx would run a PHP file requested directly from the web, so the guard stops that. In a namespaced file, put it **after** the `namespace` line. Use `__DIR__` for paths. `plugin.php` returns a function that receives the Registrar:

```php
<?php
defined('WYSITE_APP') || exit;

use WYSiteIWYG\Plugins\PluginContext;
use WYSiteIWYG\Plugins\Registrar;

require_once __DIR__ . '/src/Thing.php';

return static function (Registrar $r): void {
    // register everything here
};
```

Registration only collects. If `plugin.php` throws, the plugin is marked failed with the error, and the rest of the app keeps working. Registering the same name twice throws.

## Registrar API

Names (slugs, actions, embed types, mounts, services and events) use lowercase letters, digits and single hyphens, at most 40 characters.

### adminPage

```php
$r->adminPage('list', 'Things', static function (PluginContext $ctx): string {
    return '<h2>Things</h2>';
}, ['auth' => 'admin', 'nav' => true, 'scripts' => ['admin.js'], 'styles' => ['admin.css']]);
```

`$render(PluginContext $ctx): string` returns the body, which is shown inside the dashboard layout at `?action=plugin&plugin=<id>&page=<slug>`. `auth` is `admin` (default) or `user`. `nav: true` adds the page to the dashboard menu. `scripts` and `styles` are files in `assets/`.

### action

```php
$r->action('save', static function (PluginContext $ctx): array {
    $ctx->storage()->writeJson('note', ['text' => (string) ($_POST['text'] ?? '')]);
    return ['ok' => true];
}, ['response' => 'json']);
```

Reached at `?action=plugin-do&plugin=<id>&do=<name>`. Options: `methods` (default `['POST']`), `auth` (`admin` by default, or `user` or `none`), `csrf` (on for POST by default), `response` (`html` by default, or `json`). The Router enforces these, so the handler does not check CSRF or sign-in itself. A `json` handler returns an array, which is sent as JSON. An `html` handler returns a string rendered in the layout, or redirects.

### embed

```php
$r->embed('substack-latest', new SubstackEmbed(), [
    'label' => 'Latest Substack post',
    'insertable' => true,
    'editPage' => 'settings',
]);
```

Registers an embed type. See [Embeds](#embeds). `label` is shown in the editor. `insertable` puts it in the editor's Insert menu. `editPage` is a slug of this plugin's admin page, which the editor's **Edit** button opens with `&id=<embed id>`. `items` is an optional `static fn(PluginContext $ctx): array` returning `[['id' => '…', 'label' => '…'], …]` for the insert menu.

### publicRoute

```php
$r->publicRoute('wiki', static function (Request $req, PublicContext $ctx): Response {
    return $ctx->page('Wiki', '<h1>Wiki</h1>');
}, ['csrf' => true, 'index' => false]);
```

Mounts the handler at `<site>/wiki/`. See [Public routes](#public-routes). `csrf` (default true) requires the member CSRF token on POST. `index` (default false) lets search engines index the route. Reserved folders (`edit`, `assets`, `doc`, `blog`, `tag`, `tags`, `feed`, `feeds`, `index`, `drafts`) are refused.

### publicSession

```php
$r->publicSession(new MySessionProvider());
```

Gives `PublicContext::member()`, `requireMember()` and `csrfField()` a session. The class implements `WYSiteIWYG\Plugins\PublicSessionProvider`: `current(): ?object` and `csrfToken(): string`. The Members plugin is the only one that provides it.

### settings

```php
$r->settings([
    ['key' => 'publication', 'label' => 'Publication address', 'type' => 'url',
     'default' => '', 'help' => 'For example https://name.substack.com'],
    ['key' => 'show_date', 'label' => 'Show the date', 'type' => 'checkbox', 'default' => true],
]);
```

Field types: `text`, `url`, `textarea`, `checkbox`, `select` (with `options`, a value-to-label map), `number`. Keys match `^[a-z][a-z0-9_]{0,39}$`. The Plugins screen builds the form at the plugin's settings page. Read values with `$ctx->settings()->get('publication', '')`, or `all()`.

### schedule

```php
$r->schedule('refresh', static function (PluginContext $ctx): void {
    // fetch and store
}, 3600);
```

`$task(PluginContext $ctx): void` runs at most once per interval, which must be at least 60 seconds. It runs from `php edit/cli.php cron` and lazily after dashboard requests. A task that throws is logged, and the others still run.

### on

```php
$r->on('page.saved', static function (array $payload, PluginContext $ctx): void {
    // $payload describes the event; read it where you need it.
});
```

Events: `page.saved`, `pages.rebuilt`, `theme.applied`, `site.exported`, `plugin.enabled`, `plugin.disabled`. Listeners receive `($payload, $ctx)`. An exception is logged and does not stop the save.

### mediaReferences

```php
$r->mediaReferences(static fn(PluginContext $ctx): array => ['assets/uploads/banner.jpg']);
```

Returns site-relative paths the plugin uses. The media library counts them as used, so clean-up and duplicate removal leave them alone. Gallery reports every image and its variants this way.

### excludePaths

```php
$r->excludePaths(static fn(PluginContext $ctx): array => ['wiki']);
```

Returns root-relative folders to leave out of page scans, the sitemap and imports. Members uses it for protected folders.

### disableWarning

```php
$r->disableWarning(static fn(PluginContext $ctx): ?string =>
    'Disabling this plugin hides the wiki.');
```

Returns a sentence the Plugins screen shows before an administrator disables the plugin. Return `null` when there is nothing to warn about.

### service

```php
$r->service('things', new ThingService());
```

Exposes an object to other plugins. They get it with `$ctx->service('things')`, which returns `null` when that plugin is not enabled. Check for `null`.

## PluginContext

Every callback receives a `PluginContext`:

| Method | What it gives you |
|---|---|
| `id()`, `dir()` | Plugin id, and the absolute path of `edit/plugins/<id>/` |
| `url($page, $params)` | Dashboard URL of one of this plugin's admin pages |
| `actionUrl($do, $params)` | Dashboard URL of one of its actions |
| `assetUrl($file)` | Dashboard URL of a file in `assets/` |
| `publicAssetPath($file)` | Site-relative path of a file in `public/` once published |
| `appUrl()`, `siteBaseUrl()`, `rootPath()` | Where the dashboard and the site are |
| `storage()` | Private data folder, `edit/storage/plugins/<id>/` (see below) |
| `settings()` | The values of the `settings()` fields |
| `http()` | The safe HTTP client (see below) |
| `user()`, `isAdmin()` | The signed-in editor, when there is one |
| `csrfToken()`, `csrfField()` | The dashboard CSRF token, for forms you render |
| `service($name)`, `services()` | Services other plugins expose |
| `repository()`, `generator()`, `siteSettings()`, `media()`, `embeds()` | Core objects (read-mostly; page writes go through the generator) |
| `app($key)` | Any other bootstrap object, such as `auth` or `themes` |
| `flash($type, $message)`, `redirect($url)` | Messages and redirects |

### storage

`storage()` is a private folder, `edit/storage/plugins/<id>/`. It is never web-readable.

- `readJson($name, $default)` and `writeJson($name, $data)` store `<name>.json`. Writes are atomic. Names can contain a folder, such as `galleries/portfolio`.
- `deleteJson($name)` and `listJson($subdir)` remove and list files.
- `db()` returns a PDO connection to `data.sqlite` in the same folder. It is opened on first use with exceptions on, WAL mode, a 5-second busy timeout and foreign keys on. Create your own tables with a migration that runs once. Members keeps its schema in `migrations/`.

### http

```php
$response = $ctx->http()->get('https://example.com/feed', [
    'timeout' => 10,        // seconds, 1 to 60, default 15
    'maxBytes' => 2000000,  // default 5 MB
]);
// $response = ['status' => 200, 'headers' => [...], 'body' => '...']
```

`get()`, `post()` and `request()` return `status`, `headers` and `body`. Only `http` and `https` are allowed. Redirects are followed, up to five, and each hop is checked again.

Use `http()` for every outgoing request. It refuses private and reserved addresses, pins DNS to the address it checked, and caps the response size and timeout. A raw `curl` call skips all of that: a plugin can then be pointed at the server's own network, which is how server-side request forgery works. Do not use raw `curl` or `file_get_contents` for URLs.

## Embeds

An embed is a plugin-rendered block inside page content:

```html
<div class="wysite-embed" data-wysite-embed="gallery" data-embed-id="portfolio">…</div>
```

Implement `WYSiteIWYG\Plugins\EmbedRenderer`:

```php
use WYSiteIWYG\Plugins\EmbedContext;
use WYSiteIWYG\Plugins\EmbedOutput;
use WYSiteIWYG\Plugins\EmbedRenderer;

final class SubstackEmbed implements EmbedRenderer
{
    public function render(array $attrs, EmbedContext $ctx): EmbedOutput
    {
        // $attrs['data-embed-id'] is the id; $ctx->pagePath is the page being written.
        $html = '<p>…</p>';
        return new EmbedOutput($html, ['substack.css'], ['substack.js']);
    }
}
```

- `EmbedOutput($html, $css, $js)`: `css` and `js` are file names inside `public/`. Only plain names with a `.css` or `.js` extension are accepted. The generator adds each needed asset once to the page head, page-relative. Your `public/` folder must contain them.
- `EmbedContext` has `pagePath`, `preview` (true in a preview), `url($siteRelativePath)` and `assetUrl($file)`. Use these for every link, so an exported site works from any origin.
- **The server owns the inner HTML.** Every page save, import, rebuild, theme apply and export replaces each embed's inner HTML with a fresh render. Client-supplied inner HTML is thrown away. If the render fails or the plugin is disabled, the existing inner HTML is kept, and the site report lists the problem.
- To refresh an embed after your data changes, call `$ctx->embeds()->rerender('type')` (or `rerender('type', 'id')` for one id). It returns a count of the pages it updated.

In the editor, an embed is a single block with a bar that reads "<label> · Edit · Remove". Insert embeds from the Insert menu. The menu lists the types that have `insertable` set.

## Public routes

A public route serves pages under the site, for example a members login or a wiki.

- Enabling the plugin writes `<site>/<mount>/index.php`, a stub that loads `edit/public.php`, and an `.htaccess` that sends other requests to it. Disabling removes both, but only when they still carry the plugin's marker. A folder that already holds other files is never taken over.
- The handler receives `(Request $req, PublicContext $ctx)` and returns a `Response`. The path comes from `PATH_INFO`, then the request URI below the mount, then `?r=`, so routes also work without rewrites.
- `PublicContext::page($title, $html, ['status' => 200, 'description' => '…'])` renders `$html` inside the site's active theme, with its header, menu, footer and CSS. Pages look like the rest of the site.
- Other helpers: `url($path, $query)`, `redirect($url)`, `json($data)`, `notFound()`, `setCookie()`, `member()`, `requireMember($groups)`, `csrfField()`, `validCsrf()`.
- Responses carry `Content-Security-Policy` (no inline script), `X-Content-Type-Options`, `Referrer-Policy`, `Permissions-Policy`, and `X-Robots-Tag: noindex, nofollow` unless the route sets `index`.
- Write your own forms with `$ctx->csrfField()`. A POST without a valid token is refused.

```php
$r->publicRoute('wiki', static function (Request $req, PublicContext $ctx): Response {
    $member = $ctx->requireMember(['staff']); // redirects to sign-in, or 403
    return $ctx->page('Wiki', '<p>Hello, ' . htmlspecialchars($member->name(), ENT_QUOTES) . '.</p>');
});
```

## Using the members service

When Members is enabled, `$ctx->service('members')` returns its API (or `null`). Its methods:

- `current(): ?Member`: the signed-in member, or `null`. `Member` has `username`, `groups`, `name()` and `inGroup($group)`.
- `require(array $groups = []): Member`: stops the request. Signed-out visitors are sent to the sign-in page with a return URL. Members outside the groups get a 403.
- `inGroup(object $member, string $group): bool`
- `loginUrl(string $return = ''): string`
- `groups(): array`: every group name.

```php
$members = $ctx->service('members');
if ($members === null) {
    return $ctx->notFound();
}
$member = $members->current();
```

Editors who sign in on the members login are treated as members of every group (administrators) or of `editors` (other editors).

## Worked example: latest Substack post

This plugin shows the newest post from a Substack publication. It needs a setting, an hourly fetch, a cache in storage, and an embed. It uses no core hooks. The outline below uses only the API above.

```text
edit/plugins/substack/
  plugin.json
  plugin.php
  src/SubstackEmbed.php
```

`plugin.json`:

```json
{ "id": "substack", "name": "Substack latest post", "version": "1.0.0", "api": 1,
  "description": "Shows the newest post from a Substack publication.",
  "requires": { "php": [], "plugins": [] } }
```

`plugin.php`:

```php
<?php
defined('WYSITE_APP') || exit;

use WYSiteIWYG\Plugins\PluginContext;
use WYSiteIWYG\Plugins\Registrar;
use WYSiteIWYG\PluginSubstack\SubstackEmbed;

require_once __DIR__ . '/src/SubstackEmbed.php';

return static function (Registrar $r): void {
    $r->settings([
        ['key' => 'publication', 'label' => 'Publication address', 'type' => 'url',
         'default' => '', 'help' => 'For example https://name.substack.com'],
    ]);

    // Hourly: fetch the feed, keep the newest item, re-render the embed.
    $r->schedule('refresh', static function (PluginContext $ctx): void {
        $host = (string) parse_url((string) $ctx->settings()->get('publication', ''), PHP_URL_HOST);
        if ($host === '') {
            return;
        }
        $response = $ctx->http()->get('https://' . $host . '/feed', ['timeout' => 10, 'maxBytes' => 2000000]);
        if ($response['status'] !== 200) {
            return; // keep the cached post
        }
        $xml = @simplexml_load_string($response['body'], 'SimpleXMLElement', LIBXML_NONET);
        if ($xml === false) {
            return;
        }
        $item = $xml->channel->item[0] ?? null;
        if ($item === null) {
            return;
        }
        $ctx->storage()->writeJson('latest', [
            'title' => (string) $item->title,
            'link' => (string) $item->link,
            'fetched' => time(),
        ]);
        $ctx->embeds()->rerender('substack-latest');
    }, 3600);

    $r->embed('substack-latest', new SubstackEmbed(), [
        'label' => 'Latest Substack post',
        'insertable' => true,
    ]);
};
```

`src/SubstackEmbed.php`:

```php
<?php
namespace WYSiteIWYG\PluginSubstack;

defined('WYSITE_APP') || exit;

use WYSiteIWYG\Plugins\EmbedContext;
use WYSiteIWYG\Plugins\EmbedOutput;
use WYSiteIWYG\Plugins\EmbedRenderer;

final class SubstackEmbed implements EmbedRenderer
{
    public function render(array $attrs, EmbedContext $ctx): EmbedOutput
    {
        $latest = $ctx->plugin?->storage()->readJson('latest');
        if (!is_array($latest)) {
            return new EmbedOutput('<p class="substack-latest">No post yet.</p>');
        }
        $link = str_starts_with((string) $latest['link'], 'https://') ? (string) $latest['link'] : '#';
        $title = htmlspecialchars((string) $latest['title'], ENT_QUOTES, 'UTF-8');
        $href = htmlspecialchars($link, ENT_QUOTES, 'UTF-8');

        return new EmbedOutput('<p class="substack-latest"><a href="' . $href . '">' . $title . '</a></p>');
    }
}
```

Notes on the example:

- The guard comes after `namespace` in the class file.
- The feed is read with `http()` and parsed with `LIBXML_NONET`, so no network access happens during parsing.
- The renderer only reads storage. It never fetches, so a page save stays fast.
- The first post appears after the first run, which is the next `cron` or dashboard visit after you save the setting. Settings do not trigger a run.
- Output is escaped, and the link is limited to `https://` addresses.
