<?php
declare(strict_types=1);

use function WYSite\h;

/** @var \WYSite\App $app */
/** @var array<string, mixed> $data */
/** @var string $csrfField */

$appUrl = $app->appUrl();
$tab = (string) ($data['tab'] ?? 'site');
$user = $data['user'] ?? null;
$isAdmin = is_array($user) && !empty($user['is_admin']);
$s = is_array($data['settings'] ?? null) ? $data['settings'] : [];
?>

<?php if ($isAdmin || $tab === 'locks'): ?>
<nav class="ws-tabs" aria-label="Settings sections">
  <?php if ($isAdmin): ?>
    <a class="ws-tab <?= $tab === 'site' ? 'is-active' : '' ?>" href="<?= h($appUrl . '/index.php?action=settings&tab=site') ?>">Site</a>
    <a class="ws-tab <?= $tab === 'nav' ? 'is-active' : '' ?>" href="<?= h($appUrl . '/index.php?action=settings&tab=nav') ?>">Navigation</a>
    <a class="ws-tab <?= $tab === 'users' ? 'is-active' : '' ?>" href="<?= h($appUrl . '/index.php?action=settings&tab=users') ?>">Users</a>
    <a class="ws-tab <?= $tab === 'ai' ? 'is-active' : '' ?>" href="<?= h($appUrl . '/index.php?action=settings&tab=ai') ?>">AI</a>
    <a class="ws-tab <?= $tab === 'plugins' ? 'is-active' : '' ?>" href="<?= h($appUrl . '/index.php?action=settings&tab=plugins') ?>">Plugins</a>
    <a class="ws-tab <?= $tab === 'areas' ? 'is-active' : '' ?>" href="<?= h($appUrl . '/index.php?action=settings&tab=areas') ?>">Member areas</a>
    <a class="ws-tab <?= $tab === 'system' ? 'is-active' : '' ?>" href="<?= h($appUrl . '/index.php?action=settings&tab=system') ?>">System</a>
  <?php endif; ?>
  <a class="ws-tab <?= $tab === 'locks' ? 'is-active' : '' ?>" href="<?= h($appUrl . '/index.php?action=settings&tab=locks') ?>">Locks</a>
  <a class="ws-tab <?= $tab === 'account' ? 'is-active' : '' ?>" href="<?= h($appUrl . '/index.php?action=settings&tab=account') ?>">My Account</a>
</nav>
<?php endif; ?>

<?php if ($tab === 'site' && $isAdmin): ?>
  <?= $app->view()->renderPartial('partials/job-monitor', ['active_job_id' => (string) ($data['active_job_id'] ?? '')]) ?>
  <section class="ws-card">
    <form method="post" action="<?= h($appUrl . '/index.php?action=settings-save-site') ?>" class="ws-stack">
      <?= $csrfField ?>
      <h2>Site Identity &amp; Publishing</h2>

      <div class="ws-grid ws-grid--2">
        <label class="ws-field">
          <span>Site Name</span>
          <input type="text" name="site_name" value="<?= h((string) ($s['site_name'] ?? 'My Site')) ?>" required>
        </label>
        <label class="ws-field">
          <span>Tagline</span>
          <input type="text" name="tagline" value="<?= h((string) ($s['tagline'] ?? '')) ?>">
        </label>
      </div>

      <div class="ws-grid ws-grid--3">
        <label class="ws-field">
          <span>Public Canonical URL</span>
          <input type="url" name="public_url" value="<?= h((string) ($s['public_url'] ?? '')) ?>" placeholder="https://example.org">
          <small>Used for RSS feeds, OpenGraph links, and sitemap.xml.</small>
        </label>
        <label class="ws-field">
          <span>Language Code</span>
          <input type="text" name="language" value="<?= h((string) ($s['language'] ?? 'en')) ?>" placeholder="en">
        </label>
        <label class="ws-field">
          <span>Blog Posts Per Page</span>
          <input type="number" name="posts_per_page" value="<?= (int) ($s['posts_per_page'] ?? 10) ?>" min="1" max="100">
        </label>
      </div>

      <div class="ws-grid ws-grid--2">
        <label class="ws-field">
          <span>Logo Path / URL</span>
          <input type="text" name="logo" value="<?= h((string) ($s['logo'] ?? '')) ?>" placeholder="assets/uploads/logo.png">
        </label>
        <label class="ws-field">
          <span>Favicon Path / URL</span>
          <input type="text" name="favicon" value="<?= h((string) ($s['favicon'] ?? '')) ?>" placeholder="assets/uploads/favicon.png">
        </label>
      </div>

      <div class="ws-grid ws-grid--2">
        <label class="ws-field">
          <span>Blog Post Permalink Pattern</span>
          <?php $pp = (string) ($s['permalink_pattern'] ?? '{slug}'); ?>
          <select name="permalink_pattern">
            <option value="{slug}" <?= $pp === '{slug}' ? 'selected' : '' ?>>/{slug}/ (clean folder URL)</option>
            <option value="{year}/{month}/{slug}" <?= $pp === '{year}/{month}/{slug}' ? 'selected' : '' ?>>/{year}/{month}/{slug}/ (WordPress-style)</option>
            <option value="{year}/{month}/{day}/{slug}" <?= $pp === '{year}/{month}/{day}/{slug}' ? 'selected' : '' ?>>/{year}/{month}/{day}/{slug}/</option>
            <option value="blog/{slug}" <?= $pp === 'blog/{slug}' ? 'selected' : '' ?>>/blog/{slug}/</option>
          </select>
        </label>
        <label class="ws-field">
          <span>Tag Archive Prefix <small class="ws-faint">(blank = /tag-name/, or e.g. <code>tag</code>)</small></span>
          <input type="text" name="tag_prefix" value="<?= h((string) ($s['tag_prefix'] ?? '')) ?>" placeholder="">
        </label>
      </div>

      <label class="ws-field">
        <span>Blog listings</span>
        <select name="blog_listings">
          <option value="generated" <?= ($s['blog_listings'] ?? 'generated') !== 'mirror' ? 'selected' : '' ?>>Generate them: /blog/, a page per #tag, RSS feeds (in the active theme)</option>
          <option value="mirror" <?= ($s['blog_listings'] ?? '') === 'mirror' ? 'selected' : '' ?>>Keep the imported site's own listing pages as they are (nothing generated)</option>
        </select>
        <small>After a WordPress import the mirrored home page, page/2/, category, month and author pages are the listings. New posts do not appear in them until you switch to generated listings.</small>
      </label>

      <label class="ws-check">
        <input type="checkbox" name="home_shows_posts" value="1" <?= !empty($s['home_shows_posts']) ? 'checked' : '' ?>>
        <span>Home page lists the latest posts (like a WordPress front page showing "Your latest posts"). A Home page you create in Pages replaces the list.</span>
      </label>

      <div class="ws-field">
        <span>Footer</span>
        <p class="ws-small ws-muted" style="margin:0;">
          The footer is a shared block: edit it on any page and the change applies to every page in the theme
          (administrators only).
          <a href="<?= h($appUrl . '/index.php?action=preview&path=index.html') ?>">Edit the footer on the home page</a>
        </p>
      </div>

      <hr class="ws-divider" style="margin:6px 0;">
      <details class="ws-options" <?= $app->importRetirement()->isRetired() ? '' : 'open' ?>>
        <summary>Import defaults</summary>

      <div class="ws-grid ws-grid--2">
        <label class="ws-field">
          <span>Imported Image Variants</span>
          <?php $iv = (string) ($s['import_image_variants'] ?? 'largest'); ?>
          <select name="import_image_variants">
            <option value="largest" <?= $iv === 'largest' ? 'selected' : '' ?>>Collapse WordPress -WxH variants to largest (recommended)</option>
            <option value="all" <?= $iv === 'all' ? 'selected' : '' ?>>Download every responsive size</option>
          </select>
        </label>
        <label class="ws-field">
          <span>Import Asset Budget (MB)</span>
          <input type="number" name="import_byte_budget_mb" value="<?= (int) ($s['import_byte_budget_mb'] ?? 2048) ?>" min="50" max="50000">
        </label>
      </div>

        <label class="ws-check">
          <input type="checkbox" name="keep_imported_scripts" value="1" <?= !empty($s['keep_imported_scripts']) ? 'checked' : '' ?>>
          <span>Default to keeping original JavaScript when mirroring sites</span>
        </label>
      </details>
      <h3>Site protection and background tasks</h3>
      <label class="ws-field">
        <span>Excluded Top-Level Directories <small class="ws-faint">(comma-separated folders WYSite should ignore)</small></span>
        <input type="text" name="exclude_paths" value="<?= h(implode(', ', (array) ($s['exclude_paths'] ?? []))) ?>" placeholder="legacy-app, private-downloads">
      </label>

      <div class="ws-stack" style="gap:8px;">
        <label class="ws-check">
          <input type="checkbox" name="live_banner" value="1" <?= !empty($s['live_banner']) ? 'checked' : '' ?>>
          <span>Show lightweight "Edit this page" floating banner on live site pages when signed in (zero session cookies for anonymous visitors)</span>
        </label>
        <label class="ws-check">
          <input type="checkbox" name="page_view_ticks" value="1" <?= !empty($s['page_view_ticks']) ? 'checked' : '' ?>>
          <span>Let page views run scheduled work (scheduled drafts, plugin refreshes) without server cron: adopted pages send one empty request at most every 15 minutes per visitor; rebuild pages after changing this</span>
        </label>
        <label class="ws-check">
          <input type="checkbox" name="public_csp" value="1" <?= !empty($s['public_csp']) ? 'checked' : '' ?>>
          <span>Emit exact SHA-256 Content-Security-Policy meta tag on adopted public pages</span>
        </label>
      </div>

      <div class="ws-row">
        <button type="submit" class="ws-btn ws-btn--primary">Save Settings &amp; Refresh Adopted Pages</button>
      </div>
    </form>
  </section>

