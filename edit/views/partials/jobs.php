<?php
/**
 * THM-3: unfinished bulk jobs with Resume and Cancel, plus "Rebuild every
 * page". Needs $app and $appUrl; kept self-contained so the Tools/Migrate UI
 * can include it as is.
 */

use WYSiteIWYG\Csrf;
use function WYSiteIWYG\h;

$wysiteJobs = \WYSiteIWYG\Jobs::forApp($app)->unfinished();
?>
<div class="wysite-jobs" data-wysite-jobs>
  <?php foreach ($wysiteJobs as $wysiteJob): ?>
    <div class="wysite-flash wysite-flash--error">
      Unfinished: <strong><?= h($wysiteJob['label']) ?></strong>,
      <?= (int) $wysiteJob['percent'] ?>% done, at “<?= h($wysiteJob['step_label']) ?>”
      (<?= h($wysiteJob['status']) ?><?= $wysiteJob['error'] !== '' ? ': ' . h($wysiteJob['error']) : '' ?>, started <?= h(gmdate('Y-m-d H:i', (int) $wysiteJob['created'])) ?> UTC).
      <form method="post" action="<?= h($appUrl) ?>/index.php?action=job-run" class="wysite-inline-form" data-wysite-job-resume>
        <input type="hidden" name="csrf_token" value="<?= h(Csrf::token()) ?>">
        <input type="hidden" name="job" value="<?= h($wysiteJob['id']) ?>">
        <button type="submit" class="wysite-button">Resume</button>
        <?php include __DIR__ . '/job-progress.php'; ?>
      </form>
      <form method="post" action="<?= h($appUrl) ?>/index.php?action=job-cancel" class="wysite-inline-form" data-wysite-confirm="Stop this job? Pages it has not reached yet keep their current version; the backup taken at its start is in Backups.">
        <input type="hidden" name="csrf_token" value="<?= h(Csrf::token()) ?>">
        <input type="hidden" name="job" value="<?= h($wysiteJob['id']) ?>">
        <button type="submit" class="wysite-button wysite-button--ghost">Cancel</button>
      </form>
    </div>
  <?php endforeach; ?>
  <?php if ($wysiteJobsRebuild ?? true): /* the Migrate flow passes false: it has no use for this button */ ?>
  <form method="post" action="<?= h($appUrl) ?>/index.php?action=job-start" class="wysite-inline-form" data-wysite-job="rebuild-all" data-wysite-confirm="Re-render every page with its current template? A backup is taken first.">
    <input type="hidden" name="csrf_token" value="<?= h(Csrf::token()) ?>">
    <input type="hidden" name="job_type" value="rebuild-all">
    <button type="submit" class="wysite-button wysite-button--ghost">Rebuild every page</button>
    <?php include __DIR__ . '/job-progress.php'; ?>
  </form>
  <?php endif; ?>
</div>
