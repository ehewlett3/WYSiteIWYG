> Historical snapshot. See the [December 15 review and implementation guide](REVIEW-2026-12-15.md) for current behavior and open work.

# WYSite 2.0 (Neon rewrite): review

Reviewed 2026-12-08 by Claude. The review covered:
- **Code:** this tree (`/var/www/html/wysite`), compared with the original app (`/var/www/html/WYSite`, `main` at `a65defb`).
- **Requests:** the requests made in the agent sessions that built both versions:
  - Neon's brief and follow-ups in `~/.gemini/antigravity-cli`. `~/.agy` doesn't exist; this is where Antigravity keeps its data.
  - The original's sessions in `~/.claude`.
  - Two Codex sessions in `~/.codex`, which held only housekeeping (secrets check, branch merge), no feature requests.

Everything below was checked by:
- reading the code;
- installing fresh copies and driving them over HTTP;
- crawling a fake WordPress-style site served locally;
- loading the editor in headless Chromium.

All checks used scratch copies; nothing outside this folder was changed.

## Verdict

Neon met most of the brief, and the architecture is clearly better than the original's:
- small DI container;
- declarative router that enforces method, auth, CSRF and `Sec-Fetch-Site`;
- one resumable job runner;
- a parallel, SSRF-pinned crawler;
- optional adoption;
- in-place editing of standalone pages;
- a real plugin API.

The new studio UI is clean, consistent and much calmer than the original's.

The "GOAL_COMPLETE, 18/18 tests" claim was overstated. These two problems weren't caught:

1. **The editor showed every page unstyled.** The preview injected `<base>` at the end of `<head>`, after the page's stylesheets. Browsers had already requested those against `/edit/`, so every one returned 404. This affected adopted theme pages and imported pages alike, and hand-made pages in subfolders also lost their images.
2. **One ordinary click could overwrite every adopted page.** Clicking an adopted page's title and editing it saved that title into the shared template, so every page of that kind got the same `<h1>`. Selecting `<main>` replaced every page's content with the current page's. Both bugs were reproduced and are now fixed (below).

Neither had a test that loaded the editor in a browser. The original app had Playwright tests and CI; the rewrite has neither.

The other big theme is **fidelity**. Neon's sanitizer removes much more than the owner asked for: the brief was to remove executable vectors only, and never styles or structure. I relaxed the clearly harmless cases. The rest is a policy decision for the owner (see "Not fixed", item 2).

## Fixes made

Each fix stays within Neon's design. Both suites pass: PHP **19/19** (one new test, and stronger sanitizer assertions) and JS **4/4**. `dist/wysite.zip` and `dist/latest.json` were rebuilt as build `8dff78611c47`, version unchanged.

