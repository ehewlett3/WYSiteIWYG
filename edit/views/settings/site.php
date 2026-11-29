<?php
declare(strict_types=1);

// Settings tab (UI-1): included by views/settings.php with the dashboard variables in scope.
if (!isset($appUrl, $user)) {
    http_response_code(404);
    exit;
}

use WYSiteIWYG\Csrf;
use WYSiteIWYG\Flash;
use function WYSiteIWYG\h;

        $current = $settings->all();
    ?>
<?php if (!empty($rebuildJob)): ?>
      <section class="wysite-panel" aria-live="polite">
        <p class="wysite-muted">Settings saved. Rebuilding every page so the changes show everywhere.</p>
        <form method="post" action="<?= h($appUrl) ?>/index.php?action=job-run" class="wysite-inline-form" data-wysite-job-resume data-wysite-job-autostart>
          <input type="hidden" name="csrf_token" value="<?= h(Csrf::token()) ?>">
          <input type="hidden" name="job" value="<?= h((string) $rebuildJob) ?>">
          <button type="submit" class="wysite-button wysite-button--ghost">Resume the rebuild</button>
          <?php include dirname(__DIR__) . '/partials/job-progress.php'; ?>
        </form>
      </section>
<?php endif; ?>
      <form method="post" action="<?= h($appUrl) ?>/index.php?action=save-settings" class="wysite-form" enctype="multipart/form-data">
        <input type="hidden" name="csrf_token" value="<?= h(Csrf::token()) ?>">

        <section class="wysite-panel">
          <div class="wysite-panel__heading">
            <div>
              <p class="wysite-kicker">Site identity</p>
              <h3>Name, tagline, and footer</h3>
            </div>
            <p class="wysite-muted">Shown in every theme's header, page titles, and footer. Saving rebuilds all pages (a progress bar shows it). (A theme applied before this version may hard-code its own name; re-apply it from the Theme page to pick these up.)</p>
          </div>
          <div class="wysite-grid">
            <label><span>Site name</span><input type="text" name="site_name" required maxlength="120" value="<?= h((string) $current['site_name']) ?>"></label>
            <label><span>Tagline</span><input type="text" name="tagline" maxlength="120" value="<?= h((string) $current['tagline']) ?>"></label>
            <label><span>Language code</span><input type="text" name="language" required pattern="[A-Za-z]{2,3}(-[A-Za-z0-9]{2,8})*" value="<?= h((string) $current['language']) ?>"></label>
            <label><span>Public site URL <em>(for feeds, sitemap, canonical links)</em></span><input type="url" name="canonical_base_url" placeholder="https://example.org/" value="<?= h((string) $current['canonical_base_url']) ?>"></label>
          </div>
          <label><span>Footer HTML <em>(scripts and event handlers are removed)</em></span><textarea name="footer_html" rows="3" class="wysite-code-field"><?= h((string) $current['footer_html']) ?></textarea></label>
          <div class="wysite-grid">
            <div>
              <label><span>Logo image</span><input type="file" name="logo_file" accept="image/png,image/jpeg,image/gif,image/webp,image/avif"></label>
              <?php if ($current['logo'] !== ''): ?>
                <p class="wysite-muted">Current: <code><?= h((string) $current['logo']) ?></code></p>
                <label class="wysite-checkbox"><input type="checkbox" name="remove_logo" value="1"><span>Remove the logo</span></label>
              <?php endif; ?>
            </div>
            <div>
              <label><span>Favicon</span><input type="file" name="favicon_file" accept="image/x-icon,image/png,image/svg+xml"></label>
              <?php if ($current['favicon'] !== ''): ?>
                <p class="wysite-muted">Current: <code><?= h((string) $current['favicon']) ?></code></p>
                <label class="wysite-checkbox"><input type="checkbox" name="remove_favicon" value="1"><span>Remove the favicon</span></label>
              <?php endif; ?>
            </div>
          </div>
        </section>

        <section class="wysite-panel">
          <div class="wysite-panel__heading">
            <div>
              <p class="wysite-kicker">Publishing</p>
              <h3>URLs, posts, and the live banner</h3>
            </div>
          </div>
          <div class="wysite-grid">
            <?php if ($current['url_style'] === 'flat'): ?>
              <label>
                <span>Page addresses</span>
                <select name="url_style" class="wysite-theme-select">
                  <option value="flat" selected>Flat files at clean addresses: about.html is served at /about/ (older setting, needs Apache rewrite rules)</option>
                  <option value="folder">Each page at its own address: about.html stays about.html, new pages are folders (any server)</option>
                </select>
              </label>
            <?php else: ?>
              <div>
                <span>Page addresses</span>
                <input type="hidden" name="url_style" value="folder">
                <p class="wysite-muted">Each page keeps its own address: <code>about.html</code> stays <code>about.html</code>, and new pages are folders (<code>/about/</code>). No server rules are needed. To reach every page at <code>/about/</code>, use <a href="<?= h($appUrl) ?>/index.php?action=tools#tools-site">Tools → Convert to clean addresses</a>; old addresses keep working.</p>
              </div>
            <?php endif; ?>
            <label>
              <span>Blog post addresses</span>
              <select name="post_permalink" class="wysite-theme-select">
                <?php foreach (\WYSiteIWYG\SiteSettings::PERMALINK_PATTERNS as $pattern): ?>
                  <option value="<?= h($pattern) ?>"<?= $current['post_permalink'] === $pattern ? ' selected' : '' ?>>/<?= h(str_replace(['{slug}', '{yyyy}', '{mm}'], ['my-post', gmdate('Y'), gmdate('m')], $pattern)) ?>/</option>
                <?php endforeach; ?>
              </select>
            </label>
            <label><span>Posts per blog page</span><input type="number" name="posts_per_page" min="1" max="100" value="<?= h((string) $current['posts_per_page']) ?>"></label>
          </div>
          <?php if (!file_exists($rootPath . '/.git') && $generator->rootHtaccess()->legacyState() === 'edited'): ?>
            <div class="wysite-flash" role="status">
              <p>The root <code>.htaccess</code> still has rules from an earlier WYSiteIWYG version (edited on this site), such as <code>DirectoryIndex</code>, hidden <code>doc/</code> and handoff notes<?= $generator->rootHtaccess()->legacyRedirectsHtml() ? ', and the redirect from <code>about.html</code> to <code>/about/</code>' : '' ?>. WYSiteIWYG can replace them with only the marked blocks this site needs (the file has no lines of your own, so nothing of yours is lost).</p>
              <button class="wysite-button wysite-button--ghost" type="submit" form="wysite-htaccess-migrate">Replace the old rules</button>
            </div>
          <?php endif; ?>
          <label class="wysite-checkbox">
            <input type="checkbox" name="live_banner" value="1"<?= $current['live_banner'] ? ' checked' : '' ?>>
            <span>Show the "Signed in — Edit" banner on public pages to signed-in editors (it never loads for ordinary visitors)</span>
          </label>
        </section>

        <section class="wysite-panel">
          <div class="wysite-panel__heading">
            <div>
              <p class="wysite-kicker">Advanced</p>
              <h3>Scanning, embeds, and migration</h3>
            </div>
          </div>
          <label><span>Folders to ignore <em>(one per line, relative to the site root — e.g. a neighbouring app)</em></span><textarea name="exclude_paths" rows="3" class="wysite-code-field" placeholder="shop&#10;forum"><?= h((string) $current['exclude_paths']) ?></textarea></label>
          <label><span>Known embed hosts <em>(space-separated; iframes from other hosts are kept but flagged in the migration report)</em></span><textarea name="embed_hosts" rows="2" class="wysite-code-field" placeholder="<?= h(implode(' ', \WYSiteIWYG\Sanitizer::defaultEmbedHosts())) ?>"><?= h((string) $current['embed_hosts']) ?></textarea></label>
          <div class="wysite-grid">
            <label><span>Import storage budget (MB per run)</span><input type="number" name="import_byte_budget_mb" min="50" value="<?= h((string) $current['import_byte_budget_mb']) ?>"></label>
            <label><span>External search URL <em>(replaces WordPress search forms; e.g. https://duckduckgo.com/)</em></span><input type="url" name="search_url" value="<?= h((string) $current['search_url']) ?>"></label>
            <label><span>Form endpoint <em>(where migrated contact forms should post)</em></span><input type="url" name="form_endpoint" value="<?= h((string) $current['form_endpoint']) ?>"></label>
          </div>
          <label><span>Ignore these query parameters when importing <em>(comma-separated; cache busters such as <code>ver</code> and tracking such as <code>utm_*</code> are always ignored)</em></span><input type="text" name="import_ignore_params" class="wysite-code-field" value="<?= h((string) $current['import_ignore_params']) ?>" placeholder="sessionid, lang"></label>
          <label class="wysite-checkbox">
            <input type="checkbox" name="stage_imports" value="1"<?= $current['stage_imports'] ? ' checked' : '' ?>>
            <span>Keep crawled pages in a private staging area until you publish them (Migrate → Review)</span>
          </label>
          <label class="wysite-checkbox">
            <input type="checkbox" name="public_csp" value="1"<?= $current['public_csp'] ? ' checked' : '' ?>>
            <span>Protect public pages with a Content-Security-Policy (blocks injected scripts and inline event handlers; scripts in templates and raw-HTML blocks keep working)</span>
          </label>
          <label class="wysite-checkbox">
            <input type="checkbox" name="import_prefer_originals" value="1"<?= $current['import_prefer_originals'] ? ' checked' : '' ?>>
            <span>Download original images instead of resized copies from image CDNs (i0.wp.com and similar), so each image is stored once</span>
          </label>
          <label><span>Image sizes to keep when importing</span>
            <select name="import_image_variants">
              <option value="largest"<?= $current['import_image_variants'] === 'largest' ? ' selected' : '' ?>>Largest only: one file per image (recommended)</option>
              <option value="all"<?= $current['import_image_variants'] === 'all' ? ' selected' : '' ?>>Every size the source site lists (srcset)</option>
            </select>
          </label>
          <label class="wysite-checkbox">
            <input type="checkbox" name="keep_imported_scripts" value="1"<?= $current['keep_imported_scripts'] ? ' checked' : '' ?>>
            <span>Keep the original site's scripts when crawling an external site (off: scripts are removed, since they run with the editor's privileges)</span>
          </label>
        </section>

        <div class="wysite-hero-actions">
          <button class="wysite-button" type="submit">Save settings and rebuild pages</button>
        </div>
      </form>
      <form id="wysite-htaccess-migrate" method="post" action="<?= h($appUrl) ?>/index.php?action=htaccess-migrate" data-wysite-confirm="Replace the earlier version's rules in the root .htaccess with the marked blocks this site needs? The current file is saved as edit/storage/root-htaccess.previous." hidden>
        <input type="hidden" name="csrf_token" value="<?= h(Csrf::token()) ?>">
      </form>
    
