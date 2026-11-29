# Deploying WYSiteIWYG

WYSiteIWYG is one folder, `/edit/`. Put it in your site's web root, open `/edit/` in a browser, and follow the installer. You don't need a database, a build step, or Composer.

## 1. Check the server

- PHP 8.2 or newer with `ext-dom`. PHP 8.4 is recommended for its browser-compatible HTML5 parser. Saved content is serialized from the sanitized tree on every supported version.
- Recommended: `ext-curl`, `ext-openssl`, `ext-fileinfo`, `ext-zip`, and `ext-mbstring`.
- The Members plugin needs `pdo_sqlite`. It is optional.
- The web server's PHP user must be able to write to the web root, `/assets/`, and `/edit/storage/`, `/edit/templates/`, and `/edit/themes/`.

The installer runs these checks for you and tells you what to fix.

## 2. Copy `/edit/` into the web root

Pick whichever method suits your host.

**From the release zip (simplest).** Download [wysiteiwyg.zip](https://github.com/ehewlett3/WYSiteIWYG/raw/main/dist/wysiteiwyg.zip) and unzip it into the web root, with your host's file manager or locally before uploading over SFTP. It holds only `edit/`, so unzipping never changes your pages' addresses or replaces an `.htaccess` you (or WordPress) already have. A site installed this way can update itself from **Settings → Updates** (see [Updating](#updating)).

```sh
# The same on the server's command line:
cd /path/to/webroot
curl -LO https://github.com/ehewlett3/WYSiteIWYG/raw/main/dist/wysiteiwyg.zip
unzip -n wysiteiwyg.zip    # -n never overwrites an existing file
rm wysiteiwyg.zip
```

**From Git, on the server** (update later with `git pull`; the built-in updater does not run on a Git checkout):

```sh
git clone --depth 1 https://github.com/ehewlett3/WYSiteIWYG.git /tmp/wysite
cp -r /tmp/wysite/edit /path/to/webroot/edit
rm -rf /tmp/wysite
```

The result should look like this:

```text
webroot/
  index.html        ← your existing pages (if any) stay where they are
  edit/             ← WYSiteIWYG
```

The site can live at the domain root or in a subdirectory; pages use relative links either way.

## 3. Fix permissions (if the installer asks)

On a typical Linux host where PHP runs as `www-data`:

```sh
cd /path/to/webroot
sudo chown -R www-data: . && sudo find . -type d -exec chmod 775 {} +
```

On shared hosting, PHP usually runs as your own account, so you rarely need this. **Do not run these commands on a Virtualmin domain.** See [Virtualmin](#virtualmin).

## 4. Web server rules

- **Apache**: `edit/` ships its own `.htaccess` files that block `storage/`, `tests/`, and `views/`, and `edit/plugins/` allows only each plugin's `assets/` folder. You don't need a root `.htaccess`. WYSite adds marked blocks to it only when the site needs them (at install, a small `core` block that hides `.git/` and keeps SVG files from running script, and only if the home page still loads afterwards). It never edits your own lines. The README's [URLs and servers](README.md#urls-and-servers) lists every block. They need `AllowOverride FileInfo` (WordPress needs the same); if a write makes the site answer HTTP 500, WYSite puts the file back at once.
- **nginx, Caddy, or others**: these ignore `.htaccess`, so you must deny those paths yourself. The README's [URLs and servers](README.md#urls-and-servers) section has an nginx example. This step is required: `edit/storage/` holds account data.

Afterwards, **Settings → System status → Run HTTP checks** confirms that `edit/storage/` is not publicly readable. Run it again after every server change. If it reports the folder readable, fix the rule and run the check again.

## 5. Install

1. Visit `https://your-site/edit/` within 30 minutes of uploading `edit/index.php`.
2. If the window has closed, the installer asks for a **setup token**. Open `edit/storage/install-token.local.php` on the server and copy it. Alternatively, set the `WYSITE_INSTALL_TOKEN` environment variable before installing; it then always asks for the token.
3. Create the administrator account.
4. **New site**: tick "install the demo site" to start with sample pages.
   **Existing site**: leave it unticked. Your files are never overwritten on install.

**The install window.** For 30 minutes after `edit/index.php` last changed, the installer asks for no token. Uploading, unzipping, git and rsync all change that time, so a fresh upload opens the window. The trade-off is that anyone who can reach `/edit/` during the window can create the first administrator. Install straight after uploading, or set `WYSITE_INSTALL_TOKEN`. To reopen the window, upload `edit/index.php` again.

If someone else created the first administrator, delete `edit/storage/users.local.php` on the server. This removes every editor account (the site's pages stay) and sends the next visit to the installer. Install again with the token from `edit/storage/install-token.local.php`, or re-upload `edit/index.php` to open the window first.

## 6. Get started

**New site**: go to **Settings** (site name, public URL, logo), then **Themes** (pick a look), then edit pages from the dashboard.

**Existing site**: **Migrate → Import** lists your HTML files under "HTML files not yet added". Importing a file wraps its content in editable blocks and renders it with the *current theme*. To keep your own design:

1. **Themes → Advanced**: create a theme, for example "My Site".
2. In **Migrate → Import**, on one of your pages, choose **Use as template** and click the menu and the content area. Save.
3. On the **Themes** page, apply "My Site".
4. Back in **Migrate → Import**, choose **Import All**.

Moving from WordPress? Start the **Migrate** flow at **Source** and choose the WordPress option that fits (a site by its address, or an export file).

Take a snapshot first (**Settings → Backups**, Site snapshots). Every bulk operation also makes its own backup.

## Optional: scheduled publishing, plugin tasks and jobs

Drafts scheduled for a date and plugin tasks run when someone opens the dashboard. To run them on time when nobody does, add a cron job:

```sh
17 * * * * php /path/to/webroot/edit/cli.php cron
```

`cron` publishes the due drafts and runs the plugin tasks that are due. (`publish-due` does only the drafts.)

Bulk work runs as a **job**: applying a theme, converting an import, rebuilding every page, search and replace, the security re-scan, and AI theme design. A job saves its place, so if a request dies you can pick it up again:

```sh
php /path/to/webroot/edit/cli.php job list
php /path/to/webroot/edit/cli.php job run <id>
```

Job state lives in `edit/storage/jobs/`.

Large sites import more reliably from the command line than through the browser, with no request time limits:

```sh
php /path/to/webroot/edit/cli.php import https://old-site.example/ --max-pages=2000
php /path/to/webroot/edit/cli.php migrate https://old-site.example/ --theme=keep
```

`migrate` runs the whole Migrate flow in one go: import, analysis, theme and conversion. `--theme=keep` leaves the current theme and menu alone. `--theme=<id>` applies an installed theme. Leaving the option out creates a theme from the imported site and applies it; running the command counts as your confirmation that you may reuse that design. `--api` uses the WordPress REST API and `--crawl` uses the crawler. Use one or neither.

Run `php edit/cli.php` for every command. Crawled pages are staged; review them in **Migrate → Review**.

## Members and protected folders

The Members plugin is off until an administrator enables it (**Settings → Plugins**). Its accounts are in `edit/storage/plugins/members/data.sqlite`, inside `edit/storage/`, so the storage rules in step 4 cover it.

A protected folder (for example an uploaded wiki) is protected by the web server, not by PHP alone. Its files must be refused to visitors who are not signed in, so the server has to honour the rules Members writes:

- **Apache**: Members writes a marked `.htaccess` into the folder that sends every non-PHP request through the Members gate. It needs `mod_rewrite` and `AllowOverride All`.
- **nginx, Caddy, `php -S` and others**: these ignore `.htaccess`. For each protected folder, Members' folder check shows the rule to add. For a folder named `wiki` it looks like this:

  ```nginx
  location ^~ /wiki/ {
      # members-only folder: send everything except PHP to the gate
      if ($uri !~* \.(php[0-9]?|phtml|phar)$) {
          rewrite ^/wiki/(.*)$ /members/index.php/gate/wiki/$1 last;
      }
  }
  ```

  Copy the text the page shows, because it includes your site's base path. Add it to the server block, reload the server, and run the check again.

- **The check**: after you save a protected folder, Members requests a file in it without signing in. If the file is served, the page warns you and shows the rule. Run the check again after any server change.
- **Disabled Members fails closed**: while the plugin is disabled, every protected folder answers 404 to everyone. Disabling never publishes the folder. Members warns about this before you disable it.
- **PHP apps in a protected folder**: Members only gates non-PHP files, and it never serves `.php` source. A PHP app calls the Members include facade at the top of its entry file. The Members page shows the snippet, which looks like this:

  ```php
  <?php
  $members = require '/path/to/webroot/edit/plugins/members/include.php';
  $members->require(); // or $members->require(['staff']) for a group
  ```

Limits: the gate does not support HTTP Range requests, so video seeking and resumable downloads don't work for protected files. Members sends no email, so administrators copy invitation and reset links. Protected folders are left out of page scans, the sitemap and imports.

## Virtualmin

On a Virtualmin server, each domain usually has its own Unix account, and its PHP-FPM pool runs as that account. The `www-data` steps in section 3 do not apply. A recursive `chown` to `www-data` would take the domain's files away from the account that owns them and its PHP would lose access. Do not use it on a Virtualmin domain.

1. **Find the domain's account and document root.** In Virtualmin, the domain's details show its username and home directory. The document root is the site's public folder under that home directory. Check the owner on disk:

   ```sh
   ls -ld /home/<user>/public_html
   ```

   If your PHP-FPM runs one pool file per domain, the pool's `user =` line names the account PHP runs as, for example `grep '^user' /etc/php/8.3/fpm/pool.d/<domain>.conf`. Use that account in the steps below.

2. **Give only what you add to the domain's account.** After you copy `edit/` in, change the owner of that folder alone, and use the group the domain's files already use:

   ```sh
   chown -R <user>:<group> /home/<user>/public_html/edit
   ```

3. **Confirm PHP can write.** Test as the account PHP runs as, on the folders WYSite must write to:

   ```sh
   sudo -u <user> test -w /home/<user>/public_html/edit/storage && echo writable
   sudo -u <user> test -w /home/<user>/public_html/edit/templates && echo writable
   sudo -u <user> test -w /home/<user>/public_html/edit/themes && echo writable
   sudo -u <user> test -w /home/<user>/public_html/assets && echo writable
   sudo -u <user> test -w /home/<user>/public_html && echo writable
   ```

   The last line is the page folder, where new pages are written. If one check fails, fix the permission on that folder only.

4. **Never** run a recursive `chown` or `chmod` on a Virtualmin home folder, and never change a domain's files to `www-data`. Change only the folders listed above.

## Optional: run the editor on its own origin

Public pages and `/edit/` normally share an origin. For sites with several editors, or that keep third-party scripts, serve the same `edit/` folder from its own host (for example `https://edit.example.com/edit/`) and set:

```sh
WYSITE_EDITOR_ORIGIN=https://edit.example.com
WYSITE_COOKIE_DOMAIN=.example.com   # lets public pages see the "signed in" hint
```

Set **Settings → Public URL** to the public site's address. The editor's session cookie then never reaches the public site; public pages load the live-edit banner from the editor origin and ask it for the session status with CORS.

## Optional: AI assistance

On **Settings → AI**, add an Anthropic or OpenAI-compatible API key. Then click **Load models → Suggest models → Save**. This turns on automatic menu and content detection, and **Themes → Advanced → Design a theme with AI**. The key is stored in `edit/storage/ai.local.php`.

Theme design can take a few minutes, so raise these limits if they are lower:

- PHP's `max_execution_time` (the app raises it itself where allowed).
- Your web server's or proxy's request timeout (Apache `Timeout`, nginx `fastcgi_read_timeout`) to about 600 seconds.
- `post_max_size` to 12M or more, if you'll upload screenshots.

## Updating

**Settings → Updates** (administrators): **Check for updates**, then **Install update**. The updater downloads the newest release zip from GitHub, verifies it, saves every file it will replace or remove to `edit/storage/updates/backups/`, and puts the new files in place. It keeps `edit/storage/` and `edit/templates/`, themes and plugins of your own, and any theme file you changed, and never touches the root `.htaccess`. (Sites set up from a release before December 2026 got a root `.htaccess` that redirected `about.html` to `/about/`; after the update, an unchanged copy is replaced by only the blocks the site needs. See the README's [Updating](README.md#updating).) **Roll back** on the same page restores the previous version. The README's [Updating](README.md#updating) section lists exactly what changes.

The updater needs PHP to be able to write to `edit/` (and its subfolders). It checks that before changing anything and says which folder to fix. On a Virtualmin or shared host, PHP runs as the site's own account, so this already holds. Where PHP runs as `www-data` but you own the files, either give the group write access or run the command-line updater as the web server's user:

```sh
sudo -u www-data php /path/to/webroot/edit/cli.php update apply      # or: update rollback
php /path/to/webroot/edit/cli.php update apply --file=wysiteiwyg.zip  # a zip you downloaded, for servers without outbound access
```

### Updating by hand

Replace everything in `/edit/` **except `edit/storage/` and `edit/templates/`**. `storage/` holds your accounts, settings, plugin data, and backups. `templates/` holds the layout your applied theme published (header, menu, footer); the copies in a release are only the stock defaults, and overwriting yours would put every page back on the stock layout at the next rebuild (saving Site settings rebuilds every page). Themes you created live in `edit/themes/`, and your own plugins in `edit/plugins/<id>/`, so keep those folders too.

```sh
rsync -a --exclude storage/ --exclude templates/ --exclude 'themes/*/' --exclude 'plugins/<your-plugin-id>/' /tmp/wysite/edit/ /path/to/webroot/edit/
rsync -a /tmp/wysite/edit/themes/ /path/to/webroot/edit/themes/   # refresh built-in themes, keep yours
```

If you never applied a theme, or want a release's new template features, apply your theme again after updating (Themes → Apply); that republishes `edit/templates/` from the theme.

AI-designed themes keep their earlier versions in `edit/themes/<id>/.versions/`. Updates that keep `themes/` keep that history too, and theme exports leave it out.
