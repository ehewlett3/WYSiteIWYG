# WYSite 2.0

**[⬇ Download wysite.zip](https://github.com/ehewlett3/WYSiteIWYG/raw/main/dist/wysite.zip)** (PHP 8.2+) · Unzip it in your web root, open `/edit/`, create your account. · [SHA-256 and build](dist/latest.json) · [Deployment guide](DEPLOYMENT.md) · [whatyou.site](https://whatyou.site/)

WYSite is a visual editor for static HTML sites. Keep an existing page as it is, bring selected pages into a shared theme, or start a new site. The editor lives in `edit/`. Visitors can read the published HTML without a database, a build service, or a PHP page renderer.

## Quick start

1. Check [server requirements and directory protection](DEPLOYMENT.md). On a public host, set a private `WYSITE_INSTALL_TOKEN` before upload or restrict access to setup.
2. Extract [wysite.zip](dist/wysite.zip) **in the document root**. The archive already contains `edit/`. Keep hidden files such as `.htaccess`. Use a fresh destination for a 1.x migration.
3. Open `https://yourdomain.com/edit/`, review the checks, and create your administrator account. Without an environment token, setup opens for 30 minutes after upload. After that, read the one-time token from the server as described in [First-run setup](DEPLOYMENT.md#first-run-setup-gate).
4. In **Pages**, open a title to edit, or use **New page** and choose Page, Blog Post or Homepage. New content starts as a draft in the dashboard. Save the content, then use **Details → Publish Live Now**. Saving an existing live page publishes the edit immediately.

## Everyday use

- **Edit existing HTML.** Administrators can select sections of standalone pages directly, including pages with no markers. Adopt a page through Details when it should use a shared layout. Existing `.html` files can stay in place. New pages normally use folder URLs.
- **Share work.** In **Settings → Users → Add User**, choose Editor for people who create pages and posts, change adopted content, publish drafts and upload images. Administrators handle standalone HTML, shared menus and footers, layout changes, plugins, revisions, bulk operations and deletion. [Roles and locks](edit/docs/site-safeguards.md) explains the boundaries.
- **Signing in.** Password, with optional passkeys and authenticator codes per person. See [Signing in](edit/docs/sign-in.md).
- **Design.** Preview four bundled themes, customize colors and fonts, assign a theme to a folder, or derive a theme from an existing site. AI-assisted theme design is optional.
- **Publish.** Schedule drafts, use tags and static feeds, and keep unlisted pages out of indexes. Anyone with an unlisted page’s URL can open it. [Member areas](edit/docs/member-areas.md) require a separate membership provider.
- **Import once.** Use **Import & Adopt** for an HTML mirror, WordPress REST rebuild or WXR export. Imports can write directly to public paths. Start on a copy and review the result before cutover. After completion use **Tools → Import** to run another import. Single-page adoption stays in Details.
- **Maintain.** Tools includes site health checks, backups, search and replace, and static export. Gallery, Calendar and Latest Posts (Substack, blog and podcast feeds) are bundled plugins. Page views can trigger scheduled tasks, or you can use cron.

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

Administrators update from **Settings → System → Updates**: **Check for updates** shows the latest version, build and date; **Install update** downloads the release, verifies its SHA-256 checksum and installs it; **Roll back last update** restores the previous program files and removes any files the update added. Back up local edits to bundled code, themes and plugins before updating. Public content, active template HTML and private settings are separate. The last three rollback archives are kept in `edit/storage/updates/backups/`.

- Safety checks: a release with a different major version than the installed one (for example a 1.x release), or a zip without `edit/src/App.php`, is refused before anything is changed.
- A Git checkout (a `.git` folder in the site root) is never overwritten; the screen says to `git pull` instead.
- The CLI does the same: `php edit/cli.php update check|apply|rollback`.
- The update source defaults to `ehewlett3/WYSiteIWYG`, branch `main`. Override it with `update_repository` / `update_branch` in `edit/storage/config.local.php` (create it as `<?php return ['update_branch' => 'next'];`; updates never touch it), or the `WYSITE_UPDATE_REPOSITORY` / `WYSITE_UPDATE_BRANCH` environment variables (which win).

## Running the tests

Needs PHP 8.2+ (with `dom`, `mbstring`, `zip`, `gd`) and, for the editor and browser suites, Node 20+.

```bash
php edit/tests/run.php                  # PHP suite, in a throwaway web root under /tmp

(cd edit/tests/js && npm install --no-save jsdom@24 && node run.mjs)     # editor round-trip (jsdom)

(cd edit/tests/browser && npm install --no-save playwright@1 && npx playwright install chromium)
node edit/tests/browser/run.mjs              # real Chromium against a throwaway installed site served by php -S

php tools/build-release.php --check --head   # dist/wysite.zip matches the committed code
```

The release check extracts the real ZIP and completes setup. The other browser checks build a fresh site per `*.check.mjs`, signs in, and removes it afterwards. It finds Playwright
through `$WYSITE_PLAYWRIGHT`, then a local `playwright` / `playwright-core`; set `WYSITE_BROWSER_PORT_BASE` to pick
the first port to try and `WYSITE_BROWSER_KEEP=1` to keep the sites. After changing anything under `edit/` (except
`edit/tests/`), stage the intended files, then run `php tools/build-release.php` to refresh `dist/`; `git config core.hooksPath tools/git-hooks`
does it on every commit.

## Documentation

- [Review and implementation guide](REVIEW-2026-12-15.md) — permissions, deployment, differences from 1.x and remaining work.

- [DEPLOYMENT.md](DEPLOYMENT.md) — Apache, Nginx, Caddy, shared-group permissions (`WYSITE_FILE_MODE`), member-area folders, area-theme files, and optional cron.
- [edit/docs/plugins.md](edit/docs/plugins.md) — Plugin Authoring Guide (Zero-Database API v1), including scheduled work.
- [edit/docs/site-safeguards.md](edit/docs/site-safeguards.md) — Locks, the shared menu and footer, area themes, and Import after first use.
- [edit/docs/member-areas.md](edit/docs/member-areas.md) — Member areas, linked accounts and the provider contract.
- [edit/plugins/calendar/README.md](edit/plugins/calendar/README.md) — The Calendar plugin.
- [edit/plugins/latest-posts/README.md](edit/plugins/latest-posts/README.md) — The Latest Posts plugin.

## License

See [LICENSE](LICENSE).
