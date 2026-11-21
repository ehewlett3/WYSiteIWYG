<?php
declare(strict_types=1);

/**
 * Site import (crawler, WordPress, HTML files), duplicate clean-up, and the Manager view.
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

require_once dirname(__DIR__) . '/src/WordPressApiImporter.php';

$routes = [];

$routes['external-site-import'] = [
    'methods' => ['POST'],
    'auth' => 'admin',
    'response' => 'ndjson',
    'rejectMessage' => 'The external site import request was rejected.',
    'handler' => static function (array $ctx): void {
        [
            'generator' => $generator,
            'externalImporter' => $externalImporter,
            'appUrl' => $appUrl,
            'backups' => $backups,
        ] = $ctx;

        if (!empty($_POST['progress_stream'])) {
            if (session_status() === PHP_SESSION_ACTIVE) {
                session_write_close();
            }

            while (ob_get_level() > 0) {
                @ob_end_flush();
            }

            header('Content-Type: application/x-ndjson; charset=utf-8');
            header('Cache-Control: no-cache, no-store, must-revalidate');
            header('X-Accel-Buffering: no');

            $sendProgress = static function (array $event): void {
                echo json_encode($event, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";
                @ob_flush();
                flush();
            };

            try {
                // One short batch per request; the browser posts the job id back
                // until the crawl is complete (WP-7).
                $jobId = trim((string) ($_POST['job_id'] ?? ''));
                // IMP-5: "WordPress (fast, via its API)"; falls back to the crawler when the API is unusable.
                $wpApi = new \WYSiteIWYG\WordPressApiImporter($generator, $externalImporter, $ctx['editPath']);
                if ($jobId === '' && ($_POST['import_method'] ?? '') === 'wordpress-api') {
                    try {
                        $backups->create('site-import');
                        $jobId = $wpApi->start((string) ($_POST['url'] ?? ''), [
                            'overwrite' => !empty($_POST['overwrite']),
                            'post_types' => (array) ($_POST['post_types'] ?? []),
                        ]);
                    } catch (\WYSiteIWYG\WordPressApiUnavailable $unavailable) {
                        $sendProgress(['type' => 'fallback', 'message' => $unavailable->getMessage() . ' Crawling the site instead.']);
                    }
                }
                if (\WYSiteIWYG\WordPressApiImporter::isApiJob($jobId)) {
                    $step = $wpApi->run($jobId, 25, $sendProgress);
                    if ($step['done']) {
                        $generator->writeMigrationRedirects($externalImporter->queryRedirects());
                        $sendProgress(['type' => 'done', 'result' => $step['result']]);
                    }
                    return;
                }
                if ($jobId === '') {
                    $backups->create('site-import');
                    $jobId = $externalImporter->startImportJob(
                        (string) ($_POST['url'] ?? ''),
                        max(0, (int) ($_POST['page_limit'] ?? 0)),
                        !empty($_POST['overwrite']),
                        !empty($_POST['keep_scripts']),
                        ['known_urls' => (string) ($_POST['known_urls'] ?? '')]
                    );
                }
                $step = $externalImporter->runImportJob($jobId, 25, $sendProgress);
                if ($step['done']) {
                    $generator->writeMigrationRedirects($externalImporter->queryRedirects());
                    $sendProgress(['type' => 'done', 'result' => $step['result']]);
                }
            } catch (Throwable $error) {
                $sendProgress(['type' => 'fatal', 'message' => $error->getMessage()]);
            }
            return;
        }

        $backups->create('site-import');
        $results = $externalImporter->importSite(
            (string) ($_POST['url'] ?? ''),
            max(0, (int) ($_POST['page_limit'] ?? 0)),
            !empty($_POST['overwrite']),
            null,
            !empty($_POST['keep_scripts']),
            ['known_urls' => (string) ($_POST['known_urls'] ?? '')]
        );
        $generator->writeMigrationRedirects($externalImporter->queryRedirects());

        $message = 'External site import finished.' .
            "\n- Saved HTML pages: " . count($results['saved']) .
            "\n- Non-HTML resources saved: " . count($results['resources_saved'] ?? []) .
            "\n- Already imported (kept, links followed): " . count($results['skipped']) .
            "\n- Skipped duplicate URLs: " . count($results['duplicates'] ?? []) .
            "\n- Skipped after page limit: " . count($results['limit_skipped'] ?? []) .
            "\n- Non-essential WordPress endpoints skipped: " . count($results['nonessential_skipped'] ?? []) .
            "\n- Assets mirrored: " . count($results['assets_saved'] ?? []) .
            "\n- /wp-content assets mirrored: " . (int) ($results['wp_content_assets_saved'] ?? 0) .
            "\n- Imported asset permissions repaired: " . (int) (($results['asset_permissions_fixed']['files'] ?? 0) + ($results['asset_permissions_fixed']['directories'] ?? 0)) .
            "\n- Assets skipped or failed: " . count($results['assets_failed'] ?? []) .
            "\n- Failed: " . count($results['failed']);
        if (($results['assets_failed'] ?? []) !== []) {
            $message .= "\n- " . implode("\n- ", array_slice($results['assets_failed'], 0, 5));
        }
        if (($results['nonessential_skipped'] ?? []) !== []) {
            $message .= "\n- Non-essential: " . implode("\n- Non-essential: ", array_slice($results['nonessential_skipped'], 0, 5));
        }
        if ($results['failed'] !== []) {
            $message .= "\n- " . implode("\n- ", array_slice($results['failed'], 0, 5));
        }
        if (($results['limit_skipped'] ?? []) !== [] || $results['failed'] !== [] || ($results['assets_failed'] ?? []) !== []) {
            $message .= "\nMore pages remain or some failed. Run the import again with the same starting URL (overwrite off) to import the next batch and retry failed pages and files.";
        }
        if ((int) ($results['scripts_removed'] ?? 0) > 0) {
            $message .= "\n" . scripts_removed_notice((int) $results['scripts_removed']);
        }

        Flash::push($results['failed'] === [] && ($results['assets_failed'] ?? []) === [] ? 'success' : 'error', $message);
        redirect_to_view($appUrl, 'migrate');
    },
];

// IMP-5: does this address have a WordPress REST API? (the import form offers the fast path when it does)
$routes['wp-detect'] = [
    'methods' => ['POST'],
    'auth' => 'admin',
    'response' => 'json',
    'csrfFrom' => 'post',
    'csrfField' => 'csrf_token',
    'handler' => static function (array $ctx): void {
        $api = new \WYSiteIWYG\WordPressApiImporter($ctx['generator'], $ctx['externalImporter'], $ctx['editPath']);
        try {
            $found = $api->detect((string) ($_POST['url'] ?? ''));
        } catch (Throwable) {
            $found = ['wordpress' => false, 'api' => false, 'name' => '', 'types' => [], 'message' => ''];
        }
        json_response(['ok' => true, 'wordpress' => $found['wordpress'], 'api' => $found['api'], 'name' => $found['name'], 'types' => $found['types'], 'message' => $found['message']]);
    },
];

$routes['discard-import-job'] = [
    'methods' => ['POST'],
    'auth' => 'admin',
    'rejectMessage' => 'The request was rejected.',
    'handler' => static function (array $ctx): void {
        ['externalImporter' => $externalImporter, 'appUrl' => $appUrl] = $ctx;

        $discardId = (string) ($_POST['job'] ?? '');
        if (\WYSiteIWYG\WordPressApiImporter::isApiJob($discardId)) {
            (new \WYSiteIWYG\WordPressApiImporter($ctx['generator'], $externalImporter, $ctx['editPath']))->discard($discardId);
        } else {
            $externalImporter->discardImportJob($discardId);
        }
        Flash::push('success', 'Discarded the unfinished import. Files it already saved are kept.');
        redirect_to_view($appUrl, 'migrate');
    },
];

$routes['wxr-import'] = [
    'methods' => ['POST'],
    'auth' => 'admin',
    'rejectMessage' => 'The WordPress import request was rejected.',
    'handler' => static function (array $ctx): void {
        [
            'repository' => $repository,
            'generator' => $generator,
            'externalImporter' => $externalImporter,
            'appUrl' => $appUrl,
            'backups' => $backups,
        ] = $ctx;

        $upload = $_FILES['wxr'] ?? null;
        if (!is_array($upload) || ($upload['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_uploaded_file((string) $upload['tmp_name'])) {
            throw new RuntimeException('Choose the .xml file from WordPress → Tools → Export.');
        }

        $backups->create('wxr-import');
        $wxr = new \WYSiteIWYG\WxrImporter($generator, $repository);
        $imported = $wxr->import((string) $upload['tmp_name'], !empty($_POST['overwrite']));
        $externalImporter->recordImportSource($imported['source_hosts']);
        $externalImporter->recordQueryRedirects($imported['query_redirects'] ?? []);
        $generator->writeMigrationRedirects($externalImporter->queryRedirects());

        $message = 'WordPress import finished.'
            . "\n- Published pages and posts: " . count($imported['created'])
            . "\n- Drafts (private until published): " . count($imported['drafts'])
            . "\n- Skipped (already exist): " . count($imported['skipped']);
        if (!empty($_POST['mirror_media']) && $imported['attachments'] !== []) {
            $assets = $externalImporter->importAssetUrls($imported['attachments']);
            $message .= "\n- Media mirrored: " . count($assets['assets_saved']) . ' (failed: ' . count($assets['assets_failed']) . ')';
        } elseif ($imported['attachments'] !== []) {
            $message .= "\n- Media not mirrored: " . count($imported['attachments']) . ' file(s) still load from the old site';
        }
        foreach (array_slice($imported['failed'], 0, 5) as $failure) {
            $message .= "\n- Failed: " . $failure;
        }

        Flash::push($imported['failed'] === [] ? 'success' : 'error', $message);
        redirect($appUrl . '/index.php?action=report');
    },
];

$routes['external-assets-import'] = [
    'methods' => ['POST'],
    'auth' => 'admin',
    'rejectMessage' => 'The external asset import request was rejected.',
    'handler' => static function (array $ctx): void {
        ['externalImporter' => $externalImporter, 'appUrl' => $appUrl] = $ctx;

        $assetUrls = preg_split('/\r\n|\r|\n/', (string) ($_POST['asset_urls'] ?? '')) ?: [];
        $results = $externalImporter->importAssetUrls($assetUrls);

        $message = 'External asset import finished.' .
            "\n- Assets mirrored: " . count($results['assets_saved']) .
            "\n- Assets skipped or failed: " . count($results['assets_failed']) .
            "\n- Imported asset permissions repaired: " . (int) (($results['asset_permissions_fixed']['files'] ?? 0) + ($results['asset_permissions_fixed']['directories'] ?? 0)) .
            "\n- Files updated: " . (int) $results['updated_files'];
        if ($results['assets_failed'] !== []) {
            $message .= "\n- " . implode("\n- ", array_slice($results['assets_failed'], 0, 5));
        }

        Flash::push($results['assets_failed'] === [] ? 'success' : 'error', $message);
        redirect_to_view($appUrl, 'migrate');
    },
];

$routes['import'] = [
    'methods' => ['GET'],
    'auth' => 'admin',
    'handler' => static function (array $ctx): void {
        [
            'repository' => $repository,
            'appUrl' => $appUrl,
            'siteTitle' => $siteTitle,
            'user' => $user,
        ] = $ctx;

        $path = (string) ($_GET['path'] ?? '');
        $candidate = $repository->getImportCandidate($path);

        ob_start();
        ?>
        <main class="wysite-dashboard">
          <section class="wysite-panel">
            <div class="wysite-panel__heading">
              <div>
                <p class="wysite-kicker">Import Existing HTML</p>
                <h2><?= h($candidate['title']) ?></h2>
              </div>
              <a class="wysite-button wysite-button--ghost" href="<?= h($appUrl) ?>/index.php">Back to dashboard</a>
            </div>
            <p class="wysite-muted">WYSiteIWYG will rewrite <code><?= h($candidate['path']) ?></code> with the currently selected theme and place the imported content into editable Page Content blocks.</p>

            <form method="post" action="<?= h($appUrl) ?>/index.php?action=import-page" class="wysite-form">
              <input type="hidden" name="csrf_token" value="<?= h(Csrf::token()) ?>">
              <input type="hidden" name="path" value="<?= h($candidate['path']) ?>">
              <label>
                <span>Title</span>
                <input type="text" name="title" value="<?= h((string) ($candidate['title'] ?? '')) ?>" required>
              </label>
              <label>
                <span>Excerpt</span>
                <textarea name="excerpt" rows="3"><?= h((string) ($candidate['excerpt'] ?? '')) ?></textarea>
              </label>
              <label>
                <span>Import as</span>
                <select name="kind" class="wysite-theme-select">
                  <option value="auto">Detect automatically (WordPress posts become blog posts)</option>
                  <option value="page">Page</option>
                  <option value="blog-post">Blog post</option>
                </select>
              </label>
              <label>
                <span>Import Container XPath</span>
                <input type="text" name="container_xpath" placeholder="Leave blank to auto-detect &lt;main&gt; or &lt;body&gt;">
              </label>
              <label>
                <span>Advanced Block Placement XPaths</span>
                <textarea name="block_xpaths" rows="7" class="wysite-code-field" placeholder="./section[1]&#10;./section[3]"></textarea>
              </label>
              <p class="wysite-muted">Leave the placement field blank to import the chosen container as one editable block. For advanced placement, enter one XPath per line. Each XPath must match a direct child of the selected container; matched elements become their own Page Content blocks, and content before, between, and after them is kept in order as surrounding blocks.</p>
              <div class="wysite-hero-actions">
                <button class="wysite-button" type="submit">Import Page</button>
                <a class="wysite-button wysite-button--ghost" href="<?= h($appUrl) ?>/index.php">Cancel</a>
              </div>
            </form>
          </section>
        </main>
        <?php
        layout('Import HTML', (string) ob_get_clean(), $appUrl, $siteTitle, $user);
        return;
    },
];

$routes['import-page'] = [
    'methods' => ['POST'],
    'auth' => 'admin',
    'rejectMessage' => 'The import request was rejected.',
    'handler' => static function (array $ctx): void {
        ['generator' => $generator, 'appUrl' => $appUrl] = $ctx;

        $path = trim((string) ($_POST['path'] ?? ''));
        $containerXPath = trim((string) ($_POST['container_xpath'] ?? ''));
        $blockXpaths = preg_split('/\r\n|\r|\n/', (string) ($_POST['block_xpaths'] ?? '')) ?: [];

        $generator->importExistingPage(
            $path,
            [
                'title' => trim((string) ($_POST['title'] ?? '')),
                'excerpt' => trim((string) ($_POST['excerpt'] ?? '')),
                'container_xpath' => $containerXPath,
                'block_xpaths' => $blockXpaths,
                'kind' => (string) ($_POST['kind'] ?? 'auto'),
            ]
        );

        Flash::push('success', 'Imported ' . $path . ' into the current theme and added editable page-content blocks.');
        redirect($appUrl . '/index.php?action=preview&path=' . rawurlencode($path));
    },
];

$routes['import-all'] = [
    'methods' => ['POST'],
    'auth' => 'admin',
    'rejectMessage' => 'The bulk import request was rejected.',
    'handler' => static function (array $ctx): void {
        [
            'repository' => $repository,
            'generator' => $generator,
            'externalImporter' => $externalImporter,
            'ai' => $ai,
            'appUrl' => $appUrl,
            'rootPath' => $rootPath,
            'backups' => $backups,
        ] = $ctx;

        $candidates = $repository->listImportCandidates();
        if ($candidates === []) {
            Flash::push('success', 'There were no unmanaged HTML files to import.');
            redirect_to_view($appUrl, 'migrate');
        }

        $backups->create('import-all');
        // WP-1: when AI is configured, its classification breaks ties for pages the
        // post detector didn't recognise.
        $aiKinds = [];
        if ($ai->isConfigured('classify')) {
            try {
                $aiKinds = $ai->cachedKinds(array_map(static fn(array $c): array => [
                    'path' => $c['path'],
                    'title' => $c['title'],
                    'outline' => $c['excerpt'],
                    'mtime' => (int) (@filemtime($rootPath . '/' . $c['path']) ?: 0),
                ], $candidates), ['home', 'page', 'blog', 'blog-post']);
            } catch (Throwable) {
                $aiKinds = [];
            }
        }

        $postCount = 0;
        foreach ($candidates as $candidate) {
            $kind = 'auto';
            if (($aiKinds[$candidate['path']] ?? '') === 'blog-post' && $generator->detectPost((string) @file_get_contents($rootPath . '/' . $candidate['path'])) === null) {
                $kind = 'blog-post';
            }
            if ($generator->importExistingPage($candidate['path'], ['kind' => $kind], false) === 'blog-post') {
                $postCount++;
            }
        }
        $generator->rebuildTagPages();
        $redirects = $generator->writeMigrationRedirects($externalImporter->queryRedirects());

        Flash::push('success', ($redirects['archives'] + $redirects['queries'] > 0 ? 'Redirected ' . $redirects['archives'] . ' old category/tag archive(s) and ' . $redirects['queries'] . ' query-string URL(s) to their new pages. ' : '') . 'Imported ' . count($candidates) . ' existing HTML file(s) into the current theme (' . $postCount . ' detected as blog posts, with their dates and tags).');
        redirect_to_view($appUrl, 'migrate');
    },
];

$routes['import-publish-staged'] = [
    'methods' => ['POST'],
    'auth' => 'admin',
    'rejectMessage' => 'The request was rejected.',
    'handler' => static function (array $ctx): void {
        ['externalImporter' => $externalImporter, 'appUrl' => $appUrl, 'backups' => $backups] = $ctx;

        $backups->create('publish-staged');
        $published = $externalImporter->publishStaged(null, true);
        $externalImporter->relocalizeImportedOutput($published['published']);
        Flash::push('success', 'Published ' . count($published['published']) . ' staged file(s) to the site as they were crawled.');
        redirect_to_view($appUrl, 'migrate');
    },
];

$routes['import-dedupe-apply'] = [
    'methods' => ['POST'],
    'auth' => 'admin',
    'rejectMessage' => 'The clean-up request was rejected.',
    'handler' => static function (array $ctx): void {
        [
            'app' => $app,
            'appUrl' => $appUrl,
            'backups' => $backups,
            'action' => $action,
        ] = $ctx;

        if ($action === 'import-dedupe-undo') {
            $restored = $app['dedupe']->undo((string) ($_POST['run'] ?? ''));
            Flash::push('success', 'Undid the clean-up: restored ' . $restored . ' file(s).');
            redirect($appUrl . '/index.php?action=import-dedupe');
        }

        $backups->create('dedupe');
        $done = $app['dedupe']->apply($app['dedupe']->scan());
        Flash::push('success', 'Removed ' . $done['files_moved'] . ' duplicate file(s), updated ' . $done['files_rewritten'] . ' page(s) or stylesheet(s), and turned ' . $done['pages_redirected'] . ' duplicate page(s) into redirects. You can undo this below.');
        redirect($appUrl . '/index.php?action=import-dedupe');
    },
];
$routes['import-dedupe-undo'] = $routes['import-dedupe-apply'];

$routes['import-dedupe'] = [
    'methods' => ['GET'],
    'auth' => 'admin',
    'handler' => static function (array $ctx): void {
        [
            'app' => $app,
            'appUrl' => $appUrl,
            'siteTitle' => $siteTitle,
            'user' => $user,
        ] = $ctx;

        $scan = $app['dedupe']->scan();
        $lastRun = $app['dedupe']->lastRun();
        $duplicateCount = array_sum(array_map(static fn(array $g): int => count($g['duplicates']), $scan['groups']));
        ob_start();
        ?>
        <main class="wysite-dashboard">
          <section class="wysite-panel">
            <div class="wysite-panel__heading">
              <div>
                <p class="wysite-kicker">Imported files</p>
                <h2><?= $duplicateCount + count($scan['pages']) === 0 ? 'No duplicates found' : h((string) $duplicateCount) . ' duplicate file(s), ' . count($scan['pages']) . ' duplicate page(s)' ?></h2>
              </div>
              <a class="wysite-button wysite-button--ghost" href="<?= h($appUrl) ?>/index.php?action=migrate&amp;step=6">Back to Migrate</a>
            </div>
            <p class="wysite-muted">Files under <code>assets/imported/</code> with identical contents are merged into one, and every page and stylesheet that used a copy is pointed at the kept file. Pages that only exist because of tracking, reply or share links become redirects. Removed files go to a trash folder, so you can undo the clean-up.</p>
            <?php if ($duplicateCount + count($scan['pages']) > 0): ?>
              <p><strong><?= h(number_format($scan['reclaimable'] / 1048576, 1)) ?> MB</strong> can be reclaimed.</p>
              <form method="post" action="<?= h($appUrl) ?>/index.php?action=import-dedupe-apply" data-wysite-confirm="Merge the duplicates listed below? A backup of the pages is taken first, and you can undo the clean-up from this page.">
                <input type="hidden" name="csrf_token" value="<?= h(Csrf::token()) ?>">
                <button class="wysite-button" type="submit">Merge duplicates</button>
              </form>
              <div class="wysite-table-wrap">
                <table class="wysite-table">
                  <thead><tr><th>Kept file</th><th>Duplicates removed</th></tr></thead>
                  <tbody>
                    <?php foreach (array_slice($scan['groups'], 0, 200) as $group): ?>
                      <tr><td><code><?= h($group['keeper']) ?></code></td><td><?php foreach ($group['duplicates'] as $duplicate): ?><code><?= h($duplicate) ?></code><br><?php endforeach; ?></td></tr>
                    <?php endforeach; ?>
                    <?php foreach ($scan['pages'] as $page): ?>
                      <tr><td><code><?= h($page['target']) ?></code></td><td><code><?= h($page['path']) ?></code> (page, becomes a redirect)</td></tr>
                    <?php endforeach; ?>
                  </tbody>
                </table>
              </div>
            <?php endif; ?>
            <?php if ($lastRun !== null): ?>
              <form method="post" action="<?= h($appUrl) ?>/index.php?action=import-dedupe-undo" data-wysite-confirm="Put back every file the last clean-up removed or changed?">
                <input type="hidden" name="csrf_token" value="<?= h(Csrf::token()) ?>">
                <input type="hidden" name="run" value="<?= h($lastRun) ?>">
                <button class="wysite-button wysite-button--ghost" type="submit">Undo the last clean-up (<?= h($lastRun) ?>)</button>
              </form>
            <?php endif; ?>
          </section>
        </main>
        <?php
        layout('Duplicate files', (string) ob_get_clean(), $appUrl, $siteTitle, $user);
        return;
    },
];

// UI-1: the Manager is gone. Old links land on Tools (its System status moved to Settings).
$routes['manager'] = [
    'methods' => ['GET'],
    'auth' => 'admin',
    'adminDenied' => 'redirect', // editors are sent back to the dashboard, as before
    'handler' => static function (array $ctx): void {
        redirect($ctx['appUrl'] . '/index.php?action=' . (!empty($_GET['http']) ? 'settings&tab=system&http=1' : 'tools'));
    },
];

return $routes;
