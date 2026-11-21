<?php
declare(strict_types=1);

/**
 * Maintenance tools: backups, exports, report, re-scan, search & replace, purge, docs, activity.
 *
 * PLG-0: route definitions for WYSiteIWYG\Router (see edit/src/Router.php for the
 * route keys). Handler bodies moved unchanged from the old edit/index.php; the
 * router has already enforced method, sign-in/admin and CSRF before they run.
 */

use WYSiteIWYG\Csrf;
use WYSiteIWYG\Filesystem;
use WYSiteIWYG\Flash;
use function WYSiteIWYG\h;
use function WYSiteIWYG\is_post;
use function WYSiteIWYG\json_response;
use function WYSiteIWYG\redirect;
use function WYSiteIWYG\request_data;

$routes = [];

$routes['backup-download'] = [
    'methods' => ['GET'],
    'auth' => 'admin',
    'handler' => static function (array $ctx): void {
        ['backups' => $backups] = $ctx;

        $file = $backups->archivePath((string) ($_GET['name'] ?? ''));
        header('Content-Type: application/zip');
        header('Content-Disposition: attachment; filename="wysite-' . basename($file) . '"');
        header('Content-Length: ' . (string) filesize($file));
        readfile($file);
        return;
    },
];

$routes['restore-backup'] = [
    'methods' => ['POST'],
    'auth' => 'admin',
    'rejectMessage' => 'The restore request was rejected.',
    'handler' => static function (array $ctx): void {
        ['appUrl' => $appUrl, 'backups' => $backups] = $ctx;

        $backups->create('before-restore');
        $count = $backups->restore((string) ($_POST['name'] ?? ''));
        Flash::push('success', 'Restored ' . $count . ' file(s) from the backup. A backup of the state just before the restore was saved too.');
        redirect_to_view($appUrl, 'manager');
    },
];

$routes['docs'] = [
    'methods' => ['GET'],
    'auth' => 'user',
    'handler' => static function (array $ctx): void {
        ['appUrl' => $appUrl, 'siteTitle' => $siteTitle, 'user' => $user] = $ctx;

        $demoContent = require dirname(__DIR__) . '/docs/content.php';

        // Map a page/post slug to its on-page anchor id.
        $docAnchor = static fn(string $slug): string =>
            'doc-' . ($slug === '' || $slug === 'index' ? 'index' : trim(str_replace('/', '-', strtolower($slug)), '-'));

        // The documentation renders every page/post on one screen, so rewrite the
        // content's site links (e.g. /features/, /blog/) to in-page anchors. This
        // keeps the docs navigable whether or not the demo site is deployed.
        $docLinks = static function (string $html) use ($docAnchor): string {
            return preg_replace_callback(
                '#href="/([^"]*)"#i',
                static fn(array $m): string => 'href="#' . $docAnchor(trim($m[1], '/')) . '"',
                $html
            ) ?? $html;
        };

        ob_start();
        ?>
        <main class="wysite-dashboard wysite-docs">
          <section class="wysite-panel wysite-panel--hero">
            <div>
              <p class="wysite-kicker">Documentation</p>
              <h2>How WYSiteIWYG works</h2>
              <p>This is the built-in documentation. The same pages can be deployed to the site root as an editable demo site from the dashboard.</p>
            </div>
            <div class="wysite-hero-actions">
              <a class="wysite-button wysite-button--ghost" href="<?= h($appUrl) ?>/index.php">Back to dashboard</a>
            </div>
          </section>
          <?php foreach ($demoContent['pages'] as $docPage): ?>
          <article class="wysite-panel" id="<?= h($docAnchor($docPage['slug'])) ?>">
            <h3><?= h($docPage['title']) ?></h3>
            <p class="wysite-muted"><?= h($docPage['excerpt']) ?></p>
            <?php foreach ($docPage['blocks'] as $docBlock): ?>
            <div class="wysite-doc-block"><?= $docLinks($docBlock) ?></div>
            <?php endforeach; ?>
          </article>
          <?php endforeach; ?>
          <article class="wysite-panel" id="doc-blog">
            <h3>Journal</h3>
            <p class="wysite-muted">Blog-style posts. When the demo site is deployed these become the journal at <code>/blog/</code>.</p>
          </article>
          <?php foreach ($demoContent['posts'] as $docPost): ?>
          <article class="wysite-panel" id="<?= h($docAnchor($docPost['slug'])) ?>">
            <h3><?= h($docPost['title']) ?> <span class="wysite-muted">· Journal</span></h3>
            <p class="wysite-muted"><?= h($docPost['excerpt']) ?></p>
            <div class="wysite-doc-block"><?= $docLinks($docPost['content']) ?></div>
          </article>
          <?php endforeach; ?>
        </main>
        <?php
        layout('Documentation', (string) ob_get_clean(), $appUrl, $siteTitle, $user, 'docs');
        return;
    },
];