<?php elseif ($tab === 'nav' && $isAdmin): ?>
  <?php
    $menuItems = is_array($data['menu_items'] ?? null) ? $data['menu_items'] : [];
    $menuHtml = (string) ($data['menu_html'] ?? '');
    $allPages = is_array($data['all_pages'] ?? null) ? $data['all_pages'] : [];
  ?>
  <div class="ws-grid ws-grid--2" style="align-items:start;">
    <section class="ws-card ws-stack">
      <div>
        <h2>Shared Site Navigation</h2>
        <p class="ws-small ws-muted" style="margin:4px 0 0;">
          Saving here immediately propagates your menu across every theme-adopted page and template, automatically highlighting the active page with <code>aria-current="page"</code>.
          Editing the nav visually on any adopted page also syncs back here.
        </p>
      </div>

      <form method="post" action="<?= h($appUrl . '/index.php?action=settings-save-nav') ?>" class="ws-stack">
        <?= $csrfField ?>
        <div id="ws-nav-builder-list">
          <?php foreach ($menuItems as $item): ?>
            <div class="ws-row" style="margin-bottom:8px;">
              <input type="text" name="item_label[]" value="<?= h((string) $item['label']) ?>" placeholder="Label" style="flex:1;" required>
              <input type="text" name="item_href[]" value="<?= h((string) $item['href']) ?>" placeholder="about/ or https://…" style="flex:1;" required>
              <button type="button" class="ws-btn ws-btn--sm ws-btn--danger-outline" data-ws-remove-nav-row>Remove</button>
            </div>
          <?php endforeach; ?>
        </div>

        <div class="ws-row">
          <button type="button" class="ws-btn" id="ws-nav-add-row">+ Add Link</button>
          <button type="submit" class="ws-btn ws-btn--primary">Save &amp; Propagate Navigation</button>
        </div>
      </form>
    </section>

    <section class="ws-card ws-stack">
      <h2>Your Pages (URL Reference)</h2>
      <p class="ws-small ws-muted" style="margin:0;">Copy any relative URL below into a navigation item.</p>
      <?php if ($allPages === []): ?>
        <p class="ws-small ws-faint">No public pages yet.</p>
      <?php else: ?>
        <ul class="ws-list ws-small">
          <?php foreach (array_slice($allPages, 0, 30) as $ap): ?>
            <?php $u = (string) ($ap['url'] === '' ? './' : $ap['url']); ?>
            <li class="ws-list__row">
              <span><?= h((string) $ap['title']) ?></span>
              <button type="button" class="ws-btn ws-btn--sm ws-btn--ghost ws-mono" data-ws-copy="<?= h($u) ?>"><?= h($u) ?></button>
            </li>
          <?php endforeach; ?>
        </ul>
      <?php endif; ?>
    </section>
  </div>

