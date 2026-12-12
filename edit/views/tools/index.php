<?php
declare(strict_types=1);

use function WYSite\h;

/** @var \WYSite\App $app */
/** @var array<string, mixed> $data */
/** @var string $csrfField */

$appUrl = $app->appUrl();
$report = is_array($data['report'] ?? null) ? $data['report'] : null;
$rescan = is_array($data['rescan'] ?? null) ? $data['rescan'] : null;
$backups = is_array($data['backups'] ?? null) ? $data['backups'] : [];
$flatCount = (int) ($data['flat_count'] ?? 0);
$srPreview = is_array($data['sr_preview'] ?? null) ? $data['sr_preview'] : null;
$srInput = is_array($data['sr_input'] ?? null) ? $data['sr_input'] : [];
$activeJobId = trim((string) ($data['active_job_id'] ?? ''));
?>

<?= $app->view()->renderPartial('partials/job-monitor', ['active_job_id' => $activeJobId]) ?>

<div class="ws-grid ws-grid--2" style="align-items:start;">
  <!-- Site Health & Migration Report -->
  <section class="ws-card ws-stack">
    <div class="ws-row ws-row--between">
      <div>
        <h2>Site Health &amp; Migration Report</h2>
        <p class="ws-small ws-muted" style="margin:4px 0 0;">Check broken internal links, missing assets, accessibility issues, and legacy dynamic forms.</p>
      </div>
      <a class="ws-btn ws-btn--primary" href="<?= h($appUrl . '/index.php?action=tools&run_report=1') ?>">Run Scan</a>
    </div>

    <?php if ($report !== null): ?>
      <div class="ws-grid ws-grid--4">
        <div class="ws-card" style="padding:12px;">
          <div class="ws-small ws-faint">Pages</div>
          <strong style="font-size:20px;"><?= (int) $report['pages_scanned'] ?></strong>
        </div>
        <div class="ws-card" style="padding:12px;">
          <div class="ws-small ws-faint">Broken Links</div>
          <strong style="font-size:20px;"><?= count((array) $report['broken_links']) ?></strong>
        </div>
        <div class="ws-card" style="padding:12px;">
          <div class="ws-small ws-faint">Missing Assets</div>
          <strong style="font-size:20px;"><?= count((array) $report['missing_assets']) ?></strong>
        </div>
        <div class="ws-card" style="padding:12px;">
          <div class="ws-small ws-faint">A11y / Forms</div>
          <strong style="font-size:20px;"><?= count((array) $report['accessibility']) ?> / <?= count((array) $report['forms']) ?></strong>
        </div>
      </div>

      <?php if (!empty($report['broken_links'])): ?>
        <div>
          <h3>Broken Internal Links</h3>
          <ul class="ws-list ws-small">
            <?php foreach (array_slice((array) $report['broken_links'], 0, 25) as $bl): ?>
              <li class="ws-list__row">
                <span class="ws-mono"><?= h((string) $bl['page']) ?></span>
                <span class="ws-badge ws-badge--fail"><?= h((string) $bl['href']) ?></span>
              </li>
            <?php endforeach; ?>
          </ul>
        </div>
      <?php endif; ?>

      <?php if (!empty($report['missing_assets'])): ?>
        <div>
          <h3>Missing Local Assets</h3>
          <ul class="ws-list ws-small">
            <?php foreach (array_slice((array) $report['missing_assets'], 0, 25) as $ma): ?>
              <li class="ws-list__row">
                <span class="ws-mono"><?= h((string) $ma['page']) ?></span>
                <span class="ws-badge ws-badge--warn"><?= h((string) $ma['asset']) ?></span>
              </li>
            <?php endforeach; ?>
          </ul>
        </div>
      <?php endif; ?>

      <?php if (!empty($report['forms'])): ?>
        <div class="ws-stack">
          <h3>Legacy Dynamic Forms Found (<?= count((array) $report['forms']) ?>)</h3>
          <ul class="ws-list ws-small">
            <?php foreach (array_slice((array) $report['forms'], 0, 15) as $fm): ?>
              <li class="ws-list__row">
                <span class="ws-mono"><?= h((string) $fm['page']) ?></span>
                <span class="ws-badge"><?= h((string) $fm['kind']) ?> · <?= h((string) $fm['action']) ?></span>
              </li>
            <?php endforeach; ?>
          </ul>
          <div class="ws-row">
            <form method="post" action="<?= h($appUrl . '/index.php?action=tools-report-fix') ?>" data-ws-confirm="Remove every comment form (with its “Leave a Reply” heading) from your site? Existing comments stay. A backup is taken first.">
              <?= $csrfField ?>
              <input type="hidden" name="fix_type" value="remove-comment-forms">
              <button type="submit" class="ws-btn ws-btn--sm">Remove Comment Forms</button>
            </form>
            <form method="post" action="<?= h($appUrl . '/index.php?action=tools-report-fix') ?>" data-ws-confirm="Remove every search box from your site (with a sidebar widget that holds only the search box)? A backup is taken first.">
              <?= $csrfField ?>
              <input type="hidden" name="fix_type" value="remove-search-forms">
              <button type="submit" class="ws-btn ws-btn--sm">Remove Search Boxes</button>
            </form>
            <form method="post" action="<?= h($appUrl . '/index.php?action=tools-report-fix') ?>" class="ws-row">
              <?= $csrfField ?>
              <input type="hidden" name="fix_type" value="replace-search-forms">
              <input type="text" name="param" placeholder="yourdomain.org" style="width:170px;" required>
              <button type="submit" class="ws-btn ws-btn--sm">Replace Search with Static DDG</button>
            </form>
          </div>
        </div>
      <?php endif; ?>

      <?php if (!empty($report['accessibility'])): ?>
        <div>
          <h3>Accessibility Notices (<?= count((array) $report['accessibility']) ?>)</h3>
          <ul class="ws-list ws-small">
            <?php foreach (array_slice((array) $report['accessibility'], 0, 20) as $ac): ?>
              <li class="ws-list__row">
                <span class="ws-mono"><?= h((string) $ac['page']) ?></span>
                <span class="ws-muted"><?= h((string) $ac['issue']) ?></span>
              </li>
            <?php endforeach; ?>
          </ul>
        </div>
      <?php endif; ?>
    <?php endif; ?>
  </section>

  <!-- Search & Replace -->
  <section class="ws-card ws-stack">
    <div>
      <h2>Search &amp; Replace</h2>
      <p class="ws-small ws-muted" style="margin:4px 0 0;">DOM-aware search &amp; replace across page text, links, and attributes. Literal replacements never mangle <code>$0</code> prices.</p>
    </div>

    <form method="post" action="<?= h($appUrl . '/index.php?action=tools-search-replace') ?>" class="ws-stack">
      <?= $csrfField ?>
      <div class="ws-grid ws-grid--2">
        <label class="ws-field">
          <span>Find</span>
          <input type="text" name="find" value="<?= h((string) ($srInput['find'] ?? '')) ?>" required>
        </label>
        <label class="ws-field">
          <span>Replace With</span>
          <input type="text" name="replace" value="<?= h((string) ($srInput['replace'] ?? '')) ?>">
        </label>
      </div>
      <div class="ws-grid ws-grid--2">
        <label class="ws-field">
          <span>Scope</span>
          <?php $sc = (string) ($srInput['scope'] ?? 'all'); ?>
          <select name="scope">
            <option value="all" <?= $sc === 'all' ? 'selected' : '' ?>>All text &amp; attributes</option>
            <option value="text" <?= $sc === 'text' ? 'selected' : '' ?>>Visible text only</option>
            <option value="links" <?= $sc === 'links' ? 'selected' : '' ?>>URLs (href / src / srcset)</option>
            <option value="attrs" <?= $sc === 'attrs' ? 'selected' : '' ?>>Text attributes (alt / title)</option>
          </select>
        </label>
        <div class="ws-stack" style="justify-content:center; gap:6px; padding-top:14px;">
          <label class="ws-check">
            <input type="checkbox" name="case_sensitive" value="1" <?= !empty($srInput['case_sensitive']) ? 'checked' : '' ?>>
            <span>Case sensitive</span>
          </label>
          <label class="ws-check">
            <input type="checkbox" name="regex" value="1" <?= !empty($srInput['regex']) ? 'checked' : '' ?>>
            <span>Regular expression</span>
          </label>
        </div>
      </div>
      <div class="ws-row">
        <button type="submit" name="apply" value="0" class="ws-btn">Preview Matches</button>
        <?php if ($srPreview !== null && (int) ($srPreview['total_matches'] ?? 0) > 0): ?>
          <button type="submit" name="apply" value="1" class="ws-btn ws-btn--primary"><?= !empty($srPreview['truncated']) ? 'Apply to all pages' : 'Apply to ' . (int) $srPreview['pages_affected'] . ' Page(s)' ?></button>
        <?php endif; ?>
      </div>
    </form>

    <?php if ($srPreview !== null): ?>
      <div class="ws-flash ws-flash--info">
        <span>Found <strong><?= (int) $srPreview['total_matches'] ?></strong> match(es) across <strong><?= (int) $srPreview['pages_affected'] ?></strong> page(s).<?= !empty($srPreview['truncated']) ? ' The preview stopped after ' . (int) $srPreview['pages_scanned'] . ' page(s) to stay within the time limit; applying covers every page.' : '' ?></span>
      </div>
      <?php if (!empty($srPreview['matches'])): ?>
        <ul class="ws-list ws-small">
          <?php foreach (array_slice((array) $srPreview['matches'], 0, 20) as $m): ?>
            <li class="ws-list__row" style="flex-direction:column; align-items:stretch; gap:4px;">
              <div class="ws-row ws-row--between">
                <strong><?= h((string) $m['title']) ?></strong>
                <span class="ws-mono ws-faint"><?= h((string) $m['path']) ?> (<?= (int) $m['count'] ?>)</span>
              </div>
              <?php foreach (array_slice((array) ($m['samples'] ?? []), 0, 2) as $smp): ?>
                <div class="ws-mono ws-small">
                  <span style="color:var(--danger);">- <?= h((string) $smp['before']) ?></span><br>
                  <span style="color:var(--good);">+ <?= h((string) $smp['after']) ?></span>
                </div>
              <?php endforeach; ?>
            </li>
          <?php endforeach; ?>
        </ul>
      <?php endif; ?>
    <?php endif; ?>
  </section>