$routes['deploy-demo'] = [
    'methods' => ['POST'],
    'auth' => 'admin',
    'rejectMessage' => 'The deploy-demo request was rejected.',
    'handler' => static function (array $ctx): void {
        ['generator' => $generator, 'appUrl' => $appUrl] = $ctx;

        $deployed = $generator->deployDemoSite(require dirname(__DIR__) . '/docs/content.php');
        Flash::push($deployed['warnings'] === [] ? 'success' : 'error', demo_deploy_message($deployed));
        redirect_to_view($appUrl, 'manager');
    },
];

$routes['convert-folder-urls'] = [
    'methods' => ['POST'],
    'auth' => 'admin',
    'rejectMessage' => 'The conversion request was rejected.',
    'handler' => static function (array $ctx): void {
        [
            'generator' => $generator,
            'appUrl' => $appUrl,
            'settings' => $settings,
            'backups' => $backups,
        ] = $ctx;

        $backups->create('folder-urls');
        $converted = $generator->convertToFolderUrls();
        $settings->update(['url_style' => 'folder']);
        $message = 'Converted ' . count($converted['moved']) . ' page(s) to folder URLs. Public addresses are unchanged; the old .html files now redirect.';
        if ($converted['skipped'] !== []) {
            $message .= "\n- Skipped (a folder page already exists): " . implode(', ', $converted['skipped']);
        }
        Flash::push('success', $message);
        redirect_to_view($appUrl, 'manager');
    },
];

$routes['apply-report-fix'] = [
    'methods' => ['POST'],
    'auth' => 'admin',
    'rejectMessage' => 'The fix request was rejected.',
    'handler' => static function (array $ctx): void {
        [
            'app' => $app,
            'appUrl' => $appUrl,
            'settings' => $settings,
            'siteReport' => $siteReport,
        ] = $ctx;

        $fix = (string) ($_POST['fix'] ?? '');
        if (!in_array($fix, ['remove-comment-forms', 'replace-search-forms', 'retarget-forms'], true)) {
            throw new RuntimeException('Unknown fix.');
        }
        $siteHost = (string) parse_url((string) ($settings->get('canonical_base_url') ?: $app['siteOrigin']), PHP_URL_HOST);
        $changed = $siteReport->applyFix($fix, (string) $settings->get('search_url'), $siteHost, (string) $settings->get('form_endpoint'));
        Flash::push('success', 'Updated ' . $changed . ' page(s). Earlier versions are in each page\'s history.');
        redirect($appUrl . '/index.php?action=report');
    },
];

$routes['rescan-apply'] = [
    'methods' => ['POST'],
    'auth' => 'admin',
    'rejectMessage' => 'The re-scan request was rejected.',
    'handler' => static function (array $ctx): void {
        ['app' => $app, 'appUrl' => $appUrl] = $ctx;

        // THM-3: the security-rescan job (clean, then rebuild every page).
        $jobs = \WYSiteIWYG\Jobs::forApp($app);
        $done = $jobs->runToEnd($jobs->start('security-rescan'));
        Flash::push($done['status'] === 'done' ? 'success' : 'error', implode("\n", $done['messages']));
        redirect($appUrl . '/index.php?action=rescan');
    },
];

