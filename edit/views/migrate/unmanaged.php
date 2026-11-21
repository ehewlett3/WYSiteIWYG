<?php
declare(strict_types=1);

// Migrate step 2: HTML files in this folder that are not editable pages yet (the Manager's
// "Unmanaged pages" panel). Needs the dashboard variables in scope.
if (!isset($appUrl, $user)) {
    http_response_code(404);
    exit;
}

use WYSiteIWYG\Csrf;
use function WYSiteIWYG\h;

$importCandidates = $repository->listImportCandidates();
$kindGuesses = [];
foreach ($importCandidates as $candidate) {
    $kindGuesses[$candidate['path']] = guess_template_kind($candidate['path']);
}
// AI guesses are fetched by dashboard.js from ai-kinds after the page renders, so a
// slow model call never blocks the page (UX-7).
$aiKindsEnabled = $importCandidates !== [] && $ai->isConfigured();
?>
<section class="wysite-panel" id="migrate-unmanaged">
  <div class="wysite-panel__heading">
    <div>
      <p class="wysite-kicker">Unmanaged pages</p>
      <h3>HTML files not yet added to WYSiteIWYG</h3>
    </div>
    <?php if ($importCandidates !== []): ?>
      <form method="post" action="<?= h($appUrl) ?>/index.php?action=import-all" data-wysite-confirm="Import all <?= h((string) count($importCandidates)) ?> unmanaged HTML file(s) with the current theme? This will rewrite those files on disk.">
        <input type="hidden" name="csrf_token" value="<?= h(Csrf::token()) ?>">
        <button class="wysite-button" type="submit">Import All</button>
      </form>
    <?php endif; ?>
  </div>
  <?php if ($aiKindsEnabled): ?><p class="wysite-muted" data-wysite-ai-kinds-url="<?= h($appUrl) ?>/index.php?action=ai-kinds" hidden>Asking the AI assistant to suggest template kinds…</p><?php endif; ?>
  <p class="wysite-muted">These files are present on the server but do not yet contain WYSiteIWYG markers. Importing applies the current theme and wraps the imported content in editable Page Content blocks.</p>

  <?php if ($importCandidates === []): ?>
    <p class="wysite-muted">No unmanaged HTML files were found outside <code>/edit/</code>.</p>
  <?php else: ?>
    <div class="wysite-table-wrap">
      <table class="wysite-table">
        <thead>
          <tr>
            <th>File</th>
            <th>Detected Title</th>
            <th>Excerpt</th>
            <th></th>
          </tr>
        </thead>
        <tbody>
          <?php foreach ($importCandidates as $candidate): ?>
            <tr>
              <td><code><?= h($candidate['path']) ?></code></td>
              <td><?= h($candidate['title']) ?></td>
              <td><?= h($candidate['excerpt'] !== '' ? $candidate['excerpt'] : '—') ?></td>
              <td class="wysite-table__actions">
                <form method="post" action="<?= h($appUrl) ?>/index.php?action=import-page" data-wysite-confirm="Import <?= h($candidate['path']) ?> with the current theme?">
                  <input type="hidden" name="csrf_token" value="<?= h(Csrf::token()) ?>">
                  <input type="hidden" name="path" value="<?= h($candidate['path']) ?>">
                  <input type="hidden" name="title" value="<?= h($candidate['title']) ?>">
                  <input type="hidden" name="excerpt" value="<?= h($candidate['excerpt']) ?>">
                  <input type="hidden" name="container_xpath" value="">
                  <input type="hidden" name="block_xpaths" value="">
                  <button class="wysite-button wysite-button--ghost" type="submit">Import</button>
                </form>
                <a class="wysite-button wysite-button--ghost" href="<?= h($appUrl) ?>/index.php?action=import&path=<?= rawurlencode($candidate['path']) ?>">Advanced</a>
                <?php $guessKind = $kindGuesses[$candidate['path']] ?? 'page'; ?>
                <form method="post" action="<?= h($appUrl) ?>/index.php?action=template-from-page">
                  <input type="hidden" name="csrf_token" value="<?= h(Csrf::token()) ?>">
                  <input type="hidden" name="path" value="<?= h($candidate['path']) ?>">
                  <select name="kind" class="wysite-theme-select" aria-label="Template kind" data-wysite-ai-kind="<?= h($candidate['path']) ?>">
                    <option value="home"<?= $guessKind === 'home' ? ' selected' : '' ?>>Home template</option>
                    <option value="page"<?= $guessKind === 'page' ? ' selected' : '' ?>>Page template</option>
                    <option value="blog"<?= $guessKind === 'blog' ? ' selected' : '' ?>>Blog index template</option>
                    <option value="blog-post"<?= $guessKind === 'blog-post' ? ' selected' : '' ?>>Blog post template</option>
                  </select>
                  <button class="wysite-button wysite-button--ghost" type="submit">Use as template</button>
                </form>
              </td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  <?php endif; ?>
</section>
