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

$showImport = $isAdmin && !$app->importRetirement()->isRetired();
$headerActions = '<button type="button" class="ws-btn ws-btn--primary" data-ws-open-dialog="ws-create-page-dialog" data-ws-fill-field="kind" data-ws-fill-value="page">+ New page</button>';
?>

<?php if ($pages === []): ?>
  <section class="ws-card ws-stack" style="text-align:center; padding:42px 24px;">
    <h2 style="font-size:20px;"><?= $isAdmin ? 'Create your first page' : 'No pages in the site theme yet' ?></h2>
    <p class="ws-muted" style="max-width:520px; margin:0 auto;">
      <?= $isAdmin ? 'Start with a homepage or try the editor with sample content.' : 'Create a page or post, or ask an administrator to bring an existing page into the site theme.' ?>
    </p>
    <div class="ws-row" style="justify-content:center; margin-top:8px;">
      <?php if ($isAdmin): ?>
        <button type="button" class="ws-btn ws-btn--primary" data-ws-open-dialog="ws-create-page-dialog" data-ws-fill-field="kind" data-ws-fill-value="home">Create Homepage</button>
        <?php if ($showImport): ?>
        <a class="ws-btn" href="<?= h($appUrl . '/index.php?action=import') ?>">Import Existing Website</a>
        <?php endif; ?>
        <form method="post" action="<?= h($appUrl . '/index.php?action=tools-demo-deploy') ?>">
          <?= $csrfField ?>
          <button type="submit" class="ws-btn">Deploy Starter Pages</button>
        </form>
      <?php endif; ?>
    </div>
  </section>
<?php else: ?>
  <section class="ws-card ws-pages">
    <div class="ws-pages-heading">
      <h2><?= $isAdmin ? 'Site content' : 'Pages and posts' ?></h2>
      <input type="search" id="ws-pages-search" class="ws-search-input" placeholder="Search title, URL, or tag…" aria-label="Search pages">
    </div>
    <div class="ws-filters">
      <div class="ws-pill-group" role="group" aria-label="Filter pages">
        <button type="button" class="ws-filter-pill is-active" data-ws-page-filter="all">All (<?= (int) $counts['all'] ?>)</button>
        <?php if ($isAdmin && $counts['standalone'] > 0 && $counts['adopted'] > 0): ?>
        <button type="button" class="ws-filter-pill" data-ws-page-filter="adopted">Adopted (<?= (int) $counts['adopted'] ?>)</button>
        <button type="button" class="ws-filter-pill" data-ws-page-filter="standalone">Standalone (<?= (int) $counts['standalone'] ?>)</button>
        <?php endif; ?>
        <?php if ($counts['posts'] > 0): ?>
        <button type="button" class="ws-filter-pill" data-ws-page-filter="pages">Pages (<?= (int) $counts['pages'] ?>)</button>
        <button type="button" class="ws-filter-pill" data-ws-page-filter="posts">Posts (<?= (int) $counts['posts'] ?>)</button>
        <?php endif; ?>
        <?php if ((int) $counts['archives'] > 0): ?>
          <button type="button" class="ws-filter-pill" data-ws-page-filter="archives" title="Listing pages kept from the imported site: page/2/, months, categories, authors">Archives (<?= (int) $counts['archives'] ?>)</button>
        <?php endif; ?>
        <?php if ($counts['drafts'] > 0): ?>
        <button type="button" class="ws-filter-pill" data-ws-page-filter="drafts">Drafts (<?= (int) $counts['drafts'] ?>)</button>
        <?php endif; ?>
        <?php if ((int) $counts['unlisted'] > 0): ?>
          <button type="button" class="ws-filter-pill" data-ws-page-filter="unlisted">Unlisted (<?= (int) $counts['unlisted'] ?>)</button>
        <?php endif; ?>
        <?php if ((int) ($counts['locked'] ?? 0) > 0): ?>
          <button type="button" class="ws-filter-pill" data-ws-page-filter="locked" title="Pages protected by a layout or full lock">Locked (<?= (int) $counts['locked'] ?>)</button>
        <?php endif; ?>
      </div>
      <?php if ($isAdmin && $activeTheme !== null): ?>
        <span class="ws-small ws-faint">Theme · <?= h((string) $activeTheme['name']) ?></span>
      <?php endif; ?>
    </div>

    <?php if ($isAdmin): ?>
    <form method="post" action="<?= h($appUrl . '/index.php?action=bulk-pages') ?>" id="ws-bulk-form">
      <?= $csrfField ?>
      <div class="ws-bulk-bar" id="ws-bulk-bar" hidden>
        <strong id="ws-bulk-count">0 selected</strong>
        <div class="ws-row">
          <button type="submit" name="bulk_op" value="publish" class="ws-btn ws-btn--sm">Publish</button>
          <button type="submit" name="bulk_op" value="unpublish" class="ws-btn ws-btn--sm">Unpublish</button>
          <?php if ($showImport): ?>
            <button type="submit" name="bulk_op" value="adopt" class="ws-btn ws-btn--sm">Adopt into Theme</button>
          <?php endif; ?>
          <button type="submit" name="bulk_op" value="detach" class="ws-btn ws-btn--sm">Detach from Theme</button>
          <button type="submit" name="bulk_op" value="delete" data-ws-confirm="Delete the selected pages? Each will have a revision saved first." class="ws-btn ws-btn--sm ws-btn--danger">Delete</button>
        </div>
      </div>

    <?php endif; ?>
      <div class="ws-table-wrap">
        <table class="ws-table" id="ws-pages-table">
          <thead>
            <tr>
              <?php if ($isAdmin): ?><th style="width:36px;"><input type="checkbox" id="ws-select-all" aria-label="Select all pages"></th><?php endif; ?>
              <th>Page</th>
              <th>Type</th>
              <?php if ($isAdmin): ?><th>Mode</th><?php endif; ?>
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
              <?php if ($isAdmin): ?><td><input type="checkbox" name="paths[]" value="<?= h($key) ?>" aria-label="Select <?= h($title) ?>"></td><?php endif; ?>
                <td>
                  <a class="ws-page-title" href="<?= h($appUrl . '/index.php?action=preview&path=' . rawurlencode($key)) ?>"><?= h($title) ?></a>
                  <div class="ws-mono ws-small ws-faint">
                    /<?= h($url) ?>
                  </div>
                </td>
                <td>
                  <span class="ws-badge"><?= h($kind === 'blog-post' ? 'Post' : ($kind === 'home' ? 'Home' : ($kind === 'blog' ? 'Blog' : 'Page'))) ?></span>
                </td>
                <?php if ($isAdmin): ?>
                <td>
                  <?php if ($mode === 'adopted'): ?>
                    <span class="ws-badge ws-badge--adopted" title="Shares theme &amp; site navigation">Adopted</span>
                  <?php elseif ($mode === 'standalone_marked'): ?>
                    <span class="ws-badge ws-badge--standalone" title="Own layout with WYSITE block markers">Standalone+</span>
                  <?php else: ?>
                    <span class="ws-badge ws-badge--standalone" title="Original HTML edited directly in place">Standalone</span>
                  <?php endif; ?>
                </td>
                <?php endif; ?>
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
                    <a class="ws-btn ws-btn--sm" href="<?= h($appUrl . '/index.php?action=preview&path=' . rawurlencode($key)) ?>"><?= ($lock['level'] ?? '') === 'full' ? 'Preview' : 'Edit' ?></a>
                    <a class="ws-btn ws-btn--sm ws-btn--ghost" href="<?= h($appUrl . '/index.php?action=page-details&path=' . rawurlencode($key)) ?>">Details</a>
                    <?php if (!$isDraft): ?>
                      <a class="ws-btn ws-btn--sm ws-btn--ghost" href="<?= h($liveHref) ?>" target="_blank" rel="noopener" title="Open live page">↗</a>
                    <?php endif; ?>
                    <?php if ($showImport && $mode !== 'adopted' && !$isDraft && $lock === null): ?>
                      <a class="ws-btn ws-btn--sm ws-btn--ghost" href="<?= h($appUrl . '/index.php?action=import-adopt&path=' . rawurlencode((string) $p['path'])) ?>">Adopt</a>
                    <?php endif; ?>
                  </div>
                </td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
      <p id="ws-no-matches" class="ws-muted" role="status" hidden>No matches. Try a different search or filter.</p>
    <?php if ($isAdmin): ?></form><?php endif; ?>
  </section>
