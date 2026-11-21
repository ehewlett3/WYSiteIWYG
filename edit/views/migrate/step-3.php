<?php
declare(strict_types=1);

// Migrate step 3: review what the analysis found: layouts and their regions, the pages
// that need a hand-picked content region, and the site identity (saved here, THM-1).
if (!isset($appUrl, $user, $facts)) {
    http_response_code(404);
    exit;
}

use WYSiteIWYG\Csrf;
use function WYSiteIWYG\h;

$map = $facts['map'];
$roleLabels = [
    'main-menu' => 'Menu',
    'page-content' => 'Page content',
    'blog-post-content' => 'Post body',
    'blog-index-content' => 'Archive intro',
    'blog-items' => 'Post list',
    'title' => 'Page title',
];
$kindLabels = ['home' => 'Home page', 'page' => 'Pages', 'blog-post' => 'Blog posts', 'blog' => 'Archives (replaced by tag pages)'];
$identityLabels = ['site_name' => 'Site name', 'tagline' => 'Tagline', 'language' => 'Language', 'logo' => 'Logo', 'favicon' => 'Favicon', 'footer_html' => 'Footer'];
$identity = $map !== null ? (array) ($map['identity'] ?? []) : [];
$attentionCount = 0;
if ($map !== null) {
    foreach ($map['clusters'] as $cluster) {
        $attentionCount += count(array_unique(array_column($cluster['attention'], 'page')));
    }
}
?>
<section class="wysite-panel" aria-labelledby="migrate-step-title">
  <div class="wysite-panel__heading">
    <div>
      <p class="wysite-kicker">Step 3 of 6</p>
      <h2 id="migrate-step-title"><?= $map === null ? 'Review: find the menu and content on every page' : 'Review: ' . (int) $map['pages_total'] . ' page(s) in ' . count($map['clusters']) . ' layout(s)' ?></h2>
    </div>
  </div>
  <p class="wysite-muted">WYSiteIWYG compares the pages with each other: what is the same on every page is the site's header, menu and footer; what changes from page to page is the content. Check each layout, fix any region that looks wrong, and decide which site details to keep.</p>
  <form method="post" action="<?= h($appUrl) ?>/index.php?action=import-analyze" class="wysite-inline-form">
    <input type="hidden" name="csrf_token" value="<?= h(Csrf::token()) ?>">
    <input type="hidden" name="return" value="migrate">
    <button class="wysite-button<?= $map !== null ? ' wysite-button--ghost' : '' ?>" type="submit"><?= $map === null ? 'Analyse the pages' : 'Analyse again' ?></button>
  </form>
  <?php if ($map === null && $facts['staged'] === 0 && $facts['candidates'] === 0): ?>
    <p class="wysite-muted">There are no pages to analyse yet. <a href="<?= h($appUrl) ?>/index.php?action=migrate&amp;step=2">Import them in step 2</a>.</p>
  <?php endif; ?>
</section>

