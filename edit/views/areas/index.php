<?php
declare(strict_types=1);

use function WYSite\h;

/** @var \WYSite\App $app */
/** @var array<string, mixed> $data */
/** @var string $csrfField */

$appUrl = $app->appUrl();
$areas = is_array($data['areas'] ?? null) ? $data['areas'] : [];
$link = is_array($data['provider_link'] ?? null) ? $data['provider_link'] : null;
$me = is_array($data['provider_me'] ?? null) ? $data['provider_me'] : null;
?>
<section class="ws-card ws-stack" style="margin-bottom:16px;">
  <h2>Member areas</h2>
  <p class="ws-small ws-muted" style="margin:0;">
    Members-only pages, served by the membership app at their own addresses. They keep their own look unless an
    administrator gives the area a theme (Themes → Member-area themes); WYSite edits them in place. Whether you may
    edit is decided by your account there, not by your WYSite role.
  </p>
  <?php if (empty($data['provider_configured'])): ?>
    <p class="ws-small" style="margin:0;"><strong>No membership provider is set up</strong>, so these pages are read-only. An administrator can set it up under Settings → Member areas.</p>
  <?php elseif ($link === null): ?>
    <p class="ws-small" style="margin:0;"><strong>Your portal account isn't linked.</strong> <a href="<?= h($appUrl . '/index.php?action=settings&tab=account') ?>">Link it under Settings → My Account</a> to edit these pages.</p>
  <?php elseif ($me !== null && !$me['reachable']): ?>
    <p class="ws-small" style="margin:0;"><strong>The portal isn't answering</strong>; pages open read-only until it does.</p>
  <?php elseif ($me !== null && !$me['signed_in']): ?>
    <p class="ws-small" style="margin:0;"><strong>Sign in to the portal in this browser</strong> to edit (linked to <?= h($link['name'] !== '' ? $link['name'] : $link['email']) ?>).</p>
  <?php elseif ($me !== null && ($me['user']['link_id'] ?? '') !== $link['link_id']): ?>
    <p class="ws-small" style="margin:0;"><strong>You're signed in to the portal as someone else</strong> (<?= h((string) ($me['user']['name'] ?? '')) ?>); pages open read-only.</p>
  <?php else: ?>
    <p class="ws-small" style="margin:0;">Linked to the portal account of <strong><?= h($link['name'] !== '' ? $link['name'] : $link['email']) ?></strong>.</p>
  <?php endif; ?>
</section>

<?php if ($areas === []): ?>
  <section class="ws-card"><p class="ws-muted" style="margin:0;">No member areas are set up.</p></section>
<?php endif; ?>

<?php foreach ($areas as $area): ?>
  <section class="ws-card ws-stack" style="margin-bottom:16px;" data-ws-area="<?= h((string) $area['id']) ?>">
    <div class="ws-row ws-row--between">
      <div>
        <h2 style="margin:0;"><?= h((string) $area['label']) ?></h2>
        <div class="ws-small ws-faint"><code><?= h((string) $area['url_prefix']) ?></code> · <?= count($area['pages']) ?> page(s) · <?= $area['theme'] !== null ? 'Theme: ' . h((string) $area['theme_name']) : 'Its own look' ?></div>
      </div>
    </div>
    <?php if (!$area['writable']): ?>
      <p class="ws-small" style="margin:0;"><strong>WYSite can't write to <?= h((string) $area['dir']) ?>.</strong> Ask whoever runs the server to let the web server's user write there.</p>
    <?php endif; ?>
    <?php if ($area['pages'] !== []): ?>
      <ul class="ws-list">
        <?php foreach ($area['pages'] as $p): ?>
          <li class="ws-list__row">
            <?php $inTheme = ($p['mode'] ?? '') === 'adopted'; ?>
            <div>
              <strong><?= h((string) $p['title']) ?></strong>
              <div class="ws-small ws-faint"><code><?= h((string) $p['url']) ?></code><?= $area['theme'] !== null ? ' · ' . ($inTheme ? 'Area theme' : 'Own look') : '' ?></div>
            </div>
            <div class="ws-row">
              <?php if (!empty($data['is_admin']) && $area['theme'] !== null && ($inTheme || ($p['mode'] ?? '') === 'standalone_marked')): ?>
                <form method="post" action="<?= h($appUrl . '/index.php?action=area-page-theme') ?>"<?= $inTheme ? '' : ' data-ws-confirm="' . h('Use the area theme for this page? Its content blocks are kept; everything else is replaced by the theme’s layout. A revision of the page is kept.') . '"' ?>>
                  <?= $csrfField ?>
                  <input type="hidden" name="path" value="<?= h((string) $p['key']) ?>">
                  <input type="hidden" name="op" value="<?= $inTheme ? 'detach' : 'adopt' ?>">
                  <button type="submit" class="ws-btn ws-btn--sm"><?= $inTheme ? 'Keep its own look' : 'Use the area theme' ?></button>
                </form>
              <?php endif; ?>
              <a class="ws-btn ws-btn--sm ws-btn--primary" href="<?= h($appUrl . '/index.php?action=preview&path=' . rawurlencode((string) $p['key'])) ?>">Open</a>
            </div>
          </li>
        <?php endforeach; ?>
      </ul>
    <?php endif; ?>
    <?php if ($area['has_template']): ?>
      <form method="post" action="<?= h($appUrl . '/index.php?action=area-page-create') ?>" class="ws-row" style="align-items:end; flex-wrap:wrap;">
        <?= $csrfField ?>
        <input type="hidden" name="area" value="<?= h((string) $area['id']) ?>">
        <label class="ws-field" style="flex:2;">
          <span>New page title</span>
          <input type="text" name="title" required maxlength="300">
        </label>
        <label class="ws-field" style="flex:1;">
          <span>File <small class="ws-faint">(optional, e.g. history/founding.html)</small></span>
          <input type="text" name="page_path" maxlength="200">
        </label>
        <button type="submit" class="ws-btn">New page</button>
      </form>
    <?php else: ?>
      <p class="ws-small ws-muted" style="margin:0;">New pages are copied from <code><?= h((string) $area['dir']) ?>/_template.html</code>, which doesn't exist yet (or come from the area's theme, once it has one).</p>
    <?php endif; ?>
  </section>
<?php endforeach; ?>
