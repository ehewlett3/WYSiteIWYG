<?php
declare(strict_types=1);

use function WYSite\h;

/** @var \WYSite\App $app */
/** @var array<string, mixed> $data */
/** @var string $csrfField */

$appUrl = $app->appUrl();
$themes = is_array($data['themes'] ?? null) ? $data['themes'] : [];
$activeId = (string) ($data['active_id'] ?? 'editorial');
$activeTheme = is_array($data['active_theme'] ?? null) ? $data['active_theme'] : null;
$savedVars = is_array($data['saved_vars'] ?? null) ? $data['saved_vars'] : [];
$aiConfigured = !empty($data['ai_configured']);
$samplePages = is_array($data['sample_pages'] ?? null) ? $data['sample_pages'] : [];
$standalonePages = is_array($data['standalone_pages'] ?? null) ? $data['standalone_pages'] : [];
$adoptedCount = (int) ($data['adopted_count'] ?? 0);
$activeJobId = trim((string) ($data['active_job_id'] ?? ''));
?>

<?= $app->view()->renderPartial('partials/job-monitor', ['active_job_id' => $activeJobId]) ?>

<!-- Active Theme Customizer -->
<?php if ($activeTheme !== null && !empty($activeTheme['variables'])): ?>
  <section class="ws-card ws-stack">
    <div class="ws-row ws-row--between">
      <div>
        <h2>Customize Active Theme: <?= h((string) $activeTheme['name']) ?></h2>
        <p class="ws-small ws-muted" style="margin:4px 0 0;">
          Updates CSS custom properties in <code>/assets/site.css</code> immediately without touching page HTML.
          Applies to <strong><?= $adoptedCount ?></strong> adopted page(s).
        </p>
      </div>
      <span class="ws-badge ws-badge--adopted">Active</span>
    </div>

    <form method="post" action="<?= h($appUrl . '/index.php?action=theme-customize') ?>" class="ws-stack">
      <?= $csrfField ?>
      <input type="hidden" name="theme_id" value="<?= h($activeId) ?>">
      <div class="ws-grid ws-grid--4">
        <?php foreach ($activeTheme['variables'] as $var): ?>
          <?php
            $vName = (string) $var['name'];
            $vLabel = (string) $var['label'];
            $vType = (string) ($var['type'] ?? 'color');
            $vVal = (string) ($savedVars[$vName] ?? $var['default'] ?? '');
          ?>
          <label class="ws-field">
            <span><?= h($vLabel) ?></span>
            <?php if ($vType === 'color'): ?>
              <div class="ws-row" style="flex-wrap:nowrap;">
                <input type="color" name="vars[<?= h($vName) ?>]" value="<?= h(preg_match('/^#[0-9a-fA-F]{6}$/', $vVal) ? $vVal : '#0f766e') ?>">
                <span class="ws-mono ws-small ws-muted"><?= h($vVal) ?></span>
              </div>
            <?php else: ?>
              <input type="text" name="vars[<?= h($vName) ?>]" value="<?= h($vVal) ?>">
            <?php endif; ?>
          </label>
        <?php endforeach; ?>
      </div>
      <div class="ws-row">
        <button type="submit" class="ws-btn ws-btn--primary">Save Appearance</button>
      </div>
    </form>
  </section>
<?php endif; ?>