$routes['rescan'] = [
    'methods' => ['GET'],
    'auth' => 'admin',
    'handler' => static function (array $ctx): void {
        [
            'app' => $app,
            'externalImporter' => $externalImporter,
            'appUrl' => $appUrl,
            'siteTitle' => $siteTitle,
            'user' => $user,
        ] = $ctx;

        $result = $app['rescan']->run($externalImporter->importedFiles(), false);
        $total = \WYSiteIWYG\SecurityRescan::count($result);
        ob_start();
        ?>
        <main class="wysite-dashboard">
          <section class="wysite-panel">
            <div class="wysite-panel__heading">
              <div>
                <p class="wysite-kicker">Security re-scan</p>
                <h2><?= $total === 0 ? 'Nothing unsafe found' : $total . ' item(s) contain unsafe markup' ?></h2>
              </div>
              <a class="wysite-button wysite-button--ghost" href="<?= h($appUrl) ?>/index.php?action=manager">Back to Manager</a>
            </div>
            <p class="wysite-muted">Runs the current sanitizer over every page block (except raw-HTML blocks), imported HTML files, active templates, and the footer. Only items where scripts, event handlers, unsafe links, or markup browsers read differently would be removed are listed. Sanitizer: <?= h(\WYSiteIWYG\Sanitizer::backend() === 'lexbor' ? 'HTML5 (PHP 8.4+)' : 'compatibility mode (upgrade to PHP 8.4 for exact formatting preservation)') ?>.</p>
            <?php if ($total > 0): ?>
              <div class="wysite-table-wrap">
                <table class="wysite-table">
                  <thead><tr><th>Where</th><th>What would be removed</th></tr></thead>
                  <tbody>
                    <?php foreach ($result['blocks'] as $row): ?>
                      <tr><td><a href="<?= h($appUrl) ?>/index.php?action=preview&path=<?= rawurlencode($row['path']) ?>"><code><?= h($row['path']) ?></code></a> · block <code><?= h($row['block']) ?></code></td><td><?= h(implode(', ', $row['removed'])) ?></td></tr>
                    <?php endforeach; ?>
                    <?php foreach ($result['files'] as $row): ?>
                      <tr><td><code><?= h($row['path']) ?></code> (imported file)</td><td><?= h(implode(', ', $row['removed'])) ?></td></tr>
                    <?php endforeach; ?>
                    <?php foreach ($result['templates'] as $row): ?>
                      <tr><td><code><?= h($row['path']) ?></code> (template)</td><td><?= h(implode(', ', $row['removed'])) ?></td></tr>
                    <?php endforeach; ?>
                    <?php if ($result['footer'] !== []): ?>
                      <tr><td>Site footer (Settings)</td><td><?= h(implode(', ', $result['footer'])) ?></td></tr>
                    <?php endif; ?>
                  </tbody>
                </table>
              </div>
              <form method="post" action="<?= h($appUrl) ?>/index.php?action=rescan-apply" data-wysite-job="security-rescan" data-wysite-confirm="Remove the unsafe markup listed here? A backup is taken first, and every page keeps its previous version in its history.">
                <input type="hidden" name="csrf_token" value="<?= h(Csrf::token()) ?>">
                <button class="wysite-button" type="submit">Clean <?= (int) $total ?> item(s)</button>
                <?php include dirname(__DIR__) . '/views/partials/job-progress.php'; ?>
              </form>
            <?php endif; ?>
            <?php if ($result['skipped'] !== []): ?>
              <p class="wysite-muted">Skipped <?= count($result['skipped']) ?> imported file(s) because "Keep the original site's scripts" is on in Settings.</p>
            <?php endif; ?>
          </section>
        </main>
        <?php
        layout('Security re-scan', (string) ob_get_clean(), $appUrl, $siteTitle, $user);
        return;
    },
];

