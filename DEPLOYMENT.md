# Deploying WYSite 2.0

**[Download wysite.zip](dist/wysite.zip)** · [Release manifest](dist/latest.json) · [Direct download from GitHub main](https://github.com/ehewlett3/WYSiteIWYG/raw/main/dist/wysite.zip)

## Install from the ZIP

1. Back up the web root and private site data. For a 1.x site, use a separate copy and plan the [migration](REVIEW-2026-12-15.md#moving-from-1x) before switching traffic.
2. Check PHP and configure directory protection below. Restrict setup to the owner or set a private `WYSITE_INSTALL_TOKEN` in PHP’s environment **before** putting the files on a public host.
3. Compare `sha256sum wysite.zip` with `sha256` in the same build’s manifest. Extract in the directory containing the site’s `index.html`. The result should include `edit/index.php`, `edit/storage/.htaccess` and `edit/templates/.htaccess`. Preserve dotfiles on SFTP. Remove any uploaded ZIP from the document root.
4. Give the site’s PHP account write access to the site root, `edit/storage/`, `edit/templates/`, `edit/themes/` and the public content it manages. On Virtualmin use the domain account. For the built-in updater PHP also needs write access to program directories.
5. Check that `/edit/storage/probe.json` returns **403 or 404** while the file exists on disk. Open `/edit/`, review warnings and create the first administrator. Optional starter pages are preselected on an empty site. Verify a signed-out visit to a published page and check that `/edit/templates/page.html` is blocked.
6. On a subdirectory install, prefix every URL and protection rule with that path. For example, `/club/edit/` uses `/club/edit/storage/probe.json`.

## Server Requirements

- **PHP 8.2+** (tested on PHP 8.2 and 8.3)
- **Required extensions:** `dom`, `json`, `mbstring`
- **Recommended extensions:** `curl` (parallel imports), `fileinfo` (upload MIME validation), `zip` (backups & theme/site export), `gd` (Masonry Gallery responsive thumbnails), `xmlreader` (streaming WXR import)
- **No database server required.** All data lives in static HTML files and `0600` JSON/JSONL files inside `edit/storage/`.

## Directory Protection (CRITICAL)

WYSite ships `.htaccess` rules for **Apache 2.4** (`AllowOverride All`) that block HTTP access to:
- `edit/storage/` (users, sessions, secrets, drafts, backups, revisions, jobs)
- `edit/src/`, `edit/views/`, `edit/templates/` and, in a checkout, `edit/tests/`
- `edit/plugins/` (source PHP — published assets are served from `/assets/plugins/<id>/`)
- PHP execution inside `/assets/`

### Nginx Configuration

Nginx ignores `.htaccess` files. Add these blocks to your `server {}` config **before** your PHP location:

```nginx
location ~ ^/edit/(storage|src|views|tests|templates|plugins|docs)/ {
    deny all;
    return 403;
}

location ~ ^/assets/.*\.php$ {
    deny all;
    return 403;
}

location ~ /\.ht {
    deny all;
}
```

### Caddy Configuration

```caddyfile
@wysite_private path /edit/storage/* /edit/src/* /edit/views/* /edit/tests/* /edit/templates/* /edit/plugins/* /edit/docs/*
respond @wysite_private 403

@assets_php path_regexp ^/assets/.*\.php$
respond @assets_php 403
```

You can verify protection anytime in **Settings → System** — WYSite checks a harmless `edit/storage/probe.json` file. Successful HTTP responses block setup. Unreachable or inconclusive probes need a manual check. The PHP development server ignores Apache rules and is unsuitable for public hosting.

## Moved-Page Redirects (301s)

When a page is moved or renamed (or "Convert to folder URLs" runs), WYSite leaves a small meta-refresh stub (`<!-- WYSITE:REDIRECT to="..." -->`) at the old address. That works on every server, but it is not a real redirect. On Apache, WYSite also publishes **real 301s** from those stubs in a `# BEGIN WYSite moved-pages` block at the top of the site-root `.htaccess`.

- The stubs on disk are the only source of truth. The block is recomputed from them after a page is moved, created, overwritten or deleted, when a crawl finishes, when a folder conversion finishes, and from **Tools → Rebuild**. Never edit the block by hand.
- Chains are collapsed (A to B to C becomes A to C), loops are ignored, and a rule is dropped when its final page no longer exists. A new page created at an old address removes that address's rule at once, so a rule can never hide a real page.
- Each rule first captures the site's URL path from the request (a `RewriteCond %{REQUEST_URI}` whose `%1` prefixes the target), so the rules work at any install depth without a `RewriteBase`, and WordPress's own `RewriteBase` keeps working.
- Paths with anything other than letters, digits, `.`, `_`, `~` and `-` (spaces, quotes, non-ASCII) get no rule and keep the meta-refresh fallback.
- After a WordPress import WYSite also writes such stubs at the old `/category/<tag>/` and `/tag/<tag>/` archive addresses (pointing at the `/<tag>/` listing), and the WordPress posts page, when it was somewhere other than `/blog/`, becomes a stub to `/blog/`.
- Imported podcast audio is gathered in `assets/media/podcast/`. Old feed items and podcast apps keep asking for the old address (e.g. `/podcast/episode.m4a`), so an import also publishes a `# BEGIN WYSite legacy-media` block of 301s from each old audio address on the imported site to its new file. It is rewritten when an import finishes; same character rules as above.

### Mirroring a WordPress site

The Full HTML Mirror reads a WordPress site's REST API before it crawls, so the copy keeps every address the site had:

- Every post and page, the front page and its `page/2/`… pages, each monthly (`2025/02/`) and yearly archive, every category, tag and author archive, all as `<address>/index.html`. An old address that redirected (e.g. `/contact` to `/contact-us/`) gets a moved-page stub and a 301.
- Old `?p=123` and `?page_id=45` links: a `# BEGIN WYSite redirects` block of 301s to each permalink.
- Feeds (`feed/`, `category/<name>/feed/`, a post's comments feed, a podcast plugin's `feed/podcast/`: every feed the site links to) are saved as `<address>/index.xml`, unchanged. A `# BEGIN WYSite directory-index` block (`DirectoryIndex index.html index.htm index.php index.xml`) lets Apache serve them at the old address. On Nginx add `index.xml` to the `index` directive.
- The theme's CSS, fonts, scripts and the site's uploads (every image size, `srcset` as it was) and audio keep their original paths (`wp-content/…`, `wp-includes/…`, `podcast/…`), so the pages look the same and old links to files keep working. WordPress's emoji, embed, tracking and security-plugin scripts are left out, and the kept inline scripts are allowed by hash in the page's Content-Security-Policy.
- Every page carries `WYSITE:META` (title, kind, date, author, categories as hashtags, the original address). On posts and pages the article body is wrapped as an editable region; the theme around it is left alone (`exclude_template="1"`), so menu changes and template rebuilds do not touch the mirrored pages.
- **Settings → Blog listings** is set to *Keep the imported site's own listing pages*: WYSite leaves the mirrored home page, archives and feeds as they are, and new posts do not appear in them. Switching it to *Generate them* adds WYSite's `/blog/`, `#tag` pages and feeds; an existing page is never overwritten (that tag is skipped and reported).
- Comment forms still post to the original `wp-comments-post.php`, and the search box has nothing to search on a static site. **Tools → Site Health** (Run Scan) lists them and fixes them on every page at once, after taking a backup: *Remove Comment Forms* takes out the whole "Leave a Reply" block (and the comments area when it holds no comments; existing comments stay), *Remove Search Boxes* takes out each search form with a sidebar widget that held only it, and *Replace Search* swaps in a DuckDuckGo search of your domain. Only those elements' bytes are cut; the rest of each page stays as it was. From the command line: `php edit/cli.php fix remove-comment-forms` and `php edit/cli.php fix remove-search-forms`.

### Nginx / Caddy

These servers ignore `.htaccess`, so only the meta-refresh stubs apply. To get real 301s, translate each `RewriteRule` of the block by hand (its `RewriteCond` only supplies the install path, as `%1`). A rule pair such as:

```apache
RewriteCond %{REQUEST_URI} ^(.*/)old(?:/(?:index\.html)?)?$
RewriteRule ^old(?:/(?:index\.html)?)?$ %1new/ [R=301,L]
RewriteCond %{REQUEST_URI} ^(.*/)legacy\.html$
RewriteRule ^legacy\.html$ %1about/ [R=301,L]
```

becomes, for a site at the domain root:

```nginx
location ~ ^/old(?:/(?:index\.html)?)?$ { return 301 /new/; }
location = /legacy.html { return 301 /about/; }
```

```caddyfile
@old path_regexp ^/old(?:/(?:index\.html)?)?$
redir @old /new/ permanent
redir /legacy.html /about/ permanent
```

For an install in a subdirectory, prefix the source and destination paths with that directory. Re-translate after moving pages again.

## Shared-Group / Setgid Permissions

If your web root is shared between your SSH user and the web server group (`chmod g+ws`), WYSite automatically respects your PHP process umask. To guarantee group-writable public files (`0664` files / `0775` directories) while keeping `edit/storage/` strictly `0600`/`0700`, set:

```apache
SetEnv WYSITE_FILE_MODE 0664
```
or in PHP-FPM / systemd:
```ini
UMask=0002
```

## Member Areas: File Permissions

Member-area folders (see `edit/docs/member-areas.md`) live **outside** the public web root and are served by
your membership app. WYSite writes pages, new pages and uploaded images there as the PHP user that runs it, and
it never changes ownership or modes. So:

- Give the PHP user write access to each area folder, typically through a group shared with the membership app.
  Make the folder setgid (`chmod g+ws`) and run PHP with `UMask=0002` (or `SetEnv WYSITE_FILE_MODE 0664`).
  New files then stay group-writable for both programs.
- The membership app needs read access, plus write access if it also changes these files.
- Don't put symlinks in an area: WYSite refuses paths through them.
- If WYSite can't write to an area, the Member areas screen names the folder and does nothing else.

The provider endpoints are called from the server through WYSite's SSRF guard, so their addresses must resolve to
public IP addresses, not loopback or private ones. Calling your own public hostname is fine.

## Area Themes: Files

A folder with its own theme (Themes → Area themes) gets its active templates in `edit/templates/<theme>/` and its
stylesheet in `/assets/site-<theme>.css`, beside the site's `edit/templates/*.html` and `/assets/site.css`. Both
are created and removed by WYSite and are included in backups; nothing needs configuring.

A member area with a theme (Themes → Member-area themes) gets its template in `edit/templates/@<area>/` and its
stylesheet and assets in the area's own `theme/` folder, written like its pages (same user, group and umask), so
the membership app must serve that folder to the area's readers.

## First-Run Setup Gate

When no users exist, `/edit/` opens the initial installer for **30 minutes** after `edit/index.php` was uploaded/unpacked (its file change time).
If that window has closed, unlock installation safely using either:
- Environment variable: `WYSITE_INSTALL_TOKEN=your-random-secret` (when set, it is always required, even inside the window)
- Or the generated one-time token: once the window has closed, opening `/edit/` creates `edit/storage/install-token.local.json` (mode 0600). Read its `"token"` value over SSH/SFTP and paste it into the installer form. The file is deleted once setup completes.

If `edit/storage/users.local.json` is ever damaged or unreadable, WYSite shows a "needs attention" page and lets nobody sign in. It never treats a damaged file as an empty one, so setup cannot reopen by accident. Restore the file from a backup or fix its permissions. To start accounts over, delete it and run setup again with the install token.

## Optional Cron Job (Scheduled Publishing & Plugin Schedules)

Cron is optional. By default page views start scheduled work: adopted pages send a small beacon to `edit/tick.php`
(at most once per visitor every 15 minutes; the endpoint runs due work at most once a minute and answers `204`
straight away), and opening Pages in the Studio does the same. See "Scheduled work" in `edit/docs/plugins.md` for
the trade-off: on a quiet site the first visitor after a long gap can see the page from before the refresh.

For exact timing on a quiet site, run it every 5 minutes via cron as well:

```cron
*/5 * * * * /usr/bin/php /path/to/webroot/edit/cli.php cron >/dev/null 2>&1
```

## Updating an Existing Install

Use **Settings → System → Updates** (or `php edit/cli.php update apply`). The updater downloads `dist/wysite.zip` from the configured repository/branch (`update_repository` / `update_branch` in `edit/storage/config.local.php`; the `WYSITE_UPDATE_REPOSITORY` / `WYSITE_UPDATE_BRANCH` environment variables override them), verifies the SHA-256 from `dist/latest.json`, and refuses a different major version, a zip without `edit/src/App.php`, and any site root that is a Git checkout. Before overwriting, the old contents go into `edit/storage/updates/backups/<id>.zip` together with a list of files the update adds; **Roll back last update** (or `update rollback`) restores them and deletes the added files. The last three archives are kept. Downloads need outbound HTTPS to `raw.githubusercontent.com` and the PHP `zip` extension. For an offline 2.x update, verify the ZIP and run `php edit/cli.php update apply --file=/private/path/wysite.zip`. WYSite checks the release inventory before changing files. Back up modified bundled files first. The ZIP includes defaults and protection files, and excludes user data and active HTML templates. Older updaters may skip the new protection files. Confirm that `edit/templates/.htaccess` and `edit/storage/probe.json` are present after an upgrade.

## Building a Release Archive

Stage all intended program changes first. The builder reads the Git index. Run these commands from the repository root and include both files under `dist/` in the same commit as the source.

```bash
php tools/build-release.php
php tools/build-release.php --check
node edit/tests/browser/run.mjs release
```
