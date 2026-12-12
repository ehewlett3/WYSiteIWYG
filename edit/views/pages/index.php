<?php
declare(strict_types=1);

use function WYSite\h;

/** @var \WYSite\App $app */
/** @var array<string, mixed> $data */
/** @var string $csrfField */
/** @var string $headerActions */

$appUrl = $app->appUrl();
$siteUrl = $app->siteUrl() !== '' ? ($app->siteUrl() . '/') : '/';
$pages = is_array($data['pages'] ?? null) ? $data['pages'] : [];
$counts = is_array($data['counts'] ?? null) ? $data['counts'] : ['all' => 0, 'adopted' => 0, 'standalone' => 0, 'posts' => 0, 'drafts' => 0, 'unlisted' => 0];
$activeTheme = is_array($data['active_theme'] ?? null) ? $data['active_theme'] : null;
$homeExists = !empty($data['home_exists']);
$user = $data['user'] ?? null;
$isAdmin = is_array($user) && !empty($user['is_admin']);

$headerActions = '<button type="button" class="ws-btn" data-ws-open-dialog="ws-create-page-dialog" data-ws-fill-field="kind" data-ws-fill-value="blog-post" data-ws-fill-title="New Blog Post">+ New Post</button>'
    . '<button type="button" class="ws-btn ws-btn--primary" data-ws-open-dialog="ws-create-page-dialog" data-ws-fill-field="kind" data-ws-fill-value="page" data-ws-fill-title="New Page">+ New Page</button>';
?>

<?php if ($pages === []): ?>
  <section class="ws-card ws-stack" style="text-align:center; padding:42px 24px;">
    <h2 style="font-size:20px;">Your site has no pages yet</h2>
    <p class="ws-muted" style="max-width:520px; margin:0 auto;">
      Create your first page or blog post, import an existing website directly into folder URLs, or deploy starter demo pages to explore the visual editor.
    </p>
    <div class="ws-row" style="justify-content:center; margin-top:8px;">
      <button type="button" class="ws-btn ws-btn--primary" data-ws-open-dialog="ws-create-page-dialog" data-ws-fill-field="kind" data-ws-fill-value="home" data-ws-fill-title="Create Homepage">Create Homepage</button>
      <?php if ($isAdmin): ?>
        <a class="ws-btn" href="<?= h($appUrl . '/index.php?action=import') ?>">Import Existing Website</a>
        <form method="post" action="<?= h($appUrl . '/index.php?action=tools-demo-deploy') ?>">
          <?= $csrfField ?>
          <button type="submit" class="ws-btn">Deploy Starter Pages</button>
        </form>
      <?php endif; ?>
    </div>
  </section>