$routes['theme-export'] = [
    'methods' => ['GET'],
    'auth' => 'admin',
    'handler' => static function (array $ctx): void {
        ['app' => $app, 'action' => $action] = $ctx;

        $zipFile = $action === 'theme-export'
            ? $app['packages']->export((string) ($_GET['theme'] ?? ''))
            : $app['packages']->exportSite();
        $downloadName = $action === 'theme-export' ? 'theme-' . preg_replace('/[^a-z0-9-]/', '', (string) ($_GET['theme'] ?? '')) . '.zip' : 'site-' . gmdate('Ymd') . '.zip';
        header('Content-Type: application/zip');
        header('Content-Disposition: attachment; filename="' . $downloadName . '"');
        header('Content-Length: ' . (string) filesize($zipFile));
        readfile($zipFile);
        @unlink($zipFile);
        return;
    },
];
$routes['site-export'] = $routes['theme-export'];

$routes['redirects-download'] = [
    'methods' => ['GET'],
    'auth' => 'admin',
    'handler' => static function (array $ctx): void {
        $file = dirname(__DIR__) . '/storage/redirects.txt';
        if (!is_file($file)) {
            throw new RuntimeException('No redirect map has been generated yet.');
        }
        header('Content-Type: text/plain; charset=utf-8');
        header('Content-Disposition: attachment; filename="redirects.txt"');
        readfile($file);
        return;
    },
];

