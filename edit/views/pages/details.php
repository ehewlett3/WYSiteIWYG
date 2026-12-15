<?php
declare(strict_types=1);

use function WYSite\h;

/** @var \WYSite\App $app */
/** @var array<string, mixed> $data */
/** @var string $csrfField */
/** @var string $headerActions */

$appUrl = $app->appUrl();
$siteUrl = $app->siteUrl() !== '' ? ($app->siteUrl() . '/') : '/';
$page = (array) ($data['page'] ?? []);
$revisions = is_array($data['revisions'] ?? null) ? $data['revisions'] : [];
$user = $data['user'] ?? null;
$isAdmin = is_array($user) && !empty($user['is_admin']);

$key = (string) ($page['key'] ?? '');
$relPath = (string) ($page['path'] ?? '');
$url = (string) ($page['url'] ?? '');
$mode = (string) ($page['mode'] ?? 'standalone');
$kind = (string) ($page['kind'] ?? 'page');
$isDraft = !empty($page['is_draft']);
$meta = is_array($page['meta'] ?? null) ? $page['meta'] : [];
$lock = is_array($data['lock'] ?? null) ? $data['lock'] : null;
$fullLock = $lock !== null && $lock['level'] === 'full';
$unlockUrl = $appUrl . '/index.php?action=settings&tab=locks&page=' . rawurlencode($key) . '#ws-unlock';

$headerActions = '<a class="ws-btn" href="' . h($appUrl . '/index.php?action=pages') . '">← All Pages</a>'
    . '<a class="ws-btn ws-btn--primary" href="' . h($appUrl . '/index.php?action=preview&path=' . rawurlencode($key)) . '">Open Visual Editor</a>';
?>

<?php if ($lock !== null): ?>
  <div class="ws-flash <?= $fullLock ? 'ws-flash--error' : 'ws-flash--warning' ?>" role="status" style="margin-bottom:16px;">
    🔒 <?= $fullLock ? '<strong>Full lock:</strong> this page can\'t be changed.' : '<strong>Layout lock:</strong> this page can be edited in place, but not adopted into the theme or overwritten by an import.' ?>
    Rule for <?= h(\WYSite\Security\PageLocks::describePath((string) $lock['path'])) ?><?= ($lock['note'] ?? '') !== '' ? ': “' . h((string) $lock['note']) . '”' : '' ?>.
    <a href="<?= h($unlockUrl) ?>"><?= $isAdmin ? 'Unlock…' : 'Details' ?></a>
  </div>
<?php endif; ?>