<?php else: ?>
  <section class="ws-card">
    <div class="ws-filters">
      <div class="ws-pill-group" role="tablist" aria-label="Filter pages">
        <button type="button" class="ws-filter-pill is-active" data-ws-page-filter="all">All (<?= (int) $counts['all'] ?>)</button>
        <button type="button" class="ws-filter-pill" data-ws-page-filter="adopted">Adopted (<?= (int) $counts['adopted'] ?>)</button>
        <button type="button" class="ws-filter-pill" data-ws-page-filter="standalone">Standalone (<?= (int) $counts['standalone'] ?>)</button>
        <button type="button" class="ws-filter-pill" data-ws-page-filter="pages">Pages (<?= (int) $counts['pages'] ?>)</button>
        <button type="button" class="ws-filter-pill" data-ws-page-filter="posts">Posts (<?= (int) $counts['posts'] ?>)</button>
        <?php if ((int) $counts['archives'] > 0): ?>
          <button type="button" class="ws-filter-pill" data-ws-page-filter="archives" title="Listing pages kept from the imported site: page/2/, months, categories, authors">Archives (<?= (int) $counts['archives'] ?>)</button>
        <?php endif; ?>
        <button type="button" class="ws-filter-pill" data-ws-page-filter="drafts">Drafts (<?= (int) $counts['drafts'] ?>)</button>
        <?php if ((int) $counts['unlisted'] > 0): ?>
          <button type="button" class="ws-filter-pill" data-ws-page-filter="unlisted">Unlisted (<?= (int) $counts['unlisted'] ?>)</button>
        <?php endif; ?>
        <?php if ((int) ($counts['locked'] ?? 0) > 0): ?>
          <button type="button" class="ws-filter-pill" data-ws-page-filter="locked" title="Pages protected by a layout or full lock">Locked (<?= (int) $counts['locked'] ?>)</button>
        <?php endif; ?>
      </div>
      <div class="ws-row">
        <?php if ($activeTheme !== null): ?>
          <span class="ws-small ws-faint">Theme: <strong><?= h((string) $activeTheme['name']) ?></strong></span>
        <?php endif; ?>
        <input type="search" id="ws-pages-search" class="ws-search-input" placeholder="Search title, URL, or tag…" aria-label="Search pages">
      </div>
    </div>

    <form method="post" action="<?= h($appUrl . '/index.php?action=bulk-pages') ?>" id="ws-bulk-form">
      <?= $csrfField ?>
      <div class="ws-bulk-bar" id="ws-bulk-bar" hidden>
        <strong id="ws-bulk-count">0 selected</strong>
        <div class="ws-row">
          <button type="submit" name="bulk_op" value="publish" class="ws-btn ws-btn--sm">Publish</button>
          <button type="submit" name="bulk_op" value="unpublish" class="ws-btn ws-btn--sm">Unpublish</button>
          <?php if ($isAdmin): ?>
            <button type="submit" name="bulk_op" value="adopt" class="ws-btn ws-btn--sm">Adopt into Theme</button>
            <button type="submit" name="bulk_op" value="detach" class="ws-btn ws-btn--sm">Detach from Theme</button>
          <?php endif; ?>
          <button type="submit" name="bulk_op" value="delete" class="ws-btn ws-btn--sm ws-btn--danger">Delete</button>
        </div>
      </div>

      <div class="ws-table-wrap">
        <table class="ws-table" id="ws-pages-table">
          <thead>
            <tr>
              <th style="width:36px;"><input type="checkbox" id="ws-select-all" aria-label="Select all pages"></th>
              <th>Page</th>
              <th>Type</th>
              <th>Mode</th>
              <th>Status</th>
              <th>Updated</th>
              <th style="text-align:right;">Actions</th>
            </tr>
          </thead>
          <tbody>
            <?php foreach ($pages as $p): ?>
              <?php
                $key = (string) $p['key'];
                $title = (string) $p['title'];
                $url = (string) $p['url'];
                $mode = (string) $p['mode'];
                $kind = (string) $p['kind'];
                $isDraft = !empty($p['is_draft']);
                $isUnlisted = !empty($p['is_unlisted']);
                $publishAt = (string) ($p['publish_at'] ?? '');
                $tagsStr = implode(' ', (array) ($p['tags'] ?? []));
                $searchHay = $title . ' ' . $url . ' ' . $key . ' ' . $tagsStr;
                $liveHref = $siteUrl . ltrim($url, '/');
                $lock = is_array($p['lock'] ?? null) ? $p['lock'] : null;
              ?>
              <tr
                data-page-row="1"
                data-mode="<?= h($mode) ?>"
                data-kind="<?= h($kind) ?>"
                data-archive="<?= ($p['meta']['wp_archive'] ?? '') !== '' ? '1' : '0' ?>"
                data-draft="<?= $isDraft ? '1' : '0' ?>"
                data-unlisted="<?= $isUnlisted ? '1' : '0' ?>"
                data-locked="<?= $lock !== null ? h((string) $lock['level']) : '' ?>"
                data-search="<?= h($searchHay) ?>"
              >
                <td><input type="checkbox" name="paths[]" value="<?= h($key) ?>" aria-label="Select <?= h($title) ?>"></td>
                <td>
                  <div style="font-weight:600;"><?= h($title) ?></div>
                  <div class="ws-mono ws-small ws-faint">
                    /<?= h($url) ?>
                    <?php if ($p['path'] !== $url && $p['path'] !== 'index.html'): ?>
                      <span style="opacity:.65;"> (<?= h((string) $p['path']) ?>)</span>
                    <?php endif; ?>
                  </div>
                </td>
                <td>
                  <span class="ws-badge"><?= h($kind === 'blog-post' ? 'Post' : ($kind === 'home' ? 'Home' : ($kind === 'blog' ? 'Blog' : 'Page'))) ?></span>
                </td>
                <td>
                  <?php if ($mode === 'adopted'): ?>
                    <span class="ws-badge ws-badge--adopted" title="Shares theme &amp; site navigation">Adopted</span>
                  <?php elseif ($mode === 'standalone_marked'): ?>
                    <span class="ws-badge ws-badge--standalone" title="Own layout with WYSITE block markers">Standalone+</span>
                  <?php else: ?>
                    <span class="ws-badge ws-badge--standalone" title="Original HTML edited directly in place">Standalone</span>
                  <?php endif; ?>
                </td>
                <td>
                  <div class="ws-row" style="gap:4px;">
                    <?php if ($isDraft): ?>
                      <span class="ws-badge ws-badge--draft"><?= $publishAt !== '' ? ('Scheduled ' . h($publishAt)) : 'Draft' ?></span>
                    <?php else: ?>
                      <span class="ws-badge ws-badge--pass">Live</span>
                    <?php endif; ?>
                    <?php if ($isUnlisted): ?>
                      <span class="ws-badge ws-badge--unlisted">Unlisted</span>
                    <?php endif; ?>
                    <?php if ($lock !== null): ?>
                      <?php
                        $lockTip = ($lock['level'] === 'full' ? 'Full lock: no changes' : 'Layout lock: no adopt into theme, no import overwrite')
                            . ' (rule for ' . \WYSite\Security\PageLocks::describePath((string) $lock['path']) . ')'
                            . (($lock['note'] ?? '') !== '' ? ': ' . $lock['note'] : '');
                      ?>
                      <a class="ws-badge <?= $lock['level'] === 'full' ? 'ws-badge--fail' : 'ws-badge--warn' ?>" title="<?= h($lockTip) ?>" href="<?= h($appUrl . '/index.php?action=settings&tab=locks&page=' . rawurlencode($key) . '#ws-unlock') ?>">🔒 <?= $lock['level'] === 'full' ? 'Locked' : 'Layout' ?></a>
                    <?php endif; ?>
                  </div>
                </td>
                <td class="ws-small ws-muted" style="white-space:nowrap;">
                  <?= !empty($p['mtime']) ? h(gmdate('Y-m-d', (int) $p['mtime'])) : '—' ?>
                </td>
                <td>
                  <div class="ws-row-actions">
                    <a class="ws-btn ws-btn--sm ws-btn--primary" href="<?= h($appUrl . '/index.php?action=preview&path=' . rawurlencode($key)) ?>">Edit</a>
                    <a class="ws-btn ws-btn--sm" href="<?= h($appUrl . '/index.php?action=page-details&path=' . rawurlencode($key)) ?>">Details</a>
                    <?php if (!$isDraft): ?>
                      <a class="ws-btn ws-btn--sm ws-btn--ghost" href="<?= h($liveHref) ?>" target="_blank" rel="noopener" title="Open live page">↗</a>
                    <?php endif; ?>
                    <?php if ($isAdmin && $mode !== 'adopted' && !$isDraft && $lock === null): ?>
                      <?php $adoptHref = $app->importRetirement()->isRetired()
                          ? $appUrl . '/index.php?action=page-details&path=' . rawurlencode($key)
                          : $appUrl . '/index.php?action=import-adopt&path=' . rawurlencode((string) $p['path']); ?>
                      <a class="ws-btn ws-btn--sm ws-btn--ghost" href="<?= h($adoptHref) ?>" title="Optionally adopt into theme">Adopt</a>
                    <?php endif; ?>
                  </div>
                </td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    </form>
  </section>
