<?php
defined('WYSITE_APP') || exit;

use WYSiteIWYG\PluginGallery\GalleryAdmin as A;

/** @var \WYSiteIWYG\Plugins\PluginContext $ctx */
/** @var array<int, array{path:string, title:string, managed:bool}> $pages */
/** @var array<int, array<string, mixed>> $adoptions */
/** @var string $path */
/** @var string $selector */
/** @var ?array<string, mixed> $preview */
/** @var string $error */
?>
<main class="wysite-dashboard wg-admin">
  <section class="wysite-panel">
    <div class="wysite-panel__heading">
      <div>
        <p class="wysite-kicker">Gallery</p>
        <h2>Adopt a gallery from an existing page</h2>
      </div>
      <a class="wysite-button wysite-button--ghost" href="<?= A::e($ctx->url('galleries')) ?>">Back to galleries</a>
    </div>
    <p class="wysite-muted">Choose a page that already shows a gallery. The images stay where they are; the gallery becomes a managed one you can reorder, caption and re-use. The page keeps its own look. First you see exactly what would change; nothing is written until you apply it.</p>
    <form method="get" action="<?= A::e($ctx->appUrl()) ?>/index.php" class="wysite-form">
      <input type="hidden" name="action" value="plugin">
      <input type="hidden" name="plugin" value="<?= A::e($ctx->id()) ?>">
      <input type="hidden" name="page" value="adopt">
      <label><span>Page</span>
        <select name="path" required>
          <option value="">Choose a page</option>
          <?php foreach ($pages as $page): ?>
            <option value="<?= A::e($page['path']) ?>"<?= $page['path'] === $path ? ' selected' : '' ?>><?= A::e($page['path']) ?> &mdash; <?= A::e($page['title']) ?><?= $page['managed'] ? ' (managed)' : ' (not managed yet)' ?></option>
          <?php endforeach; ?>
        </select>
      </label>
      <label><span>Gallery container (optional)</span>
        <input type="text" name="selector" value="<?= A::e($selector) ?>" maxlength="200" placeholder=".gallery or #artwork" aria-describedby="wg-adopt-selector-help">
        <small id="wg-adopt-selector-help" class="wysite-muted">Leave empty to use the element with the most linked images.</small>
      </label>
      <div><button class="wysite-button" type="submit">Preview</button></div>
    </form>
  </section>

  <?php if ($error !== ''): ?>
    <section class="wysite-panel"><p class="wg-admin__error" role="alert"><?= A::e($error) ?></p></section>
  <?php endif; ?>

  <?php if ($preview !== null): ?>
  <section class="wysite-panel" aria-labelledby="wg-adopt-preview">
    <h3 id="wg-adopt-preview">Preview: <?= A::e($preview['page']) ?></h3>
    <p><strong><?= (int) $preview['count'] ?></strong> images found in <code><?= A::e($preview['container']['description']) ?></code> (<?= A::e($preview['container']['selector']) ?>), in page order.</p>
    <?php if ($preview['thumbs'] !== []): ?>
      <ul class="wg-adopt__thumbs">
        <?php foreach ($preview['thumbs'] as $thumb): ?>
          <li><img src="<?= A::e($thumb['url']) ?>" alt="<?= A::e($thumb['alt']) ?>" loading="lazy" width="96" height="96"></li>
        <?php endforeach; ?>
      </ul>
    <?php endif; ?>

    <?php if ($preview['missing'] !== []): ?>
      <div class="wg-admin__error" role="alert">
        <p><strong>Missing files (<?= count($preview['missing']) ?>):</strong></p>
        <ul><?php foreach (array_slice($preview['missing'], 0, 20) as $file): ?><li><code><?= A::e($file) ?></code></li><?php endforeach; ?></ul>
      </div>
    <?php endif; ?>
    <?php foreach ($preview['blockers'] as $blocker): ?><p class="wg-admin__error" role="alert"><?= A::e($blocker) ?></p><?php endforeach; ?>
    <?php foreach ($preview['warnings'] as $warning): ?><p class="wysite-flash wysite-flash--info" role="note"><?= A::e($warning) ?></p><?php endforeach; ?>

    <h4>What will change in the page</h4>
    <ol>
      <?php foreach ($preview['changes'] as $change): ?><li><?= A::e($change) ?></li><?php endforeach; ?>
    </ol>
    <p class="wysite-muted"><?= (int) $preview['stats']['removed_bytes'] ?> bytes of the <?= (int) $preview['stats']['file_bytes'] ?>-byte file are replaced. Everything else stays as it is, and a snapshot is saved first.</p>

    <?php if ($preview['can_apply']): ?>
    <form method="post" action="<?= A::e($ctx->actionUrl('adopt-apply')) ?>" class="wysite-form">
      <?= $ctx->csrfField() ?>
      <input type="hidden" name="path" value="<?= A::e($preview['page']) ?>">
      <input type="hidden" name="selector" value="<?= A::e($selector) ?>">
      <input type="hidden" name="expect_sha1" value="<?= A::e($preview['sha1']) ?>">
      <label><span>Gallery name</span><input type="text" name="gallery_title" value="<?= A::e($preview['gallery_title']) ?>" maxlength="200" required></label>
      <?php if ($preview['visibility']['choice']): ?>
      <fieldset>
        <legend>Who can find this page</legend>
        <label><input type="radio" name="visibility" value="public"<?= $preview['visibility']['chosen'] === 'public' ? ' checked' : '' ?>> Public: listed in menus, the sitemap and feeds</label>
        <label><input type="radio" name="visibility" value="unlisted"<?= $preview['visibility']['chosen'] === 'unlisted' ? ' checked' : '' ?>> Unlisted: anyone with the link can open it and search engines are asked to skip it. It is not a password.</label>
        <?php if ($preview['visibility']['detected'] !== ''): ?><small class="wysite-muted">The page already asks not to be indexed (<?= A::e($preview['visibility']['detected']) ?>).</small><?php endif; ?>
      </fieldset>
      <?php endif; ?>
      <div><button class="wysite-button" type="submit">Apply</button></div>
    </form>
    <?php endif; ?>
  </section>
  <?php endif; ?>

  <?php if ($adoptions !== []): ?>
  <section class="wysite-panel" aria-labelledby="wg-adopt-done">
    <h3 id="wg-adopt-done">Adopted galleries</h3>
    <div class="wysite-table-wrap">
      <table class="wysite-table">
        <thead><tr><th>Page</th><th>Gallery</th><th>Images</th><th>Adopted</th><th></th></tr></thead>
        <tbody>
        <?php foreach ($adoptions as $record): ?>
          <tr>
            <td><code><?= A::e($record['page']) ?></code></td>
            <td><a href="<?= A::e($ctx->url('edit', ['id' => $record['gallery']])) ?>"><?= A::e($record['gallery']) ?></a></td>
            <td><?= (int) $record['items'] ?></td>
            <td><?= A::e($record['created']) ?></td>
            <td>
              <form method="post" action="<?= A::e($ctx->actionUrl('adopt-undo')) ?>" data-wysite-confirm="Undo this adoption? The page goes back to how it was before and the gallery is deleted.">
                <?= $ctx->csrfField() ?>
                <input type="hidden" name="id" value="<?= A::e($record['id']) ?>">
                <button class="wysite-button wysite-button--ghost" type="submit">Undo</button>
              </form>
            </td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  </section>
  <?php endif; ?>
</main>