<?php endif; ?>

<!-- Create Page / Post Modal -->
<dialog class="ws-dialog" id="ws-create-page-dialog">
  <form method="post" action="<?= h($appUrl . '/index.php?action=create-page') ?>">
    <?= $csrfField ?>
    <div class="ws-dialog__head">
      <h2 data-ws-dialog-title>New Page</h2>
      <button type="button" class="ws-btn ws-btn--ghost ws-btn--sm" data-ws-close-dialog aria-label="Close">✕</button>
    </div>
    <div class="ws-dialog__body ws-stack">
      <div class="ws-grid ws-grid--2">
        <label class="ws-field">
          <span>Title</span>
          <input type="text" name="title" id="ws-new-title" autofocus required placeholder="About Us">
        </label>
        <label class="ws-field">
          <span>Type</span>
          <select name="kind" id="ws-new-kind">
            <option value="page">Page</option>
            <option value="blog-post">Blog Post</option>
            <?php if ($isAdmin && !$homeExists): ?>
              <option value="home">Homepage (index.html)</option>
            <?php endif; ?>
          </select>
        </label>
      </div>

      <label class="ws-field">
        <span>URL Slug <small class="ws-faint">(optional — nested paths like <code>team/bios</code> supported)</small></span>
        <input type="text" name="slug" id="ws-new-slug" placeholder="auto-generated from title">
        <small>Saves to: <code id="ws-url-preview" data-style="<?= h($data['url_style']) ?>" data-pattern="<?= h($data['permalink_pattern']) ?>">new-page/index.html</code></small>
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

      <label class="ws-check">
        <input type="checkbox" name="is_draft" value="1" checked>
        <span>Start as a private draft. Publish from Details when ready.</span>
      </label>
      <details class="ws-options">
        <summary>Publishing options</summary>
      <div class="ws-grid ws-grid--2">
        <label class="ws-field">
          <span>Visibility</span>
          <select name="visibility">
            <option value="">Public (listed &amp; indexed)</option>
            <option value="unlisted">Unlisted (direct link only, noindex)</option>
          </select>
        </label>
        <label class="ws-field">
          <span>Schedule draft (UTC)</span>
          <input type="text" name="publish_at" placeholder="YYYY-MM-DD HH:MM">
        </label>
      </div>

      <div class="ws-stack" style="gap:8px;">
        <?php if ($isAdmin): ?>
        <label class="ws-check">
          <input type="checkbox" name="add_to_menu" value="1">
          <span>Add to shared menu (public pages published now)</span>
        </label>
        <?php endif; ?>
        <label class="ws-check">
          <input type="checkbox" name="open_editor" value="1" checked>
          <span>Open immediately in the visual editor</span>
        </label>
      </div>
      </details>
    </div>
    <div class="ws-dialog__foot">
      <button type="button" class="ws-btn" data-ws-close-dialog>Cancel</button>
      <button type="submit" class="ws-btn ws-btn--primary">Create</button>
    </div>
  </form>
</dialog>