</div>

<!-- Security Re-scan & Site Maintenance -->
<div class="ws-grid ws-grid--2" style="align-items:start;">
  <section class="ws-card ws-stack">
    <div class="ws-row ws-row--between">
      <div>
        <h2>Security Re-scan</h2>
        <p class="ws-small ws-muted" style="margin:4px 0 0;">Re-sanitize editable blocks, standalone HTML, templates, and footer HTML against the latest XSS/mXSS rules.</p>
      </div>
      <a class="ws-btn" href="<?= h($appUrl . '/index.php?action=tools&run_rescan=1') ?>">Dry-Run Scan</a>
    </div>
    <?php if ($rescan !== null): ?>
      <?php $findings = (array) ($rescan['findings'] ?? []); ?>
      <div class="ws-flash <?= $findings === [] ? 'ws-flash--success' : 'ws-flash--warning' ?>">
        <span>Scanned <?= (int) $rescan['scanned'] ?> target(s) · <?= count($findings) ?> item(s) would be normalized.<?= !empty($rescan['truncated']) ? ' The scan stopped early to stay within the time limit; the cleanup below covers every page.' : '' ?></span>
      </div>
      <?php if ($findings !== [] || !empty($rescan['truncated'])): ?>
        <ul class="ws-list ws-small">
          <?php foreach (array_slice($findings, 0, 15) as $fn): ?>
            <li class="ws-list__row">
              <span class="ws-mono"><?= h((string) $fn['path']) ?></span>
              <span class="ws-badge ws-badge--warn"><?= h((string) $fn['kind']) ?></span>
            </li>
          <?php endforeach; ?>
        </ul>
        <form method="post" action="<?= h($appUrl . '/index.php?action=tools-rescan-apply') ?>" data-ws-confirm="Apply security sanitizer changes across <?= count($findings) ?> target(s)? A backup will be created first.">
          <?= $csrfField ?>
          <button type="submit" class="ws-btn ws-btn--primary">Apply Security Cleanup</button>
        </form>
      <?php endif; ?>
    <?php endif; ?>
  </section>

  <section class="ws-card ws-stack">
    <h2>Site Maintenance &amp; Static Export</h2>
    <div class="ws-stack" style="gap:10px;">
      <div class="ws-row ws-row--between">
        <div>
          <strong>Rebuild Adopted Pages &amp; Feeds</strong>
          <div class="ws-small ws-muted">Re-render adopted pages, blog archive, tags, RSS, and sitemap.xml.</div>
        </div>
        <form method="post" action="<?= h($appUrl . '/index.php?action=tools-rebuild') ?>">
          <?= $csrfField ?>
          <button type="submit" class="ws-btn ws-btn--sm">Rebuild Site</button>
        </form>
      </div>
      <hr class="ws-divider" style="margin:2px 0;">
      <div class="ws-row ws-row--between">
        <div>
          <strong>Export Complete Static Site (.zip)</strong>
          <div class="ws-small ws-muted">Download clean static HTML + assets (excluding <code>/edit/</code>).</div>
        </div>
        <a class="ws-btn ws-btn--sm" href="<?= h($appUrl . '/index.php?action=tools-export-site') ?>">Download ZIP</a>
      </div>
      <?php if ($flatCount > 0): ?>
        <hr class="ws-divider" style="margin:2px 0;">
        <div class="ws-row ws-row--between">
          <div>
            <strong>Convert Flat <code>.html</code> to Folders (<?= $flatCount ?>)</strong>
            <div class="ws-small ws-muted">Moves <code>about.html</code> → <code>about/index.html</code> as a background job, with automatic redirects (real 301s on Apache).</div>
          </div>
          <form method="post" action="<?= h($appUrl . '/index.php?action=tools-convert-folders') ?>" data-ws-confirm="Convert <?= $flatCount ?> flat .html file(s) into folder/index.html URLs? Automatic redirects will be left at the old URLs.">
            <?= $csrfField ?>
            <button type="submit" class="ws-btn ws-btn--sm">Convert</button>
          </form>
        </div>
      <?php endif; ?>
    </div>
  </section>
