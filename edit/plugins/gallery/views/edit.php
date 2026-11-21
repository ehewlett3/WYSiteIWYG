<?php
defined('WYSITE_APP') || exit;

use WYSiteIWYG\PluginGallery\Gallery;
use WYSiteIWYG\PluginGallery\GalleryAdmin as A;

/** @var \WYSiteIWYG\Plugins\PluginContext $ctx */
/** @var array<string, mixed> $gallery */
/** @var string[] $pages */
/** @var bool $gd */
$columns = $gallery['layout']['columns'];
$select = static function (string $name, string $label, int $min, int $max, int $value, int $step = 1) {
    $html = '<label><span>' . A::e($label) . '</span><select data-wg-field="' . A::e($name) . '">';
    for ($n = $min; $n <= $max; $n += $step) {
        $html .= '<option value="' . $n . '"' . ($n === $value ? ' selected' : '') . '>' . $n . '</option>';
    }

    return $html . '</select></label>';
};
$data = [
    'gallery' => $gallery,
    'siteBase' => $ctx->siteBaseUrl(),
    'urls' => ['save' => $ctx->actionUrl('save'), 'item' => $ctx->actionUrl('item'), 'upload' => $ctx->actionUrl('upload'), 'media' => $ctx->actionUrl('media')],
    'csrf' => $ctx->csrfToken(),
    'limit' => Gallery::MAX_ITEMS,
];
?>
<main class="wysite-dashboard wg-admin">
  <section class="wysite-panel" data-wg-admin data-config="<?= A::e(json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)) ?>">
    <div class="wysite-panel__heading">
      <div>
        <p class="wysite-kicker"><a href="<?= A::e($ctx->url('galleries')) ?>">Galleries</a></p>
        <h2><?= A::e($gallery['title']) ?></h2>
      </div>
      <div class="wg-admin__save">
        <button class="wysite-button" type="button" data-wg-action="save">Save gallery</button>
      </div>
    </div>
    <noscript><p class="wg-admin__error" role="alert">Editing a gallery needs JavaScript.</p></noscript>
    <p class="wg-admin__status" role="status" aria-live="polite" data-wg-status></p>
    <?php if (!$gd): ?>
      <p class="wysite-flash wysite-flash--info" role="note">The PHP GD extension is not installed, so smaller image sizes are not generated. The gallery works, but each thumbnail downloads the original image.</p>
    <?php endif; ?>

    <div class="wysite-form wg-admin__settings">
      <label><span>Name</span><input type="text" data-wg-field="title" maxlength="200" value="<?= A::e($gallery['title']) ?>"></label>
      <?= $select('desktop', 'Columns on desktop', Gallery::MIN_COLUMNS, Gallery::MAX_COLUMNS, $columns['desktop']) ?>
      <?= $select('tablet', 'Columns on tablet', Gallery::MIN_COLUMNS, Gallery::MAX_COLUMNS, $columns['tablet']) ?>
      <?= $select('mobile', 'Columns on mobile', Gallery::MIN_COLUMNS, Gallery::MAX_COLUMNS, $columns['mobile']) ?>
      <?= $select('gap', 'Gap between images (px)', 0, Gallery::MAX_GAP, $gallery['layout']['gap'], 4) ?>
      <label class="wysite-checkbox"><input type="checkbox" data-wg-field="viewer"<?= $gallery['viewer']['enabled'] ? ' checked' : '' ?>><span>Open images in a full-screen viewer when clicked</span></label>
    </div>

    <div class="wg-admin__toolbar">
      <button class="wysite-button wysite-button--ghost" type="button" data-wg-action="library">Add from media library</button>
      <label class="wysite-button wysite-button--ghost wg-admin__upload">Upload images<input type="file" accept="image/jpeg,image/png,image/gif,image/webp,image/avif" multiple data-wg-upload></label>
    </div>

    <p class="wysite-muted" data-wg-empty hidden>No images yet. Add some from the media library or upload them.</p>
    <ol class="wg-admin__items" data-wg-items aria-label="Images in this gallery, in display order"></ol>

    <p class="wysite-muted">Describe each image in the alt text for people who cannot see it; leave it empty only for purely decorative images. Drag the handle to reorder, or use Move up and Move down.</p>
    <input type="file" class="wg-admin__hidden" accept="image/jpeg,image/png,image/gif,image/webp,image/avif" data-wg-replace-file tabindex="-1" aria-hidden="true">

    <dialog class="wg-admin__picker" data-wg-picker aria-labelledby="wg-picker-title">
      <form method="dialog" class="wysite-form">
        <h3 id="wg-picker-title">Media library</h3>
        <label><span>Name contains</span><input type="search" data-wg-picker-search></label>
        <p class="wysite-muted" data-wg-picker-status role="status" aria-live="polite"></p>
        <ul class="wg-admin__picker-grid" data-wg-picker-grid></ul>
        <div class="wg-admin__picker-actions">
          <button class="wysite-button" type="button" data-wg-action="picker-add">Use selected</button>
          <button class="wysite-button wysite-button--ghost" type="submit">Cancel</button>
        </div>
      </form>
    </dialog>

    <h3>On pages</h3>
    <?php if ($pages === []): ?>
      <p class="wysite-muted">No page shows this gallery yet. In the page editor choose <strong>Insert &rarr; Gallery</strong>, or paste <code><?= A::e('<div data-wysite-embed="gallery" data-embed-id="' . $gallery['id'] . '"></div>') ?></code> into the page HTML. Saving here updates every page that shows it.</p>
    <?php else: ?>
      <ul><?php foreach ($pages as $page): ?><li><?= A::e($page) ?></li><?php endforeach; ?></ul>
    <?php endif; ?>
  </section>
</main>