$routes['report'] = [
    'methods' => ['GET'],
    'auth' => 'admin',
    'handler' => static function (array $ctx): void {
        [
            'externalImporter' => $externalImporter,
            'appUrl' => $appUrl,
            'siteTitle' => $siteTitle,
            'settings' => $settings,
            'siteReport' => $siteReport,
            'user' => $user,
        ] = $ctx;

        $knownEmbeds = $settings->embedHosts() ?: \WYSiteIWYG\Sanitizer::defaultEmbedHosts();
        $migration = $siteReport->migrationReport($externalImporter->importedSourceHosts(), $knownEmbeds);
        $fixCounts = [];
        foreach ($migration as $findings) {
            foreach ($findings as $finding) {
                if (!empty($finding['fix'])) {
                    $fixCounts[$finding['fix']] = ($fixCounts[$finding['fix']] ?? 0) + 1;
                }
            }
        }
        $fixLabels = [
            'remove-comment-forms' => ['Remove comment forms', 'Comment forms can\'t work on a static site.'],
            'replace-search-forms' => ['Replace search forms', 'Uses the external search URL from Site settings (' . ($settings->get('search_url') ?: 'not set') . ').'],
            'retarget-forms' => ['Point forms at the form endpoint', 'Uses the form endpoint from Site settings (' . ($settings->get('form_endpoint') ?: 'not set') . ').'],
        ];
        ob_start();
        ?>
        <main class="wysite-dashboard">
          <section class="wysite-panel">
            <div class="wysite-panel__heading">
              <div>
                <p class="wysite-kicker">Site report</p>
                <h2><?= count($migration) ?> page(s) need a look</h2>
              </div>
              <a class="wysite-button wysite-button--ghost" href="<?= h($appUrl) ?>/index.php?action=manager">Back to Manager</a>
            </div>
            <p class="wysite-muted">Broken internal links and missing assets on every page, plus what a WordPress migration typically breaks (forms, search, comments, embeds, links and scripts still on the old site<?= $externalImporter->importedSourceHosts() !== [] ? ': ' . h(implode(', ', $externalImporter->importedSourceHosts())) : '' ?>).</p>
            <?php if (is_file(dirname(__DIR__) . '/storage/redirects.txt')): ?>
              <p class="wysite-muted">Old query-string URLs (<code>?p=123</code>) redirect to their new pages through a block in the root <code>.htaccess</code>. On nginx or other servers, <a href="<?= h($appUrl) ?>/index.php?action=redirects-download">download the redirect list</a> and add it to the server config.</p>
            <?php endif; ?>
            <?php if ($fixCounts !== []): ?>
              <div class="wysite-hero-actions">
                <?php foreach ($fixCounts as $fix => $count): ?>
                  <form method="post" action="<?= h($appUrl) ?>/index.php?action=apply-report-fix" data-wysite-confirm="<?= h($fixLabels[$fix][0]) ?> on every page (<?= (int) $count ?> found)? <?= h($fixLabels[$fix][1]) ?>">
                    <input type="hidden" name="csrf_token" value="<?= h(Csrf::token()) ?>">
                    <input type="hidden" name="fix" value="<?= h($fix) ?>">
                    <button class="wysite-button wysite-button--ghost" type="submit"><?= h($fixLabels[$fix][0]) ?> (<?= (int) $count ?>)</button>
                  </form>
                <?php endforeach; ?>
              </div>
            <?php endif; ?>
            <?php if ($migration === []): ?>
              <p>Nothing found — every internal link resolves and no migration issues were detected.</p>
            <?php else: ?>
              <div class="wysite-table-wrap">
                <table class="wysite-table">
                  <thead><tr><th>Page</th><th>Issue</th><th>Detail</th></tr></thead>
                  <tbody>
                    <?php foreach ($migration as $reportPath => $findings): ?>
                      <?php foreach ($findings as $index => $finding): ?>
                        <tr>
                          <td><?php if ($index === 0): ?><a href="<?= h($appUrl) ?>/index.php?action=preview&path=<?= rawurlencode($reportPath) ?>"><code><?= h($reportPath) ?></code></a><?php endif; ?></td>
                          <td><?= h($finding['type']) ?></td>
                          <td><?= h($finding['detail']) ?></td>
                        </tr>
                      <?php endforeach; ?>
                    <?php endforeach; ?>
                  </tbody>
                </table>
              </div>
            <?php endif; ?>
          </section>
          <?php $accessibility = $siteReport->accessibilityReport(); ?>
          <section class="wysite-panel">
            <div class="wysite-panel__heading">
              <div>
                <p class="wysite-kicker">Accessibility</p>
                <h3><?= $accessibility === [] ? 'No common problems found' : count($accessibility) . ' page(s) with accessibility problems' ?></h3>
              </div>
            </div>
            <p class="wysite-muted">Images need alt text (use an empty alt for decorative images), links and buttons need words, headings shouldn't skip levels, and form fields need labels.</p>
            <?php if ($accessibility !== []): ?>
              <div class="wysite-table-wrap">
                <table class="wysite-table">
                  <thead><tr><th>Page</th><th>Problem</th><th>Where</th></tr></thead>
                  <tbody>
                    <?php foreach ($accessibility as $reportPath => $findings): ?>
                      <?php foreach (array_slice($findings, 0, 30) as $index => $finding): ?>
                        <tr>
                          <td><?php if ($index === 0): ?><a href="<?= h($appUrl) ?>/index.php?action=preview&path=<?= rawurlencode($reportPath) ?>"><code><?= h($reportPath) ?></code></a><?php endif; ?></td>
                          <td><?= h($finding['type']) ?></td>
                          <td><?= h($finding['detail']) ?></td>
                        </tr>
                      <?php endforeach; ?>
                    <?php endforeach; ?>
                  </tbody>
                </table>
              </div>
            <?php endif; ?>
          </section>
        </main>
        <?php
        layout('Site report', (string) ob_get_clean(), $appUrl, $siteTitle, $user);
        return;
    },
];