<?php elseif ($tab === 'users' && $isAdmin): ?>
  <?php $users = is_array($data['users'] ?? null) ? $data['users'] : []; ?>
  <section class="ws-card ws-stack">
    <div class="ws-row ws-row--between">
      <div>
        <h2>Users &amp; Roles</h2>
        <p class="ws-small ws-muted" style="margin:4px 0 0;">Editors create and publish pages and posts, edit content in the site theme and upload images. Administrators also manage standalone pages, shared layouts, plugins and accounts.</p>
      </div>
      <button type="button" class="ws-btn ws-btn--primary" data-ws-open-dialog="ws-user-create-dialog">+ Add User</button>
    </div>

    <div class="ws-table-wrap">
      <table class="ws-table">
        <thead>
          <tr>
            <th>Username</th>
            <th>Role</th>
            <th>Created</th>
            <th>Sign-in</th>
            <th>Portal account</th>
            <th style="text-align:right;">Actions</th>
          </tr>
        </thead>
        <tbody>
          <?php foreach ($users as $u): ?>
            <tr>
              <td style="font-weight:600;"><?= h((string) $u['username']) ?></td>
              <td><span class="ws-badge <?= !empty($u['is_admin']) ? 'ws-badge--adopted' : '' ?>"><?= h((string) $u['role']) ?></span></td>
              <td class="ws-small ws-muted"><?= h(substr((string) ($u['created_at'] ?? ''), 0, 10)) ?></td>
              <td class="ws-small">
                <?= h(implode(', ', array_filter([
                    'Password' . (!empty($u['two_step']) ? ' + codes' : (!empty($u['passkey_step']) ? ' + passkey' : '')),
                    !empty($u['passkeys']) ? $u['passkeys'] . ' passkey' . ($u['passkeys'] === 1 ? '' : 's') : '',
                ]))) ?>
              </td>
              <td class="ws-small">
                <?php $pl = is_array($u['provider_link'] ?? null) ? $u['provider_link'] : null; ?>
                <?php if ($pl !== null): ?>
                  <?= h((string) (($pl['name'] ?? '') !== '' ? $pl['name'] : ($pl['email'] ?? ''))) ?>
                  <form method="post" action="<?= h($appUrl . '/index.php?action=settings-user-provider-unlink') ?>" style="display:inline;" data-ws-confirm="Unlink <?= h((string) $u['username']) ?>'s portal account? They can't edit member-area pages until they link again.">
                    <?= $csrfField ?>
                    <input type="hidden" name="username" value="<?= h((string) $u['username']) ?>">
                    <button type="submit" class="ws-btn ws-btn--sm ws-btn--ghost">Unlink</button>
                  </form>
                <?php else: ?>
                  <span class="ws-faint">—</span>
                <?php endif; ?>
              </td>
              <td>
                <div class="ws-row-actions">
                  <button
                    type="button"
                    class="ws-btn ws-btn--sm"
                    data-ws-open-dialog="ws-user-pw-dialog"
                    data-ws-fill-field="username"
                    data-ws-fill-value="<?= h((string) $u['username']) ?>"
                    data-ws-fill-title="Reset Password: <?= h((string) $u['username']) ?>"
                  >Reset Password</button>
                  <button
                    type="button"
                    class="ws-btn ws-btn--sm"
                    data-ws-open-dialog="ws-user-role-dialog"
                    data-ws-fill-field="username"
                    data-ws-fill-value="<?= h((string) $u['username']) ?>"
                    data-ws-fill-field2="is_admin"
                    data-ws-fill-value2="<?= !empty($u['is_admin']) ? '1' : '0' ?>"
                    data-ws-fill-title="Change Role: <?= h((string) $u['username']) ?>"
                  >Role</button>
                  <?php if ((!empty($u['two_step']) || !empty($u['passkeys'])) && (string) $u['username'] !== (string) ($user['username'] ?? '')): ?>
                    <button
                      type="button"
                      class="ws-btn ws-btn--sm"
                      data-ws-open-dialog="ws-user-two-step-dialog"
                      data-ws-fill-field="username"
                      data-ws-fill-value="<?= h((string) $u['username']) ?>"
                      data-ws-fill-title="Lost phone: <?= h((string) $u['username']) ?>"
                    >Lost phone</button>
                  <?php endif; ?>
                  <?php if ((string) $u['username'] !== (string) ($user['username'] ?? '')): ?>
                    <button
                      type="button"
                      class="ws-btn ws-btn--sm ws-btn--danger-outline"
                      data-ws-open-dialog="ws-user-delete-dialog"
                      data-ws-fill-field="username"
                      data-ws-fill-value="<?= h((string) $u['username']) ?>"
                      data-ws-fill-title="Delete User: <?= h((string) $u['username']) ?>"
                    >Delete</button>
                  <?php endif; ?>
                </div>
              </td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  </section>

  <!-- Create User Modal -->
  <dialog class="ws-dialog" id="ws-user-create-dialog">
    <form method="post" action="<?= h($appUrl . '/index.php?action=settings-user-create') ?>">
      <?= $csrfField ?>
      <div class="ws-dialog__head">
        <h2>Add User</h2>
        <button type="button" class="ws-btn ws-btn--ghost ws-btn--sm" data-ws-close-dialog>✕</button>
      </div>
      <div class="ws-dialog__body ws-stack">
        <label class="ws-field">
          <span>Username</span>
          <input type="text" name="username" required minlength="2" maxlength="32" autocomplete="off">
        </label>
        <label class="ws-field">
          <span>Password (min 10 characters)</span>
          <input type="password" name="password" required minlength="10">
        </label>
        <label class="ws-field">
          <span>Role</span>
          <select name="is_admin">
            <option value="0">Editor</option>
            <option value="1">Administrator</option>
          </select>
        </label>
        <label class="ws-field">
          <span>Your Current Admin Password <small class="ws-faint">(required when granting admin)</small></span>
          <input type="password" name="current_password" autocomplete="current-password">
        </label>
      </div>
      <div class="ws-dialog__foot">
        <button type="button" class="ws-btn" data-ws-close-dialog>Cancel</button>
        <button type="submit" class="ws-btn ws-btn--primary">Create User</button>
      </div>
    </form>
  </dialog>

  <!-- Reset Password Modal -->
  <dialog class="ws-dialog" id="ws-user-pw-dialog">
    <form method="post" action="<?= h($appUrl . '/index.php?action=settings-user-password') ?>">
      <?= $csrfField ?>
      <input type="hidden" name="username" value="">
      <div class="ws-dialog__head">
        <h2 data-ws-dialog-title>Reset Password</h2>
        <button type="button" class="ws-btn ws-btn--ghost ws-btn--sm" data-ws-close-dialog>✕</button>
      </div>
      <div class="ws-dialog__body ws-stack">
        <label class="ws-field">
          <span>New Password (min 10 characters)</span>
          <input type="password" name="new_password" required minlength="10">
        </label>
        <label class="ws-field">
          <span>Your Current Admin Password</span>
          <input type="password" name="current_password" required autocomplete="current-password">
        </label>
      </div>
      <div class="ws-dialog__foot">
        <button type="button" class="ws-btn" data-ws-close-dialog>Cancel</button>
        <button type="submit" class="ws-btn ws-btn--primary">Update Password</button>
      </div>
    </form>
  </dialog>

  <!-- Change Role Modal -->
  <dialog class="ws-dialog" id="ws-user-role-dialog">
    <form method="post" action="<?= h($appUrl . '/index.php?action=settings-user-role') ?>">
      <?= $csrfField ?>
      <input type="hidden" name="username" value="">
      <div class="ws-dialog__head">
        <h2 data-ws-dialog-title>Change Role</h2>
        <button type="button" class="ws-btn ws-btn--ghost ws-btn--sm" data-ws-close-dialog>✕</button>
      </div>
      <div class="ws-dialog__body ws-stack">
        <label class="ws-check">
          <input type="checkbox" name="is_admin" value="1">
          <span>Administrator privileges</span>
        </label>
        <label class="ws-field">
          <span>Your Current Admin Password</span>
          <input type="password" name="current_password" required autocomplete="current-password">
        </label>
      </div>
      <div class="ws-dialog__foot">
        <button type="button" class="ws-btn" data-ws-close-dialog>Cancel</button>
        <button type="submit" class="ws-btn ws-btn--primary">Save Role</button>
      </div>
    </form>
  </dialog>

  <!-- Lost Phone Modal -->
  <dialog class="ws-dialog" id="ws-user-two-step-dialog">
    <form method="post" action="<?= h($appUrl . '/index.php?action=settings-user-two-step-reset') ?>">
      <?= $csrfField ?>
      <input type="hidden" name="username" value="">
      <div class="ws-dialog__head">
        <h2 data-ws-dialog-title>Lost phone</h2>
        <button type="button" class="ws-btn ws-btn--ghost ws-btn--sm" data-ws-close-dialog>✕</button>
      </div>
      <div class="ws-dialog__body ws-stack">
        <p class="ws-small ws-muted" style="margin:0;">This removes their authenticator codes and passkeys and signs them out everywhere. They can then sign in with their password alone. Make sure the request really comes from them.</p>
        <label class="ws-field">
          <span>Your Current Admin Password</span>
          <input type="password" name="current_password" required autocomplete="current-password">
        </label>
      </div>
      <div class="ws-dialog__foot">
        <button type="button" class="ws-btn" data-ws-close-dialog>Cancel</button>
        <button type="submit" class="ws-btn ws-btn--primary">Remove codes and passkeys</button>
      </div>
    </form>
  </dialog>

  <!-- Delete User Modal -->
  <dialog class="ws-dialog" id="ws-user-delete-dialog">
    <form method="post" action="<?= h($appUrl . '/index.php?action=settings-user-delete') ?>">
      <?= $csrfField ?>
      <input type="hidden" name="username" value="">
      <div class="ws-dialog__head">
        <h2 data-ws-dialog-title>Delete User</h2>
        <button type="button" class="ws-btn ws-btn--ghost ws-btn--sm" data-ws-close-dialog>✕</button>
      </div>
      <div class="ws-dialog__body ws-stack">
        <p class="ws-small ws-muted" style="margin:0;">Enter your administrator password to confirm permanent deletion of this account.</p>
        <label class="ws-field">
          <span>Your Current Admin Password</span>
          <input type="password" name="current_password" required autocomplete="current-password">
        </label>
      </div>
      <div class="ws-dialog__foot">
        <button type="button" class="ws-btn" data-ws-close-dialog>Cancel</button>
        <button type="submit" class="ws-btn ws-btn--danger">Delete User</button>
      </div>
    </form>
  </dialog>