<div class="ws-grid ws-grid--2" style="align-items:start;">
  <!-- Metadata & Publishing Settings -->
  <section class="ws-card">
    <div class="ws-card__head">
      <h2>Page Details</h2>
      <div class="ws-row">
        <span class="ws-badge <?= $mode === 'adopted' ? 'ws-badge--adopted' : 'ws-badge--standalone' ?>"><?= h($mode === 'adopted' ? 'Theme-Adopted' : 'Standalone') ?></span>
        <?php if ($isDraft): ?>
          <span class="ws-badge ws-badge--draft">Private Draft</span>
        <?php else: ?>
          <a class="ws-btn ws-btn--sm" href="<?= h($siteUrl . ltrim($url, '/')) ?>" target="_blank" rel="noopener">View Live ↗</a>
        <?php endif; ?>
      </div>
    </div>

    <form method="post" action="<?= h($appUrl . '/index.php?action=save-metadata') ?>" class="ws-stack">
      <?= $csrfField ?>
      <input type="hidden" name="path" value="<?= h($key) ?>">

      <label class="ws-field">
        <span>Title</span>
        <input type="text" name="title" value="<?= h((string) ($page['title'] ?? '')) ?>" required>
      </label>

      <div class="ws-grid ws-grid--2">
        <label class="ws-field">
          <span>Page Kind</span>
          <select name="kind" <?= $isAdmin ? '' : 'disabled' ?>>
            <option value="page" <?= $kind === 'page' ? 'selected' : '' ?>>Page</option>
            <option value="blog-post" <?= $kind === 'blog-post' ? 'selected' : '' ?>>Blog Post</option>
            <option value="home" <?= $kind === 'home' ? 'selected' : '' ?>>Home</option>
            <option value="blog" <?= $kind === 'blog' ? 'selected' : '' ?>>Blog Index</option>
          </select>
        </label>
        <label class="ws-field">
          <span>Date</span>
          <input type="date" name="date" value="<?= h((string) ($page['date'] ?? '')) ?>">
        </label>
      </div>

      <div class="ws-grid ws-grid--2">
        <label class="ws-field">
          <span>Author</span>
          <input type="text" name="author" value="<?= h((string) ($page['author'] ?? '')) ?>">
        </label>
        <label class="ws-field">
          <span>Featured Image (path or URL)</span>
          <input type="text" name="image" value="<?= h((string) ($page['image'] ?? '')) ?>" placeholder="assets/uploads/…">
        </label>
      </div>

      <label class="ws-field">
        <span>Tags</span>
        <input type="text" name="hashtags" value="<?= h((string) ($page['hashtags'] ?? '')) ?>" placeholder="#news #stories">
      </label>

      <label class="ws-field">
        <span>Excerpt</span>
        <textarea name="excerpt" rows="3"><?= h((string) ($page['excerpt'] ?? '')) ?></textarea>
      </label>

      <div class="ws-grid ws-grid--2">
        <label class="ws-field">
          <span>Visibility</span>
          <select name="visibility" <?= $isAdmin ? '' : 'disabled' ?>>
            <option value="" <?= empty($page['is_unlisted']) ? 'selected' : '' ?>>Public</option>
            <option value="unlisted" <?= !empty($page['is_unlisted']) ? 'selected' : '' ?>>Unlisted (noindex, excluded from feeds/sitemap)</option>
          </select>
          <small>Unlisted hides a page from listings and search engines, but anyone with the direct URL can still view it.</small>
        </label>
        <label class="ws-field">
          <span>Scheduled Publish (UTC)</span>
          <input type="text" name="publish_at" value="<?= h((string) ($page['publish_at'] ?? '')) ?>" placeholder="YYYY-MM-DD HH:MM">
        </label>
      </div>

      <?php if ($isAdmin): ?>
      <label class="ws-check">
        <input type="checkbox" name="exclude_template" value="1" <?= !empty($page['exclude_template']) ? 'checked' : '' ?>>
        <span>Keep own layout (<code>exclude_template</code> — theme rebuilds will not overwrite this page's HTML shell)</span>
      </label>

        <label class="ws-field">
          <span>Admin-Only Raw HTML Blocks <small class="ws-faint">(comma-separated block names)</small></span>
          <input type="text" name="admin_blocks" value="<?= h((string) ($meta['admin_blocks'] ?? '')) ?>" placeholder="e.g. embed-widget">
        </label>
      <?php endif; ?>

      <div class="ws-row">
        <button type="submit" class="ws-btn ws-btn--primary">Save Details</button>
      </div>
    </form>
  </section>

  <!-- Right Column: Publishing, Theme Adoption, Move, Duplicate, Delete -->
  <div class="ws-stack">
    <section class="ws-card ws-stack">
      <h2>Publishing</h2>
      <div class="ws-small ws-muted">
        File: <code class="ws-mono"><?= h($relPath) ?></code> &nbsp;·&nbsp; Public URL: <code class="ws-mono">/<?= h($url) ?></code>
      </div>

      <div class="ws-row">
        <?php if ($isDraft): ?>
          <form method="post" action="<?= h($appUrl . '/index.php?action=publish-draft') ?>">
            <?= $csrfField ?>
            <input type="hidden" name="path" value="<?= h($key) ?>">
            <button type="submit" class="ws-btn ws-btn--primary">Publish Live Now</button>
          </form>
        <?php elseif ($isAdmin): ?>
          <form method="post" action="<?= h($appUrl . '/index.php?action=unpublish-page') ?>" data-ws-confirm="Move this live page back to private drafts? Its public URL will stop serving until republished.">
            <?= $csrfField ?>
            <input type="hidden" name="path" value="<?= h($key) ?>">
            <button type="submit" class="ws-btn">Unpublish to Draft</button>
          </form>
        <?php endif; ?>

        <?php if ($isAdmin && !$isDraft): ?>
          <?php if ($mode === 'adopted'): ?>
            <form method="post" action="<?= h($appUrl . '/index.php?action=detach-page') ?>" data-ws-confirm="Detach this page from your active theme? Future theme switches and nav rebuilds will leave it untouched.">
              <?= $csrfField ?>
              <input type="hidden" name="path" value="<?= h($key) ?>">
              <button type="submit" class="ws-btn">Detach from Theme</button>
            </form>
          <?php else: ?>
            <form method="post" action="<?= h($appUrl . '/index.php?action=adopt-page') ?>">
              <?= $csrfField ?>
              <input type="hidden" name="path" value="<?= h($key) ?>">
              <input type="hidden" name="mode" value="theme">
              <input type="hidden" name="back" value="details">
              <button type="submit" class="ws-btn" <?= $lock !== null ? 'disabled title="' . h('Blocked by the ' . $lock['level'] . ' lock (rule for ' . \WYSite\Security\PageLocks::describePath((string) $lock['path']) . ')') . '"' : '' ?>>Adopt into Active Theme</button>
            </form>
            <form method="post" action="<?= h($appUrl . '/index.php?action=adopt-page') ?>">
              <?= $csrfField ?>
              <input type="hidden" name="path" value="<?= h($key) ?>">
              <input type="hidden" name="mode" value="in_place">
              <input type="hidden" name="back" value="details">
              <button type="submit" class="ws-btn">Add Block Markers In Place</button>
            </form>
          <?php endif; ?>
        <?php endif; ?>
      </div>
    </section>

    <?php if ($isAdmin): ?>
    <section class="ws-card ws-stack">
      <h2>Move or Duplicate</h2>
      <form method="post" action="<?= h($appUrl . '/index.php?action=move-page') ?>" class="ws-row">
        <?= $csrfField ?>
        <input type="hidden" name="path" value="<?= h($key) ?>">
        <input type="text" name="new_slug" placeholder="new-folder/slug" style="flex:1;" required>
        <button type="submit" class="ws-btn">Move &amp; Redirect</button>
      </form>
      <p class="ws-small ws-faint" style="margin:0;">Moving a live page leaves an automatic redirect stub at the old URL.</p>

      <hr class="ws-divider" style="margin:6px 0;">

      <form method="post" action="<?= h($appUrl . '/index.php?action=duplicate-page') ?>" class="ws-row">
        <?= $csrfField ?>
        <input type="hidden" name="path" value="<?= h($key) ?>">
        <input type="text" name="new_slug" placeholder="copy-slug" style="flex:1;" required>
        <button type="submit" class="ws-btn">Duplicate Page</button>
      </form>
    </section>

    <section class="ws-card ws-card--danger">
      <div class="ws-row ws-row--between">
        <div>
          <h3 style="color:var(--danger); margin:0 0 4px;">Delete Page</h3>
          <p class="ws-small ws-muted" style="margin:0;">A revision snapshot is saved before deletion.</p>
        </div>
        <form method="post" action="<?= h($appUrl . '/index.php?action=delete-page') ?>" data-ws-confirm="Delete this page? A revision snapshot will be kept in edit/storage/revisions/.">
          <?= $csrfField ?>
          <input type="hidden" name="path" value="<?= h($key) ?>">
          <button type="submit" class="ws-btn ws-btn--danger">Delete Page</button>
        </form>
      </div>
    </section>
    <?php endif; ?>
  </div>
</div>

<?php if ($isAdmin): ?>
<!-- Revision History -->
<section class="ws-card">
  <div class="ws-card__head">
    <h2>Revision History</h2>
    <span class="ws-small ws-muted"><?= count($revisions) ?> saved snapshot(s)</span>
  </div>
  <?php if ($revisions === []): ?>
    <p class="ws-muted ws-small" style="margin:0;">No prior revisions yet. Every save automatically keeps a snapshot here.</p>
  <?php else: ?>
    <div class="ws-table-wrap">
      <table class="ws-table">
        <thead>
          <tr>
            <th>Saved At (UTC)</th>
            <th>Revision ID</th>
            <th>Size</th>
            <th style="text-align:right;">Actions</th>
          </tr>
        </thead>
        <tbody>
          <?php foreach ($revisions as $rev): ?>
            <tr>
              <td><?= h((string) $rev['created_at']) ?></td>
              <td class="ws-mono ws-small"><?= h((string) $rev['id']) ?></td>
              <td class="ws-small ws-muted"><?= h(number_format(((int) $rev['size']) / 1024, 1) . ' KB') ?></td>
              <td>
                <div class="ws-row-actions">
                  <a class="ws-btn ws-btn--sm" href="<?= h($appUrl . '/index.php?action=revision-diff&path=' . rawurlencode($key) . '&rev=' . rawurlencode((string) $rev['id'])) ?>">View Diff</a>
                  <form method="post" action="<?= h($appUrl . '/index.php?action=revision-restore') ?>" data-ws-confirm="Restore revision <?= h((string) $rev['id']) ?>? Current contents will be backed up as a new revision first.">
                    <?= $csrfField ?>
                    <input type="hidden" name="path" value="<?= h($key) ?>">
                    <input type="hidden" name="rev" value="<?= h((string) $rev['id']) ?>">
                    <button type="submit" class="ws-btn ws-btn--sm">Restore</button>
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
<?php endif; ?>
