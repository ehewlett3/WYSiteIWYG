<?php
/**
 * IMP-3: "Tidy imported files" panel for Migrate step 6 and Tools. Needs $app
 * and $appUrl. Shows what under assets/imported/ nothing uses (count and size),
 * a button that runs the import-cleanup job with the progress bar, an undo for
 * the last run, and the references to local files that do not exist.
 * Self-contained, no inline script; dashboard.js drives the job form.
 */

use WYSiteIWYG\Csrf;
use WYSiteIWYG\ImportCleanup;
use function WYSiteIWYG\h;

$wysiteCleanup = $app['importCleanup'];
$wysiteScan = $wysiteCleanup->scan();
$wysiteLastRun = $wysiteCleanup->lastRun();
$wysiteMissing = isset($app['report']) ? $app['report']->missingAssets() : [];
?>
<div class="wysite-import-cleanup" data-wysite-import-cleanup>
  <?php if ($wysiteScan['count'] === 0): ?>
    <p class="wysite-muted">Nothing under <code>assets/imported/</code> is unused (<?= (int) $wysiteScan['total'] ?> file(s) checked).</p>
  <?php else: ?>
    <p><strong><?= (int) $wysiteScan['count'] ?> of <?= (int) $wysiteScan['total'] ?> imported file(s)</strong> are not used by any page, stylesheet, template or setting (<?= h(ImportCleanup::formatBytes((int) $wysiteScan['bytes'])) ?>). They move to a trash folder and the clean-up can be undone.</p>
    <form method="post" action="<?= h($appUrl) ?>/index.php?action=job-start" data-wysite-job="import-cleanup" data-wysite-confirm="Move the unused imported files to the trash? You can undo it afterwards.">
      <input type="hidden" name="csrf_token" value="<?= h(Csrf::token()) ?>">
      <input type="hidden" name="job_type" value="import-cleanup">
      <button class="wysite-button" type="submit">Remove unused imported files</button>
      <?php include __DIR__ . '/job-progress.php'; ?>
    </form>
    <details>
      <summary>Show the files</summary>
      <ul>
        <?php foreach (array_slice($wysiteScan['files'], 0, 200) as $wysiteFile): ?>
          <li><code><?= h($wysiteFile['path']) ?></code> <span class="wysite-muted">(<?= h(ImportCleanup::formatBytes((int) $wysiteFile['bytes'])) ?>)</span></li>
        <?php endforeach; ?>
        <?php if ($wysiteScan['count'] > 200): ?><li class="wysite-muted">and <?= (int) $wysiteScan['count'] - 200 ?> more</li><?php endif; ?>
      </ul>
    </details>
  <?php endif; ?>
  <?php if ($wysiteLastRun !== null): ?>
    <form method="post" action="<?= h($appUrl) ?>/index.php?action=import-cleanup-undo" data-wysite-confirm="Put back every file the last clean-up moved?">
      <input type="hidden" name="csrf_token" value="<?= h(Csrf::token()) ?>">
      <input type="hidden" name="run" value="<?= h($wysiteLastRun) ?>">
      <button class="wysite-button wysite-button--ghost" type="submit">Undo the last clean-up (<?= h($wysiteLastRun) ?>)</button>
    </form>
  <?php endif; ?>
  <h3>Missing files</h3>
  <?php if ($wysiteMissing === []): ?>
    <p class="wysite-muted">Every image, stylesheet and file the pages refer to exists.</p>
  <?php else: ?>
    <p><strong><?= count($wysiteMissing) ?></strong> reference(s) point at files that do not exist.</p>
    <div class="wysite-table-wrap">
      <table class="wysite-table">
        <thead><tr><th>Found in</th><th>Missing file</th></tr></thead>
        <tbody>
          <?php foreach (array_slice($wysiteMissing, 0, 200) as $wysiteRow): ?>
            <tr><td><code><?= h($wysiteRow['page']) ?></code></td><td><code><?= h($wysiteRow['target']) ?></code></td></tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  <?php endif; ?>
</div>