<?php elseif ($tab === 'ai' && $isAdmin): ?>
  <?php $ai = is_array($data['ai'] ?? null) ? $data['ai'] : []; ?>
  <section class="ws-card ws-stack">
    <div>
      <h2>AI Theme Studio Provider</h2>
      <p class="ws-small ws-muted" style="margin:4px 0 0;">Optional. Configure Anthropic or any OpenAI-compatible endpoint to design and revise themes from plain English.</p>
    </div>

    <div id="ws-ai-status" class="ws-flash" hidden></div>

    <form method="post" action="<?= h($appUrl . '/index.php?action=settings-save-ai') ?>" id="ws-ai-form" class="ws-stack">
      <?= $csrfField ?>
      <div class="ws-grid ws-grid--2">
        <label class="ws-field">
          <span>Provider</span>
          <?php $prov = (string) ($ai['provider'] ?? 'anthropic'); ?>
          <select name="provider">
            <option value="anthropic" <?= $prov === 'anthropic' ? 'selected' : '' ?>>Anthropic (Claude)</option>
            <option value="openai" <?= $prov === 'openai' ? 'selected' : '' ?>>OpenAI / OpenAI-Compatible</option>
          </select>
        </label>
        <label class="ws-field">
          <span>API Base URL <small class="ws-faint">(optional override)</small></span>
          <input type="url" name="base_url" value="<?= h((string) ($ai['base_url'] ?? '')) ?>" placeholder="https://api.anthropic.com">
        </label>
      </div>

      <label class="ws-field">
        <span>API Key <?= !empty($ai['has_key']) ? '<span class="ws-badge ws-badge--pass" style="margin-left:6px;">Saved (' . h((string) ($ai['api_key_masked'] ?? '***')) . ')</span>' : '' ?></span>
        <input type="password" name="api_key" placeholder="<?= !empty($ai['has_key']) ? 'Leave blank to keep saved key' : 'sk-…' ?>" autocomplete="new-password">
      </label>

      <?php if (!empty($ai['has_key'])): ?>
        <label class="ws-check">
          <input type="checkbox" name="clear_key" value="1">
          <span>Clear stored API key</span>
        </label>
      <?php endif; ?>

      <div class="ws-grid ws-grid--2">
        <label class="ws-field">
          <span>Fast Model</span>
          <input type="text" name="model_fast" list="ws-ai-models-datalist" value="<?= h((string) ($ai['model_fast'] ?? '')) ?>" placeholder="e.g. claude-haiku-4-5 / gpt-4o-mini">
        </label>
        <label class="ws-field">
          <span>Theme Design Model</span>
          <input type="text" name="model_theme" list="ws-ai-models-datalist" value="<?= h((string) ($ai['model_theme'] ?? '')) ?>" placeholder="e.g. claude-sonnet-4-5 / gpt-4.1">
        </label>
      </div>
      <datalist id="ws-ai-models-datalist"></datalist>

      <div class="ws-row">
        <button type="submit" class="ws-btn ws-btn--primary">Save AI Settings</button>
        <button type="button" class="ws-btn" id="ws-ai-test-btn">Test Connection</button>
        <button type="button" class="ws-btn" id="ws-ai-models-btn">Load Available Models</button>
      </div>
    </form>
  </section>