<?php if ($map !== null): ?>
  <section class="wysite-panel" aria-labelledby="migrate-layouts-title">
    <div class="wysite-panel__heading">
      <div>
        <p class="wysite-kicker">Layouts</p>
        <h3 id="migrate-layouts-title">Menu and content regions found</h3>
      </div>
      <a class="wysite-button wysite-button--ghost" href="<?= h($appUrl) ?>/index.php?action=import-map">Edit regions in the full import map</a>
    </div>
    <div class="wysite-table-wrap">
      <table class="wysite-table">
        <caption class="wysite-visually-hidden">Layouts found in the imported pages</caption>
        <thead><tr><th scope="col">Layout</th><th scope="col">Pages</th><th scope="col">Regions found</th><th scope="col"></th></tr></thead>
        <tbody>
          <?php foreach ($map['clusters'] as $cluster): ?>
            <tr>
              <th scope="row">Layout <?= h(strtoupper((string) $cluster['id'])) ?> <span class="wysite-muted">(<?= h($kindLabels[$cluster['kind']] ?? (string) $cluster['kind']) ?>)</span></th>
              <td><?= count($cluster['pages']) ?></td>
              <td>
                <?php foreach ($cluster['roles'] as $role => $info): ?>
                  <?php $confidence = (float) ($info['confidence'] ?? 0); ?>
                  <span class="wysite-status wysite-status--<?= $confidence >= 0.75 ? 'pass' : ($confidence >= 0.5 ? 'warn' : 'fail') ?>"><?= h($roleLabels[$role] ?? (string) $role) ?> <?= h((string) round(100 * $confidence)) ?>%</span>
                <?php endforeach; ?>
              </td>
              <td><a target="_blank" rel="noreferrer" href="<?= h($appUrl) ?>/index.php?action=import-region-preview&amp;cluster=<?= rawurlencode((string) $cluster['id']) ?>&amp;page=<?= rawurlencode((string) $cluster['representative']) ?>">See the regions on <?= h((string) $cluster['representative']) ?></a></td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  </section>

  <section class="wysite-panel" aria-labelledby="migrate-attention-title">
    <div class="wysite-panel__heading">
      <div>
        <p class="wysite-kicker">Needs attention</p>
        <h3 id="migrate-attention-title"><?= $attentionCount === 0 ? 'Every page matched its layout' : $attentionCount . ' page(s) need a look' ?></h3>
      </div>
    </div>
    <?php foreach ($map['clusters'] as $cluster): ?>
      <?php if ($cluster['attention'] === []) { continue; } ?>
      <details class="wysite-muted">
        <summary>Layout <?= h(strtoupper((string) $cluster['id'])) ?>: <?= count(array_unique(array_column($cluster['attention'], 'page'))) ?> page(s)</summary>
        <ul>
          <?php foreach (array_slice($cluster['attention'], 0, 50) as $item): ?>
            <li><a target="_blank" rel="noreferrer" href="<?= h($appUrl) ?>/index.php?action=import-region-preview&amp;cluster=<?= rawurlencode((string) $cluster['id']) ?>&amp;page=<?= rawurlencode((string) $item['page']) ?>"><code><?= h((string) $item['page']) ?></code></a>: <?= h($roleLabels[$item['role']] ?? (string) $item['role']) ?> <?= (int) $item['matches'] === 0 ? 'not found' : 'found ' . (int) $item['matches'] . ' times' ?>
              <?php if (in_array($item['role'], ['page-content', 'blog-post-content'], true)): ?>
                · <a href="<?= h($appUrl) ?>/index.php?action=import-map-pick&amp;cluster=<?= rawurlencode((string) $cluster['id']) ?>&amp;page=<?= rawurlencode((string) $item['page']) ?>">Pick the content on this page</a>
              <?php endif; ?>
            </li>
          <?php endforeach; ?>
        </ul>
      </details>
    <?php endforeach; ?>
  </section>

  <section class="wysite-panel" aria-labelledby="migrate-identity-title">
    <div class="wysite-panel__heading">
      <div>
        <p class="wysite-kicker">Site identity<?= $facts['identity_saved'] ? ' · saved' : '' ?></p>
        <h3 id="migrate-identity-title">What the old site calls itself</h3>
      </div>
    </div>
    <?php if ($identity === []): ?>
      <p class="wysite-muted">No site name, logo or footer could be read from these pages. Set them in <a href="<?= h($appUrl) ?>/index.php?action=settings&amp;tab=site">Settings → Site</a>.</p>
    <?php else: ?>
      <form method="post" action="<?= h($appUrl) ?>/index.php?action=import-map-identity" class="wysite-form">
        <input type="hidden" name="csrf_token" value="<?= h(Csrf::token()) ?>">
        <input type="hidden" name="return" value="migrate">
        <?php foreach ($identityLabels as $field => $label): ?>
          <?php if (!isset($identity[$field])) { continue; } ?>
          <?php $customized = $settings->isCustomized($field); ?>
          <label class="wysite-checkbox"><input type="checkbox" name="identity[]" value="<?= h($field) ?>"<?= $customized ? ' disabled' : ' checked' ?>><span>
            <strong>Use as <?= h(strtolower($label)) ?>:</strong>
            <?php if ($field === 'footer_html'): ?><?= h(mb_strimwidth(trim(preg_replace('/\s+/', ' ', strip_tags((string) $identity[$field]['value'])) ?? ''), 0, 120, '...')) ?><?php else: ?><code><?= h((string) $identity[$field]['value']) ?></code><?php endif; ?>
            <span class="wysite-muted">(from <?= h((string) $identity[$field]['source']) ?><?= $customized ? '; you changed this in Site settings, so it is left alone' : '' ?>)</span>
          </span></label>
        <?php endforeach; ?>
        <?php if (isset($map['sidebar'])): ?>
          <p class="wysite-muted">A sidebar was found (<code><?= h((string) $map['sidebar']['selector']) ?></code>). It is not carried over; add its content to a page or the footer if you want to keep it.</p>
        <?php endif; ?>
        <button class="wysite-button wysite-button--ghost" type="submit">Save the ticked items to Site settings</button>
      </form>
    <?php endif; ?>
  </section>

  <div class="wysite-hero-actions">
    <a class="wysite-button wysite-button--ghost" href="<?= h($appUrl) ?>/index.php?action=migrate&amp;step=2">Back</a>
    <a class="wysite-button" href="<?= h($appUrl) ?>/index.php?action=migrate&amp;step=4">Continue to the look</a>
  </div>
<?php endif; ?>
