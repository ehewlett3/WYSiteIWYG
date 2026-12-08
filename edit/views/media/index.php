<?php
declare(strict_types=1);

use function WYSite\h;

/** @var \WYSite\App $app */
/** @var array<string, mixed> $data */
/** @var string $csrfField */

$appUrl = $app->appUrl();
$siteUrl = $app->siteUrl() !== '' ? ($app->siteUrl() . '/') : '/';
$media = is_array($data['media'] ?? null) ? $data['media'] : [];
$unusedCount = (int) ($data['unused_count'] ?? 0);
$lastTrashId = trim((string) ($data['last_trash_id'] ?? ''));
$user = $data['user'] ?? null;
$isAdmin = is_array($user) && !empty($user['is_admin']);
?>

<?php if ($lastTrashId !== '' && $isAdmin): ?>
  <div class="ws-flash ws-flash--warning">
    <span>Moved files to recoverable trash (<code><?= h($lastTrashId) ?></code>).</span>
    <form method="post" action="<?= h($appUrl . '/index.php?action=media-restore-trash') ?>">
      <?= $csrfField ?>
      <input type="hidden" name="trash_id" value="<?= h($lastTrashId) ?>">
      <button type="submit" class="ws-btn ws-btn--sm">Undo / Restore</button>
    </form>
  </div>
<?php endif; ?>

<section class="ws-card">
  <div class="ws-row ws-row--between">
    <form method="post" action="<?= h($appUrl . '/index.php?action=media-upload') ?>" enctype="multipart/form-data" class="ws-row">
      <?= $csrfField ?>
      <input type="file" name="image" accept="image/*,.svg,.webp,.avif" required style="width:auto;">
      <button type="submit" class="ws-btn ws-btn--primary">Upload Image</button>
    </form>

    <?php if ($isAdmin && $media !== []): ?>
      <div class="ws-row">
        <form method="post" action="<?= h($appUrl . '/index.php?action=media-dedupe') ?>" data-ws-confirm="Deduplicate exact duplicate media files by SHA-256 hash and rewrite page references?">
          <?= $csrfField ?>
          <button type="submit" class="ws-btn ws-btn--sm">Deduplicate Exact Copies</button>
        </form>
        <?php if ($unusedCount > 0): ?>
          <form method="post" action="<?= h($appUrl . '/index.php?action=media-trash') ?>" data-ws-confirm="Move <?= $unusedCount ?> unused file(s) to recoverable trash?">
            <?= $csrfField ?>
            <input type="hidden" name="mode" value="unused">
            <button type="submit" class="ws-btn ws-btn--sm ws-btn--danger-outline">Clean Unused (<?= $unusedCount ?>)</button>
          </form>
        <?php endif; ?>
      </div>
    <?php endif; ?>
  </div>
</section>

<?php if ($media === []): ?>
  <section class="ws-card" style="text-align:center; padding:36px 20px;">
    <p class="ws-muted" style="margin:0;">No media files yet. Upload an image above or insert images directly while editing any page.</p>
  </section>
<?php else: ?>
  <section class="ws-media-grid">
    <?php foreach ($media as $m): ?>
      <?php
        $rel = (string) $m['path'];
        $usedBy = is_array($m['used_by'] ?? null) ? $m['used_by'] : [];
        $usedCount = count($usedBy);
        $href = $siteUrl . ltrim($rel, '/');
      ?>
      <article class="ws-media-card">
        <a class="ws-media-card__thumb" href="<?= h($href) ?>" target="_blank" rel="noopener">
          <?php if (!empty($m['is_image'])): ?>
            <img src="<?= h($href) ?>" alt="<?= h((string) $m['name']) ?>" loading="lazy">
          <?php else: ?>
            <span class="ws-mono ws-faint">.<?= h((string) ($m['ext'] ?? 'file')) ?></span>
          <?php endif; ?>
        </a>
        <div class="ws-media-card__body">
          <div class="ws-media-card__name" title="<?= h($rel) ?>"><?= h((string) $m['name']) ?></div>
          <div class="ws-row ws-row--between">
            <span class="ws-faint"><?= h(number_format(((int) ($m['size'] ?? 0)) / 1024, 1) . ' KB') ?></span>
            <?php if ($usedCount > 0): ?>
              <span class="ws-badge ws-badge--pass" title="<?= h(implode(', ', array_slice($usedBy, 0, 5))) ?>">Used (<?= $usedCount ?>)</span>
            <?php else: ?>
              <span class="ws-badge">Unused</span>
            <?php endif; ?>
          </div>
          <div class="ws-row" style="margin-top:4px;">
            <button type="button" class="ws-btn ws-btn--sm" style="flex:1;" data-ws-copy="<?= h('/' . ltrim($rel, '/')) ?>">Copy Path</button>
            <?php if ($isAdmin): ?>
              <form method="post" action="<?= h($appUrl . '/index.php?action=media-trash') ?>" data-ws-confirm="Move <?= h((string) $m['name']) ?> to recoverable trash?">
                <?= $csrfField ?>
                <input type="hidden" name="mode" value="single">
                <input type="hidden" name="path" value="<?= h($rel) ?>">
                <button type="submit" class="ws-btn ws-btn--sm ws-btn--danger-outline" title="Move to trash">Trash</button>
              </form>
            <?php endif; ?>
          </div>
        </div>
      </article>
    <?php endforeach; ?>
  </section>
<?php endif; ?>