<?php endif; ?>

<!-- Create Page / Post Modal -->
<dialog class="ws-dialog" id="ws-create-page-dialog">
  <form method="post" action="<?= h($appUrl . '/index.php?action=create-page') ?>">
    <?= $csrfField ?>
    <div class="ws-dialog__head">
      <h2 data-ws-dialog-title>New Page</h2>
      <button type="button" class="ws-btn ws-btn--ghost ws-btn--sm" data-ws-close-dialog>✕</button>
    </div>
    <div class="ws-dialog__body ws-stack">
      <div class="ws-grid ws-grid--2">
        <label class="ws-field">
          <span>Title</span>
          <input type="text" name="title" id="ws-new-title" required placeholder="About Us">
        </label>
        <label class="ws-field">
          <span>Type</span>
          <select name="kind" id="ws-new-kind">
            <option value="page">Page</option>
            <option value="blog-post">Blog Post</option>
            <?php if (!$homeExists): ?>
              <option value="home">Homepage (index.html)</option>
            <?php endif; ?>
          </select>
        </label>
      </div>

      <label class="ws-field">
        <span>URL Slug <small class="ws-faint">(optional — nested paths like <code>team/bios</code> supported)</small></span>
        <input type="text" name="slug" id="ws-new-slug" placeholder="auto-generated from title">
        <small>Saves to: <code id="ws-url-preview">new-page/index.html</code></small>
      </label>

      <div id="ws-post-fields" class="ws-stack" hidden>
        <div class="ws-grid ws-grid--2">
          <label class="ws-field">
            <span>Publish Date</span>
            <input type="date" name="date" value="<?= h(gmdate('Y-m-d')) ?>">
          </label>
          <label class="ws-field">
            <span>Author</span>
            <input type="text" name="author" value="<?= h(is_array($user) ? (string) $user['username'] : '') ?>">
          </label>
        </div>
        <label class="ws-field">
          <span>Tags</span>
          <input type="text" name="hashtags" placeholder="#news #updates">
        </label>
        <label class="ws-field">
          <span>Excerpt</span>
          <textarea name="excerpt" rows="2" placeholder="Short summary shown in blog listings and RSS feed…"></textarea>
        </label>
      </div>

      <div class="ws-grid ws-grid--2">
        <label class="ws-field">
          <span>Visibility</span>
          <select name="visibility">
            <option value="">Public (listed &amp; indexed)</option>
            <option value="unlisted">Unlisted (direct link only, noindex)</option>
          </select>
        </label>
        <label class="ws-field">
          <span>Schedule Publish (optional UTC)</span>
          <input type="text" name="publish_at" placeholder="YYYY-MM-DD HH:MM">
        </label>
      </div>

      <div class="ws-stack" style="gap:8px;">
        <label class="ws-check">
          <input type="checkbox" name="is_draft" value="1">
          <span>Save as private draft (kept in <code>edit/storage/drafts/</code> until published)</span>
        </label>
        <label class="ws-check">
          <input type="checkbox" name="add_to_menu" value="1">
          <span>Add link to shared site navigation (published pages only)</span>
        </label>
        <label class="ws-check">
          <input type="checkbox" name="open_editor" value="1" checked>
          <span>Open immediately in the visual editor</span>
        </label>
      </div>
    </div>
    <div class="ws-dialog__foot">
      <button type="button" class="ws-btn" data-ws-close-dialog>Cancel</button>
      <button type="submit" class="ws-btn ws-btn--primary">Create</button>
    </div>
  </form>
</dialog>
