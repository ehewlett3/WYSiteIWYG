<?php
declare(strict_types=1);

use function WYSite\h;

/** @var \WYSite\App $app */
/** @var array<string, mixed> $data */
/** @var string $csrfField */

$appUrl = $app->appUrl();
$recentJobs = is_array($data['recent_jobs'] ?? null) ? $data['recent_jobs'] : [];
$activeJobId = trim((string) ($data['active_job_id'] ?? ''));
$standaloneCount = (int) ($data['standalone_count'] ?? 0);
$keepScriptsDefault = !empty($data['keep_scripts_default']);
?>

<div class="ws-tabs">
  <a class="ws-tab is-active" href="<?= h($appUrl . '/index.php?action=import') ?>">Import Website</a>
  <a class="ws-tab" href="<?= h($appUrl . '/index.php?action=import-adopt') ?>">Adopt &amp; Retheme (Optional<?= $standaloneCount > 0 ? ' · ' . $standaloneCount : '' ?>)</a>
</div>

<?= $app->view()->renderPartial('partials/job-monitor', ['active_job_id' => $activeJobId]) ?>

<div class="ws-grid ws-grid--2" style="align-items:start;">
  <!-- Import from Live URL (Full HTML Mirror OR WordPress REST API) -->
  <section class="ws-card ws-stack">
    <div>
      <h2>Import from Live URL</h2>
      <p class="ws-small ws-muted" style="margin:4px 0 0;">
        Unlimited resumable import — no batch caps. Pages save directly into folder URLs (e.g. <code>about/index.html</code>) so existing links work immediately with zero retheming required.
      </p>
    </div>

    <form method="post" action="<?= h($appUrl . '/index.php?action=import-start-crawl') ?>" id="ws-import-url-form" class="ws-stack">
      <?= $csrfField ?>
      <div class="ws-field">
        <span>Website URL</span>
        <div class="ws-row">
          <input type="url" name="url" id="ws-import-url" placeholder="https://example.org" required style="flex:1;">
          <button type="button" class="ws-btn" id="ws-detect-btn">Probe Site</button>
        </div>
      </div>

      <div id="ws-detect-status" class="ws-flash" hidden></div>

      <div class="ws-radio-cards">
        <label class="ws-radio-card">
          <input type="radio" name="import_method" value="crawl" checked>
          <div>
            <strong>Full HTML Mirror</strong>
            <small>Keeps the site's original look, CSS, images, and folder URLs. Editable immediately via WYSIWYG &amp; Section Selector.</small>
          </div>
        </label>
        <label class="ws-radio-card">
          <input type="radio" name="import_method" value="wp-api">
          <div>
            <strong>WordPress REST API</strong>
            <small>Imports structured posts, pages, tags, authors, featured images, and RSS podcast enclosures directly into your active theme.</small>
          </div>
        </label>
      </div>

      <!-- Full HTML Mirror Options -->
      <div id="ws-crawl-opts" class="ws-stack">
        <label class="ws-check">
          <input type="checkbox" name="keep_scripts" value="1" <?= $keepScriptsDefault ? 'checked' : '' ?>>
          <span>Keep original JavaScript files (useful for interactive galleries, audio players, or nav menus)</span>
        </label>
        <label class="ws-check">
          <input type="checkbox" name="overwrite" value="1">
          <span>Overwrite pages that already exist on disk</span>
        </label>
        <label class="ws-field">
          <span>Extra Seed URLs <small class="ws-faint">(optional, one per line — e.g. unlisted pages not in navigation)</small></span>
          <textarea name="known_urls" rows="2" placeholder="https://example.org/unlisted-page/"></textarea>
        </label>
        <label class="ws-field">
          <span>Optional Page Cap <small class="ws-faint">(0 = unlimited, crawls the entire site)</small></span>
          <input type="number" name="max_pages" value="0" min="0" max="100000">
        </label>
      </div>

      <!-- WordPress REST API Options -->
      <div id="ws-wp-opts" class="ws-stack" hidden>
        <label class="ws-check">
          <input type="checkbox" name="import_enclosures" value="1" checked>
          <span>Import podcast / RSS audio enclosures into <code>/assets/media/podcast/</code></span>
        </label>
        <label class="ws-field">
          <span>Only download enclosures older than (optional)</span>
          <input type="date" name="enclosure_before">
          <small>Leave blank to download all podcast audio files locally.</small>
        </label>
        <label class="ws-check">
          <input type="checkbox" name="overwrite" value="1">
          <span>Overwrite pages/posts that already exist</span>
        </label>
      </div>

      <div class="ws-row">
        <button type="submit" class="ws-btn ws-btn--primary">Start Unlimited Import</button>
      </div>
    </form>
  </section>

  <!-- Import from WordPress WXR XML Export -->
  <section class="ws-card ws-stack">
    <div>
      <h2>Import WordPress Export (.xml)</h2>
      <p class="ws-small ws-muted" style="margin:4px 0 0;">
        Upload a WordPress Tools → Export XML file (WXR). Parsed via streaming XMLReader with parallel media mirroring, featured image resolution, and podcast enclosures.
      </p>
    </div>

    <form method="post" action="<?= h($appUrl . '/index.php?action=import-start-wxr') ?>" enctype="multipart/form-data" class="ws-stack">
      <?= $csrfField ?>
      <label class="ws-field">
        <span>WordPress WXR File (.xml)</span>
        <input type="file" name="wxr_file" accept=".xml,application/xml,text/xml" required>
      </label>

      <label class="ws-check">
        <input type="checkbox" name="mirror_media" value="1" checked>
        <span>Mirror referenced images &amp; audio locally (collapsing WordPress <code>-WxH</code> duplicates)</span>
      </label>
      <label class="ws-check">
        <input type="checkbox" name="skip_syndicated" value="1" checked>
        <span>Skip FeedWordPress / syndicated external posts</span>
      </label>
      <label class="ws-check">
        <input type="checkbox" name="overwrite" value="1">
        <span>Overwrite existing pages with matching URLs</span>
      </label>

      <div class="ws-row">
        <button type="submit" class="ws-btn ws-btn--primary">Upload &amp; Import XML</button>
      </div>
    </form>

    <?php if ($standaloneCount > 0): ?>
      <hr class="ws-divider" style="margin:4px 0;">
      <div class="ws-row ws-row--between">
        <div class="ws-small ws-muted">
          You have <strong><?= $standaloneCount ?></strong> standalone page(s). You can edit them directly now, or optionally adopt them into a shared theme.
        </div>
        <a class="ws-btn ws-btn--sm" href="<?= h($appUrl . '/index.php?action=import-adopt') ?>">Optional Adoption →</a>
      </div>
    <?php endif; ?>
  </section>