<!-- Installed Themes Grid -->
<section class="ws-stack">
  <div class="ws-row ws-row--between">
    <h2 style="margin:0; font-size:16px;">Installed Themes (<?= count($themes) ?>)</h2>
    <span class="ws-small ws-muted">Applying a theme rebuilds adopted pages while leaving standalone pages untouched.</span>
  </div>

  <div class="ws-theme-grid">
    <?php foreach ($themes as $tid => $t): ?>
      <?php $isActive = ($tid === $activeId); ?>
      <article class="ws-theme-card <?= $isActive ? 'is-active' : '' ?>">
        <div class="ws-row ws-row--between">
          <div>
            <h3 style="margin:0; font-size:15px;"><?= h((string) $t['name']) ?></h3>
            <span class="ws-mono ws-small ws-faint"><?= h((string) $tid) ?></span>
          </div>
          <div class="ws-row" style="gap:4px;">
            <?php if ($isActive): ?>
              <span class="ws-badge ws-badge--adopted">Active</span>
            <?php endif; ?>
            <?php if (!empty($t['ai_generated'])): ?>
              <span class="ws-badge">AI</span>
            <?php elseif (!empty($t['bundled'])): ?>
              <span class="ws-badge">Bundled</span>
            <?php else: ?>
              <span class="ws-badge">Custom</span>
            <?php endif; ?>
          </div>
        </div>

        <?php if (!empty($t['swatches'])): ?>
          <div class="ws-swatches" aria-hidden="true">
            <?php foreach (array_slice((array) $t['swatches'], 0, 5) as $sw): ?>
              <span class="ws-swatch" style="background:<?= h((string) $sw) ?>;"></span>
            <?php endforeach; ?>
          </div>
        <?php endif; ?>

        <?php if (!empty($t['description'])): ?>
          <p class="ws-small ws-muted" style="margin:0; flex:1;"><?= h((string) $t['description']) ?></p>
        <?php endif; ?>

        <div class="ws-row" style="margin-top:auto;">
          <button
            type="button"
            class="ws-btn ws-btn--sm"
            data-ws-preview-theme="<?= h((string) $tid) ?>"
            data-ws-theme-name="<?= h((string) $t['name']) ?>"
          >4-Up Preview</button>

          <?php if (!$isActive): ?>
            <form method="post" action="<?= h($appUrl . '/index.php?action=theme-apply') ?>" data-ws-confirm="Apply theme '<?= h((string) $t['name']) ?>' to all adopted pages? A backup will be created automatically.">
              <?= $csrfField ?>
              <input type="hidden" name="theme_id" value="<?= h((string) $tid) ?>">
              <button type="submit" class="ws-btn ws-btn--sm ws-btn--primary">Apply</button>
            </form>
          <?php endif; ?>

          <a class="ws-btn ws-btn--sm ws-btn--ghost" href="<?= h($appUrl . '/index.php?action=theme-export&theme=' . rawurlencode((string) $tid)) ?>">Export</a>

          <?php if (!empty($t['ai_generated']) && $aiConfigured): ?>
            <button
              type="button"
              class="ws-btn ws-btn--sm"
              data-ws-open-dialog="ws-ai-revise-dialog"
              data-ws-fill-field="theme_id"
              data-ws-fill-value="<?= h((string) $tid) ?>"
              data-ws-fill-title="AI Revise: <?= h((string) $t['name']) ?>"
            >Revise</button>
          <?php endif; ?>

          <?php if (!empty($t['versions_count']) && (int) $t['versions_count'] > 0): ?>
            <form method="post" action="<?= h($appUrl . '/index.php?action=theme-ai-revert') ?>" data-ws-confirm="Revert theme '<?= h((string) $t['name']) ?>' to its previous saved version?">
              <?= $csrfField ?>
              <input type="hidden" name="theme_id" value="<?= h((string) $tid) ?>">
              <button type="submit" class="ws-btn ws-btn--sm ws-btn--ghost">Revert</button>
            </form>
          <?php endif; ?>

          <?php if (!$isActive && empty($t['bundled'])): ?>
            <form method="post" action="<?= h($appUrl . '/index.php?action=theme-delete') ?>" data-ws-confirm="Permanently delete custom theme '<?= h((string) $t['name']) ?>'?">
              <?= $csrfField ?>
              <input type="hidden" name="theme_id" value="<?= h((string) $tid) ?>">
              <button type="submit" class="ws-btn ws-btn--sm ws-btn--danger-outline">Delete</button>
            </form>
          <?php endif; ?>
        </div>
      </article>
    <?php endforeach; ?>
  </div>
</section>

<?php $areaThemes = is_array($data['area_themes'] ?? null) ? $data['area_themes'] : []; ?>
<section class="ws-card ws-stack" id="ws-area-themes" style="margin-top:16px;">
  <h2 style="margin:0;">Area themes</h2>
  <p class="ws-small ws-muted" style="margin:0;">
    Give a folder of the site its own theme. Its adopted pages use that theme's templates, stylesheet, menu and footer
    (shared by every folder using the same theme); everything else keeps the site theme. The blog index, tags and feeds
    always use the site theme. Saving takes a backup and re-renders adopted pages.
  </p>
  <form method="post" action="<?= h($appUrl . '/index.php?action=theme-areas-save') ?>" class="ws-stack">
    <?= $csrfField ?>
    <?php foreach (array_merge($areaThemes, [['path' => '', 'theme' => '']]) as $i => $a): ?>
      <div class="ws-row" style="align-items:end; flex-wrap:wrap;">
        <label class="ws-field" style="flex:2;">
          <span>Folder</span>
          <input type="text" name="areas[<?= (int) $i ?>][path]" value="<?= h((string) $a['path']) ?>" placeholder="archive/">
        </label>
        <label class="ws-field" style="flex:1;">
          <span>Theme</span>
          <select name="areas[<?= (int) $i ?>][theme]">
            <?php foreach ($themes as $tid => $tdef): ?>
              <?php if ($tid === $activeId) { continue; } ?>
              <option value="<?= h((string) $tid) ?>" <?= $a['theme'] === $tid ? 'selected' : '' ?>><?= h((string) ($tdef['name'] ?? $tid)) ?></option>
            <?php endforeach; ?>
          </select>
        </label>
        <?php if ($a['path'] !== ''): ?>
          <label class="ws-check"><input type="checkbox" name="areas[<?= (int) $i ?>][remove]" value="1"><span>Back to the site theme</span></label>
        <?php endif; ?>
      </div>
    <?php endforeach; ?>
    <div class="ws-row"><button type="submit" class="ws-btn ws-btn--primary">Save area themes</button></div>
  </form>
