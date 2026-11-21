<?php
declare(strict_types=1);

// Migrate step 5: convert the pages and apply the look as one job (the "convert" job), with
// a progress bar, then the result: what was converted and the consistency report.
if (!isset($appUrl, $user, $facts, $migration)) {
    http_response_code(404);
    exit;
}

use WYSiteIWYG\Csrf;
use function WYSiteIWYG\h;

$convert = $facts['convert'];
$deriveTheme = $migration['look'] === 'original' || $migration['look'] === '';
$hasMap = $facts['map'] !== null;
$wysiteJobsRebuild = false; // partials/jobs.php: list unfinished jobs only
$lookNames = ['original' => 'keep the original look', 'copy' => 'copy another site\'s look', 'ai' => 'design with AI', 'builtin' => 'a built-in theme'];
?>
<section class="wysite-panel" aria-labelledby="migrate-step-title">
  <div class="wysite-panel__heading">
    <div>
      <p class="wysite-kicker">Step 5 of 6</p>
      <h2 id="migrate-step-title">Convert the pages and apply the look</h2>
    </div>
  </div>
  <?php include dirname(__DIR__) . '/partials/jobs.php'; /* unfinished jobs with Resume and Cancel */ ?>

  <?php if ($convert !== null): ?>
    <?php
      $report = (array) $convert['report'];
      $conversion = (array) ($report['conversion'] ?? []);
      $differPaths = (array) ($report['differ_paths'] ?? []);
    ?>
    <div class="wysite-flash wysite-flash--success" role="status">
      <strong>Converted.</strong> The last run finished <?= h(gmdate('Y-m-d H:i', (int) $convert['updated'])) ?> UTC.
    </div>
    <h3>Consistency report</h3>
    <ul>
      <?php if ($conversion !== []): ?>
        <li><?= (int) ($conversion['converted'] ?? 0) ?> page(s) converted<?= (int) ($conversion['skipped'] ?? 0) > 0 ? ', ' . (int) $conversion['skipped'] . ' skipped' : '' ?><?= (int) ($conversion['failed'] ?? 0) > 0 ? ', <strong>' . (int) $conversion['failed'] . ' failed</strong>' : '' ?>.</li>
        <?php if ((int) ($conversion['needs_attention'] ?? 0) > 0): ?>
          <li><?= (int) $conversion['needs_attention'] ?> page(s) need attention: open <a href="<?= h($appUrl) ?>/index.php?action=migrate&amp;step=3">Review</a> to pick their content by hand, then convert again.</li>
        <?php endif; ?>
      <?php endif; ?>
      <?php if (isset($report['checked'])): ?>
        <li>Checked <?= (int) $report['checked'] ?> page(s) against a fresh render: <?= (int) ($report['differ'] ?? 0) === 0 ? 'all match' : '<strong>' . (int) $report['differ'] . ' differ</strong>' ?>; <?= (int) ($report['excluded'] ?? 0) ?> excluded by their own setting.</li>
      <?php endif; ?>
      <?php if ($differPaths !== []): ?>
        <li>Differ: <?php foreach (array_slice($differPaths, 0, 10) as $differPath): ?><code><?= h((string) $differPath) ?></code> <?php endforeach; ?><?= count($differPaths) > 10 ? 'and ' . (count($differPaths) - 10) . ' more' : '' ?></li>
      <?php endif; ?>
    </ul>
    <?php if ($convert['messages'] !== []): ?>
      <details>
        <summary>Everything the job reported</summary>
        <pre class="wysite-import-progress__log"><?= h(implode("\n", $convert['messages'])) ?></pre>
      </details>
    <?php endif; ?>
    <div class="wysite-hero-actions">
      <a class="wysite-button" href="<?= h($appUrl) ?>/index.php?action=migrate&amp;step=6">Continue to tidy up</a>
    </div>
  <?php endif; ?>
</section>

<section class="wysite-panel" aria-labelledby="migrate-run-title">
  <div class="wysite-panel__heading">
    <div>
      <p class="wysite-kicker"><?= $convert !== null ? 'Run it again' : 'Run' ?></p>
      <h3 id="migrate-run-title">Convert and apply</h3>
    </div>
  </div>
  <?php if (!$hasMap): ?>
    <p class="wysite-muted">Analyse the pages first: <a href="<?= h($appUrl) ?>/index.php?action=migrate&amp;step=3">go to Review</a>.</p>
  <?php else: ?>
    <p class="wysite-muted">Your look: <strong><?= h($lookNames[$migration['look']] ?? 'not chosen yet') ?></strong> (<a href="<?= h($appUrl) ?>/index.php?action=migrate&amp;step=4">change</a>). A backup is taken first and the job saves its place, so it can be resumed.</p>
    <form method="post" action="<?= h($appUrl) ?>/index.php?action=import-map-apply" class="wysite-form" data-wysite-job="convert" data-wysite-confirm="Run the selected steps? A backup is taken first.">
      <input type="hidden" name="csrf_token" value="<?= h(Csrf::token()) ?>">
      <label class="wysite-checkbox"><input type="checkbox" name="create_theme" value="1"<?= $deriveTheme ? ' checked' : '' ?> data-wysite-derived-toggle><span>Create a theme from this site's layouts (stylesheets, fonts and images are copied into the theme)</span></label>
      <label><span>Theme name</span><input type="text" name="theme_name" placeholder="My imported site"></label>
      <label class="wysite-checkbox"><input type="checkbox" name="rights_confirmed" value="1"><span>I have the right to reuse this site's design and assets</span></label>
      <label class="wysite-checkbox"><input type="checkbox" name="apply_theme" value="1"<?= $deriveTheme ? ' checked' : '' ?>><span>Apply that theme to the whole site</span></label>
      <label class="wysite-checkbox"><input type="checkbox" name="use_menu" value="1" checked><span>Use the imported menu as the site menu</span></label>
      <label class="wysite-checkbox"><input type="checkbox" name="convert_pages" value="1" checked><span>Turn every imported page into an editable page, using the content regions found in Review</span></label>
      <label class="wysite-checkbox"><input type="checkbox" name="clean_markup" value="1"<?= $deriveTheme ? '' : ' checked' ?> data-wysite-clean-markup><span>Clean up page-builder markup in the content (helps when you apply a different theme)</span></label>
      <p class="wysite-muted" data-wysite-clean-note>The theme made from this site keeps the old class names working, so cleaning is off. It turns on by itself if you do not create the theme from this site.</p>
      <button class="wysite-button" type="submit"><?= $convert !== null ? 'Convert again' : 'Convert and apply' ?></button>
      <?php include dirname(__DIR__) . '/partials/job-progress.php'; ?>
    </form>
  <?php endif; ?>
  <div class="wysite-hero-actions">
    <a class="wysite-button wysite-button--ghost" href="<?= h($appUrl) ?>/index.php?action=migrate&amp;step=4">Back</a>
  </div>
</section>