</div>

<!-- Recent Jobs -->
<?php if ($recentJobs !== []): ?>
  <section class="ws-card">
    <div class="ws-card__head">
      <h2>Recent Import &amp; Adoption Jobs</h2>
      <span class="ws-small ws-faint">Unfinished jobs can be resumed anytime from where they stopped</span>
    </div>
    <div class="ws-table-wrap">
      <table class="ws-table">
        <thead>
          <tr>
            <th>Job</th>
            <th>Type</th>
            <th>Status</th>
            <th>Progress</th>
            <th>Started</th>
            <th style="text-align:right;">Action</th>
          </tr>
        </thead>
        <tbody>
          <?php foreach ($recentJobs as $j): ?>
            <?php
              $st = (string) ($j['status'] ?? 'queued');
              $badge = $st === 'completed' ? 'ws-badge--pass' : ($st === 'failed' ? 'ws-badge--fail' : 'ws-badge--warn');
              $targetAction = ($j['type'] ?? '') === 'adopt' ? 'import-adopt' : 'import';
            ?>
            <tr>
              <td>
                <div style="font-weight:600;"><?= h((string) ($j['label'] ?? $j['id'])) ?></div>
                <?php if (!empty($j['summary'])): ?>
                  <div class="ws-small ws-muted"><?= h((string) $j['summary']) ?></div>
                <?php endif; ?>
              </td>
              <td><span class="ws-badge"><?= h((string) ($j['type'] ?? '')) ?></span></td>
              <td><span class="ws-badge <?= $badge ?>"><?= h($st) ?></span></td>
              <td class="ws-small"><?= (int) ($j['percent'] ?? 0) ?>%</td>
              <td class="ws-small ws-muted"><?= h(substr((string) ($j['created_at'] ?? ''), 0, 16)) ?></td>
              <td style="text-align:right;">
                <a class="ws-btn ws-btn--sm" href="<?= h($appUrl . '/index.php?action=' . $targetAction . '&job=' . rawurlencode((string) $j['id'])) ?>">
                  <?= in_array($st, ['queued', 'running'], true) ? 'Resume / Watch' : 'View Log' ?>
                </a>
              </td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  </section>
<?php endif; ?>
