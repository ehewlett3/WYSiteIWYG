<?php
declare(strict_types=1);

use function WYSite\h;

/** @var \WYSite\App $app */
/** @var array<string, mixed> $data */
/** @var string $csrfField */

$appUrl = $app->appUrl();
$standalone = is_array($data['standalone'] ?? null) ? $data['standalone'] : [];
$map = is_array($data['map'] ?? null) ? $data['map'] : [];
$themes = is_array($data['themes'] ?? null) ? $data['themes'] : [];
$activeThemeId = (string) ($data['active_theme_id'] ?? 'editorial');
$preselectPath = trim((string) ($data['preselect_path'] ?? ''));
$activeJobId = trim((string) ($data['active_job_id'] ?? ''));
$retiredDate = substr((string) ($data['retired_at'] ?? ''), 0, 10);
$clusters = is_array($map['clusters'] ?? null) ? $map['clusters'] : [];
$identity = is_array($map['identity'] ?? null) ? $map['identity'] : [];
?>

<div class="ws-tabs">
  <a class="ws-tab" href="<?= h($appUrl . '/index.php?action=import') ?>">Import Website</a>
  <a class="ws-tab is-active" href="<?= h($appUrl . '/index.php?action=import-adopt') ?>">Adopt &amp; Retheme (Optional)</a>
</div>

<?= $app->view()->renderPartial('partials/job-monitor', ['active_job_id' => $activeJobId]) ?>

<section class="ws-card ws-row ws-row--between">
  <div style="max-width:720px;">
    <h2>Adopting Pages is 100% Optional</h2>
    <p class="ws-small ws-muted" style="margin:4px 0 0;">
      Standalone HTML pages already edit cleanly in place using the WYSIWYG editor and Section Selector with their exact URLs and styling preserved.
      Adopt pages only when you want them to share a unified WYSite theme and automatic navigation propagation across all adopted pages.
    </p>
  </div>
  <?php if ($standalone !== []): ?>
    <form method="post" action="<?= h($appUrl . '/index.php?action=adopt-analyze') ?>">
      <?= $csrfField ?>
      <button type="submit" class="ws-btn ws-btn--primary"><?= $clusters === [] ? 'Analyze Layouts' : 'Re-analyze Layouts' ?></button>
    </form>
  <?php endif; ?>
</section>

<?php if ($standalone === []): ?>
  <section class="ws-card">
    <p class="ws-muted" style="margin:0;">All pages in your site are already adopted into a theme (or there are no standalone HTML files yet).</p>
  </section>