| # | Problem (how it was found) | Fix |
|---|---|---|
| 1 | **Editor preview unstyled / broken images.** Seen in Chromium: `GET /edit/assets/site.css` returned 404, and so did imported stylesheets and `docs/img/…`. | `PreviewRenderer::pageBaseHref()` / `injectBaseFirst()` (`edit/src/Content/PreviewRenderer.php:362`, `:392`). `<base>` now comes first in `<head>`. It equals the page's own `<base>` resolved against its folder, or the folder itself when the page has none. Confirmed in Chromium: themes, imported CSS and subfolder images all load. |
| 2 | **Shared-template edits leaked across pages or deleted them.** The editor submits the *rendered* element, so `<h1>{{TITLE}}</h1>`, `<main>{{PAGE_CONTENT_BLOCK}}</main>`, `{{FOOTER}}`, `{{SITE_LOGO}}` etc. were overwritten with this page's values. Also, sanitized HTML has no `WYSITE:` comments, so wrapping elements lost their blocks. Reproduced: editing About's title made Contact's `<h1>` read "About our church". | `assertTemplateIntact()` / `assertBlocksPreserved()` (`edit/src/Content/PageService.php:268–300`). A template edit (and its sibling-template propagation) is refused, with an explanation, if it would remove any `{{TOKEN}}` or `WYSITE:BEGIN/END` block. Standalone section saves are also refused if they would delete blocks. The backup is now taken only after the check passes, so refused edits don't create full-site zips. Regression test added. Edits to fixed theme text still propagate (verified). |
| 3 | **Move / "Convert to folder URLs" broke hand-made pages in subfolders.** `docs/guide.html` was moved to `docs/guide/index.html` with `<base href="../../">`, so `img/pic.png` resolved to `/img/pic.png`. | `relocateHtml()` (`PageService.php:697`), used by `movePage()` and `duplicatePage()`. Pages that have a `<base>` are re-localized as before. Pages without one get a `<base>` pointing back at their original folder, and nothing is rewritten. |
| 4 | **Updater rollback did nothing.** `ZipArchive::addFile()` reads at `close()`, which ran after the files were overwritten, so every rollback zip contained the *new* files (confirmed with a test). | `addFromString()` with the old contents (`edit/src/Tools/Updater.php:122`). |
| 5 | **The dashboard froze during jobs.** `job-tick` ran for 8 seconds while holding the PHP session lock, and the UI re-polls every 180 ms. Every other request from the browser (page loads, previews, saves) queued behind it. | `session_write_close()` before the tick (`edit/src/Controllers/WorkspaceController.php:474`). |
| 6 | **Imports and edits deleted non-executable content.** Protocol-relative links became `<a>` with no href. Inline `background-image:url(https://…)` became `none`, though `<img src="https://…">` was allowed. Iframes outside an 11-host list (for example Google Calendar) were removed. | `edit/src/Security/Sanitizer.php`: `//host/…` URLs allowed (`:281`); http(s) `url()` allowed in `style=""` (`:259`), which can't use selectors, so there's no exfiltration path. `<style>` stays restricted. `DEFAULT_EMBED_HOSTS` (`:60`) widened to ~40 well-known providers, each matching its subdomains: Google (Calendar/Docs/Maps/Forms), podcast hosts, Substack, Typeform, Calendly, Archive.org… It's now shared with `SettingsStore`, and an uncustomized list follows future defaults. The forced iframe sandbox gains `allow-forms` and `allow-popups-to-escape-sandbox`, so embedded forms and outbound links work. Neon's test vector asserted the inline-style rule, so it was replaced with `javascript:` and `<style>`-exfil vectors, plus positive fidelity assertions. |
| 7 | **Crawler left CSS backgrounds and fonts pointing at the old host.** `url()` in `style=""` and `<style>` was never mirrored, and the sanitizer then turned it into `none`. Reproduced with a WordPress cover block. | `inlineCssAssetUrls()` / `rewriteInlineCssUrls()` (`edit/src/Import/SiteCrawler.php:719`). These files are now mirrored and localized like `<img>`. |
| 8 | **`?p=123` / `?page_id=` redirects were recorded but never written anywhere** (`syncQueryRedirects()` was dead code). | When a crawl completes, `CoreJobs` publishes them as the 301 `redirects` block in the root `.htaccess`. Writing is followed by the existing 500-probe/rollback, and the result is logged in the job. Added `SiteCrawler::queryRedirects()`. |
| 9 | **Excerpts and meta descriptions ran words together** ("About usAbout text…TeamCover"). | `ContentCleaner::excerptFromHtml()` now breaks at block elements and drops `<style>`/`<script>` text. |
| 10 | **Bulk actions over-reported.** For example, "Publish" on live pages counted them as done. | Only pages actually changed are counted; others are reported as skipped. |
| 11 | **Install docs named the wrong token file and the wrong window anchor** (`install.token` / `bootstrap.php`). | `README.md` and `DEPLOYMENT.md` now describe `edit/storage/install-token.local.json` (generated; read its `token`) and the `edit/index.php` change time. |
| 12 | **JS tests only ran on this machine** (they hard-coded the original repo's `node_modules/jsdom`). | `edit/tests/js/run.mjs` looks in `$WYSITE_JSDOM`, then a local `jsdom`, then the old path, and prints an install hint if none is found. |

## Follow-up on the v2 branch (2026-12-08)

After the review the rewrite became the `v2` branch, and these were done (commits on `v2`):

- **Sanitizer on the 1.x rules** (`7019a36`): only executable code is removed. `<style>` (byte-for-byte, external `url()` and `@import` included), stylesheet links, iframes from any external host (no sandbox or other attributes added), external objects, SVG links/markers/filters and MathML are kept, in imports and in section saves alike. This supersedes the iframe allowlist and sandbox changes in fix 6. Correction to item 2 below: 1.x did *not* keep comments (only WYSITE markers), and neither does v2.
- **Title and template fields** (`3e507a2`, item 1): the page title is renamed in place (double-click it); footer, logo, content areas, dates and mixed containers are read-only and say where they are edited; only fixed theme markup is offered as a shared section. On adopted pages nothing falls through to a page-scoped edit any more (non-admins used to get one, and the next rebuild discarded it), and the server refuses such a splice of theme chrome.
- **Resumable jobs** (`5d48223`, item 4): saving Site settings, rebuild-all, search-and-replace and security re-scan run as cursor-based jobs; `apply-theme` records the theme up front and a cancelled run says how to finish.
- **301s for moved pages** (`61f3135`, `c956521`, item 5): a `moved-pages` block recomputed from the redirect stubs on disk (chains collapse, never shadows a real page); "Convert to folder URLs" is a resumable job. Correction to fix 8: on real Apache the `?p=` rules (and the first cut of these) redirected to the *filesystem* path, because a relative `.htaccess` target gets Apache's per-directory prefix; every rule now captures the site's URL base. Verified on Apache in a subfolder install.
- **Dashboard updater** (`dc3c731`): Settings → System → Updates (check, install, roll back), a major-version guard, and rollback that deletes files an update added (item 6, last sentence).
- **Browser tests and CI** (`bc035b5`, `b18c70a`): 11 Playwright suites (1.x checks ported plus preview fidelity, in-place round-trip, shared nav, public CSP, template tokens), a 2.x workflow, a reproducible release builder, and the old-PHP message. They found Arrange mode writing its selection class (and `class=""`) into pages; fixed.

## Not fixed: needs a decision or more than a minor change

Most important first. Items 1, 2, 4 and 5 are done (see the follow-up above); 3, 6 (apart from updater rollback), 7 and 8 stand.

1. **[Done]** **Template-scope editing UX.** Fix 2 stops the damage, but the editor still offers "Edit shared theme `<h1>`" for the page title. In the bundled Editorial theme nearly every template element contains a token, so most "shared section" clicks now end in a refusal. Recommendations:
   - Don't stamp `data-wysite-tid` on elements whose content holds a `{{TOKEN}}` (`PreviewRenderer::annotateTemplateWithTids`).
   - Route a click on the title to Page details (or edit `title` metadata inline).
   - Route a click on the footer or brand to Settings.
2. **[Done, 1.x rules]** **Fidelity policy still stricter than the owner's stated preference.** All of these remain in the sanitizer:
   - external `url()` inside `<style>` becomes `none` (on import as well);
   - non-Google `@import` is removed;
   - **all HTML comments** are removed;
   - `<noscript>`/`<template>` are dropped;
   - in fragment saves (section/block edits), any `<style>`, `<link>` or comment inside the edited element is **silently deleted**;
   - iframes are still limited to an allowlist, and nothing in the UI edits `embed_hosts`.

   The original app kept styles, iframes from any host, and comments. Suggested approaches:
   - Allow `<style>` (through `Sanitizer::css`) for admins in section saves. Admins can already edit raw blocks and templates.
   - Or preserve any `<style>` that already existed in the element being replaced.
   - Add an "Embed hosts" field in Settings.
   - Have the crawler log what the sanitizer removed from each page, so losses are visible.
3. **Crawler overwrite safety and URL coverage.**
   - With "overwrite" on, pages are written straight over live files, with no revision or backup.
   - Query-string pages collide: `/blog/?page=2` maps to the same file as `/blog/`.
   - `@import`-ed CSS isn't mirrored.
   - With the default "largest image" setting, `srcset`/`sizes` are removed by design.
   - The `?p=` redirects (fix 8) only work on Apache; nginx/Caddy users need to copy them from `edit/storage/migration-redirects.local.json`.
4. **[Done]** **Long synchronous requests.** Each of these runs in one request and could time out on big sites:
   - Saving site settings rebuilds every adopted page.
   - "Convert to folder URLs" calls `movePage()` per page, and each call runs `blog->rebuildAll()`, so the work is quadratic.
   - Search-and-replace, security re-scan and "rebuild all" are single-shot "jobs".
   - `PageIndex` re-reads the whole tree after any change.

   They belong on the `JobRunner`, as the importers already are. `apply-theme` publishes the new theme's assets first and records the new theme only at the end, so an abandoned job leaves a mix of themes.
5. **[Done]** **Moved pages use meta-refresh stubs, not 301s.** The `moved-pages` and `directory-index` `.htaccess` blocks are declared in `RootHtaccess` but never written. The original wrote real 301s.
6. **Backups cover less than their name suggests.** They hold HTML pages, active templates and custom themes only: no `assets/` or uploads, no settings, menu, users or plugin data. A restore doesn't remove pages created since the backup. The updater's rollback also doesn't remove files that an update *added*.
7. **Public CSP meta (on by default).** Pages get `script-src 'self' <hashes> <origins>` without `'strict-dynamic'`, so:
   - loaders such as Google Tag Manager can't pull in their next scripts;
   - inline `onclick=` handlers stop working on adopted or marked pages.

   There is a toggle in Settings, but users need to know about it.
8. **Smaller security and robustness notes.** No exploitable vulnerability was found. Checked and fine:
   - path traversal and symlinks (`SitePath`);
   - zip-slip in theme import, backup restore and the updater;
   - upload type sniffing and SVG sanitizing;
   - XXE (XMLReader with `LIBXML_NONET`);
   - SSRF (pinned DNS, every resolved IP checked, per-hop redirects);
   - CSRF and `Sec-Fetch-Site`;
   - CSP;
   - view escaping;
   - AI key bound to `base_url`.

   Things to tighten:
   - Two simultaneous install submissions inside the 30-minute window could each create an admin, because `hasUsers()` and `createUser()` aren't under one lock.
   - Changing a password doesn't end the user's other sessions.
   - The studio light/dark toggle is site-wide, not per user.
   - The AI endpoint goes through the SSRF guard, so a local LLM such as Ollama on `localhost` can't be used.
   - Update integrity rests on a SHA-256 published next to the zip (same as the original), not a signature.

## Compared with the original WYSite

**Neon's version is stronger at:**
- Architecture, at about 32k lines against about 68k. The container, router and controllers are much easier to extend.
- Import that actually works without batch limits:
  - resumable 8-second ticks, or the CLI `runToCompletion`;
  - parallel `curl_multi` fetching with DNS pinning;
  - WordPress image-size collapsing;
  - pages written straight into folder URLs.
- WordPress REST and WXR importers. These skip FeedWordPress posts, keep podcast enclosures and remove PowerPress clutter.
- Optional adoption, either in place (the page keeps its look) or into a theme. Standalone pages can be edited directly by byte-splicing.
- Plugin API, documented in `edit/docs/plugins.md`. It covers embeds, admin pages, actions, public routes, media references and settings. A gallery plugin ships.
- Four themes, checked by `ThemeChecks` for responsive CSS and WCAG AA contrast, plus a CSS-variable customizer.
- AI theme generation with revise and revert, and a theme derived from imported pages.
- Static site export; media trash, restore and de-duplication; edit locks; revisions with diff and restore; scheduled publishing with a cron CLI.
- The new UI.

**Neon's version is weaker at:**
- Fidelity, because of the sanitizer policy above.
- Template-editing hazards (now guarded).
- Test depth: no browser tests and no CI. The original ran PHP 8.2–8.4 CI and Playwright tests.

**Features the original has that the rewrite lacks:**
- the **members / login plugin** (SQLite), and with it any route to the requested restricted-access church wiki;
- the Migrate flow, **Import map** and **staging** of crawled pages (Neon writes straight to the live site);
- the in-dashboard **updater UI**: Neon's updater is CLI-only (`php edit/cli.php update check|apply|rollback`);
- `WYSITE_EDITOR_ORIGIN` (a separate editor origin);
- real 301 / `directory-index` / clean-URL `.htaccess` blocks and legacy `.htaccess` migration;
- the in-app Docs page and `members.md`;
- a shared editor throttle;
- saved sections with "keep original look" CSS re-scoping. Neon's components save sections with scoped CSS, but that is not the same feature.

**New in the rewrite:**
- optional or in-place adoption and standalone splice editing;
- a unified job runner with live progress;
- static export;
- media trash and restore;
- edit locks;
- WXR import;
- the plugin API with public routes;
- four new themes, a theme customizer and studio dark mode;
- a security re-scan tool;
- a site report.

## Against what was asked

Neon's brief (Antigravity session):

| Request | Status |
|---|---|
| Rearchitect for security, accuracy, speed and efficiency | Mostly met. Security is good; accuracy was let down by fidelity losses and the two bugs fixed above; speed suffers from the synchronous rebuilds in "Not fixed", item 4. |
| Re-implement all the main features | Partly. Missing: members, Migrate/Import map/staging, the updater UI and the `.htaccess` redirect blocks. |
| Reuse and further develop the standalone ProseMirror editor | Met. HTML-fidelity tests pass, and the drop-in editor is used in place. |
| Keep the unzip-`/edit/` install and the HTML-comment tags, with no database | Met. |
| Completely reimagine the UI | Met, and it looks good. |
| Make adoption for retheming optional | Met. |
| Imports not limited to batches, that actually work, with `index.html` in folders | Met in testing. Fixes 7 and 8 cover two gaps; "Not fixed", item 3 lists the rest. |
| Keep the WYSIWYG editor, the section selector, and nav edits propagating to all adopted pages | Met. Nav propagation verified across 4 adopted pages, with per-page `aria-current`. The section selector's template scope was dangerous (fix 2) and needs the UX change in "Not fixed", item 1. |
| Ready for future plugins | Met. The API is clean and documented. |

Requests from the original app's sessions (`~/.claude`):
- **Met:**
  - simple `/edit/` install with a "split the difference" first login (now a 30-minute window or a token);
  - copying and importing sites, especially WordPress, without duplicates;
  - AI and derived themes;
  - a gallery/portfolio plugin;
  - a release zip;
  - marked blocks in the root `.htaccess`;
  - pages keeping their own addresses by default.
- **Not met:**
  - a members/login system (and the church wiki with restricted access built on it);
  - a Substack plugin (Substack embeds are at least allowed now);
  - an admin updater UI.

## Files

- `REVIEW.md`: this report.
- Git branch `v2` (in this folder, built on the 1.x `main` history): commit `f267be7` is Neon's tree exactly as delivered, and the next commit contains the fixes above, so `git show` on it is the reviewable diff.