<?php elseif ($tab === 'plugins' && $isAdmin): ?>
  <?php $plugins = is_array($data['plugins'] ?? null) ? $data['plugins'] : []; ?>
  <section class="ws-card ws-stack">
    <div>
      <h2>Plugins (Zero-Database API v1)</h2>
      <p class="ws-small ws-muted" style="margin:4px 0 0;">
        Drop any plugin folder into <code>edit/plugins/&lt;id&gt;/</code> with <code>plugin.json</code> and <code>plugin.php</code>. Plugins stay disabled until you enable them here.
      </p>
    </div>

    <?php if ($plugins === []): ?>
      <p class="ws-muted ws-small" style="margin:0;">No plugins found in <code>edit/plugins/</code>.</p>
    <?php else: ?>
      <div class="ws-grid ws-grid--2">
        <?php foreach ($plugins as $pl): ?>
          <article class="ws-card ws-stack" style="box-shadow:none;">
            <div class="ws-row ws-row--between">
              <div>
                <h3 style="margin:0;"><?= h((string) $pl['name']) ?></h3>
                <span class="ws-mono ws-small ws-faint"><?= h((string) $pl['id']) ?> · v<?= h((string) $pl['version']) ?></span>
              </div>
              <span class="ws-badge <?= $pl['status'] === 'enabled' ? 'ws-badge--pass' : ($pl['status'] === 'failed' ? 'ws-badge--fail' : '') ?>"><?= h((string) $pl['status']) ?></span>
            </div>
            <p class="ws-small ws-muted" style="margin:0;"><?= h((string) $pl['description']) ?></p>
            <?php if (!empty($pl['error'])): ?>
              <div class="ws-flash ws-flash--error"><?= h((string) $pl['error']) ?></div>
            <?php endif; ?>
            <div class="ws-row">
              <form method="post" action="<?= h($appUrl . '/index.php?action=settings-plugin-toggle') ?>">
                <?= $csrfField ?>
                <input type="hidden" name="plugin_id" value="<?= h((string) $pl['id']) ?>">
                <input type="hidden" name="enable" value="<?= !empty($pl['enabled']) ? '0' : '1' ?>">
                <button type="submit" class="ws-btn ws-btn--sm <?= !empty($pl['enabled']) ? '' : 'ws-btn--primary' ?>">
                  <?= !empty($pl['enabled']) ? 'Disable' : 'Enable' ?>
                </button>
              </form>
              <?php foreach ((array) ($pl['admin_pages'] ?? []) as $ap): ?>
                <a class="ws-btn ws-btn--sm" href="<?= h($appUrl . '/index.php?action=plugin-page&plugin=' . rawurlencode((string) $pl['id']) . '&page=' . rawurlencode((string) $ap['slug'])) ?>">
                  Open <?= h((string) $ap['label']) ?>
                </a>
              <?php endforeach; ?>
            </div>
          </article>
        <?php endforeach; ?>
      </div>
    <?php endif; ?>
  </section>

