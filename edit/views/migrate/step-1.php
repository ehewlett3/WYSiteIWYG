<?php
declare(strict_types=1);

// Migrate step 1: where the site comes from. The choice is saved (migration.local.json);
// the preselected option comes from the detected site type (INST-2).
if (!isset($appUrl, $suggestedSource)) {
    http_response_code(404);
    exit;
}

use WYSiteIWYG\Csrf;
use WYSiteIWYG\MigrationFlow;
use function WYSiteIWYG\h;

$sourceHelp = [
    'folder' => 'HTML pages already sit in this folder. They are listed, then turned into editable pages. Nothing changes until you say so.',
    'wordpress' => 'Reads posts, pages, dates and tags straight from the site\'s WordPress API when it has one. Far fewer requests than crawling.',
    'wxr' => 'The most faithful copy: WordPress → Tools → Export → All content gives an .xml file to upload.',
    'website' => 'Crawls the site\'s pages and copies their images and files. Works on any website, but is slower.',
];
?>
<section class="wysite-panel" aria-labelledby="migrate-step-title">
  <div class="wysite-panel__heading">
    <div>
      <p class="wysite-kicker">Step 1 of 6</p>
      <h2 id="migrate-step-title">Where does the site come from?</h2>
    </div>
  </div>
  <?php if ($facts['staged'] > 0 || $facts['candidates'] > 0 || $facts['hosts'] !== []): ?>
    <p class="wysite-muted">Pages are already here (<?= (int) $facts['staged'] ?> staged, <?= (int) $facts['candidates'] ?> not yet editable<?= $facts['hosts'] !== [] ? ', imported from ' . h(implode(', ', $facts['hosts'])) : '' ?>). Choosing a source again does not remove any of them.</p>
  <?php endif; ?>
  <form method="post" action="<?= h($appUrl) ?>/index.php?action=migrate-save" class="wysite-form">
    <input type="hidden" name="csrf_token" value="<?= h(Csrf::token()) ?>">
    <input type="hidden" name="what" value="source">
    <fieldset class="wysite-form">
      <legend class="wysite-visually-hidden">Source of the site</legend>
      <?php foreach (MigrationFlow::SOURCES as $id => $label): ?>
        <label class="wysite-checkbox">
          <input type="radio" name="source" value="<?= h($id) ?>"<?= $id === $suggestedSource ? ' checked' : '' ?>>
          <span><strong><?= h($label) ?></strong><br><span class="wysite-muted"><?= h($sourceHelp[$id]) ?></span></span>
        </label>
      <?php endforeach; ?>
    </fieldset>
    <button class="wysite-button" type="submit">Continue to import</button>
  </form>
</section>
