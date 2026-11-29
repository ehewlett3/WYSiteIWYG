# WYSiteIWYG

WYSiteIWYG is a PHP-powered static site editor that lives entirely inside the site's `/edit/` directory while editing the real HTML files in the parent web root. Pages stay plain static HTML; editable regions are marked with HTML comments.

**[⬇ Download WYSiteIWYG (zip)](https://github.com/ehewlett3/WYSiteIWYG/raw/main/dist/wysiteiwyg.zip)**: unzip it into your site's web root and open `/edit/`. See [Install from the zip](#install-from-the-zip). An administrator updates an installed site from **Settings → Updates**.

## What it does

**Editing**
- Edits the real `.html` files in place with a bundled ProseMirror editor, either on marked blocks or on any section picked with **Select section**.
- Preserves existing markup and styling. Blocks you don't touch are saved back byte-for-byte. Every attribute (`class`, `style`, `data-*`, `width`/`srcset`, `target`/`rel`, …) survives. Elements the visual editor can't model (iframes, video/audio, forms, `<details>`, SVG, custom elements) are kept verbatim as read-only "embedded content", editable in HTML mode. Before a save would drop anything, the editor asks first.
- Selector edits splice only the edited element's bytes into the file, so doctypes, template tokens and HTML5 markup elsewhere are never rewritten.
- Unsaved-changes guard, Ctrl/Cmd+S to save, Esc to cancel, and a link picker that lists the site's pages.
- Refuses a save if someone else changed the page since you opened it, and shows who else is editing a page.
- Edits **in place**: the editor works on the element itself, so a card keeps its look while you type.
- **Arrange** mode: pick any section (a card, column, paragraph, list) and duplicate, move, delete, copy or paste it. Ids stay unique, and a section pasted somewhere else, even on another page, can **keep its original look**: the CSS rules that styled it are re-scoped to the copy (media queries included) and saved to `/assets/wysite-components.css`.
- **Saved sections**: save a section and insert it anywhere; the built-in themes ship starter sections.
- Inside the editor: select the surrounding block, duplicate and move blocks (Ctrl/Cmd+D, Alt+Shift+↑/↓). Press `?` in the preview for every shortcut.
- Preview at phone, tablet and desktop widths.

**Pages and blog**
- Creates pages and posts (optionally as private **drafts**, optionally added to the menu). Drafts are published now or on a scheduled date. Pages can be moved (the old address redirects), deleted, or unpublished.
- Explicit page types (Home / Page / Blog post). Hashtags put posts on `/blog/` and on per-tag landing pages, paginated (`/blog/page/2/`).
- RSS feeds (`/blog/feed.xml`, `/<tag>/feed.xml`), `sitemap.xml`, a default `robots.txt`, and SEO/Open Graph metadata on every page.
- Revision history for every page (view, compare with the current version, restore in Page details) and a full backup before every bulk operation (Settings → Backups, which also holds site snapshots); backups include custom themes.
- **Unlisted** pages are reachable by link but kept out of every listing and out of search engines. They are not a password. See [Unlisted pages](#unlisted-pages).
- Bulk actions on the page list, site-wide **search & replace** (text, alt text, links), a **media library** (where each file is used, unused files), and an **activity log** of who changed what.

**Site, navigation, themes**
- **Site settings**: site name, tagline, language, logo, favicon, footer, public URL, URL style, post permalinks. These survive theme changes.
- One shared menu, with the current page's link marked `aria-current="page"`.
- Theme preview (any page) and apply. Per-theme colour/font **customization**, an optional **Home** template, and blog templates synthesized from a theme's page template when it has none. A theme's `assets/` folder is published to `/assets/theme/<id>/`.
- Builds a theme from imported pages by tagging their menu/content regions (optionally AI-assisted with your own API key). Themes made this way are **self-contained**: stylesheets, fonts and images are copied into the theme (`{{THEME_ASSET_BASE}}`), never loaded from the source site.
- **Import map**: compares every imported page to find the menu and content automatically, reads the site name, tagline, language, logo, favicon and footer (offered for Site settings; a sidebar is reported but not carried over), groups pages by layout, shows how many pages each region selector matches and which pages need attention, lets you correct a selector, then creates a theme from the site and converts every page in one step. AI (when configured) only reviews regions the comparison was unsure about.
- Themes can be exported and installed as zip files. A theme's AI revision history is left out of exports.
- **Copy a site's look** (Migrate step 4, or Themes → Copy another site's look): give an address and confirm you may reuse the design. WYSite reads the start page and up to four more pages from the same site and builds a self-contained theme. Regions it isn't sure about are reported, so you can fix just those in the manual designer. Nothing changes on your site until you apply the theme.
- **Design a theme with AI** (Themes → Advanced): describe a look, give sample sites or screenshots ("make it look like this"), or tick **Restyle my current site** to start from the site's own layout and styles. The design runs as a background job and passes automatic checks on its stylesheet, with one repair round. It uses your own Anthropic or OpenAI-compatible API key (Settings → AI), and you choose a model per task: a fast one for region detection, a capable one for theme design.
- **Revise with AI**: an AI-designed theme can be revised with feedback. Each earlier version is kept (the last 20) and can be restored from the theme's card.
- Theme cards show a four-up preview (home page, a page, a post and the blog index), and so does Migrate step 4.

**Plugins**
- Gallery and Members ship in `edit/plugins/`. Plugins are off until an administrator enables them. See [Plugins](#plugins).

**Migration from WordPress**
- **The Migrate flow** (Migrate in the menu) takes a site from source to live in six steps. See [Moving a site](#moving-a-site-the-migrate-flow).
- **Import a WordPress export** (Tools → Export → All content): posts, pages, dates, tags, authors, excerpts, drafts and permalinks, with media mirrored locally.
- **WordPress REST API first.** When a site has a REST API (`/wp-json/wp/v2/`), WYSite reads its pages, posts, dates, tags and featured images directly: 100 items per request, so 50 items take a handful of requests instead of one per rendered page. The Import step selects this option when it detects WordPress. If the API is missing or blocked, the site is crawled instead.
- **Or crawl a live site.** The crawl runs in resumable batches and removes source scripts by default. It starts from the known pages you list and the URLs in the site's sitemaps, then follows links. It mirrors assets, detects posts (date, tags, body) when importing, keeps `/feed/` working, redirects old category/tag archives to tag pages, and redirects `?p=123`-style links.
- **One file per resource**: www and apex hosts, cache-busting and tracking query strings, image CDN copies and redirects all resolve to the same file; a persistent, content-hashed index means re-runs download nothing twice and different files never overwrite each other. Pages that name another URL as canonical become redirects. Each image is kept once. Imports don't resize images; the Gallery plugin makes 480 and 960 pixel copies locally with GD when GD is installed. **Tools → Find duplicate imported files** cleans up older imports (undoable).
- **Same-folder WordPress.** When WYSite sits in the WordPress folder (`wp-content/uploads/` exists under the site root), a link to this site's own uploads is read from disk and referenced in place. Files are read only when a page links to them.
- Crawled pages are **staged** privately until you review them in the Import map or publish them.
- Imported content keeps its own navs and headings, doesn't duplicate the page title, and can be cleaned of page-builder wrappers; `/assets/wysite-content.css` styles common CMS markup under any theme.
- A **Site report** lists broken links, missing assets, forms, search/comment forms, embeds and accessibility problems, with one-click fixes.
- A command line (`php edit/cli.php`) for long imports, the whole migration in one command (`migrate`), scheduled publishing and plugin tasks (`cron`), resumable jobs (`job`), re-scans and clean-ups.

**Security**
- The first-run install asks for a setup token from the server's filesystem, except during the 30-minute install window after `edit/index.php` is uploaded. See [The install window](#the-install-window).
- A server-side sanitizer removes scripts, event handlers and `javascript:` URLs from everything saved or imported; admins can mark specific blocks as raw HTML. It is tested against parser-differential (mXSS) payloads in a real browser. On PHP 8.4 it uses the HTML5 parser browsers use; on 8.2–8.3 it uses a compatibility parser. Every version serializes the cleaned tree before saving. **Tools → Security re-scan** cleans content saved earlier.
- Public pages carry a hash-based **Content-Security-Policy** (Settings), so script that slips past the sanitizer, inline event handlers included, doesn't run.
- Imported SVG and XML files are made inert; frames may only show pages or PDFs from this site.
- The editor can run on its own origin (`WYSITE_EDITOR_ORIGIN`, see DEPLOYMENT.md).
- Hardened sessions, throttled sign-in, re-authentication for account changes, a strict CSP, SSRF protection with DNS pinning on every outbound fetch, `0600` storage files, and an `.htaccess` that stops `/assets/` from ever executing PHP.

## Getting started

See **[DEPLOYMENT.md](DEPLOYMENT.md)** for a step-by-step guide to dropping `/edit/` into a new or existing site.

### Install from the zip

You need PHP 8.2 or newer with `ext-dom` (PHP 8.4 recommended; `ext-curl`, `ext-fileinfo` and `ext-zip` recommended). No database, Composer or build step.

1. **Download** [wysiteiwyg.zip](https://github.com/ehewlett3/WYSiteIWYG/raw/main/dist/wysiteiwyg.zip). It always holds the current version of `main`.
2. **Unzip it into your site's web root**, the folder that holds (or will hold) your `index.html`. Upload the zip and extract it with your host's file manager, or upload the extracted files over SFTP. You get:

   ```text
   webroot/
     edit/        ← WYSiteIWYG (the only thing in the zip)
   ```

   Unzipping changes nothing visitors see: your pages keep their addresses, and an existing `.htaccess` (WordPress has one) is never replaced. See [URLs and servers](#urls-and-servers) for what WYSite may add to the root `.htaccess` later, and when.
3. **Check permissions** if the installer asks: PHP must be able to write to the web root, `/assets/`, and `edit/storage/`, `edit/templates/` and `edit/themes/`. See [DEPLOYMENT.md](DEPLOYMENT.md#3-fix-permissions-if-the-installer-asks).
4. **Visit `/edit/` within 30 minutes** of unzipping (for example `https://example.com/edit/`). The install page runs a **server check**, then creates the administrator. If the window has closed, it asks for the **setup token** instead. See [The install window](#the-install-window).
5. **Create the first administrator.** Tick "install the demo site" only on an empty site; existing pages are never overwritten.
6. Visit **Settings** to set the site name and public URL, then **Themes** to pick a look.
7. Open a page from the dashboard and click a block badge (or **Select section**) to edit.

nginx, Caddy and other servers ignore `.htaccess`, so add the deny rules in [URLs and servers](#urls-and-servers) before step 4.

### Updating

Administrators update the app from **Settings → Updates**:

1. Click **Check for updates**. WYSite asks GitHub for the newest `dist/wysiteiwyg.zip` on `main`.
2. Click **Install update**. WYSite downloads the zip, checks its size and SHA-256 against `dist/latest.json` and every file against the zip's own checksums, then puts the new files in place.

What an update changes, and what it never touches:

- **Replaced:** the app code in `edit/` (including the bundled Gallery and Members plugins). Files a release no longer ships are removed, but only if they were never changed on your site.
- **Refreshed only while unchanged:** the built-in themes in `edit/themes/` and the stock files in `edit/storage/`. A file you changed is kept and listed after the update.
- **Never touched:** your pages and `/assets/`, the root `.htaccess`, accounts, settings, plugin data and backups (`edit/storage/`), the applied theme's layout (`edit/templates/`), themes and plugins of your own, and a bundled theme or plugin you deleted.
- **Once, after updating from a release before December 2026:** those releases put a root `.htaccess` into every site that redirected `about.html` to `/about/`, which broke the stylesheets of hand-written pages. If that file is still exactly as shipped, the first page load after the update replaces it with only the [marked blocks](#urls-and-servers) your site needs, and keeps the old file as `edit/storage/root-htaccess.previous`. Pages WYSite built for `/about/` keep those addresses (the site switches to the older "Flat files" style). If you edited the file, **Settings → Site** offers the same replacement as a button.

Every file an update replaces or removes is saved first to `edit/storage/updates/backups/` (the last 3 updates). If an update fails part-way, it is undone straight away. **Roll back** on the same page puts the previous version back.

From the server's command line, run as a user that can write to `edit/` (often the web server's user, for example `sudo -u www-data`):

```sh
php edit/cli.php update                       # installed and latest build
php edit/cli.php update apply                 # install the latest release
php edit/cli.php update apply --file=wysiteiwyg.zip   # install a zip you downloaded (no outbound access)
php edit/cli.php update rollback              # undo the last update
```

The updater refuses to run on a Git checkout (use `git pull` there) and checks that PHP can write to every folder it needs before it changes anything. A fork can point it at its own repository with the `WYSITE_UPDATE_REPOSITORY` (`owner/repo`) and `WYSITE_UPDATE_BRANCH` environment variables.

### The install window

The installer asks for no setup token for 30 minutes after `edit/index.php` last changed. Uploading, unzipping, git and rsync all change that time, so a fresh upload opens the window. After it closes, the installer asks for the setup token. Copy it from `edit/storage/install-token.local.php` on the server (SSH, SFTP or your host's file manager), or set the `WYSITE_INSTALL_TOKEN` environment variable before you install. Setting that variable always requires the token. To reopen the window, upload `edit/index.php` again.

The trade-off: anyone who can reach `/edit/` during the window can create the first administrator. Install straight after uploading, or set `WYSITE_INSTALL_TOKEN`.

If the site was claimed by mistake, delete `edit/storage/users.local.php`. This removes every editor account, but not the site's pages, and sends you back to the installer.

## Moving a site: the Migrate flow

**Migrate** (administrators only) takes a site from its source to live in six steps. Each step saves its choices, so you can leave and come back. The Manager's panels are now split between Migrate, **Tools** (site report, search & replace, security re-scan, duplicate files, bulk jobs) and **Settings** (backups, system status, activity).

1. **Source**: the pages already in this folder, a WordPress site by its address, a WordPress export file, or any other website by its address.
2. **Import**: reads the pages and media. A WordPress address is checked first; the REST API is used when the site has one. The known-pages box takes addresses the crawler might miss. Crawled pages are staged until you review them.
3. **Review**: shows the menu and content areas found on each kind of page, the site's name, tagline and logo, and which pages need attention. Correct a selector in the import map if needed.
4. **Look**: keep the original look, copy another site's look, design a look with AI, or apply an installed theme. The four-up preview shows a home page, a page, a post and the blog index before you choose.
5. **Convert and apply**: a consistency report, then one resumable job that takes a backup, converts the pages and applies the look.
6. **Tidy up and go live**: clean up the imported files, check broken links and forms, redirect the old addresses, set the public address, and mark the migration finished.

From the command line, `php edit/cli.php migrate <url>` runs the import, analysis, theme and conversion in one go. See [DEPLOYMENT.md](DEPLOYMENT.md#optional-scheduled-publishing-plugin-tasks-and-jobs).

## Unlisted pages

A page's **Visibility** can be **Public** or **Unlisted** (Page details). An unlisted page still publishes at its address, but it is left out of the sitemap, the feeds, the blog and tag pages, and the automatic menu additions. Saving a page as unlisted removes its menu link; you can add it back by hand. It carries `noindex, nofollow`, so search engines don't index it.

**Unlisted is not a password.** Anyone with the link can open the page. For content that needs sign-in, use a protected folder with the Members plugin. Drafts stay drafts whatever their visibility.

## Plugins

Plugins add features from their own folder, `edit/plugins/<id>/`. Two are bundled:

- **Gallery**: masonry image galleries with a full-screen viewer. Insert one into any page from the editor's Insert menu, and manage galleries under **Galleries**.
- **Members**: visitor accounts, sign-in at `/members/login`, groups, and protected folders (for example an uploaded wiki). It needs PHP's `pdo_sqlite` extension. See [edit/docs/members.md](edit/docs/members.md).

A plugin on disk does nothing until an administrator enables it, under **Settings → Plugins**, or with `php edit/cli.php plugins enable <id>`. To remove one, disable it first, then delete its folder. Plugin authors can read [edit/docs/plugins.md](edit/docs/plugins.md).

## URLs and servers

- **Every page keeps its own address.** A hand-written or imported `about.html` stays at `/about.html`, a WordPress permalink such as `/about/` or `/2024/05/post/` is imported as a folder (`about/index.html`), and new pages are folders too. None of this needs rewrite rules, so it works on any server.
- **Clean addresses are a choice:** **Tools → Convert to clean addresses** moves each `about.html` to `about/index.html`, so it is reached at `/about/`. The old `about.html` becomes a forwarding page (on every server), Apache also gets a real 301 for it, and menu links follow. Only pages WYSite moved are ever redirected.
- Pages are location-agnostic (relative `<base href>` and base-relative links), so the same files work at the domain root or in any subdirectory.
- **The root `.htaccess`** belongs to you (and WordPress). WYSite only writes marked blocks (`# BEGIN WYSiteIWYG <name>` … `# END WYSiteIWYG <name>`) at the top of it, never edits your lines, and writes a block only when the site needs it:

  | Block | Written when | What it does |
  |---|---|---|
  | `core` | at install, if the home page still loads afterwards | SVG/XML never run script; `.git/` and `.claude/` are hidden |
  | `moved-pages` | after **Convert to clean addresses** or moving a page | 301 from each old address |
  | `redirects` | after a WordPress import with `?p=123` links | 301 to the new page |
  | `unlisted` | while a page is unlisted | `X-Robots-Tag: noindex` |
  | `directory-index` | on a migrated WordPress site | `/feed/` serves `feed/index.xml`; WordPress's `index.php` keeps the home page until **Migrate → Go live → Serve the new home page** |
  | `clean-urls` | only for the older "Flat files" URL style | serves `about.html` at `/about/` |

  After each write WYSite loads the home page; if the server answers HTTP 500 (a host that forbids a directive), the file is put back at once.
- On Apache, the `edit/storage/`, `edit/tests/`, `edit/views/`, `edit/src/` and `edit/actions/` folders carry their own `Require all denied` files, and `edit/plugins/` only serves each plugin's `assets/` folder.
- **nginx, Caddy, `php -S` and other servers ignore `.htaccess`.** Deny these paths yourself, e.g. for nginx:

  ```nginx
  location ~ ^/(\.git|\.claude)(/|$)                { return 404; }
  location ~ ^/edit/(storage|tests|views|src|actions)(/|$) { return 404; }
  location ~ ^/edit/plugins/[^/]+/(?!assets/)          { return 404; }
  location ~ ^/assets/.*\.(php\d?|phtml|phar|phps)$  { return 403; }
  location ~* \.(svg|xml)$ { add_header Content-Security-Policy "script-src 'none'; object-src 'none'"; }
  location ~ ^/edit/.*\.php$ { include fastcgi_params; fastcgi_param SCRIPT_FILENAME $document_root$fastcgi_script_name; fastcgi_pass php; }
  location = /edit/ { index index.php; }
  location /feed/ { index index.xml; }   # migrated WordPress feeds
  ```

  **Settings → System status → Run HTTP checks** warns if `edit/storage/` is publicly readable.
- Members-only folders on nginx need a rule as well. Members shows the rule for each protected folder. See [DEPLOYMENT.md](DEPLOYMENT.md#members-and-protected-folders).
- Sessions follow the editor's 8-hour idle timeout. On Debian/Ubuntu, PHP's session clean-up cron uses `php.ini`'s `session.gc_maxlifetime` (24 minutes by default); raise it if editors get signed out early.

## Marker format

Editable blocks are delimited with HTML comments:

```html
<!-- WYSITE:BEGIN name="page-content" type="page" label="Page Content" -->
<p>This section is editable.</p>
<!-- WYSITE:END name="page-content" -->
```

File metadata:

```html
<!-- WYSITE:META title="About" kind="page" excerpt="Intro text" hashtags="#blog #launch" exclude_template="1" -->
```

Posts also carry `date`, and optionally `author` and `image`. Drafts carry `status="draft"` (and `publish_at`); `admin_blocks` lists raw-HTML blocks.

### Template tokens

Scalar tokens are HTML-escaped: `{{TITLE}}`, `{{EXCERPT}}`, `{{DATE}}`, `{{DATE_HUMAN}}`, `{{AUTHOR}}`, `{{HASHTAGS}}`, `{{TAG}}`, `{{TAG_LABEL}}`, `{{BODY_CLASS}}`, `{{SITE_NAME}}`, `{{SITE_TAGLINE}}`, `{{SITE_LANG}}`.

`{{THEME_ASSET_BASE}}` is the base URL of a theme's own `assets/` folder (used by imported themes).

HTML tokens: `{{MAIN_MENU}}`, `{{PAGE_CONTENT_BLOCK}}`/`{{PAGE_CONTENT_BLOCKS}}`, `{{BLOG_POST_CONTENT}}`, `{{BLOG_INDEX_CONTENT}}`, `{{BLOG_ITEMS}}`, `{{PAGINATION}}`, `{{TAG_LINKS}}`, `{{SITE_LOGO}}`, `{{FOOTER}}`, `{{HEAD_META}}` (injected before `</head>` when a theme omits it), and `{{WYSITE_PUBLIC_BRIDGE}}`.

### Themes

A theme is a folder in `edit/themes/<id>/` with `theme.json`, `site.css`, and `page.html`. `home.html`, `blog-post.html`, `blog-index.html` and an `assets/` folder are optional. `theme.json` may declare customizable CSS variables:

```json
{ "name": "My Theme", "variables": [ { "name": "site-accent", "label": "Accent colour", "type": "color", "default": "#2d624a" } ] }
```

Themes built from imported sites also record `regions` (CSS selectors of the menu and content per page kind), `content_scope` and `renders_title`. A template element marked `data-wysite-optional` is hidden while the editable blocks inside it are empty. Ready-made sections live in `components/*.html`, each starting with `<!-- WYSITE:COMPONENT name="…" -->`.

Legacy `theme.php` manifests are still read, as plain data; they are never executed.

AI-designed themes keep their earlier versions in `edit/themes/<id>/.versions/`. Theme exports leave that folder out.

## Folder layout

```text
/assets/site.css                 Published theme stylesheet (+ customizations)
/assets/theme/<id>/              Published theme assets
/assets/uploads/, /assets/imported/  Uploads and mirrored media (PHP disabled by assets/.htaccess)
/<page>/index.html               Pages and posts (folder style; flat <page>.html also supported)
/blog/, /<tag>/                  Generated landing pages, feeds and pagination
/edit/index.php                  Front controller; views in /edit/views/
/edit/src/                       PHP classes
/edit/assets/                    Editor, dashboard JS/CSS, vendored ProseMirror
/edit/templates/                 Active templates (published from the applied theme)
/edit/themes/                    Theme packages
/edit/plugins/<id>/              Plugins, one folder each (only assets/ is web-readable)
/members/                        Visitor sign-in, when the Members plugin is enabled
/edit/src/vendor/                Bundled third-party PHP (HTML5 parser; see manifest.json)
/edit/cli.php                    Command line (imports, migrate, cron, job, plugins, rescan, dedupe, rebuild)
/edit/storage/                   Per-install state (git-ignored): users, settings, drafts, revisions, backups,
                                 import staging, the asset index, saved sections, trash, audit log,
                                 update backups (updates/)
/edit/src/release.json           The installed release's build and file checksums (written by the zip; git-ignored)
/edit/tests/                     Test suites (not in the release zip)
/dist/wysiteiwyg.zip             The installer zip and its manifest, latest.json (repository only)
/tools/                          build-release.php and the pre-commit hook that rebuilds the zip (repository only)
```

## Tests

```sh
php edit/tests/run.php                   # PHP suite (uses throwaway site roots)
cd edit/tests/js && npm install --no-save jsdom@24 && node run-node.mjs   # editor round-trip
cd edit/tests/browser && npm install --no-save playwright@1 && npx playwright install chromium && node run.mjs   # Chromium checks
```

The browser checks run every sanitizer vector in Chromium and cover DOM-path parity with the server, duplicating and pasting sections with their look, in-place editing, the editor's block commands and the public CSP.

CI runs all three, plus `php -l` on every file, on PHP 8.2, 8.3 and 8.4, and checks that `dist/wysiteiwyg.zip` matches the committed code.

## Releasing

`dist/wysiteiwyg.zip` is what the download link and every site's updater install, so it must be rebuilt from the final code **before each commit** and committed with it. The order is: finish the changes, run the tests, rebuild the zip, commit (code and `dist/` together), push.

A Git hook does the rebuild for you. Enable it once per clone:

```sh
git config core.hooksPath tools/git-hooks
```

On every `git commit`, the hook runs `php tools/build-release.php --add`, which builds the zip from the **staged** files and stages `dist/wysiteiwyg.zip` and `dist/latest.json`. When no shipped file changed (only docs or tests), the zip is left alone, so it is only committed again when its contents change. It needs PHP with `ext-zip` and a recent Git (2.43 tested).

```sh
php tools/build-release.php            # rebuild by hand from the staged files
php tools/build-release.php --check    # is dist/ current? (CI runs --check --head)
```

The zip holds `edit/` without `edit/tests/`, plus `edit/LICENSE` and `edit/src/release.json` (in `edit/src/`, so the web server never serves it). It has no root `.htaccess`: the repository's own is for this checkout only. `release.json` lists every file's Git blob id and the blob ids each path had earlier in the history. The updater uses these to tell stock files, which it may replace or remove, from files changed on a site, which it keeps. After a merge, run `php tools/build-release.php` and commit if CI reports the zip out of date. Sites see a new version once it is pushed to `main`.

## Runtime notes

- ProseMirror is vendored under `edit/assets/vendor/` (one deduplicated module graph), so the editor works offline. Regenerate it with `edit/assets/vendor/fetch-prosemirror.py`.
- The public "Signed in — Edit" banner only loads for browsers that have signed in (a non-secret `wysite_editor` hint cookie). Ordinary visitors get no cookie and make no request to `/edit/`. It can be turned off in Settings.
- Imports have a per-run storage budget (Settings) and stop when the disk is nearly full.
