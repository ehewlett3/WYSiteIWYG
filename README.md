# WYSite 2.0

A fast, zero-database, flat-file visual website editor and static site studio for PHP 8.2+.
Drop the `edit/` folder into any web root, visit `/edit/` to create your admin account, and visually edit existing HTML pages or build a new site — with zero databases, zero Node/Composer runtime dependencies, and clean static HTML output.

## Key Capabilities

- **Drop-in `/edit/` install** — Unzip into any Apache/Nginx/PHP web root; all public pages remain plain static HTML with zero PHP execution and zero session cookies for anonymous visitors.
- **Folder-based clean URLs** — Pages save to `<path>/index.html` (e.g. `about/index.html`, `2024/05/post/index.html`) so existing URLs resolve natively without `.htaccess` rewrite hacks, while pre-existing `.html` files are preserved in place.
- **Standalone ProseMirror WYSIWYG + Visual Section Selector** — Edit marked content blocks OR select any DOM element on any standalone or adopted page (with Edit, Duplicate, Move Up/Down, Insert Component/Embed, Arrange, and Delete) from a bottom-docked sleek editor bar that never covers fixed site navbars.
- **Automatic Navigation Propagation** — Editing the shared navigation menu on any theme-adopted page (or in Settings → Navigation) immediately propagates to all adopted pages and templates with per-page `aria-current="page"`, while leaving standalone and `exclude_template="1"` pages untouched.
- **100% Optional Page Adoption & Retheming** — Imported or hand-written HTML pages work and edit immediately in place via byte-range splicing. Adopt selected pages into a shared theme (or derive a theme from your existing site) only if and when you choose to.
- **Unlimited Resumable Website Importer** — No batch caps. Powered by a unified locked resumable job runner (`curl_multi`, SSRF + DNS pinning, real `final_url` redirect deduplication, WordPress `-WxH` image variant collapsing, podcast enclosure mirroring):
  - **Full HTML Mirror** (recommended): an exact copy in folder URLs with the original look, CSS, images and optional JS. For a WordPress site it also reads the REST API, so every address is kept (posts, pages, `page/2/`, monthly, category and author archives, feeds, old `?p=` links as 301s), the theme's scripts and files stay at their original paths, and each page is marked for editing with its title, date, author and categories, ready to adopt into a theme later
  - **Rebuild in a WYSite theme** (WordPress REST API: posts, pages, tags, authors, featured media, RSS podcast enclosures, in a new look)
  - **WordPress WXR `.xml` Export** (streaming `XMLReader` with parallel asset mirroring)
- **Site Health & static cleanup** — Tools → Site Health finds broken links, missing files, accessibility issues and forms a static site can't serve, and fixes the forms on every page at once: remove comment forms (the whole "Leave a Reply" block) or search boxes (with a widget that held only them), point search at DuckDuckGo, or retarget other forms. Removals cut only those elements' bytes, after a backup.
- **Locks & deliberate unlocks** — Protect the whole site, a folder or a page from accidental adoption, retheming and import overwrites (`layout`) or from any change (`full`). Unlocking needs an administrator, a warning and a confirmation; bulk tools skip locked pages and say so. Adoption never defaults to "everything".
- **Shared menu & footer** — Edit the menu or footer in place on any adopted page and it updates every page in the theme, like the menu always has. Themes can mark more shared blocks.
- **Area themes** — Give a folder its own theme, with its own templates, stylesheet, menu and footer; the rest of the site keeps the site theme.
- **Member areas** — Edit members-only pages that a separate membership app serves from outside the web root, in their own look. Who may edit is asked of that app (linked accounts, a two-endpoint JSON contract); member pages stay out of sitemaps, feeds, exports and AI features, and their media stays in their folder.
- **Import retires after first use** — Once a site is imported, Import moves under Tools and further imports need a typed confirmation.
- **Scheduled work without cron** — Page views trigger due work (scheduled publishing, plugin schedules) through a rate-limited beacon; cron is optional.
- **Bundled Themes, 4-Up Preview, Look Copier & Optional AI Studio** — Four AAA-contrast bundled themes (`editorial`, `atelier`, `nocturne`, `heritage`), live CSS custom property customizer, clean read-only 4-up preview modal, one-step site look copier, theme ZIP import/export, and optional Anthropic/OpenAI theme studio.
- **Zero-Database Extensible Plugin API (v1)** — Drop plugin folders into `edit/plugins/<id>/` to register embeds, admin pages, actions, media references, scheduled tasks, and public endpoints. Ships with bundled zero-DB **Masonry Gallery** and **Calendar** (upcoming events from any public iCal feed) plugins.
- **Hardened Security Architecture** — Argon2id passwords, dual-bucket login throttling, time-window + token install gate, declarative Router with Method/`Sec-Fetch-Site`/Auth/CSRF enforcement, mXSS-stabilized HTML5 sanitizer, strict SVG sanitization, SSRF guard with IPv4-mapped IPv6/NAT64 blocking and DNS pinning, strict Dashboard CSP (zero inline `<script>`), nonced Preview CSP, and `0600` private storage.

