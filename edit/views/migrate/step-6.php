<?php
declare(strict_types=1);

// Migrate step 6: tidy up and go live. Each item shows what it found, computed now:
// duplicate-file clean-up (and, from IMP-3, unreferenced files), broken links and forms from
// the site report, the redirect list, replacing the old domain, the public URL.
if (!isset($appUrl, $user, $facts, $migration)) {
    http_response_code(404);
    exit;
}

use WYSiteIWYG\Csrf;
use function WYSiteIWYG\h;

$hosts = $facts['hosts'];
$publicUrl = (string) $facts['public_url'];
$embedHosts = $settings->embedHosts() ?: \WYSiteIWYG\Sanitizer::defaultEmbedHosts();
try {
    $findings = $siteReport->migrationReport($hosts, $embedHosts);
} catch (Throwable) {
    $findings = [];
}
$findingTypes = [];
foreach ($findings as $pageFindings) {
    foreach ($pageFindings as $finding) {
        $findingTypes[$finding['type']] = ($findingTypes[$finding['type']] ?? 0) + 1;
    }
}
$hasRedirects = is_file(($app['editPath'] ?? $app['edit']) . '/storage/redirects.txt');
$replaceQuery = $hosts !== []
    ? '&find=' . rawurlencode('https://' . $hosts[0]) . ($publicUrl !== '' ? '&replace=' . rawurlencode(rtrim($publicUrl, '/')) : '')
    : '';
?>
<section class="wysite-panel" aria-labelledby="migrate-step-title">
  <div class="wysite-panel__heading">
    <div>
      <p class="wysite-kicker">Step 6 of 6</p>
      <h2 id="migrate-step-title">Tidy up and go live</h2>
    </div>
  </div>
  <?php if ($migration['finished_at'] !== ''): ?>
    <div class="wysite-flash wysite-flash--success" role="status">Marked as finished on <?= h(substr($migration['finished_at'], 0, 10)) ?>. You can still use everything below.</div>
  <?php endif; ?>
</section>

<section class="wysite-panel" aria-labelledby="migrate-cleanup-title">
  <h3 id="migrate-cleanup-title">Clean up the files</h3>
  <p class="wysite-muted">
    <?= $facts['cleanup_run'] !== null ? 'The duplicate clean-up has run (' . h((string) $facts['cleanup_run']) . '); it can be undone from the same page.' : 'Imported files that are identical are merged into one, and pages that every link pointed at are updated. Nothing has been merged yet.' ?>
  </p>
  <p><a class="wysite-button wysite-button--ghost" href="<?= h($appUrl) ?>/index.php?action=import-dedupe">Find duplicate imported files</a></p>
  <?php include __DIR__ . '/hooks/unreferenced-files.php'; /* IMP-3 */ ?>
</section>

<section class="wysite-panel" aria-labelledby="migrate-links-title">
  <h3 id="migrate-links-title">Broken links and forms</h3>
  <?php if ($findings === []): ?>
    <p class="wysite-muted">The site report found nothing that needs a look.</p>
  <?php else: ?>
    <p><?= count($findings) ?> page(s) have something that needs a look:
      <?php foreach ($findingTypes as $type => $count): ?><span class="wysite-status wysite-status--warn"><?= h((string) $type) ?>: <?= (int) $count ?></span> <?php endforeach; ?>
    </p>
  <?php endif; ?>
  <p><a class="wysite-button wysite-button--ghost" href="<?= h($appUrl) ?>/index.php?action=report">Open the site report</a></p>
</section>

<section class="wysite-panel" aria-labelledby="migrate-redirects-title">
  <h3 id="migrate-redirects-title">Redirects from the old addresses</h3>
  <?php if ($hasRedirects): ?>
    <p class="wysite-muted">Old query-string addresses (<code>?p=123</code>) redirect to their new pages through a block in the root <code>.htaccess</code>. On nginx or another server, download the list and add it to the server configuration.</p>
    <p><a class="wysite-button wysite-button--ghost" href="<?= h($appUrl) ?>/index.php?action=redirects-download">Download the redirect list</a></p>
  <?php else: ?>
    <p class="wysite-muted">No old query-string addresses were recorded, so there is nothing to download.</p>
  <?php endif; ?>
</section>

<section class="wysite-panel" aria-labelledby="migrate-domain-title">
  <h3 id="migrate-domain-title">Point links at the new address</h3>
  <?php if ($hosts !== []): ?>
    <p class="wysite-muted">Pages may still contain links to the old site (<code><?= h(implode(', ', $hosts)) ?></code>). The search &amp; replace page opens with the old address filled in; add the new one and preview before you apply.</p>
    <p><a class="wysite-button wysite-button--ghost" href="<?= h($appUrl) ?>/index.php?action=search-replace<?= h($replaceQuery) ?>">Replace <?= h($hosts[0]) ?> in links</a></p>
  <?php else: ?>
    <p class="wysite-muted">No old site address was recorded. If links still point at the old domain, use <a href="<?= h($appUrl) ?>/index.php?action=search-replace">search &amp; replace</a>.</p>
  <?php endif; ?>
</section>

<section class="wysite-panel" aria-labelledby="migrate-public-title">
  <h3 id="migrate-public-title">The public address</h3>
  <p class="wysite-muted">Used in the sitemap, feeds and canonical links. <?= $publicUrl === '' ? 'Not set yet.' : 'Currently <code>' . h($publicUrl) . '</code>.' ?></p>
  <form method="post" action="<?= h($appUrl) ?>/index.php?action=migrate-save" class="wysite-form">
    <input type="hidden" name="csrf_token" value="<?= h(Csrf::token()) ?>">
    <input type="hidden" name="what" value="public-url">
    <label><span>Public site URL</span><input type="url" name="canonical_base_url" placeholder="https://example.org/" value="<?= h($publicUrl) ?>"></label>
    <button class="wysite-button" type="submit">Save the address</button>
  </form>
  <?php include __DIR__ . '/hooks/directory-index.php'; /* IMP-9 */ ?>
</section>

<section class="wysite-panel" aria-labelledby="migrate-finish-title">
  <h3 id="migrate-finish-title">Finish</h3>
  <form method="post" action="<?= h($appUrl) ?>/index.php?action=migrate-save" class="wysite-inline-form">
    <input type="hidden" name="csrf_token" value="<?= h(Csrf::token()) ?>">
    <input type="hidden" name="what" value="<?= $migration['finished_at'] !== '' ? 'reopen' : 'finish' ?>">
    <button class="wysite-button<?= $migration['finished_at'] !== '' ? ' wysite-button--ghost' : '' ?>" type="submit"><?= $migration['finished_at'] !== '' ? 'Mark as not finished' : 'Mark the migration as finished' ?></button>
    <a class="wysite-button wysite-button--ghost" href="<?= h($appUrl) ?>/index.php">Go to the dashboard</a>
  </form>
</section>