$routes['purge-preview'] = [
    'methods' => ['GET'],
    'auth' => 'admin',
    'handler' => static function (array $ctx): void {
        [
            'generator' => $generator,
            'externalImporter' => $externalImporter,
            'appUrl' => $appUrl,
            'siteTitle' => $siteTitle,
            'user' => $user,
        ] = $ctx;

        $purgeFiles = $generator->purgeCandidates($externalImporter->importedFiles());
        ob_start();
        ?>
        <main class="wysite-dashboard">
          <section class="wysite-panel">
            <div class="wysite-panel__heading">
              <div>
                <p class="wysite-kicker">Delete all pages</p>
                <h2><?= count($purgeFiles) ?> file(s) will be deleted</h2>
              </div>
              <a class="wysite-button wysite-button--ghost" href="<?= h($appUrl) ?>/index.php?action=manager">Cancel</a>
            </div>
            <p class="wysite-muted">Only pages managed by WYSiteIWYG, its redirect stubs, and HTML created by the site importer are removed. Other HTML under the site root, assets, and the editor are left alone. A backup is taken first (Manager → Backups).</p>
            <?php if ($purgeFiles === []): ?>
              <p>There are no pages to delete.</p>
            <?php else: ?>
              <ul class="wysite-file-list">
                <?php foreach ($purgeFiles as $purgeFile): ?><li><code><?= h($purgeFile) ?></code></li><?php endforeach; ?>
              </ul>
              <form method="post" action="<?= h($appUrl) ?>/index.php?action=purge-site" data-wysite-confirm="Delete these <?= count($purgeFiles) ?> file(s)? You can restore them from the backup taken just before.">
                <input type="hidden" name="csrf_token" value="<?= h(Csrf::token()) ?>">
                <button class="wysite-button" type="submit">Delete <?= count($purgeFiles) ?> file(s)</button>
              </form>
            <?php endif; ?>
          </section>
        </main>
        <?php
        layout('Delete all pages', (string) ob_get_clean(), $appUrl, $siteTitle, $user);
        return;
    },
];

$routes['purge-site'] = [
    'methods' => ['POST'],
    'auth' => 'admin',
    'rejectMessage' => 'The clear-site request was rejected.',
    'handler' => static function (array $ctx): void {
        [
            'generator' => $generator,
            'externalImporter' => $externalImporter,
            'appUrl' => $appUrl,
            'backups' => $backups,
        ] = $ctx;

        $backups->create('purge');
        $removed = $generator->purgeAllPages($externalImporter->importedFiles());
        Flash::push(
            'success',
            $removed > 0
                ? 'Removed ' . $removed . ' page(s). Assets were left in place; restore from Manager → Backups if needed.'
                : 'There were no pages to remove.'
        );
        redirect_to_view($appUrl, 'manager');
    },
];

$routes['delete-demo'] = [
    'methods' => ['POST'],
    'auth' => 'admin',
    'rejectMessage' => 'The delete-demo request was rejected.',
    'handler' => static function (array $ctx): void {
        ['generator' => $generator, 'appUrl' => $appUrl, 'backups' => $backups] = $ctx;

        $backups->create('delete-demo');
        $removed = $generator->deleteDemoContent();
        Flash::push(
            'success',
            $removed > 0
                ? 'Removed ' . $removed . ' demo page(s).'
                : 'There was no demo content to remove.'
        );
        redirect_to_view($appUrl, 'manager');
    },
];

