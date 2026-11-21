<?php
defined('WYSITE_APP') || exit;
/** @var \WYSiteIWYG\Plugins\PluginContext $ctx */
$modeLabels = ['closed' => 'closed (administrators create members)', 'invite' => 'by invitation', 'approval' => 'open, with approval'];
$groupNames = array_column($groups, 'name');
$actionUrl = static fn(string $name): string => $ctx->actionUrl($name);
?>
<section class="wysite-panel">
  <div class="wysite-panel__heading">
    <div><p class="wysite-kicker">Visitor accounts</p><h2>Members</h2></div>
    <a class="wysite-button wysite-button--ghost" href="<?= $h($ctx->url('settings')) ?>">Settings</a>
  </div>
  <p>Registration is <strong><?= $h($modeLabels[$mode] ?? $mode) ?></strong>. People sign in at <a href="<?= $h($self->publicUrl($ctx, 'login')) ?>"><?= $h($self->publicUrl($ctx, 'login')) ?></a>. Editors can sign in there too: administrators belong to every group, other editors to the group <code>editors</code>.</p>
  <?php if ($pending > 0): ?><p class="wysite-alert wysite-alert--warning"><?= (int) $pending ?> account<?= $pending === 1 ? ' is' : 's are' ?> waiting for approval.</p><?php endif; ?>

  <form method="get" class="wysite-form wysite-form--inline" action="<?= $h($ctx->url('members')) ?>">
    <input type="hidden" name="action" value="plugin"><input type="hidden" name="plugin" value="members"><input type="hidden" name="page" value="members">
    <label class="wysite-field"><span>Search</span><input type="search" name="q" value="<?= $h($query) ?>"></label>
    <label class="wysite-field"><span>Status</span>
      <select name="status"><option value="">All</option><?php foreach (['active', 'pending', 'disabled'] as $s): ?><option value="<?= $h($s) ?>"<?= $status === $s ? ' selected' : '' ?>><?= $h($s) ?></option><?php endforeach; ?></select></label>
    <button class="wysite-button" type="submit">Filter</button>
  </form>

  <?php if ($members === []): ?><p class="wysite-muted">No members yet.</p><?php endif; ?>
  <?php foreach ($members as $m): ?>
    <form method="post" class="wysite-card members-row" action="<?= $h($actionUrl('member-save')) ?>">
      <?= $ctx->csrfField() ?>
      <input type="hidden" name="id" value="<?= (int) $m->id ?>">
      <p><strong><?= $h($m->username) ?></strong> <span class="wysite-muted">(<?= $h($m->source === 'editor' ? 'editor account' : 'member') ?><?= $m->email !== '' ? ', ' . $h($m->email) : '' ?>)</span>
        <?= $m->lastLoginAt !== null ? '<small class="wysite-muted">last sign-in ' . $h($m->lastLoginAt) . ' UTC</small>' : '' ?></p>
      <?php if ($m->source === 'local'): ?>
        <label class="wysite-field"><span>Display name</span><input type="text" name="display_name" value="<?= $h($m->displayName) ?>"></label>
        <label class="wysite-field"><span>Status</span>
          <select name="status"><?php foreach (['active', 'pending', 'disabled'] as $s): ?><option value="<?= $h($s) ?>"<?= $m->status === $s ? ' selected' : '' ?>><?= $h($s) ?></option><?php endforeach; ?></select></label>
        <fieldset class="wysite-field"><legend>Groups</legend>
          <?php foreach ($groupNames as $g): if ($g === 'editors') { continue; } ?>
            <label><input type="checkbox" name="groups[]" value="<?= $h($g) ?>"<?= $m->inGroup($g) ? ' checked' : '' ?>> <?= $h($g) ?></label>
          <?php endforeach; ?></fieldset>
      <?php else: ?>
        <p class="wysite-muted">Groups: <?= $h($m->isAdmin ? 'all (administrator)' : 'editors') ?>. Managed through the editor account.</p>
      <?php endif; ?>
      <div class="wysite-hero-actions">
        <?php if ($m->source === 'local'): ?><button class="wysite-button" type="submit">Save</button><?php endif; ?>
        <?php if ($m->status === 'pending'): ?><button class="wysite-button" type="submit" formaction="<?= $h($actionUrl('member-approve')) ?>">Approve</button><?php endif; ?>
        <?php if ($m->source === 'local'): ?><button class="wysite-button wysite-button--ghost" type="submit" formaction="<?= $h($actionUrl('member-reset')) ?>">Password reset link</button><?php endif; ?>
        <button class="wysite-button wysite-button--danger" type="submit" formaction="<?= $h($actionUrl('member-delete')) ?>" data-members-confirm="Delete <?= $h($m->username) ?>? Their sessions end immediately.">Delete</button>
      </div>
    </form>
  <?php endforeach; ?>

  <h3>Add a member</h3>
  <form method="post" class="wysite-form" action="<?= $h($actionUrl('member-create')) ?>">
    <?= $ctx->csrfField() ?>
    <label class="wysite-field"><span>Username</span><input type="text" name="username" required autocomplete="off"></label>
    <label class="wysite-field"><span>Display name</span><input type="text" name="display_name"></label>
    <label class="wysite-field"><span>Email</span><input type="email" name="email" autocomplete="off"></label>
    <label class="wysite-field"><span>Password (at least <?= (int) \WYSiteIWYG\PluginMembers\Accounts::MIN_PASSWORD ?> characters)</span><input type="password" name="password" required autocomplete="new-password"></label>
    <fieldset class="wysite-field"><legend>Groups</legend>
      <?php foreach ($groupNames as $g): if ($g === 'editors') { continue; } ?><label><input type="checkbox" name="groups[]" value="<?= $h($g) ?>"> <?= $h($g) ?></label> <?php endforeach; ?></fieldset>
    <button class="wysite-button" type="submit">Add member</button>
  </form>