## Quick Start

1. Download and unzip `wysite.zip` into your website's document root so `/edit/` sits beside `index.html`.
2. Visit `https://yourdomain.com/edit/` within 30 minutes of uploading to create your first administrator account.
   - If more than 30 minutes have elapsed, set `WYSITE_INSTALL_TOKEN` in your server environment, or copy the one-time token WYSite generates in `edit/storage/install-token.local.json` (see DEPLOYMENT.md).
3. Create pages, edit existing standalone HTML files in place, or open **Import & Adopt** to mirror an existing website.

## CLI Automation

Run any long-running import, scheduled publishing, rebuild, or maintenance task from the command line:

```bash
php edit/cli.php import https://example.org          # exact mirror (WordPress-aware)
php edit/cli.php import https://example.org --api    # rebuild a WordPress site in the active theme
php edit/cli.php publish-due
php edit/cli.php cron
php edit/cli.php rebuild
php edit/cli.php dedupe
php edit/cli.php rescan --apply
php edit/cli.php fix remove-comment-forms             # also: remove-search-forms, replace-search-forms --param=example.org
php edit/cli.php plugins list
php edit/cli.php locks                                # also: lock <path> layout|full|none, unlock <path> --confirm
php edit/cli.php import-done                          # retire Import by hand
php edit/cli.php update check
```

## Updates

Administrators update from **Settings → System → Updates**: **Check for updates** shows the latest version, build and date; **Install update** downloads the release, verifies its SHA-256 checksum and installs it; **Roll back last update** restores the previous program files and removes any files the update added. Pages, uploads, templates, theme customizations and user data are never touched, and the last three rollback archives are kept in `edit/storage/updates/backups/`.

- Safety checks: a release with a different major version than the installed one (for example a 1.x release), or a zip without `edit/src/App.php`, is refused before anything is changed.
- A Git checkout (a `.git` folder in the site root) is never overwritten; the screen says to `git pull` instead.
- The CLI does the same: `php edit/cli.php update check|apply|rollback`.
- The update source defaults to `ehewlett3/WYSiteIWYG`, branch `main`. Override it with `update_repository` / `update_branch` in `edit/storage/config.local.php` (create it as `<?php return ['update_branch' => 'next'];`; updates never touch it), or the `WYSITE_UPDATE_REPOSITORY` / `WYSITE_UPDATE_BRANCH` environment variables (which win).

## Running the tests

Needs PHP 8.2+ (with `dom`, `mbstring`, `zip`, `gd`) and, for the editor and browser suites, Node 20+.

```bash
php edit/tests/run.php                  # PHP suite, in a throwaway web root under /tmp

cd edit/tests/js && npm install --no-save jsdom@24 && node run.mjs     # editor round-trip (jsdom)

cd edit/tests/browser && npm install --no-save playwright@1 && npx playwright install chromium
node run.mjs [name-filter]              # real Chromium against a throwaway installed site served by php -S

php tools/build-release.php --check --head   # dist/wysite.zip matches the committed code
```

The browser runner builds a fresh site per `*.check.mjs`, signs in, and removes it afterwards. It finds Playwright
through `$WYSITE_PLAYWRIGHT`, then a local `playwright` / `playwright-core`; set `WYSITE_BROWSER_PORT_BASE` to pick
the first port to try and `WYSITE_BROWSER_KEEP=1` to keep the sites. After changing anything under `edit/` (except
`edit/tests/`), run `php tools/build-release.php` to refresh `dist/`; `git config core.hooksPath tools/git-hooks`
does it on every commit.

## Documentation

- [DEPLOYMENT.md](DEPLOYMENT.md) — Apache, Nginx, Caddy, shared-group permissions (`WYSITE_FILE_MODE`), member-area folders, area-theme files, and optional cron.
- [edit/docs/plugins.md](edit/docs/plugins.md) — Plugin Authoring Guide (Zero-Database API v1), including scheduled work.
- [edit/docs/site-safeguards.md](edit/docs/site-safeguards.md) — Locks, the shared menu and footer, area themes, and Import after first use.
- [edit/docs/member-areas.md](edit/docs/member-areas.md) — Member areas, linked accounts and the provider contract.
- [edit/plugins/calendar/README.md](edit/plugins/calendar/README.md) — The Calendar plugin.

## License

See [LICENSE](LICENSE).
