<?php
declare(strict_types=1);

// Migrate step 2: bring the pages in. Shows the form for the source chosen in step 1, the
// crawl/API progress (dashboard.js), unfinished imports with Resume, staged pages, and
// what the last crawl fetched, failed or skipped, with the reason (IMP-7).
if (!isset($appUrl, $user, $flow, $migration)) {
    http_response_code(404);
    exit;
}

use WYSiteIWYG\Csrf;
use WYSiteIWYG\MigrationFlow;
use WYSiteIWYG\WordPressApiImporter;
use function WYSiteIWYG\h;

$source = $migration['source'] !== '' ? $migration['source'] : $suggestedSource;
$stagedCount = $externalImporter->stagedPageCount();
$unfinishedCrawls = $externalImporter->unfinishedImportJobs();
$unfinishedApi = (new WordPressApiImporter($generator, $externalImporter, $app['editPath'] ?? $app['edit']))->unfinishedJobs();
$inventoryId = $flow->latestCrawlJobId();
$inventory = null;
if ($inventoryId !== '') {
    try {
        $inventory = $externalImporter->importJobInventory($inventoryId);
    } catch (Throwable) {
        $inventory = null;
    }
}
$statusLabels = ['fetched' => 'Saved', 'failed' => 'Failed', 'skipped' => 'Skipped', 'queued' => 'Not fetched yet'];
$crawlSource = in_array($source, ['wordpress', 'website'], true);
?>
<section class="wysite-panel" aria-labelledby="migrate-step-title">
  <div class="wysite-panel__heading">
    <div>
      <p class="wysite-kicker">Step 2 of 6</p>
      <h2 id="migrate-step-title">Import: <?= h(MigrationFlow::SOURCES[$source] ?? 'the pages') ?></h2>
    </div>
    <a class="wysite-button wysite-button--ghost" href="<?= h($appUrl) ?>/index.php?action=migrate&amp;step=1">Change the source</a>
  </div>

  <?php if ($source === 'folder'): ?>
    <p class="wysite-muted">These files are in the site folder but are not editable pages yet. Nothing has changed. The next steps look at their layout and turn them into pages; you can also import single files below.</p>
  <?php elseif ($source === 'wxr'): ?>
    <p class="wysite-muted">The most faithful migration: in WordPress go to Tools → Export → All content, then upload the .xml file here. Posts keep their dates, tags, authors, excerpts and permalinks; drafts stay private.</p>
    <form method="post" action="<?= h($appUrl) ?>/index.php?action=wxr-import" class="wysite-form" enctype="multipart/form-data" data-wysite-confirm="Import this WordPress export? Existing pages at the same addresses are skipped unless you chose to overwrite them. A backup is taken first.">
      <input type="hidden" name="csrf_token" value="<?= h(Csrf::token()) ?>">
      <label>
        <span>WordPress export (.xml)</span>
        <input type="file" name="wxr" accept=".xml,application/xml,text/xml" required>
      </label>
      <label class="wysite-checkbox"><input type="checkbox" name="mirror_media" value="1" checked><span>Download images and media into /assets/imported/</span></label>
      <label class="wysite-checkbox"><input type="checkbox" name="overwrite" value="1"><span>Overwrite pages that already exist</span></label>
      <button class="wysite-button" type="submit">Import export file</button>
    </form>
  <?php endif; ?>

  <?php if ($crawlSource): ?>
    <p class="wysite-muted"><?= $source === 'wordpress'
        ? 'Enter the WordPress site\'s address. If it has a WordPress API you can import through it (fast); otherwise it is crawled.'
        : 'Crawls the site\'s HTML pages from a starting address, saves feeds and other files, rewrites links on the source domain, and copies referenced images and files into /assets/imported/.' ?></p>
    <form method="post" action="<?= h($appUrl) ?>/index.php?action=external-site-import" class="wysite-form" data-wysite-external-import-form="1" data-wysite-confirm="Import HTML pages, feeds, and referenced assets from this external site? Existing local files will only be replaced if overwrite is checked.">
      <input type="hidden" name="csrf_token" value="<?= h(Csrf::token()) ?>">
      <label>
        <span>Starting address</span>
        <input type="url" name="url" required placeholder="https://example.com/"<?= $externalImporter->importedSourceHosts() !== [] ? ' value="https://' . h($externalImporter->importedSourceHosts()[0]) . '/"' : '' ?>>
      </label>
      <label>
        <span>Stop after this many new pages <em>(leave empty for no limit; the storage budget and free-disk check still apply)</em></span>
        <input type="number" name="page_limit" min="1" value="" placeholder="No limit">
      </label>
      <label>
        <span>Known pages <em>(optional, one address per line: pages the crawler might not find by itself; the site's sitemaps are read automatically)</em></span>
        <textarea name="known_urls" rows="3" class="wysite-code-field" placeholder="https://example.com/old-page/&#10;/another-page/"></textarea>
      </label>
      <fieldset class="wysite-form" data-wysite-wp-api hidden>
        <legend class="wysite-visually-hidden">How to import this WordPress site</legend>
        <p class="wysite-muted" data-wysite-wp-api-note></p>
        <label class="wysite-checkbox"><input type="radio" name="import_method" value="wordpress-api" data-wysite-wp-method> <span>WordPress (fast, via its API)</span></label>
        <label class="wysite-checkbox"><input type="radio" name="import_method" value="crawl" checked data-wysite-wp-method> <span>Crawl the site (slower, works on any site)</span></label>
        <div data-wysite-wp-types hidden></div>
      </fieldset>
      <label class="wysite-checkbox">
        <input type="checkbox" name="overwrite" value="1">
        <span>Overwrite existing local HTML files <em>(leave off to continue an earlier import; turning it on re-downloads every page and counts each one toward the limit)</em></span>
      </label>
      <label class="wysite-checkbox">
        <input type="checkbox" name="keep_scripts" value="1"<?= $externalImporter->keepsScripts() ? ' checked' : '' ?>>
        <span>Keep the site's scripts <em>(needed for menus, tabs, toggles and sliders built with JavaScript; only for sites you trust, since the scripts run alongside the editor)</em></span>
      </label>
      <button class="wysite-button" type="submit">Import the site</button>
    </form>
    <details class="wysite-muted">
      <summary>Stopping early, or retrying pages that failed</summary>
      <p>If you set a page limit, run the import again with the <strong>same starting address</strong> and overwrite <strong>off</strong>. Pages you already imported are kept and do not count toward the limit, but the crawler still follows their links, so each run imports the next batch of new pages.</p>
      <p>The same re-run retries anything that failed last time. To retry just a few files without re-crawling, use <strong>Backfill specific files</strong> under <a href="<?= h($appUrl) ?>/index.php?action=tools">Tools</a>.</p>
      <p>If an import was interrupted partway through a run, use <strong>Resume</strong> below to pick up exactly where it stopped.</p>
    </details>
    <div class="wysite-import-progress" data-wysite-external-import-progress hidden aria-live="polite">
      <div class="wysite-import-progress__bar"><span data-wysite-import-progress-bar></span></div>
      <p class="wysite-muted" data-wysite-import-progress-status>Preparing import...</p>
      <pre class="wysite-import-progress__log" data-wysite-import-progress-log></pre>
      <p data-wysite-import-continue hidden><a class="wysite-button" href="<?= h($appUrl) ?>/index.php?action=migrate&amp;step=2">See what was imported</a></p>
    </div>
  <?php endif; ?>

  <?php foreach ($unfinishedCrawls as $unfinishedJob): ?>
    <div class="wysite-flash wysite-flash--error" role="status">
      Unfinished import of <code><?= h($unfinishedJob['start_url']) ?></code> (<?= (int) $unfinishedJob['saved'] ?> page(s) saved, <?= (int) $unfinishedJob['queued'] ?> address(es) left).
      <button type="button" class="wysite-button wysite-button--ghost" data-wysite-resume-job="<?= h($unfinishedJob['id']) ?>" data-wysite-resume-url="<?= h($unfinishedJob['start_url']) ?>">Resume</button>
      <form method="post" action="<?= h($appUrl) ?>/index.php?action=discard-import-job" class="wysite-inline-form">
        <input type="hidden" name="csrf_token" value="<?= h(Csrf::token()) ?>">
        <input type="hidden" name="job" value="<?= h($unfinishedJob['id']) ?>">
        <button type="submit" class="wysite-button wysite-button--ghost">Discard</button>
      </form>
    </div>
  <?php endforeach; ?>
  <?php foreach ($unfinishedApi as $unfinishedJob): ?>
    <div class="wysite-flash wysite-flash--error" role="status">
      Unfinished WordPress import of <code><?= h($unfinishedJob['start_url']) ?></code> (<?= (int) $unfinishedJob['saved'] ?> item(s) saved, <?= (int) $unfinishedJob['queued'] ?> left).
      <?php if ($crawlSource): ?>
        <button type="button" class="wysite-button wysite-button--ghost" data-wysite-resume-job="<?= h($unfinishedJob['id']) ?>" data-wysite-resume-url="<?= h($unfinishedJob['start_url']) ?>">Resume</button>
      <?php else: ?>
        <a class="wysite-button wysite-button--ghost" href="<?= h($appUrl) ?>/index.php?action=migrate&amp;step=1">Choose a website source to resume it</a>
      <?php endif; ?>
      <form method="post" action="<?= h($appUrl) ?>/index.php?action=discard-import-job" class="wysite-inline-form">
        <input type="hidden" name="csrf_token" value="<?= h(Csrf::token()) ?>">
        <input type="hidden" name="job" value="<?= h($unfinishedJob['id']) ?>">
        <button type="submit" class="wysite-button wysite-button--ghost">Discard</button>
      </form>
    </div>
  <?php endforeach; ?>

  <?php if ($stagedCount > 0): ?>
    <div class="wysite-flash wysite-flash--success" role="status">
      <?= (int) $stagedCount ?> crawled page(s) are waiting in staging and are not on the live site yet.
      <form method="post" action="<?= h($appUrl) ?>/index.php?action=import-publish-staged" class="wysite-inline-form" data-wysite-confirm="Publish every staged page exactly as it was crawled? Existing pages at the same addresses are replaced (a backup is taken first).">
        <input type="hidden" name="csrf_token" value="<?= h(Csrf::token()) ?>">
        <button type="submit" class="wysite-button wysite-button--ghost">Publish as crawled, without converting</button>
      </form>
    </div>
  <?php endif; ?>

  <?php if ($inventory !== null && $inventory['pages'] !== []): ?>
    <h3>What the last import found</h3>
    <p>
      <?php foreach ($statusLabels as $status => $label): ?>
        <?php if (($inventory['counts'][$status] ?? 0) > 0): ?><span class="wysite-status wysite-status--<?= $status === 'failed' ? 'fail' : ($status === 'fetched' ? 'pass' : 'warn') ?>"><?= h($label) ?>: <?= (int) $inventory['counts'][$status] ?></span> <?php endif; ?>
      <?php endforeach; ?>
    </p>
    <details<?= ($inventory['counts']['failed'] ?? 0) + ($inventory['counts']['skipped'] ?? 0) > 0 ? ' open' : '' ?>>
      <summary>Every address, with the reason it was skipped or failed</summary>
      <div class="wysite-table-wrap">
        <table class="wysite-table">
          <caption class="wysite-visually-hidden">Addresses found by the import</caption>
          <thead><tr><th scope="col">Address</th><th scope="col">Found by</th><th scope="col">Result</th><th scope="col">Reason</th></tr></thead>
          <tbody>
            <?php foreach (array_slice($inventory['pages'], 0, 500) as $row): ?>
              <tr>
                <td><code><?= h((string) $row['url']) ?></code></td>
                <td><?= h((string) $row['origin']) ?></td>
                <td><?= h($statusLabels[$row['status']] ?? (string) $row['status']) ?></td>
                <td><?= h((string) ($row['reason'] ?? '')) ?></td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
      <?php if (count($inventory['pages']) > 500): ?><p class="wysite-muted">Showing the first 500 of <?= count($inventory['pages']) ?> addresses.</p><?php endif; ?>
    </details>
  <?php endif; ?>

  <div class="wysite-hero-actions">
    <a class="wysite-button wysite-button--ghost" href="<?= h($appUrl) ?>/index.php?action=migrate&amp;step=1">Back</a>
    <a class="wysite-button" href="<?= h($appUrl) ?>/index.php?action=migrate&amp;step=3">Continue to review</a>
  </div>
</section>

<?php if ($source === 'folder' || (int) $facts['candidates'] > 0): ?>
  <?php include __DIR__ . '/unmanaged.php'; ?>
<?php endif; ?>