</section>

<section class="wysite-panel">
  <div class="wysite-panel__heading"><div><p class="wysite-kicker">Single-use links</p><h2>Invitations</h2></div></div>
  <p>No email is sent: create a link and pass it on yourself.</p>
  <form method="post" class="wysite-form" action="<?= $h($actionUrl('invite-create')) ?>">
    <?= $ctx->csrfField() ?>
    <label class="wysite-field"><span>Note (who is it for?)</span><input type="text" name="note" maxlength="120"></label>
    <fieldset class="wysite-field"><legend>Join these groups</legend>
      <?php foreach ($groupNames as $g): if ($g === 'editors') { continue; } ?><label><input type="checkbox" name="groups[]" value="<?= $h($g) ?>"> <?= $h($g) ?></label> <?php endforeach; ?></fieldset>
    <button class="wysite-button" type="submit">Create invitation link</button>
  </form>
  <?php if ($invites !== []): ?>
    <table class="wysite-table"><thead><tr><th>Note</th><th>Status</th><th></th></tr></thead><tbody>
    <?php foreach ($invites as $i): ?>
      <tr><td><?= $h($i['note'] !== '' ? $i['note'] : 'Invitation #' . $i['id']) ?></td>
        <td><?= $i['used_at'] !== null ? 'used' : ($i['expires_at'] <= $now ? 'expired' : 'open until ' . $h(gmdate('Y-m-d H:i', $i['expires_at'])) . ' UTC') ?></td>
        <td><form method="post" action="<?= $h($actionUrl('invite-revoke')) ?>"><?= $ctx->csrfField() ?><input type="hidden" name="id" value="<?= (int) $i['id'] ?>"><button class="wysite-button wysite-button--ghost" type="submit">Remove</button></form></td></tr>
    <?php endforeach; ?></tbody></table>
  <?php endif; ?>
</section>