<?php elseif ($tab === 'locks'): ?>
  <?php
    $lockRules = is_array($data['lock_rules'] ?? null) ? $data['lock_rules'] : [];
    $lockFocus = is_array($data['lock_focus'] ?? null) ? $data['lock_focus'] : null;
    $lockKeys = is_array($data['lock_page_keys'] ?? null) ? $data['lock_page_keys'] : [];
    $describe = static fn(string $p): string => \WYSite\Security\PageLocks::describePath($p);
    $levelBadge = static fn(string $l): string => match ($l) {
        'full' => '<span class="ws-badge ws-badge--fail">Full lock</span>',
        'layout' => '<span class="ws-badge ws-badge--warn">Layout lock</span>',
        default => '<span class="ws-badge ws-badge--pass">Unlocked (exception)</span>',
    };
  ?>
  <?php if ($lockFocus !== null): ?>
    <?php $fr = is_array($lockFocus['rule'] ?? null) ? $lockFocus['rule'] : null; ?>
    <section class="ws-card ws-card--danger ws-stack" id="ws-unlock">
      <h2>Unlock <?= h((string) $lockFocus['page']) ?>?</h2>
      <?php if ($fr === null || ($fr['level'] ?? 'none') === 'none'): ?>
        <p>This page is not locked.</p>
      <?php else: ?>
        <?php
          $frPath = (string) $fr['path'];
          $frLevel = (string) $fr['level'];
          $cov = is_array($lockFocus['coverage'] ?? null) ? $lockFocus['coverage'] : ['covered' => 1, 'governed' => 1];
          $isOwnRule = $frPath === (string) $lockFocus['page'];
          $typed = $frLevel === 'full' || !$isOwnRule;
        ?>
        <p>
          <?= $levelBadge($frLevel) ?>
          The rule for <strong><?= h($describe($frPath)) ?></strong> governs this page<?= !empty($fr['area_default']) ? ' (the member area\'s default)' : '' ?>.
          It covers <?= (int) $cov['covered'] ?> page(s)<?= (int) $cov['governed'] !== (int) $cov['covered'] ? ', ' . (int) $cov['governed'] . ' of them directly' : '' ?>.
          <?php if (($fr['note'] ?? '') !== ''): ?>Note: “<?= h((string) $fr['note']) ?>”.<?php endif; ?>
        </p>
        <p><strong>What becomes possible:</strong> <?= h(\WYSite\Controllers\LocksController::unlockEffect($frLevel)) ?></p>
        <?php if ($isAdmin): ?>
          <form method="post" action="<?= h($appUrl . '/index.php?action=locks-set') ?>" class="ws-stack">
            <?= $csrfField ?>
            <input type="hidden" name="path" value="<?= h((string) $lockFocus['page']) ?>">
            <input type="hidden" name="level" value="none">
            <input type="hidden" name="return_page" value="<?= h((string) $lockFocus['page']) ?>">
            <input type="hidden" name="note" value="Exception: this page only">
            <label class="ws-check"><input type="checkbox" name="confirm_unlock" value="1" required> <span>I understand that this page is no longer protected by the lock.</span></label>
            <?php if ($frLevel === 'full'): ?>
              <label class="ws-field"><span>Type <code><?= h((string) $lockFocus['page']) ?></code> to confirm</span><input type="text" name="confirm_path" autocomplete="off" required></label>
            <?php endif; ?>
            <div class="ws-row"><button type="submit" class="ws-btn ws-btn--primary">Allow this page only</button></div>
          </form>
          <?php if (empty($fr['area_default'])): ?>
            <details>
              <summary>Remove the lock for <?= h($describe($frPath)) ?> instead</summary>
              <form method="post" action="<?= h($appUrl . '/index.php?action=locks-remove') ?>" class="ws-stack" style="margin-top:10px;">
                <?= $csrfField ?>
                <input type="hidden" name="path" value="<?= h($frPath) ?>">
                <label class="ws-check"><input type="checkbox" name="confirm_unlock" value="1" required> <span>I understand that every page this rule covers loses its protection.</span></label>
                <?php if ($typed): ?>
                  <label class="ws-field"><span>Type <code><?= h($frPath === '' ? 'site' : $frPath) ?></code> to confirm</span><input type="text" name="confirm_path" autocomplete="off" required></label>
                <?php endif; ?>
                <div class="ws-row"><button type="submit" class="ws-btn ws-btn--danger">Remove this lock</button></div>
              </form>
            </details>
          <?php endif; ?>
        <?php else: ?>
          <p class="ws-muted">Only an administrator can unlock it.</p>
        <?php endif; ?>
      <?php endif; ?>
    </section>
  <?php endif; ?>

  <section class="ws-card ws-stack">
    <h2>Locks</h2>
    <p class="ws-muted">
      Locks protect pages from accidental changes. A <strong>layout lock</strong> stops adopting pages into the theme and
      stops imports overwriting them; editing in place still works. A <strong>full lock</strong> stops every change WYSite
      could make. The nearest rule wins: a page's own rule, then its deepest folder, then the whole site. Locks are not
      visitor access control: locked pages stay public.
    </p>
    <?php if ($lockRules === []): ?>
      <p>No locks yet.</p>
    <?php else: ?>
      <div class="ws-table-wrap">
        <table class="ws-table">
          <thead><tr><th>Applies to</th><th>Level</th><th>Pages</th><th>Note</th><th>Set by</th><?php if ($isAdmin): ?><th></th><?php endif; ?></tr></thead>
          <tbody>
            <?php foreach ($lockRules as $r): ?>
              <?php $rPath = (string) $r['path']; $rLevel = (string) $r['level']; $rTyped = $rPath === '' || str_ends_with($rPath, '/') || $rLevel === 'full'; ?>
              <tr>
                <td><?= $rPath === '' ? '<strong>Whole site</strong>' : '<code>' . h($rPath) . '</code>' ?></td>
                <td><?= $levelBadge($rLevel) ?></td>
                <td class="ws-small"><?= (int) $r['coverage']['governed'] ?><?= (int) $r['coverage']['covered'] !== (int) $r['coverage']['governed'] ? ' <span class="ws-faint">of ' . (int) $r['coverage']['covered'] . '</span>' : '' ?></td>
                <td class="ws-small"><?= h((string) $r['note']) ?></td>
                <td class="ws-small ws-faint"><?= h((string) $r['by']) ?><?= ($r['at'] ?? '') !== '' ? ' · ' . h(substr((string) $r['at'], 0, 10)) : '' ?></td>
                <?php if ($isAdmin): ?>
                  <td>
                    <details>
                      <summary class="ws-btn ws-btn--sm ws-btn--danger-outline">Remove…</summary>
                      <form method="post" action="<?= h($appUrl . '/index.php?action=locks-remove') ?>" class="ws-stack" style="margin-top:8px; min-width:260px;">
                        <?= $csrfField ?>
                        <input type="hidden" name="path" value="<?= h($rPath) ?>">
                        <?php if ($rLevel !== 'none'): ?>
                          <p class="ws-small"><?= h(\WYSite\Controllers\LocksController::unlockEffect($rLevel)) ?></p>
                          <label class="ws-check"><input type="checkbox" name="confirm_unlock" value="1"> <span>I understand</span></label>
                          <?php if ($rTyped): ?>
                            <label class="ws-field"><span>Type <code><?= h($rPath === '' ? 'site' : $rPath) ?></code></span><input type="text" name="confirm_path" autocomplete="off"></label>
                          <?php endif; ?>
                        <?php endif; ?>
                        <button type="submit" class="ws-btn ws-btn--sm ws-btn--danger">Remove rule</button>
                      </form>
                    </details>
                  </td>
                <?php endif; ?>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    <?php endif; ?>
  </section>

  <?php if ($isAdmin): ?>
    <section class="ws-card ws-stack">
      <h2>Add a lock</h2>
      <form method="post" action="<?= h($appUrl . '/index.php?action=locks-set') ?>" class="ws-stack">
        <?= $csrfField ?>
        <div class="ws-grid ws-grid--3">
          <label class="ws-field">
            <span>Page or folder</span>
            <input type="text" name="path" list="ws-lock-paths" placeholder="2019/ or about/index.html (empty: whole site)">
            <small>A folder ends with <code>/</code>. Leave empty for the whole site.</small>
            <datalist id="ws-lock-paths">
              <?php
                $folders = [];
                foreach ($lockKeys as $k) {
                    $parts = explode('/', (string) $k);
                    array_pop($parts);
                    $acc = '';
                    foreach ($parts as $seg) { $acc .= $seg . '/'; $folders[$acc] = true; }
                }
                ksort($folders);
              ?>
              <?php foreach (array_keys($folders) as $f): ?><option value="<?= h((string) $f) ?>"><?php endforeach; ?>
              <?php foreach ($lockKeys as $k): ?><?php if (!str_starts_with((string) $k, 'draft:')): ?><option value="<?= h((string) $k) ?>"><?php endif; ?><?php endforeach; ?>
            </datalist>
          </label>
          <label class="ws-field">
            <span>Level</span>
            <select name="level">
              <option value="layout">Layout lock (no adopt into theme, no import overwrite)</option>
              <option value="full">Full lock (no changes at all)</option>
              <option value="none">Exception (unlocked inside a locked folder)</option>
            </select>
          </label>
          <label class="ws-field">
            <span>Note <small class="ws-faint">(optional)</small></span>
            <input type="text" name="note" maxlength="300" placeholder="Why it's locked">
          </label>
        </div>
        <p class="ws-small ws-faint">A rule weaker than the one that applies now counts as unlocking: it asks for confirmation.</p>
        <details>
          <summary class="ws-small">Confirm an unlock</summary>
          <label class="ws-check"><input type="checkbox" name="confirm_unlock" value="1"> <span>I understand that this weakens a lock</span></label>
          <label class="ws-field"><span>For a folder, the whole site (<code>site</code>) or a full lock, type its path</span><input type="text" name="confirm_path" autocomplete="off"></label>
        </details>
        <div class="ws-row"><button type="submit" class="ws-btn ws-btn--primary">Save rule</button></div>
      </form>
    </section>
  <?php endif; ?>