$routes['search-replace'] = [
    'methods' => ['GET', 'POST'],
    'auth' => 'admin',
    'rejectMessage' => 'The request was rejected.',
    'handler' => static function (array $ctx): void {
        [
            'repository' => $repository,
            'generator' => $generator,
            'externalImporter' => $externalImporter,
            'appUrl' => $appUrl,
            'siteTitle' => $siteTitle,
            'backups' => $backups,
            'user' => $user,
        ] = $ctx;

        $query = [
            'find' => (string) ($_POST['find'] ?? ($_GET['find'] ?? '')),
            'replace' => (string) ($_POST['replace'] ?? ''),
            'regex' => !empty($_POST['regex']),
            'case' => !empty($_POST['case']),
            'text' => is_post() ? !empty($_POST['text']) : true,
            'links' => is_post() ? !empty($_POST['links']) : true,
        ];
        $results = null;
        if (is_post()) {
            if (!Csrf::validate($_POST['csrf_token'] ?? null)) {
                throw new RuntimeException('The request was rejected.');
            }
            $searchReplace = new \WYSiteIWYG\SearchReplace($repository, $generator);
            if (!empty($_POST['apply'])) {
                // THM-3: the search-replace job (backup, then page by page).
                $jobs = \WYSiteIWYG\Jobs::forApp($ctx['app']);
                $done = $jobs->runToEnd($jobs->start('search-replace', $query));
                Flash::push($done['status'] === 'done' ? 'success' : 'error', implode("\n", $done['messages']));
                redirect($appUrl . '/index.php?action=search-replace');
            }
            $results = $searchReplace->run($query, false);
        }
        $oldHosts = $externalImporter->importedSourceHosts();
        ob_start();
        ?>
        <main class="wysite-dashboard">
          <section class="wysite-panel">
            <div class="wysite-panel__heading">
              <div>
                <p class="wysite-kicker">Search &amp; replace</p>
                <h2>Change text or links on every page</h2>
              </div>
              <a class="wysite-button wysite-button--ghost" href="<?= h($appUrl) ?>/index.php?action=manager">Back to Manager</a>
            </div>
            <p class="wysite-muted">Searches the editable blocks of every page and draft (raw-HTML blocks are skipped). Only visible text, alt/title text, and link and image addresses change; markup stays as it is. Preview first, then replace.</p>
            <?php if ($oldHosts !== []): ?>
              <p class="wysite-muted">Links to the old site? Search for <code>https://<?= h($oldHosts[0]) ?>/</code> with "Links" ticked and replace it with your new address (or nothing, to make them relative).</p>
            <?php endif; ?>
            <form method="post" class="wysite-form">
              <input type="hidden" name="csrf_token" value="<?= h(Csrf::token()) ?>">
              <div class="wysite-grid">
                <label><span>Find</span><input type="text" name="find" required value="<?= h($query['find']) ?>"></label>
                <label><span>Replace with</span><input type="text" name="replace" value="<?= h($query['replace']) ?>"></label>
              </div>
              <label class="wysite-checkbox"><input type="checkbox" name="text" value="1"<?= $query['text'] ? ' checked' : '' ?>><span>Text (including image alt text and titles)</span></label>
              <label class="wysite-checkbox"><input type="checkbox" name="links" value="1"<?= $query['links'] ? ' checked' : '' ?>><span>Links and image addresses</span></label>
              <label class="wysite-checkbox"><input type="checkbox" name="case" value="1"<?= $query['case'] ? ' checked' : '' ?>><span>Match case</span></label>
              <label class="wysite-checkbox"><input type="checkbox" name="regex" value="1"<?= $query['regex'] ? ' checked' : '' ?>><span>Regular expression (use $1 for groups)</span></label>
              <div class="wysite-hero-actions">
                <button class="wysite-button wysite-button--ghost" type="submit">Preview</button>
                <?php if ($results !== null && $results !== []): ?>
                  <button class="wysite-button" type="submit" name="apply" value="1" data-wysite-job="search-replace">Replace <?= (int) array_sum(array_column($results, 'count')) ?> occurrence(s)</button>
                <?php endif; ?>
              </div>
              <?php include dirname(__DIR__) . '/views/partials/job-progress.php'; ?>
            </form>
            <?php if ($results !== null): ?>
              <?php if ($results === []): ?>
                <p>No matches.</p>
              <?php else: ?>
                <div class="wysite-table-wrap">
                  <table class="wysite-table">
                    <thead><tr><th>Page</th><th>Matches</th><th>Examples</th></tr></thead>
                    <tbody>
                      <?php foreach ($results as $row): ?>
                        <tr><td><code><?= h($row['path']) ?></code> · <?= h($row['block']) ?></td><td><?= (int) $row['count'] ?></td><td><?= h(implode(' · ', $row['samples'])) ?></td></tr>
                      <?php endforeach; ?>
                    </tbody>
                  </table>
                </div>
              <?php endif; ?>
            <?php endif; ?>
          </section>
        </main>
        <?php
        layout('Search & replace', (string) ob_get_clean(), $appUrl, $siteTitle, $user);
        return;
    },
];

