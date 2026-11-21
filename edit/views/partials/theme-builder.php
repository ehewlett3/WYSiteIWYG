<?php
declare(strict_types=1);

// Theme template builder (UI-1): moved here from the Manager and shown under
// "Advanced" on the Themes page. Needs the dashboard variables in scope.
if (!isset($appUrl, $user)) {
    http_response_code(404);
    exit;
}

use WYSiteIWYG\Csrf;
use function WYSiteIWYG\h;

$builderThemeId = $themes->builderThemeId();
$templateKinds = [
    'home' => 'Home / front page',
    'page' => 'Page',
    'blog' => 'Blog index / archive',
    'blog-post' => 'Blog post',
];
$builderTemplates = [];
if ($builderThemeId !== '') {
    foreach ($templateKinds as $templateKind => $templateLabel) {
        $filename = basename($repository->activeTemplateRelativePath($templateKind));
        $builderTemplates[$templateKind] = is_file($rootPath . '/edit/themes/' . $builderThemeId . '/' . $filename);
    }
}
?>
<details class="wysite-panel" id="advanced"<?= $builderThemeId !== '' ? ' open' : '' ?>>
  <summary><strong>Advanced:</strong> build a theme from your pages, or design one with AI</summary>
  <div class="wysite-panel__heading">
    <div>
      <p class="wysite-kicker">Template builder</p>
      <h3>Build a theme from your pages</h3>
    </div>
    <p class="wysite-muted">Select or create a theme to build into, then choose "Use as template" on a page under Migrate → Import to add its templates. This does not touch your live site until you Apply the theme.</p>
  </div>

  <div class="wysite-grid">
    <article class="wysite-panel">
      <h3>Build target</h3>
      <form method="post" action="<?= h($appUrl) ?>/index.php?action=set-builder-theme" class="wysite-form">
        <input type="hidden" name="csrf_token" value="<?= h(Csrf::token()) ?>">
        <label>
          <span>Building templates into</span>
          <select name="theme" class="wysite-theme-select">
            <option value="">— none selected —</option>
            <?php foreach ($availableThemes as $theme): ?>
            <option value="<?= h($theme['id']) ?>"<?= $theme['id'] === $builderThemeId ? ' selected' : '' ?>><?= h($theme['name']) ?></option>
            <?php endforeach; ?>
          </select>
        </label>
        <button class="wysite-button" type="submit">Set build target</button>
      </form>
    </article>
    <article class="wysite-panel">
      <h3>Create a new theme</h3>
      <form method="post" action="<?= h($appUrl) ?>/index.php?action=create-theme" class="wysite-form">
        <input type="hidden" name="csrf_token" value="<?= h(Csrf::token()) ?>">
        <label>
          <span>Theme name</span>
          <input type="text" name="name" required placeholder="e.g. Kamloops Mission">
        </label>
        <button class="wysite-button" type="submit">Create &amp; select</button>
      </form>
    </article>
  </div>

  <article class="wysite-panel" id="design-with-ai">
    <h3>Design a theme with AI</h3>
    <?php if (!$ai->isConfigured('theme')): ?>
    <p class="wysite-muted">Describe the look you want, or point at sites to imitate, and a model designs a complete theme: stylesheet, page template, and optionally a home page. <a href="<?= h($appUrl) ?>/index.php?action=settings&amp;tab=ai">Set up AI assistance</a> to use it.</p>
    <?php else: ?>
    <p class="wysite-muted">Uses <code><?= h($ai->modelFor('theme')) ?></code>. The new theme becomes the build target but isn't applied: preview it from the list above first. Sample sites are read for their layout and CSS only; the theme doesn't copy their text or images. Designing a theme can take a few minutes.</p>
    <form method="post" action="<?= h($appUrl) ?>/index.php?action=ai-generate-theme" class="wysite-form" enctype="multipart/form-data" data-wysite-ai-theme-form>
      <input type="hidden" name="csrf_token" value="<?= h(Csrf::token()) ?>">
      <label>
        <span>Theme name</span>
        <input type="text" name="name" required maxlength="80" placeholder="e.g. Harbour Light">
      </label>
      <label>
        <span>Describe the look <em>(optional if you give samples)</em></span>
        <textarea name="brief" rows="4" maxlength="4000" placeholder="e.g. Calm and welcoming for a small parish: warm off-white background, deep navy and gold accents, a classic serif for headings, generous spacing, and a centred logo above the menu."></textarea>
      </label>
      <label>
        <span>Make it look like these sites <em>(optional; up to 4 URLs, one per line)</em></span>
        <textarea name="sample_urls" rows="2" placeholder="https://example.org/"></textarea>
      </label>
      <label>
        <span>Screenshots to follow <em>(optional; up to 3 PNG, JPEG, GIF, or WebP images, 3.5 MB each)</em></span>
        <input type="file" name="screenshots[]" accept="image/png,image/jpeg,image/gif,image/webp" multiple>
      </label>
      <label class="wysite-checkbox">
        <input type="checkbox" name="with_home" value="1">
        <span>Also design a distinct home page</span>
      </label>
      <p class="wysite-muted" data-wysite-ai-theme-status role="status" hidden></p>
      <button class="wysite-button" type="submit">Design theme</button>
    </form>
    <?php endif; ?>
  </article>

  <div class="wysite-grid">
    <article>
      <h3>Build a template from a URL</h3>
      <?php if ($builderThemeId === ''): ?>
        <p class="wysite-flash wysite-flash--error">Choose or create a build-target theme above first — templates are saved into that theme.</p>
      <?php endif; ?>
      <p class="wysite-muted">Fetch one external page, select the menu and content regions in the browser, and save them as a template in the build-target theme<?= $builderThemeId !== '' ? ' (<code>edit/themes/' . h($builderThemeId) . '/</code>)' : '' ?>. Apply that theme when it's complete.</p>
      <form method="post" action="<?= h($appUrl) ?>/index.php?action=external-template-fetch" class="wysite-form">
        <input type="hidden" name="csrf_token" value="<?= h(Csrf::token()) ?>">
        <label>
          <span>Source URL</span>
          <input type="url" name="url" required placeholder="https://example.com/about/">
        </label>
        <label>
          <span>Template type</span>
          <select name="kind" class="wysite-theme-select">
            <option value="home">Home / front page template</option>
            <option value="page" selected>Page template</option>
            <option value="blog-post">Blog post template</option>
            <option value="blog">Blog / archive template</option>
          </select>
        </label>
        <button class="wysite-button" type="submit"<?= $builderThemeId === '' ? ' disabled' : '' ?>>Fetch and Select Sections</button>
      </form>
    </article>

  </div>

  <?php if ($builderThemeId === ''): ?>
    <p class="wysite-muted">No build target selected. Create a theme (recommended for an imported site) or pick one above, then add templates from the pages below.</p>
  <?php else: ?>
    <p class="wysite-muted">Templates for <strong><?= h($themes->getTheme($builderThemeId)['name']) ?></strong> (<code>edit/themes/<?= h($builderThemeId) ?>/</code>). Apply this theme from the list above when it's complete.</p>
    <div class="wysite-table-wrap">
      <table class="wysite-table">
        <thead><tr><th>Kind</th><th>Status</th><th></th></tr></thead>
        <tbody>
          <?php foreach ($templateKinds as $templateKind => $templateLabel): ?>
          <tr>
            <td><?= h($templateLabel) ?><?php if ($templateKind === 'home'): ?> <span class="wysite-muted">(optional; falls back to Page)</span><?php endif; ?></td>
            <td><?= !empty($builderTemplates[$templateKind]) ? 'Established' : '<span class="wysite-muted">Not set</span>' ?></td>
            <td class="wysite-table__actions">
              <?php if (!empty($builderTemplates[$templateKind])): ?>
              <form method="post" action="<?= h($appUrl) ?>/index.php?action=clear-template" data-wysite-confirm="Clear the <?= h($templateLabel) ?> template from this theme?">
                <input type="hidden" name="csrf_token" value="<?= h(Csrf::token()) ?>">
                <input type="hidden" name="kind" value="<?= h($templateKind) ?>">
                <button class="wysite-button wysite-button--ghost" type="submit">Clear</button>
              </form>
              <?php endif; ?>
            </td>
          </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  <?php endif; ?>
</details>

