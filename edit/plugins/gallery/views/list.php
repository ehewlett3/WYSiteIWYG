<?php
defined('WYSITE_APP') || exit;

use WYSiteIWYG\PluginGallery\GalleryAdmin as A;

/** @var \WYSiteIWYG\Plugins\PluginContext $ctx */
/** @var array<string, array{gallery:?array<string,mixed>, error:string}> $entries */
/** @var array<string, int> $uses */
/** @var bool $gd */
?>
<main class="wysite-dashboard wg-admin">
  <section class="wysite-panel">
    <div class="wysite-panel__heading">
      <div>
        <p class="wysite-kicker">Gallery</p>
        <h2>Galleries</h2>
      </div>
    </div>
    <p class="wysite-muted">A gallery is a set of images shown in a masonry layout, with an optional full-screen viewer. Create one here, then put it on a page with <strong>Insert &rarr; Gallery</strong> in the editor.</p>
    <?php if (!$gd): ?>
      <p class="wysite-flash wysite-flash--info" role="note">The PHP GD extension is not installed, so smaller image sizes cannot be generated. Galleries still work; visitors just download the original image for each thumbnail.</p>
    <?php endif; ?>
    <form method="post" action="<?= A::e($ctx->actionUrl('create')) ?>" class="wysite-form wg-admin__create">
      <?= $ctx->csrfField() ?>
      <label><span>New gallery name</span><input type="text" name="title" required maxlength="200" placeholder="Portfolio"></label>
      <div><button class="wysite-button" type="submit">Create gallery</button></div>
    </form>
  </section>

  <?php if ($ctx->isAdmin()): ?>
  <section class="wysite-panel">
    <h3>Adopt a gallery from an existing page</h3>
    <p class="wysite-muted">Already have a page with a gallery of images, such as a migrated portfolio? Turn it into a managed gallery without changing how the page looks. You see exactly what changes before anything is written, and you can undo it.</p>
    <p><a class="wysite-button" href="<?= A::e($ctx->url('adopt')) ?>">Adopt a gallery from an existing page</a></p>
  </section>
  <?php endif; ?>

  <section class="wysite-panel">
    <?php if ($entries === []): ?>
      <p class="wysite-muted">No galleries yet.</p>
    <?php else: ?>
      <div class="wysite-table-wrap">
        <table class="wysite-table">
          <thead><tr><th>Name</th><th>Images</th><th>Pages</th><th></th></tr></thead>
          <tbody>
          <?php foreach ($entries as $id => $entry): ?>
            <tr>
              <td>
                <a href="<?= A::e($ctx->url('edit', ['id' => $id])) ?>"><?= A::e($entry['gallery']['title'] ?? $id) ?></a>
                <span class="wysite-muted"><code><?= A::e($id) ?></code></span>
                <?php if ($entry['error'] !== ''): ?><span class="wg-admin__error" role="alert"><?= A::e($entry['error']) ?> Pages keep their last good version until it is fixed.</span><?php endif; ?>
              </td>
              <td><?= $entry['gallery'] !== null ? count($entry['gallery']['items']) : '&ndash;' ?></td>
              <td><?= (int) ($uses[$id] ?? 0) ?></td>
              <td class="wg-admin__row-actions">
                <a class="wysite-button wysite-button--ghost" href="<?= A::e($ctx->url('edit', ['id' => $id])) ?>">Edit</a>
                <form method="post" action="<?= A::e($ctx->actionUrl('delete')) ?>" data-wysite-confirm="Delete the gallery &quot;<?= A::e($entry['gallery']['title'] ?? $id) ?>&quot;? Its images stay in the media library.">
                  <?= $ctx->csrfField() ?>
                  <input type="hidden" name="id" value="<?= A::e($id) ?>">
                  <button class="wysite-button wysite-button--ghost" type="submit"<?= ($uses[$id] ?? 0) > 0 ? ' disabled title="Pages still show this gallery. Remove it from them first."' : '' ?>>Delete</button>
                </form>
              </td>
            </tr>
          <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    <?php endif; ?>
  </section>
</main>