$routes['activity'] = [
    'methods' => ['GET'],
    'auth' => 'admin',
    'handler' => static function (array $ctx): void {
        [
            'app' => $app,
            'appUrl' => $appUrl,
            'siteTitle' => $siteTitle,
            'user' => $user,
        ] = $ctx;

        $filters = ['user' => trim((string) ($_GET['user'] ?? '')), 'action' => trim((string) ($_GET['what'] ?? '')), 'path' => trim((string) ($_GET['page'] ?? ''))];
        $entries = $app['audit']->recent(300, $filters['user'], $filters['action'], $filters['path']);
        ob_start();
        ?>
        <main class="wysite-dashboard">
          <section class="wysite-panel">
            <div class="wysite-panel__heading">
              <div>
                <p class="wysite-kicker">Activity</p>
                <h2>Who changed what</h2>
              </div>
            </div>
            <form method="get" class="wysite-form wysite-grid">
              <input type="hidden" name="action" value="activity">
              <label><span>User</span><input type="text" name="user" value="<?= h($filters['user']) ?>"></label>
              <label><span>Action</span><input type="text" name="what" value="<?= h($filters['action']) ?>" placeholder="save-block"></label>
              <label><span>Page contains</span><input type="text" name="page" value="<?= h($filters['path']) ?>"></label>
              <div><button class="wysite-button wysite-button--ghost" type="submit">Filter</button></div>
            </form>
            <?php if ($entries === []): ?>
              <p class="wysite-muted">Nothing recorded yet.</p>
            <?php else: ?>
              <div class="wysite-table-wrap">
                <table class="wysite-table">
                  <thead><tr><th>When (UTC)</th><th>User</th><th>Action</th><th>Details</th></tr></thead>
                  <tbody>
                    <?php foreach ($entries as $entry): ?>
                      <tr>
                        <td><?= h(str_replace(['T', '+00:00'], [' ', ''], (string) $entry['t'])) ?></td>
                        <td><?= h((string) $entry['user']) ?></td>
                        <td><code><?= h((string) $entry['action']) ?></code></td>
                        <td><?php foreach ((array) $entry['detail'] as $key => $value): ?><span class="wysite-muted"><?= h((string) $key) ?>:</span> <?= h((string) $value) ?> <?php endforeach; ?></td>
                      </tr>
                    <?php endforeach; ?>
                  </tbody>
                </table>
              </div>
            <?php endif; ?>
          </section>
        </main>
        <?php
        layout('Activity', (string) ob_get_clean(), $appUrl, $siteTitle, $user, 'activity');
        return;
    },
];

// IMP-3: standalone clean-up of imported files nothing uses. The page wraps the
// partial the Migrate/Tools views include (edit/views/partials/import-cleanup.php);
// the work itself is the "import-cleanup" job started through job-start.
$routes['import-cleanup'] = [
    'methods' => ['GET'],
    'auth' => 'admin',
    'handler' => static function (array $ctx): void {
        ['app' => $app, 'appUrl' => $appUrl, 'siteTitle' => $siteTitle, 'user' => $user] = $ctx;

        ob_start();
        ?>
        <main class="wysite-dashboard">
          <section class="wysite-panel">
            <div class="wysite-panel__heading">
              <div>
                <p class="wysite-kicker">Imported files</p>
                <h2>Tidy up imported files</h2>
              </div>
            </div>
            <?php include dirname(__DIR__) . '/views/partials/import-cleanup.php'; ?>
          </section>
        </main>
        <?php
        layout('Imported files', (string) ob_get_clean(), $appUrl, $siteTitle, $user);
        return;
    },
];

$routes['import-cleanup-undo'] = [
    'methods' => ['POST'],
    'auth' => 'admin',
    'rejectMessage' => 'The clean-up request was rejected.',
    'handler' => static function (array $ctx): void {
        ['app' => $app, 'appUrl' => $appUrl] = $ctx;

        try {
            $restored = $app['importCleanup']->undo((string) ($_POST['run'] ?? ''));
            Flash::push('success', 'Undid the clean-up: restored ' . $restored . ' file(s).');
        } catch (\RuntimeException $error) {
            Flash::push('error', $error->getMessage());
        }
        redirect($appUrl . '/index.php?action=import-cleanup');
    },
];

return $routes;