</section>

<?php
$memberAreas = is_array($data['member_areas'] ?? null) ? $data['member_areas'] : [];
$memberThemes = is_array($data['member_area_themes'] ?? null) ? $data['member_area_themes'] : [];
?>
<?php if ($memberAreas !== []): ?>
<section class="ws-card ws-stack" id="ws-member-area-themes" style="margin-top:16px;">
  <h2 style="margin:0;">Member-area themes</h2>
  <p class="ws-small ws-muted" style="margin:0;">
    A member area keeps its own look unless you give it a theme here. Its stylesheet and assets are then published into
    the area's <code>theme/</code> folder (served by the membership app), and the pages you adopt into it under
    Member areas share the theme's layout, menu and shared blocks. The theme's templates must not run inline scripts.
    Saving takes a backup and re-renders the adopted pages.
  </p>
  <form method="post" action="<?= h($appUrl . '/index.php?action=theme-member-areas-save') ?>" class="ws-stack">
    <?= $csrfField ?>
    <?php foreach ($memberAreas as $areaId => $area): ?>
      <label class="ws-field">
        <span><?= h((string) $area['label']) ?> <small class="ws-faint"><code><?= h((string) $area['url_prefix']) ?></code></small></span>
        <select name="member_themes[<?= h((string) $areaId) ?>]">
          <option value="">Its own look</option>
          <?php foreach ($themes as $tid => $tdef): ?>
            <option value="<?= h((string) $tid) ?>" <?= ($memberThemes[$areaId] ?? '') === $tid ? 'selected' : '' ?>><?= h((string) ($tdef['name'] ?? $tid)) ?></option>
          <?php endforeach; ?>
        </select>
      </label>
    <?php endforeach; ?>
    <div class="ws-row"><button type="submit" class="ws-btn ws-btn--primary">Save member-area themes</button></div>
  </form>
</section>
<?php endif; ?>

