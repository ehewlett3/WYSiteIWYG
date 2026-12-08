<?php
declare(strict_types=1);

use function WYSite\h;

/** @var string $activeJobId */
$activeJobId = trim((string) ($data['active_job_id'] ?? ''));
if ($activeJobId === '') {
    return;
}
?>
<section class="ws-job-box" data-ws-job-runner="<?= h($activeJobId) ?>" aria-live="polite">
  <div class="ws-row ws-row--between">
    <div>
      <strong data-job-phase>Starting job…</strong>
      <span class="ws-mono ws-faint ws-small" style="margin-left:8px;"><?= h($activeJobId) ?></span>
    </div>
    <div class="ws-row">
      <span class="ws-badge ws-badge--adopted" data-job-percent>0%</span>
      <button type="button" class="ws-btn ws-btn--sm" data-job-pause>Pause</button>
      <button type="button" class="ws-btn ws-btn--sm ws-btn--danger-outline" data-job-cancel>Cancel</button>
    </div>
  </div>
  <div class="ws-progress-track">
    <div class="ws-progress-fill" data-job-bar></div>
  </div>
  <div class="ws-small ws-muted" data-job-stats>Preparing…</div>
  <div class="ws-flash" data-job-summary hidden></div>
  <pre class="ws-job-log" data-job-log>Connecting to job runner…</pre>
</section>