<?php elseif ($tab === 'areas' && $isAdmin): ?>
  <?php
    $areaRows = is_array($data['areas_raw'] ?? null) ? array_values($data['areas_raw']) : [];
    if (empty($data['areas_pinned'])) $areaRows[] = ['id' => '', 'label' => '', 'dir' => '', 'url_prefix' => '', 'edit_permission' => '', 'default_lock' => 'layout'];
    $prov = is_array($data['provider_raw'] ?? null) ? $data['provider_raw'] : [];
  ?>
  <section class="ws-card ws-stack">
    <h2>Member areas</h2>
    <p class="ws-small ws-muted" style="margin:0;">
      Folders of members-only pages that a membership app serves at a URL prefix from <strong>outside</strong> the public
      web root. WYSite edits them in place, in their own look; the membership app decides who may edit (the edit permission,
      asked for each page's address). They never appear in the sitemap, feeds, menus, exports, reports or AI features.
    </p>
    <?php foreach ((array) ($data['areas_errors'] ?? []) as $err): ?>
      <p class="ws-small" style="margin:0; color:#b91c1c;"><?= h((string) $err) ?></p>
    <?php endforeach; ?>
    <form method="post" action="<?= h($appUrl . '/index.php?action=settings-save-areas') ?>" class="ws-stack">
      <?= $csrfField ?>
      <h3 style="margin:0;">Membership provider</h3>
      <div class="ws-grid ws-grid--2">
        <label class="ws-field"><span>“Who is signed in” address (me)</span><input type="url" name="me_url" value="<?= h((string) ($prov['me_url'] ?? '')) ?>" placeholder="https://example.org/members/api/v1/me"></label>
        <label class="ws-field"><span>“May they?” address (can)</span><input type="url" name="can_url" value="<?= h((string) ($prov['can_url'] ?? '')) ?>" placeholder="https://example.org/members/api/v1/can"></label>
        <label class="ws-field"><span>Its session cookie's name</span><input type="text" name="cookie_name" value="<?= h((string) ($prov['cookie_name'] ?? '')) ?>"></label>
        <label class="ws-field"><span>Timeout (seconds)</span><input type="number" name="timeout_s" min="1" max="10" value="<?= (int) ($prov['timeout_s'] ?? 3) ?>"></label>
      </div>
      <?php if (!empty($data['provider_pinned'])): ?>
        <p class="ws-small" style="margin:0;"><strong>Set on the server</strong> (<code>edit/storage/config.local.php</code>), so it can't be changed here.</p>
      <?php else: ?>
        <label class="ws-field"><span>Your current password (needed to change the provider)</span><input type="password" name="current_password" autocomplete="current-password"></label>
      <?php endif; ?>
      <p class="ws-small ws-muted" style="margin:0;">WYSite forwards only that cookie from the editor's own request, to these two addresses only, and never stores it.</p>
      <label class="ws-field"><span>Record who edited each block</span>
        <select name="edit_attribution">
          <?php foreach (['member-areas' => 'On member-area pages (their portal name)', 'all' => 'On every page (portal name in areas, WYSite username elsewhere)', 'off' => 'Off'] as $av => $albl): ?>
            <option value="<?= h($av) ?>" <?= ($data['edit_attribution'] ?? 'member-areas') === $av ? 'selected' : '' ?>><?= h($albl) ?></option>
          <?php endforeach; ?>
        </select>
      </label>
      <p class="ws-small ws-muted" style="margin:0;">Stored in the page as <code>edited-by</code> and <code>edited-at</code> on each changed block's marker, so the page itself says who last changed what.</p>
      <h3 style="margin:0;">Areas</h3>
      <?php if (!empty($data['areas_pinned'])): ?>
        <p class="ws-small" style="margin:0;"><strong>Set on the server</strong> (<code>edit/storage/config.local.php</code>), so they can't be changed here.</p>
      <?php endif; ?>
      <?php foreach ($areaRows as $i => $a): ?>
        <fieldset class="ws-card ws-stack" style="padding:12px;"<?= !empty($data['areas_pinned']) ? ' disabled' : '' ?>>
          <div class="ws-grid ws-grid--3">
            <label class="ws-field"><span>Id</span><input type="text" name="areas[<?= (int) $i ?>][id]" value="<?= h((string) ($a['id'] ?? '')) ?>" pattern="[a-z0-9][a-z0-9-]{0,39}" placeholder="library"></label>
            <label class="ws-field"><span>Label</span><input type="text" name="areas[<?= (int) $i ?>][label]" value="<?= h((string) ($a['label'] ?? '')) ?>"></label>
            <label class="ws-field"><span>Edit permission</span><input type="text" name="areas[<?= (int) $i ?>][edit_permission]" value="<?= h((string) ($a['edit_permission'] ?? '')) ?>" placeholder="library.edit"></label>
            <label class="ws-field"><span>Folder (absolute)</span><input type="text" name="areas[<?= (int) $i ?>][dir]" value="<?= h((string) ($a['dir'] ?? '')) ?>" placeholder="/srv/members/library"></label>
            <label class="ws-field"><span>URL prefix</span><input type="text" name="areas[<?= (int) $i ?>][url_prefix]" value="<?= h((string) ($a['url_prefix'] ?? '')) ?>" placeholder="/members/library/"></label>
            <label class="ws-field"><span>Default lock</span>
              <select name="areas[<?= (int) $i ?>][default_lock]">
                <?php foreach (['layout' => 'Layout (edit in place only)', 'none' => 'None', 'full' => 'Full (read-only)'] as $lv => $lbl): ?>
                  <option value="<?= h($lv) ?>" <?= ($a['default_lock'] ?? 'layout') === $lv ? 'selected' : '' ?>><?= h($lbl) ?></option>
                <?php endforeach; ?>
              </select>
            </label>
          </div>
          <?php if (($a['id'] ?? '') !== ''): ?>
            <label class="ws-check"><input type="checkbox" name="areas[<?= (int) $i ?>][remove]" value="1"><span>Remove this area from WYSite (its files stay)</span></label>
          <?php else: ?>
            <p class="ws-small ws-faint" style="margin:0;">Fill in to add an area.</p>
          <?php endif; ?>
        </fieldset>
      <?php endforeach; ?>
      <div class="ws-row"><button type="submit" class="ws-btn ws-btn--primary">Save member areas</button></div>
    </form>
  </section>

<?php elseif ($tab === 'system' && $isAdmin): ?>
  <?php
    $checks = is_array($data['checks'] ?? null) ? $data['checks'] : ['ok' => true, 'checks' => []];
    $audit = is_array($data['audit'] ?? null) ? $data['audit'] : [];
    $relInfo = is_array($data['installed_release'] ?? null) ? $data['installed_release'] : [];
  ?>
  <div class="ws-grid ws-grid--2" style="align-items:start;">
    <section class="ws-card ws-stack">
      <div class="ws-row ws-row--between">
        <h2>Environment &amp; Security Checks</h2>
        <span class="ws-badge <?= !empty($checks['ok']) ? 'ws-badge--pass' : 'ws-badge--fail' ?>">
          <?= !empty($checks['ok']) ? 'All Required Passed' : 'Attention Needed' ?>
        </span>
      </div>
      <ul class="ws-list ws-small">
        <?php foreach ((array) ($checks['checks'] ?? []) as $ck): ?>
          <li class="ws-list__row">
            <div>
              <strong><?= h((string) $ck['label']) ?></strong>
              <div class="ws-faint"><?= h((string) $ck['detail']) ?></div>
            </div>
            <span class="ws-badge ws-badge--<?= h((string) $ck['status']) ?>"><?= h((string) $ck['status']) ?></span>
          </li>
        <?php endforeach; ?>
      </ul>
      <div class="ws-small ws-faint">PHP <?= h(PHP_VERSION) ?></div>
      <?php $tickState = is_array($data['tick_state'] ?? null) ? $data['tick_state'] : []; ?>
      <div class="ws-small" data-ws-tick-status>
        <strong>Scheduled work</strong>
        <?php if (($tickState['last_run'] ?? '') === ''): ?>
          <span class="ws-faint">has not run yet.</span>
        <?php else: ?>
          last ran <?= h(str_replace('T', ' ', substr((string) $tickState['last_run'], 0, 16))) ?> UTC, triggered by <?= h((string) ($tickState['last_trigger'] ?? '')) ?>
          (<?= (int) ($tickState['last_drafts'] ?? 0) ?> draft(s) published, <?= (int) ($tickState['last_tasks'] ?? 0) ?> plugin task(s) run<?= ($tickState['last_error'] ?? '') !== '' ? '; failed: ' . h((string) $tickState['last_error']) : '' ?>).
          <?php foreach ((array) ($tickState['runs'] ?? []) as $by => $at): ?>
            <span class="ws-faint">Last by <?= h((string) $by) ?>: <?= h(str_replace('T', ' ', substr((string) $at, 0, 16))) ?>.</span>
          <?php endforeach; ?>
          <?php if (!empty($tickState['next_due'])): ?><span class="ws-faint">Next check after <?= h(gmdate('Y-m-d H:i', (int) $tickState['next_due'])) ?> UTC.</span><?php endif; ?>
        <?php endif; ?>
      </div>
    </section>

    <section class="ws-card ws-stack">
      <h2>Updates</h2>
      <p class="ws-small" style="margin:0;">
        Installed: <strong><?= h((string) ($relInfo['version'] ?? '2.0.0')) ?></strong>
        · build <code><?= h((string) ($relInfo['build'] ?? 'dev')) ?></code>
        <?php if (!empty($relInfo['date'])): ?>· <?= h((string) $relInfo['date']) ?><?php endif; ?>
      </p>
      <?php if (!empty($data['update_is_git'])): ?>
        <p class="ws-small ws-muted" style="margin:0;">This is a Git checkout &mdash; update with <code>git pull</code>. The dashboard updater is disabled so it cannot overwrite your working tree.</p>
      <?php else: ?>
        <p class="ws-small ws-muted" style="margin:0;">Updates are checksum-verified and never touch your pages, uploads, templates or user data. A rollback copy is kept automatically.</p>
        <div class="ws-row">
          <form method="post" action="<?= h($appUrl . '/index.php?action=settings-update-check') ?>">
            <?= $csrfField ?>
            <button type="submit" class="ws-btn ws-btn--sm">Check for updates</button>
          </form>
          <form method="post" action="<?= h($appUrl . '/index.php?action=settings-update-apply') ?>" data-ws-confirm="Download and install the latest WYSite release? Your content is not changed, and you can roll back afterwards.">
            <?= $csrfField ?>
            <button type="submit" class="ws-btn ws-btn--sm ws-btn--primary">Install update</button>
          </form>
          <?php if (!empty($data['update_has_rollback'])): ?>
            <form method="post" action="<?= h($appUrl . '/index.php?action=settings-update-rollback') ?>" data-ws-confirm="Roll back the last update? Program files return to their previous versions and files the update added are removed.">
              <?= $csrfField ?>
              <button type="submit" class="ws-btn ws-btn--sm ws-btn--danger-outline">Roll back last update</button>
            </form>
          <?php endif; ?>
        </div>
      <?php endif; ?>
    </section>

    <section class="ws-card ws-stack">
      <h2>Recent Audit Log</h2>
      <?php if ($audit === []): ?>
        <p class="ws-small ws-muted" style="margin:0;">No audit events recorded yet.</p>
      <?php else: ?>
        <div class="ws-table-wrap">
          <table class="ws-table">
            <thead>
              <tr>
                <th>Time (UTC)</th>
                <th>User</th>
                <th>Action</th>
                <th>Target</th>
              </tr>
            </thead>
            <tbody>
              <?php foreach ($audit as $ev): ?>
                <tr>
                  <td class="ws-mono ws-small ws-faint" style="white-space:nowrap;"><?= h(substr((string) ($ev['at'] ?? ''), 0, 19)) ?></td>
                  <td class="ws-small"><?= h((string) ($ev['actor'] ?? '')) ?></td>
                  <td><span class="ws-badge"><?= h((string) ($ev['action'] ?? '')) ?></span></td>
                  <td class="ws-mono ws-small"><?= h((string) ($ev['target'] ?? '')) ?></td>
                </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>
      <?php endif; ?>
    </section>
  </div>

<?php else: ?>
  <!-- My Account (all authenticated users) -->
  <?= $app->view()->renderPartial('settings/sign-in', ['methods' => $data['methods'], 'setup' => $data['setup'], 'new_codes' => $data['new_codes'], 'passkey_host' => $data['passkey_host']]) ?>
  <?php if (!empty($data['provider_configured'])): ?>
    <?php $myLink = is_array($data['provider_link'] ?? null) ? $data['provider_link'] : null; ?>
    <section class="ws-card ws-stack" style="max-width:520px; margin-bottom:16px;" data-ws-provider-link>
      <h2>Portal account</h2>
      <?php if ($myLink !== null): ?>
        <p class="ws-small" style="margin:0;">Linked to <strong><?= h($myLink['name'] !== '' ? $myLink['name'] : $myLink['email']) ?></strong><?= $myLink['email'] !== '' && $myLink['name'] !== '' ? ' (' . h($myLink['email']) . ')' : '' ?> since <?= h(substr($myLink['linked_at'], 0, 10)) ?>. Member-area pages are editable when you are signed in to the portal as this account and it allows editing.</p>
        <form method="post" action="<?= h($appUrl . '/index.php?action=account-provider-unlink') ?>">
          <?= $csrfField ?>
          <button type="submit" class="ws-btn">Unlink portal account</button>
        </form>
      <?php else: ?>
        <p class="ws-small" style="margin:0;">To edit member-area pages, link your portal account: sign in to the portal in this browser, then press the button.</p>
        <form method="post" action="<?= h($appUrl . '/index.php?action=account-provider-link') ?>">
          <?= $csrfField ?>
          <button type="submit" class="ws-btn ws-btn--primary">Link portal account</button>
        </form>
      <?php endif; ?>
    </section>
  <?php endif; ?>
  <section class="ws-card" style="max-width:520px;">
    <form method="post" action="<?= h($appUrl . '/index.php?action=settings-change-own-password') ?>" class="ws-stack">
      <?= $csrfField ?>
      <h2>Change My Password</h2>
      <p class="ws-small ws-muted" style="margin:0;">Signed in as <strong><?= h(is_array($user) ? (string) $user['username'] : '') ?></strong>.</p>
      <label class="ws-field">
        <span>Current Password</span>
        <input type="password" name="current_password" required autocomplete="current-password">
      </label>
      <label class="ws-field">
        <span>New Password (min 10 characters)</span>
        <input type="password" name="new_password" required minlength="10" autocomplete="new-password">
      </label>
      <label class="ws-field">
        <span>Confirm New Password</span>
        <input type="password" name="confirm_password" required minlength="10" autocomplete="new-password">
      </label>
      <div class="ws-row">
        <button type="submit" class="ws-btn ws-btn--primary">Update Password</button>
      </div>
    </form>
  </section>
<?php endif; ?>