<!-- Theme Creation Studio Tools -->
<div class="ws-grid ws-grid--2" style="align-items:start;">
  <!-- AI Theme Studio -->
  <section class="ws-card ws-stack">
    <div>
      <h2>AI Theme Studio</h2>
      <p class="ws-small ws-muted" style="margin:4px 0 0;">
        Generate a complete, contrast-checked, mobile-responsive theme from a plain-English design brief.
      </p>
    </div>
    <?php if (!$aiConfigured): ?>
      <div class="ws-flash ws-flash--info">
        <span>Configure an Anthropic or OpenAI-compatible API key in <a href="<?= h($appUrl . '/index.php?action=settings&tab=ai') ?>">Settings → AI</a> to enable AI Theme Studio.</span>
      </div>
    <?php else: ?>
      <form method="post" action="<?= h($appUrl . '/index.php?action=theme-ai-generate') ?>" class="ws-stack">
        <?= $csrfField ?>
        <label class="ws-field">
          <span>Theme Name</span>
          <input type="text" name="name" required placeholder="e.g. Pacific Cedar">
        </label>
        <label class="ws-field">
          <span>Design Brief</span>
          <textarea name="brief" rows="3" required placeholder="Describe colors, typography mood, header layout, and audience…"></textarea>
        </label>
        <div class="ws-row">
          <button type="submit" class="ws-btn ws-btn--primary">Generate Theme</button>
        </div>
      </form>
    <?php endif; ?>
  </section>

  <!-- Copy Another Site's Look -->
  <section class="ws-card ws-stack">
    <div>
      <h2>Copy a Site's Look</h2>
      <p class="ws-small ws-muted" style="margin:4px 0 0;">
        Sample a website you own or have permission to reuse and build a self-contained WYSite theme with localized stylesheets, fonts, and layout templates.
      </p>
    </div>
    <form method="post" action="<?= h($appUrl . '/index.php?action=theme-copy') ?>" class="ws-stack">
      <?= $csrfField ?>
      <div class="ws-grid ws-grid--2">
        <label class="ws-field">
          <span>Source URL</span>
          <input type="url" name="url" required placeholder="https://example.org">
        </label>
        <label class="ws-field">
          <span>New Theme Name</span>
          <input type="text" name="name" required placeholder="My Existing Design">
        </label>
      </div>
      <label class="ws-check">
        <input type="checkbox" name="rights_confirmed" value="1" required>
        <span>I own this design or have explicit permission to reuse it.</span>
      </label>
      <div class="ws-row">
        <button type="submit" class="ws-btn">Extract Theme</button>
      </div>
    </form>
  </section>

  <!-- Build Theme from Local Standalone Page -->
  <?php if ($standalonePages !== []): ?>
    <section class="ws-card ws-stack">
      <div>
        <h2>Build Template from Local Page</h2>
        <p class="ws-small ws-muted" style="margin:4px 0 0;">Extract a reusable theme template from any standalone page already on disk.</p>
      </div>
      <form method="post" action="<?= h($appUrl . '/index.php?action=theme-build-local') ?>" class="ws-stack">
        <?= $csrfField ?>
        <div class="ws-grid ws-grid--2">
          <label class="ws-field">
            <span>Theme Name</span>
            <input type="text" name="theme_name" value="Custom Local Theme" required>
          </label>
          <label class="ws-field">
            <span>Theme ID</span>
            <input type="text" name="theme_id" value="custom-local" required>
          </label>
        </div>
        <div class="ws-grid ws-grid--2">
          <label class="ws-field">
            <span>Source Page</span>
            <select name="page_path">
              <?php foreach ($standalonePages as $sp): ?>
                <option value="<?= h((string) $sp['path']) ?>"><?= h((string) $sp['path']) ?></option>
              <?php endforeach; ?>
            </select>
          </label>
          <label class="ws-field">
            <span>Template Kind</span>
            <select name="kind">
              <option value="page">Page (page.html)</option>
              <option value="home">Home (home.html)</option>
              <option value="blog-post">Blog Post (blog-post.html)</option>
            </select>
          </label>
        </div>
        <div class="ws-grid ws-grid--2">
          <label class="ws-field">
            <span>Navigation CSS Selector</span>
            <input type="text" name="menu_selector" value="nav" class="ws-mono">
          </label>
          <label class="ws-field">
            <span>Main Content CSS Selector</span>
            <input type="text" name="content_selector" value="main" class="ws-mono">
          </label>
        </div>
        <div class="ws-row">
          <button type="submit" class="ws-btn">Save Template</button>
        </div>
      </form>
    </section>
  <?php endif; ?>

  <!-- Install Theme ZIP -->
  <section class="ws-card ws-stack">
    <div>
      <h2>Install Theme Archive (.zip)</h2>
      <p class="ws-small ws-muted" style="margin:4px 0 0;">Upload a WYSite theme package exported from another installation.</p>
    </div>
    <form method="post" action="<?= h($appUrl . '/index.php?action=theme-import') ?>" enctype="multipart/form-data" class="ws-stack">
      <?= $csrfField ?>
      <label class="ws-field">
        <span>Theme Package (.zip)</span>
        <input type="file" name="theme_zip" accept=".zip,application/zip" required>
      </label>
      <label class="ws-field">
        <span>Optional Custom Theme ID</span>
        <input type="text" name="theme_id" placeholder="Leave blank to use archive name">
      </label>
      <div class="ws-row">
        <button type="submit" class="ws-btn">Install Theme ZIP</button>
      </div>
    </form>
  </section>
</div>

<!-- 4-Up Read-Only Theme Preview Dialog -->
<dialog class="ws-dialog ws-dialog--wide" id="ws-theme-preview-dialog">
  <div class="ws-dialog__head">
    <h2 id="ws-fourup-title">Theme Preview</h2>
    <button type="button" class="ws-btn ws-btn--ghost ws-btn--sm" data-ws-close-dialog>✕</button>
  </div>
  <div class="ws-dialog__body">
    <div class="ws-fourup" id="ws-fourup-grid" data-samples="<?= h((string) json_encode($samplePages, JSON_UNESCAPED_SLASHES)) ?>"></div>
  </div>
  <div class="ws-dialog__foot">
    <button type="button" class="ws-btn" data-ws-close-dialog>Close</button>
  </div>
</dialog>

<!-- AI Theme Revision Dialog -->
<dialog class="ws-dialog" id="ws-ai-revise-dialog">
  <form method="post" action="<?= h($appUrl . '/index.php?action=theme-ai-revise') ?>">
    <?= $csrfField ?>
    <input type="hidden" name="theme_id" value="">
    <div class="ws-dialog__head">
      <h2 data-ws-dialog-title>Revise Theme with AI</h2>
      <button type="button" class="ws-btn ws-btn--ghost ws-btn--sm" data-ws-close-dialog>✕</button>
    </div>
    <div class="ws-dialog__body ws-stack">
      <label class="ws-field">
        <span>What would you like to change?</span>
        <textarea name="feedback" rows="4" required placeholder="e.g. Make the header narrower, deepen the teal accent, increase body font size slightly…"></textarea>
      </label>
    </div>
    <div class="ws-dialog__foot">
      <button type="button" class="ws-btn" data-ws-close-dialog>Cancel</button>
      <button type="submit" class="ws-btn ws-btn--primary">Run AI Revision</button>
    </div>
  </form>
</dialog>