<section class="wysite-panel">
  <div class="wysite-panel__heading"><div><p class="wysite-kicker">Access control</p><h2>Groups</h2></div></div>
  <table class="wysite-table"><thead><tr><th>Name</th><th>Label</th><th>Members</th><th></th></tr></thead><tbody>
  <?php foreach ($groups as $g): ?>
    <tr><td><code><?= $h($g['name']) ?></code></td><td><?= $h($g['label']) ?></td><td><?= $g['name'] === 'editors' ? 'editor accounts' : (int) $g['members'] ?></td>
      <td><?php if ($g['name'] !== 'editors'): ?><form method="post" action="<?= $h($actionUrl('group-delete')) ?>"><?= $ctx->csrfField() ?><input type="hidden" name="name" value="<?= $h($g['name']) ?>"><button class="wysite-button wysite-button--ghost" type="submit" data-members-confirm="Delete the group <?= $h($g['name']) ?>?">Delete</button></form><?php endif; ?></td></tr>
  <?php endforeach; ?></tbody></table>
  <form method="post" class="wysite-form wysite-form--inline" action="<?= $h($actionUrl('group-save')) ?>">
    <?= $ctx->csrfField() ?>
    <label class="wysite-field"><span>Group name</span><input type="text" name="name" required pattern="[a-z0-9][a-z0-9_-]*" placeholder="staff"></label>
    <label class="wysite-field"><span>Label</span><input type="text" name="label"></label>
    <button class="wysite-button" type="submit">Add or rename group</button>
  </form>
</section>

<section class="wysite-panel">
  <div class="wysite-panel__heading"><div><p class="wysite-kicker">Members-only content</p><h2>Protected folders</h2></div></div>
  <p>A protected folder of this site is served only to signed-in members of the groups you pick (none selected: any member). WYSite writes a marked <code>.htaccess</code> into the folder that sends every non-PHP request through the sign-in gate, then checks that the folder really is closed. Protected folders are left out of page scans, the sitemap and imports.</p>
  <?php foreach ($folders as $folder => $info): ?>
    <div class="wysite-card">
      <p><strong><?= $h($folder) ?>/</strong> — <?= $info['groups'] === [] ? 'any member' : 'groups: ' . $h(implode(', ', $info['groups'])) ?>
        <?php if (!$folderObject->htaccessInPlace($folder)): ?><span class="wysite-alert wysite-alert--error">The protecting .htaccess is missing: save the folder again.</span><?php endif; ?></p>
      <?php if ($folderObject->hasPhp($folder)): ?>
        <p>This folder has PHP files. The gate cannot guard PHP, so put this at the top of the app's entry file:</p>
        <pre><code><?= $h($folderObject->facadeSnippet(dirname($ctx->dir(), 2), $ctx->rootPath())) ?></code></pre>
      <?php endif; ?>
      <form method="post" class="wysite-hero-actions" action="<?= $h($actionUrl('folder-check')) ?>">
        <?= $ctx->csrfField() ?><input type="hidden" name="folder" value="<?= $h($folder) ?>">
        <button class="wysite-button" type="submit">Check protection</button>
        <button class="wysite-button wysite-button--ghost" type="submit" formaction="<?= $h($actionUrl('folder-remove')) ?>" data-members-confirm="Make <?= $h($folder) ?>/ public again?">Make public again</button>
      </form>
    </div>
  <?php endforeach; ?>
  <form method="post" class="wysite-form" action="<?= $h($actionUrl('folder-save')) ?>">
    <?= $ctx->csrfField() ?>
    <label class="wysite-field"><span>Folder of the site</span><input type="text" name="folder" list="members-site-folders" required placeholder="wiki"></label>
    <datalist id="members-site-folders"><?php foreach ($siteFolders as $f): ?><option value="<?= $h($f) ?>"><?php endforeach; ?></datalist>
    <fieldset class="wysite-field"><legend>Allowed groups (none: any member)</legend>
      <?php foreach ($groupNames as $g): ?><label><input type="checkbox" name="groups[]" value="<?= $h($g) ?>"> <?= $h($g) ?></label> <?php endforeach; ?></fieldset>
    <button class="wysite-button" type="submit">Protect folder</button>
  </form>
  <h3>For a separate PHP app</h3>
  <p>An app outside WYSite (a wiki, say) can use the same sign-in:</p>
  <pre><code><?= $h($folderObject->facadeSnippet(dirname($ctx->dir(), 2), $ctx->rootPath())) ?></code></pre>
</section>
