<?php
declare(strict_types=1);

// Tools (UI-1): what the Manager's "Demo & bulk actions" panel held, grouped by purpose,
// with the destructive actions in a danger zone. Included by render_dashboard_view().
if (!isset($appUrl, $user)) {
    http_response_code(404);
    exit;
}

use WYSiteIWYG\Csrf;
use function WYSiteIWYG\h;

$hasDemoContent = $generator->hasDemoContent();
$hasRedirects = is_file($app['editPath'] . '/storage/redirects.txt');
?>
<main class="wysite-dashboard">
  <section class="wysite-panel" id="tools-check">
    <div class="wysite-panel__heading">
      <div>
        <p class="wysite-kicker">Tools</p>
        <h2>Check the site</h2>
      </div>
    </div>
    <ul class="wysite-tool-list">
      <li><a class="wysite-button wysite-button--ghost" href="<?= h($appUrl) ?>/index.php?action=report">Site report</a> <span class="wysite-muted">Broken links, missing files, and what a WordPress move usually breaks (forms, search, comments, embeds).</span></li>
      <li><a class="wysite-button wysite-button--ghost" href="<?= h($appUrl) ?>/index.php?action=search-replace">Search &amp; replace</a> <span class="wysite-muted">Change text or links across every page, with a preview and a backup.</span></li>
      <li><a class="wysite-button wysite-button--ghost" href="<?= h($appUrl) ?>/index.php?action=rescan">Security re-scan</a> <span class="wysite-muted">Run the current safety filter over every page again and clean what it finds.</span></li>
      <li><a class="wysite-button wysite-button--ghost" href="<?= h($appUrl) ?>/index.php?action=import-dedupe">Find duplicate imported files</a> <span class="wysite-muted">Merge identical files under <code>assets/imported/</code>; undoable.</span></li>
      <?php if ($hasRedirects): ?>
      <li><a class="wysite-button wysite-button--ghost" href="<?= h($appUrl) ?>/index.php?action=redirects-download">Download the redirect list</a> <span class="wysite-muted">Old <code>?p=123</code> addresses for nginx and other servers.</span></li>
      <?php endif; ?>
    </ul>
  </section>

  <section class="wysite-panel" id="tools-site">
    <div class="wysite-panel__heading">
      <div>
        <p class="wysite-kicker">Site</p>
        <h2>Export and convert</h2>
      </div>
    </div>
    <div class="wysite-hero-actions">
      <a class="wysite-button wysite-button--ghost" href="<?= h($appUrl) ?>/index.php?action=site-export">Download the public site (.zip)</a>
      <form method="post" action="<?= h($appUrl) ?>/index.php?action=convert-folder-urls" data-wysite-confirm="Give every page a clean address? Each page like about.html moves to about/index.html and is then reached at /about/. The old about.html address keeps working: it forwards to the new one (with a 301 redirect on Apache), and menu links are updated. Works on any server. A backup is taken first.">
        <input type="hidden" name="csrf_token" value="<?= h(Csrf::token()) ?>">
        <button class="wysite-button wysite-button--ghost" type="submit">Convert to clean addresses (/about/)</button>
      </form>
      <form method="post" action="<?= h($appUrl) ?>/index.php?action=section-styles-gc" data-wysite-confirm="Remove saved looks of copied sections that no page uses any more?">
        <input type="hidden" name="csrf_token" value="<?= h(Csrf::token()) ?>">
        <button class="wysite-button wysite-button--ghost" type="submit">Remove unused section styles</button>
      </form>
    </div>
  </section>

  <section class="wysite-panel" id="tools-jobs">
    <div class="wysite-panel__heading">
      <div>
        <p class="wysite-kicker">Jobs</p>
        <h2>Bulk jobs</h2>
      </div>
      <p class="wysite-muted">Long jobs (apply theme, convert, rebuild, search &amp; replace) save their place. If one stopped, resume or cancel it here.</p>
    </div>
    <?php include __DIR__ . '/partials/jobs.php'; ?>
  </section>

  <section class="wysite-panel" id="tools-repair">
    <div class="wysite-panel__heading">
      <div>
        <p class="wysite-kicker">Import repair</p>
        <h2>Backfill specific files</h2>
      </div>
    </div>
    <p class="wysite-muted">A repair pass for individual media URLs that were blocked, discovered later, or listed in an import report. Files are saved into <code>/assets/imported/</code>, then matching references in local HTML, CSS and JavaScript are rewritten.</p>
    <form method="post" action="<?= h($appUrl) ?>/index.php?action=external-assets-import" class="wysite-form">
      <input type="hidden" name="csrf_token" value="<?= h(Csrf::token()) ?>">
      <label>
        <span>File URLs <em>(one per line)</em></span>
        <textarea name="asset_urls" rows="5" placeholder="https://example.com/wp-content/uploads/audio.m4a"></textarea>
      </label>
      <button class="wysite-button" type="submit">Backfill files</button>
    </form>
  </section>

  <section class="wysite-panel wysite-danger-zone" id="tools-danger" aria-labelledby="tools-danger-title">
    <div class="wysite-panel__heading">
      <div>
        <p class="wysite-kicker">Danger zone</p>
        <h2 id="tools-danger-title">Delete or replace content</h2>
      </div>
      <p class="wysite-muted">A backup is taken first (Settings → Backups), but check what you are about to remove.</p>
    </div>
    <div class="wysite-hero-actions">
      <a class="wysite-button wysite-button--ghost" href="<?= h($appUrl) ?>/index.php?action=purge-preview">Delete all pages…</a>
      <?php if (!$hasDemoContent): ?>
      <form method="post" action="<?= h($appUrl) ?>/index.php?action=deploy-demo" data-wysite-confirm="Deploy the demo site? Documentation pages are added at the site root; any existing page at the same path is skipped and left untouched.">
        <input type="hidden" name="csrf_token" value="<?= h(Csrf::token()) ?>">
        <button class="wysite-button wysite-button--ghost" type="submit">Deploy demo site</button>
      </form>
      <?php else: ?>
      <form method="post" action="<?= h($appUrl) ?>/index.php?action=delete-demo" data-wysite-confirm="Delete all demo pages and posts? This removes every page flagged as demo content and cannot be undone.">
        <input type="hidden" name="csrf_token" value="<?= h(Csrf::token()) ?>">
        <button class="wysite-button wysite-button--ghost" type="submit">Delete demo content</button>
      </form>
      <?php endif; ?>
    </div>
  </section>
</main>