</div>

<?php $ret = $app->importRetirement(); ?>
<section class="ws-card ws-stack" style="margin-bottom:16px;">
  <div class="ws-row ws-row--between">
    <div>
      <h2>Import<?= $ret->isRetired() ? ' <span class="ws-small ws-faint">(used ' . h($ret->retiredDate()) . ')</span>' : '' ?></h2>
      <p class="ws-small ws-muted" style="margin:4px 0 0;">
        <?= $ret->isRetired()
            ? 'Import is for setting a site up and has been used. Running it again shows what it could replace and asks for confirmation; locked pages are always skipped.'
            : 'Bring in an existing website or WordPress export.' ?>
      </p>
    </div>
    <a class="ws-btn" href="<?= h($appUrl . '/index.php?action=import') ?>"><?= $ret->isRetired() ? 'Open Import…' : 'Import' ?></a>
  </div>
</section>

<!-- Backups & Snapshots -->
<section class="ws-card ws-stack">
  <div class="ws-row ws-row--between">
    <div>
      <h2>Site Backups</h2>
      <p class="ws-small ws-muted" style="margin:4px 0 0;">Snapshots of all HTML pages, templates, and custom themes (excluding mirrored media &amp; credentials).</p>
    </div>
    <form method="post" action="<?= h($appUrl . '/index.php?action=tools-backup-create') ?>" class="ws-row">
      <?= $csrfField ?>
      <input type="text" name="label" placeholder="manual-backup" style="width:180px;">
      <button type="submit" class="ws-btn ws-btn--primary">Create Snapshot</button>
    </form>
  </div>

  <?php if ($backups === []): ?>
    <p class="ws-small ws-muted" style="margin:0;">No backups recorded yet. Snapshots are also created automatically before bulk operations and theme switches.</p>
  <?php else: ?>
    <div class="ws-table-wrap">
      <table class="ws-table">
        <thead>
          <tr>
            <th>Snapshot</th>
            <th>Created (UTC)</th>
            <th>Files</th>
            <th>Size</th>
            <th style="text-align:right;">Actions</th>
          </tr>
        </thead>
        <tbody>
          <?php foreach ($backups as $bk): ?>
            <tr>
              <td class="ws-mono ws-small"><?= h((string) $bk['id']) ?></td>
              <td class="ws-small ws-muted"><?= h((string) $bk['created_at']) ?></td>
              <td class="ws-small"><?= (int) $bk['files'] ?></td>
              <td class="ws-small ws-muted"><?= h(number_format(((int) $bk['size']) / 1024, 1) . ' KB') ?></td>
              <td>
                <div class="ws-row-actions">
                  <?php if (($bk['format'] ?? 'zip') === 'zip'): ?>
                    <a class="ws-btn ws-btn--sm" href="<?= h($appUrl . '/index.php?action=tools-backup-download&id=' . rawurlencode((string) $bk['id'])) ?>">Download</a>
                  <?php endif; ?>
                  <form method="post" action="<?= h($appUrl . '/index.php?action=tools-backup-restore') ?>" data-ws-confirm="Restore backup <?= h((string) $bk['id']) ?>? Current pages and templates will be overwritten.">
                    <?= $csrfField ?>
                    <input type="hidden" name="id" value="<?= h((string) $bk['id']) ?>">
                    <button type="submit" class="ws-btn ws-btn--sm">Restore</button>
                  </form>
                  <form method="post" action="<?= h($appUrl . '/index.php?action=tools-backup-delete') ?>" data-ws-confirm="Delete backup <?= h((string) $bk['id']) ?> permanently?">
                    <?= $csrfField ?>
                    <input type="hidden" name="id" value="<?= h((string) $bk['id']) ?>">
                    <button type="submit" class="ws-btn ws-btn--sm ws-btn--danger-outline">Delete</button>
                  </form>
                </div>
              </td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  <?php endif; ?>
</section>

<!-- Starter Demo Content (Danger Zone) -->
<section class="ws-card ws-card--danger">
  <div class="ws-row ws-row--between">
    <div>
      <h3 style="margin:0 0 4px;">Starter Demo Content</h3>
      <p class="ws-small ws-muted" style="margin:0;">Deploy sample pages (never overwrites existing pages) or remove pages tagged as demo content.</p>
    </div>
    <div class="ws-row">
      <form method="post" action="<?= h($appUrl . '/index.php?action=tools-demo-deploy') ?>">
        <?= $csrfField ?>
        <button type="submit" class="ws-btn ws-btn--sm">Deploy Starter Pages</button>
      </form>
      <form method="post" action="<?= h($appUrl . '/index.php?action=tools-demo-delete') ?>" data-ws-confirm="Delete all pages tagged as demo starter content?">
        <?= $csrfField ?>
        <button type="submit" class="ws-btn ws-btn--sm ws-btn--danger-outline">Remove Demo Content</button>
      </form>
    </div>
  </div>
</section>