<?php else: ?>

  <?php if ($clusters !== []): ?>
    <section class="ws-card ws-stack">
      <div class="ws-row ws-row--between">
        <div>
          <h2>Discovered Layout Clusters</h2>
          <p class="ws-small ws-muted" style="margin:4px 0 0;">
            Analyzed <?= (int) ($map['pages_total'] ?? count($standalone)) ?> standalone page(s)
            <?php if (!empty($identity['site_name'])): ?>
              · Detected site name: <strong><?= h((string) $identity['site_name']) ?></strong>
            <?php endif; ?>
          </p>
        </div>
      </div>

      <div class="ws-table-wrap">
        <table class="ws-table">
          <thead>
            <tr>
              <th>Cluster</th>
              <th>Kind</th>
              <th>Pages</th>
              <th>Menu Selector</th>
              <th>Main Content Selector</th>
            </tr>
          </thead>
          <tbody>
            <?php foreach ($clusters as $c): ?>
              <tr>
                <td class="ws-mono ws-small"><?= h((string) $c['id']) ?></td>
                <td><span class="ws-badge"><?= h((string) $c['kind']) ?></span></td>
                <td>
                  <strong><?= (int) ($c['count'] ?? 0) ?></strong>
                  <div class="ws-small ws-faint">Sample: <?= h((string) ($c['sample_path'] ?? '')) ?></div>
                </td>
                <td>
                  <form method="post" action="<?= h($appUrl . '/index.php?action=adopt-override') ?>" class="ws-row" style="flex-wrap:nowrap;">
                    <?= $csrfField ?>
                    <input type="hidden" name="cluster_id" value="<?= h((string) $c['id']) ?>">
                    <input type="hidden" name="role" value="menu">
                    <input type="text" name="selector" value="<?= h((string) ($c['menu_selector'] ?? 'nav')) ?>" class="ws-mono" style="min-width:140px;">
                    <button type="submit" class="ws-btn ws-btn--sm">Save</button>
                  </form>
                </td>
                <td>
                  <form method="post" action="<?= h($appUrl . '/index.php?action=adopt-override') ?>" class="ws-row" style="flex-wrap:nowrap;">
                    <?= $csrfField ?>
                    <input type="hidden" name="cluster_id" value="<?= h((string) $c['id']) ?>">
                    <input type="hidden" name="role" value="content">
                    <input type="text" name="selector" value="<?= h((string) ($c['content_selector'] ?? 'main')) ?>" class="ws-mono" style="min-width:160px;">
                    <button type="submit" class="ws-btn ws-btn--sm">Save</button>
                  </form>
                </td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    </section>
  <?php endif; ?>

  <!-- Select Pages & Adoption Mode -->
  <section class="ws-card">
    <form method="post" action="<?= h($appUrl . '/index.php?action=adopt-start') ?>" class="ws-stack" data-ws-confirm="Adopt the selected pages? A backup is taken first, but adopting into a theme replaces each page's own layout.">
      <?= $csrfField ?>
      <div class="ws-card__head" style="margin-bottom:0;">
        <h2>Choose Pages &amp; Adoption Mode</h2>
        <span class="ws-small ws-muted"><?= count($standalone) ?> standalone page(s) available</span>
      </div>

      <div class="ws-radio-cards">
        <label class="ws-radio-card">
          <input type="radio" name="adopt_mode" value="theme" checked>
          <div>
            <strong>Adopt into Shared Theme</strong>
            <small>Wraps selected pages in a WYSite theme (yours or derived from this site) so navigation edits propagate across every adopted page.</small>
          </div>
        </label>
        <label class="ws-radio-card">
          <input type="radio" name="adopt_mode" value="in_place">
          <div>
            <strong>Adopt In Place (Keep Exact Look)</strong>
            <small>Adds <code>WYSITE:BEGIN/END</code> block markers around main content with <code>exclude_template="1"</code> — keeps every pixel of original styling.</small>
          </div>
        </label>
      </div>

      <div id="ws-adopt-theme-options" class="ws-stack">
        <div class="ws-grid ws-grid--2">
          <label class="ws-field">
            <span>Target Theme</span>
            <select name="theme_id">
              <?php foreach ($themes as $tid => $t): ?>
                <option value="<?= h((string) $tid) ?>" <?= $tid === $activeThemeId ? 'selected' : '' ?>>
                  <?= h((string) $t['name']) ?><?= $tid === $activeThemeId ? ' (Active)' : '' ?>
                </option>
              <?php endforeach; ?>
            </select>
          </label>
          <label class="ws-field">
            <span>Or Derive a New Theme from This Site <small class="ws-faint">(optional)</small></span>
            <input type="text" name="derive_theme_name" placeholder="Leave blank to use target theme above">
          </label>
        </div>

        <label class="ws-check">
          <input type="checkbox" name="clean_markup" value="1" checked>
          <span>Clean page-builder wrapper clutter (Elementor/Divi/WPBakery boilerplate)</span>
        </label>
        <label class="ws-check">
          <input type="checkbox" name="apply_identity" value="1" checked>
          <span>Apply detected site title, logo, favicon, and footer if not already customized</span>
        </label>
      </div>

      <div class="ws-table-wrap">
        <table class="ws-table">
          <thead>
            <tr>
              <th style="width:36px;"><input type="checkbox" data-ws-check-all=".ws-adopt-cb" aria-label="Select all standalone pages"></th>
              <th>Page <span class="ws-small ws-faint">(<?= count($standalone) ?> standalone; tick the box on the left to choose them all)</span></th>
              <th>File Path</th>
              <th>URL</th>
            </tr>
          </thead>
          <tbody>
            <?php foreach ($standalone as $p): ?>
              <?php
                $pPath = (string) $p['path'];
                // ADP-0: nothing is pre-selected except a page the editor came from.
                $checked = $preselectPath !== '' && $preselectPath === $pPath;
              ?>
              <tr>
                <td><input type="checkbox" class="ws-adopt-cb" name="paths[]" value="<?= h($pPath) ?>" <?= $checked ? 'checked' : '' ?>></td>
                <td style="font-weight:600;"><?= h((string) $p['title']) ?></td>
                <td class="ws-mono ws-small ws-faint"><?= h($pPath) ?></td>
                <td class="ws-mono ws-small">/<?= h((string) $p['url']) ?></td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>

      <?php if ($retiredDate !== ''): ?>
        <label class="ws-field">
          <span>Bulk adoption was retired with Import (<?= h($retiredDate) ?>). To adopt more than one page at once, type <code><?= h(\WYSite\Import\ImportRetirement::CONFIRM_WORD) ?></code></span>
          <input type="text" name="confirm_import" autocomplete="off">
        </label>
      <?php endif; ?>
      <div class="ws-row">
        <button type="submit" class="ws-btn ws-btn--primary">Adopt Selected Pages</button>
        <span class="ws-small ws-faint">A full backup snapshot is automatically created before modifying any file.</span>
      </div>
    </form>
  </section>
<?php endif; ?>
