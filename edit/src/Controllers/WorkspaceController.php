<?php
declare(strict_types=1);

namespace WYSite\Controllers;

use WYSite\App;
use WYSite\Content\NavigationService;
use WYSite\Http\Flash;
use WYSite\Http\Request;
use WYSite\Http\Response;
use WYSite\Http\Router;
use WYSite\Security\Sanitizer;

/**
 * Handles Media, Tools, Settings, Plugins, and Unified Jobs endpoints.
 */
final class WorkspaceController
{
    public static function register(Router $router, App $app): void
    {
        // ==================== MEDIA ====================
        $router->add('media', static function (Request $req, ?array $user) use ($app): Response {
            $items = $app->media()->listMedia(true);
            $unused = array_values(array_filter($items, static fn(array $m): bool => $m['used_by'] === []));
            return Response::html($app->view()->render('media/index', [
                'media' => $items,
                'unused_count' => count($unused),
                'last_trash_id' => trim($req->queryString('trash')),
            ], $user, 'media', 'Media Library — WYSite'));
        }, ['methods' => ['GET'], 'auth' => 'user']);

        $router->add('media-upload', static function (Request $req, ?array $user) use ($app): Response {
            try {
                $file = $req->file('image');
                if ($file === null) {
                    throw new \RuntimeException('Select an image file to upload.');
                }
                $stored = $app->media()->uploadImage($file);
                $app->audit()->record($user['username'], 'media-upload', $stored['path'], [], $req->clientIp());
                Flash::success('Uploaded ' . $stored['path'] . '.');
            } catch (\Throwable $e) {
                Flash::error($e->getMessage());
            }
            return Response::redirect($app->appUrl() . '/index.php?action=media');
        }, ['methods' => ['POST'], 'auth' => 'user', 'csrf' => true]);

        $router->add('media-trash', static function (Request $req, ?array $user) use ($app): Response {
            $mode = $req->inputString('mode', 'single');
            $paths = [];
            if ($mode === 'unused') {
                foreach ($app->media()->listMedia(true) as $m) {
                    if ($m['used_by'] === []) {
                        $paths[] = $m['path'];
                    }
                }
            } else {
                $p = trim($req->inputString('path'));
                if ($p !== '') $paths[] = $p;
            }
            $res = $app->media()->moveToTrash($paths, $mode);
            $app->audit()->record($user['username'], 'media-trash', $res['trash_id'], ['moved' => $res['moved']], $req->clientIp());
            Flash::success('Moved ' . $res['moved'] . ' file(s) to trash (' . round($res['bytes_reclaimed'] / 1024, 1) . ' KB).');
            return Response::redirect($app->appUrl() . '/index.php?action=media&trash=' . rawurlencode($res['trash_id']));
        }, ['methods' => ['POST'], 'auth' => 'admin', 'csrf' => true]);

        $router->add('media-restore-trash', static function (Request $req, ?array $user) use ($app): Response {
            try {
                $n = $app->media()->restoreTrash($req->inputString('trash_id'));
                Flash::success('Restored ' . $n . ' file(s) from trash.');
            } catch (\Throwable $e) {
                Flash::error($e->getMessage());
            }
            return Response::redirect($app->appUrl() . '/index.php?action=media');
        }, ['methods' => ['POST'], 'auth' => 'admin', 'csrf' => true]);

        $router->add('media-dedupe', static function (Request $req, ?array $user) use ($app): Response {
            $res = $app->media()->deduplicate();
            $app->audit()->record($user['username'], 'media-dedupe', $res['trash_id'], $res, $req->clientIp());
            Flash::success('Deduplicated ' . $res['groups'] . ' group(s): trashed ' . $res['files_trashed'] . ' duplicate(s) and updated ' . $res['pages_updated'] . ' page(s).');
            return Response::redirect($app->appUrl() . '/index.php?action=media' . ($res['trash_id'] ? '&trash=' . rawurlencode($res['trash_id']) : ''));
        }, ['methods' => ['POST'], 'auth' => 'admin', 'csrf' => true]);

        // ==================== TOOLS ====================
        $router->add('tools', static function (Request $req, ?array $user) use ($app): Response {
            $report = $req->queryString('run_report') === '1' ? $app->siteReport()->scan() : null;
            // Dry-run is time-bounded so a huge site can't time out this page; applying is a job.
            $rescan = $req->queryString('run_rescan') === '1' ? $app->securityRescan()->run(false, $app->plugins()->enabledIds(), microtime(true) + 8.0) : null;
            $flatCount = 0;
            foreach ($app->pageIndex()->allPublicPages(false) as $p) {
                $rel = (string) $p['path'];
                if ($rel !== 'index.html' && $rel !== 'index.htm' && !preg_match('#/index\.html?$#i', $rel)) {
                    $flatCount++;
                }
            }
            return Response::html($app->view()->render('tools/index', [
                'report' => $report,
                'rescan' => $rescan,
                'backups' => $app->backups()->list(),
                'flat_count' => $flatCount,
                'sr_preview' => null,
                'sr_input' => [],
                'active_job_id' => trim($req->queryString('job')),
            ], $user, 'tools', 'Tools — WYSite'));
        }, ['methods' => ['GET'], 'auth' => 'admin']);

        $router->add('tools-search-replace', static function (Request $req, ?array $user) use ($app): Response {
            $apply = $req->inputBool('apply', false);
            $opts = [
                'find' => $req->inputString('find'),
                'replace' => $req->inputString('replace'),
                'regex' => $req->inputBool('regex', false),
                'case_sensitive' => $req->inputBool('case_sensitive', false),
                'scope' => $req->inputString('scope', 'all'),
                'apply' => $apply,
            ];
            try {
                if ($apply) {
                    // Validate now so a bad pattern is a form error, not a failed job. The counts that
                    // used to go into the flash message are now the job's summary.
                    $app->searchReplace()->validate($opts);
                    $job = $app->jobs()->create('search-replace', 'Search & replace "' . mb_substr($opts['find'], 0, 40) . '"', $opts, $user['username']);
                    $app->audit()->record($user['username'], 'search-replace', $opts['find'], ['job_id' => $job['id']], $req->clientIp());
                    return Response::redirect($app->appUrl() . '/index.php?action=tools&job=' . rawurlencode($job['id']));
                }
                $result = $app->searchReplace()->run($opts, microtime(true) + 8.0);
                return Response::html($app->view()->render('tools/index', [
                    'report' => null,
                    'rescan' => null,
                    'backups' => $app->backups()->list(),
                    'flat_count' => 0,
                    'sr_preview' => $result,
                    'sr_input' => $opts,
                    'active_job_id' => '',
                ], $user, 'tools', 'Tools — Search & Replace Preview'));
            } catch (\Throwable $e) {
                Flash::error($e->getMessage());
                return Response::redirect($app->appUrl() . '/index.php?action=tools');
            }
        }, ['methods' => ['POST'], 'auth' => 'admin', 'csrf' => true]);

        $router->add('tools-report-fix', static function (Request $req, ?array $user) use ($app): Response {
            try {
                $fix = $req->inputString('fix_type');
                $res = $app->siteReport()->applyFix($fix, $req->inputString('param'));
                $app->audit()->record($user['username'], 'report-fix', $fix, ['fixed' => $res['fixed'], 'pages' => $res['pages'], 'backup_id' => $res['backup_id']], $req->clientIp());
                Flash::success(\WYSite\Tools\SiteReport::fixSummary($fix, $res));
            } catch (\Throwable $e) {
                Flash::error($e->getMessage());
            }
            return Response::redirect($app->appUrl() . '/index.php?action=tools&run_report=1');
        }, ['methods' => ['POST'], 'auth' => 'admin', 'csrf' => true]);

        $router->add('tools-rescan-apply', static function (Request $req, ?array $user) use ($app): Response {
            $job = $app->jobs()->create('security-rescan', 'Security re-scan & cleanup', ['apply' => true], $user['username']);
            $app->audit()->record($user['username'], 'security-rescan', 'site', ['job_id' => $job['id']], $req->clientIp());
            return Response::redirect($app->appUrl() . '/index.php?action=tools&job=' . rawurlencode($job['id']));
        }, ['methods' => ['POST'], 'auth' => 'admin', 'csrf' => true]);

        $router->add('tools-rebuild', static function (Request $req, ?array $user) use ($app): Response {
            $app->movedPages()->sync(); // refresh the 301 block from the stubs on disk
            $job = $app->jobs()->startReplacing('rebuild-all', 'Rebuild adopted pages & feeds', ['backup' => 1], $user['username']);
            return Response::redirect($app->appUrl() . '/index.php?action=tools&job=' . rawurlencode($job['id']));
        }, ['methods' => ['POST'], 'auth' => 'admin', 'csrf' => true]);

        $router->add('tools-convert-folders', static function (Request $req, ?array $user) use ($app): Response {
            $job = $app->jobs()->create('convert-folders', 'Convert to folder URLs', [], $user['username']);
            $app->audit()->record($user['username'], 'convert-folders', 'site', ['job' => $job['id']], $req->clientIp());
            return Response::redirect($app->appUrl() . '/index.php?action=tools&job=' . rawurlencode($job['id']));
        }, ['methods' => ['POST'], 'auth' => 'admin', 'csrf' => true]);

        $router->add('tools-export-site', static function (Request $req, ?array $user) use ($app): Response {
            try {
                $zip = $app->themePackage()->exportStaticSiteZip();
                $app->plugins()->emit('site.exported', ['actor' => $user['username']]);
                return Response::download($zip, 'wysite-static-export-' . gmdate('Ymd') . '.zip', 'application/zip');
            } catch (\Throwable $e) {
                Flash::error($e->getMessage());
                return Response::redirect($app->appUrl() . '/index.php?action=tools');
            }
        }, ['methods' => ['GET'], 'auth' => 'admin', 'response' => 'raw', 'csp' => 'none']);

        $router->add('tools-backup-create', static function (Request $req, ?array $user) use ($app): Response {
            $id = $app->backups()->create($req->inputString('label', 'manual'));
            Flash::success('Created backup snapshot ' . $id . '.');
            return Response::redirect($app->appUrl() . '/index.php?action=tools');
        }, ['methods' => ['POST'], 'auth' => 'admin', 'csrf' => true]);

        $router->add('tools-backup-download', static function (Request $req, ?array $user) use ($app): Response {
            $id = $req->queryString('id');
            $zip = $app->backups()->zipPathForDownload($id);
            if ($zip === null) {
                Flash::error('Backup archive not found.');
                return Response::redirect($app->appUrl() . '/index.php?action=tools');
            }
            // Backups hold member-area pages: only for people who may open every area in this one.
            try {
                foreach ($app->backups()->memberAreasIn($id) as $area) {
                    $app->areaAccess()->assertCanOpen($user, '@' . $area . '/index.html');
                }
            } catch (\RuntimeException $e) {
                Flash::error('Not downloaded: this backup includes members-only pages. ' . $e->getMessage());
                return Response::redirect($app->appUrl() . '/index.php?action=tools');
            }
            return Response::download($zip, 'wysite-backup-' . $id . '.zip', 'application/zip');
        }, ['methods' => ['GET'], 'auth' => 'admin', 'response' => 'raw', 'csp' => 'none']);

        $router->add('tools-backup-restore', static function (Request $req, ?array $user) use ($app): Response {
            try {
                $n = $app->backups()->restore($req->inputString('id'));
                $app->audit()->record($user['username'], 'backup-restore', $req->inputString('id'), ['files' => $n], $req->clientIp());
                Flash::success('Restored ' . $n . ' file(s) from backup.');
            } catch (\Throwable $e) {
                Flash::error($e->getMessage());
            }
            return Response::redirect($app->appUrl() . '/index.php?action=tools');
        }, ['methods' => ['POST'], 'auth' => 'admin', 'csrf' => true]);

        $router->add('tools-backup-delete', static function (Request $req) use ($app): Response {
            try {
                $app->backups()->delete($req->inputString('id'));
                Flash::success('Deleted backup.');
            } catch (\Throwable $e) {
                Flash::error($e->getMessage());
            }
            return Response::redirect($app->appUrl() . '/index.php?action=tools');
        }, ['methods' => ['POST'], 'auth' => 'admin', 'csrf' => true]);

        $router->add('tools-demo-deploy', static function (Request $req, ?array $user) use ($app): Response {
            $res = $app->pages()->deployDemoSite();
            Flash::success('Created ' . count($res['created']) . ' starter page(s) (' . count($res['skipped']) . ' existing page(s) untouched).');
            return Response::redirect($app->appUrl() . '/index.php?action=pages');
        }, ['methods' => ['POST'], 'auth' => 'admin', 'csrf' => true]);

        $router->add('tools-demo-delete', static function (Request $req, ?array $user) use ($app): Response {
            $n = $app->pages()->deleteDemoContent();
            Flash::success('Removed ' . $n . ' demo starter page(s).');
            return Response::redirect($app->appUrl() . '/index.php?action=tools');
        }, ['methods' => ['POST'], 'auth' => 'admin', 'csrf' => true]);

        // ==================== SETTINGS ====================
        $router->add('settings', static function (Request $req, ?array $user) use ($app): Response {
            $tab = $req->queryString('tab', 'site');
            if (!$user['is_admin'] && !in_array($tab, ['account', 'locks'], true)) {
                $tab = 'account';
            }
            $data = [
                'tab' => $tab,
                'active_job_id' => trim($req->queryString('job')),
                'settings' => $app->settings()->all(),
                'menu_items' => $tab === 'nav' ? $app->navigation()->parseMenuItems() : [],
                'menu_html' => $tab === 'nav' ? $app->navigation()->currentMenuHtml() : '',
                'all_pages' => $tab === 'nav' ? $app->pageIndex()->allPublicPages(false) : [],
                'users' => $tab === 'users' ? $app->auth()->listUsers() : [],
                'ai' => $tab === 'ai' ? $app->ai()->config(true) : [],
                'plugins' => $tab === 'plugins' ? $app->plugins()->listAll() : [],
                'checks' => $tab === 'system' ? $app->systemCheck()->run($app->absoluteAppUrl()) : null,
                'audit' => $tab === 'system' ? $app->audit()->recent(60) : [],
                'tick_state' => $tab === 'system' ? $app->ticker()->state() : [],
                'installed_release' => $tab === 'system' ? $app->updater()->installedInfo() : [],
                'update_is_git' => $tab === 'system' && $app->updater()->isGitCheckout(),
                'update_has_rollback' => $tab === 'system' && $app->updater()->hasRollback(),
            ] + ($tab === 'locks' ? LocksController::viewData($app, $req) : [])
              + (in_array($tab, ['areas', 'account', 'users'], true) ? AreasController::settingsData($app, $tab, $user) : [])
              + ($tab === 'account' ? TwoStepController::accountData($app, $user) : []);
            return Response::html($app->view()->render('settings/index', $data, $user, 'settings', $user['is_admin'] ? 'Settings — WYSite' : 'My account — WYSite'));
        }, ['methods' => ['GET'], 'auth' => 'user']);

        // ---- Updater (admin only). Errors become Flash messages, never 500s. ----
        $systemTab = $app->appUrl() . '/index.php?action=settings&tab=system';

        $router->add('settings-update-check', static function (Request $req, ?array $user) use ($app, $systemTab): Response {
            try {
                $latest = $app->updater()->checkLatest();
                $label = 'Latest release: ' . (string) ($latest['version'] ?? '?') . ' (build ' . (string) $latest['build']
                    . (!empty($latest['date']) ? ', ' . (string) $latest['date'] : '') . '). ';
                if (!$latest['compatible']) {
                    Flash::warning($label . 'It is a different major version and cannot be installed over this site.');
                } elseif ($latest['update_available']) {
                    Flash::info($label . 'An update is available.');
                } else {
                    Flash::success($label . 'You are up to date.');
                }
            } catch (\Throwable $e) {
                Flash::error($e->getMessage());
            }
            return Response::redirect($systemTab);
        }, ['methods' => ['POST'], 'auth' => 'admin', 'csrf' => true]);

        $router->add('settings-update-apply', static function (Request $req, ?array $user) use ($app, $systemTab): Response {
            $tmp = $app->storageDir() . '/update-' . bin2hex(random_bytes(6)) . '.zip';
            try {
                $updater = $app->updater();
                if ($updater->isGitCheckout()) {
                    throw new \RuntimeException('This is a Git checkout; update with git pull instead.');
                }
                $latest = $updater->checkLatest();
                // Refuse before downloading; applyZip() re-checks against the zip's own manifest.
                $updater->assertCompatibleVersion((string) ($latest['version'] ?? ''));
                if (!$latest['update_available']) {
                    Flash::info('Already up to date (build ' . (string) $latest['build'] . ').');
                    return Response::redirect($systemTab);
                }
                $dl = $app->http()->downloadToFile((string) $latest['zip_url'], $tmp, 60);
                if (!$dl['ok']) {
                    throw new \RuntimeException('Could not download the update (' . $dl['error'] . ').');
                }
                $result = $updater->applyZip($tmp, (string) $latest['sha256']);
                $app->audit()->record($user['username'], 'settings-update-apply', (string) $latest['build'], [
                    'version' => $latest['version'] ?? '',
                    'replaced' => $result['replaced'],
                    'backup_id' => $result['backup_id'],
                ], $req->clientIp());
                Flash::success('Updated to build ' . (string) $latest['build'] . ': ' . $result['replaced'] . ' file(s) replaced. You can roll back from this page.');
            } catch (\Throwable $e) {
                Flash::error($e->getMessage());
            } finally {
                @unlink($tmp);
            }
            return Response::redirect($systemTab);
        }, ['methods' => ['POST'], 'auth' => 'admin', 'csrf' => true]);

        $router->add('settings-update-rollback', static function (Request $req, ?array $user) use ($app, $systemTab): Response {
            try {
                $n = $app->updater()->rollback();
                $app->audit()->record($user['username'], 'settings-update-rollback', 'update', ['files' => $n], $req->clientIp());
                Flash::success('Rolled back the last update (' . $n . ' file(s) restored or removed).');
            } catch (\Throwable $e) {
                Flash::error($e->getMessage());
            }
            return Response::redirect($systemTab);
        }, ['methods' => ['POST'], 'auth' => 'admin', 'csrf' => true]);

        $router->add('settings-save-site', static function (Request $req, ?array $user) use ($app): Response {
            $excludeRaw = trim($req->inputString('exclude_paths'));
            $excludes = $excludeRaw !== '' ? array_values(array_filter(array_map('trim', preg_split('/[\r\n,]+/', $excludeRaw) ?: []))) : [];
            $oldSiteName = (string) $app->settings()->get('site_name', 'My Site');

            $app->settings()->save([
                'site_name' => trim($req->inputString('site_name')) ?: 'My Site',
                'tagline' => trim($req->inputString('tagline')),
                'language' => preg_replace('/[^a-zA-Z0-9-]/', '', $req->inputString('language', 'en')) ?: 'en',
                'public_url' => rtrim(trim($req->inputString('public_url')), '/'),
                'logo' => trim($req->inputString('logo')),
                'favicon' => trim($req->inputString('favicon')),
                'permalink_pattern' => $req->inputString('permalink_pattern', '{slug}'),
                'posts_per_page' => max(1, min(100, $req->inputInt('posts_per_page', 10))),
                'tag_prefix' => trim(preg_replace('/[^a-z0-9-]/', '', strtolower($req->inputString('tag_prefix'))) ?? ''),
                'home_shows_posts' => $req->inputBool('home_shows_posts', false),
                'blog_listings' => $req->inputString('blog_listings', 'generated') === 'mirror' ? 'mirror' : 'generated',
                'live_banner' => $req->inputBool('live_banner', false),
                'page_view_ticks' => $req->inputBool('page_view_ticks', false),
                'public_csp' => $req->inputBool('public_csp', false),
                'import_image_variants' => $req->inputString('import_image_variants', 'largest') === 'all' ? 'all' : 'largest',
                'import_byte_budget_mb' => max(50, $req->inputInt('import_byte_budget_mb', 2048)),
                'keep_imported_scripts' => $req->inputBool('keep_imported_scripts', false),
                'exclude_paths' => $excludes,
            ], true);

            // The footer is a shared block now (edited on the pages themselves). The one exception: while it is
            // still WYSite's starting "© year site name" line, it follows a new site name.
            $newSiteName = (string) $app->settings()->get('site_name', 'My Site');
            $footerNow = $app->sharedBlocks()->current(\WYSite\Content\SharedBlocks::FOOTER);
            if ($newSiteName !== $oldSiteName && $footerNow !== null && \WYSite\Content\SharedBlocks::isDefaultFooter($footerNow)
                && str_contains($footerNow, \WYSite\h($oldSiteName))
            ) {
                // Templates only: the rebuild job below re-renders the pages from them.
                $app->sharedBlocks()->sync(\WYSite\Content\SharedBlocks::FOOTER, \WYSite\Security\Sanitizer::html('<p>&copy; ' . gmdate('Y') . ' ' . \WYSite\h($newSiteName) . '</p>'), false, false);
            }

            // Settings are saved; re-rendering every adopted page happens in a resumable job. If a rebuild
            // is already queued or running it is cancelled and restarted: it may have rendered some pages
            // with the previous settings, and only a run from the first page covers them all.
            $job = $app->jobs()->startReplacing('rebuild-all', 'Refresh adopted pages after settings change', ['backup' => 0], $user['username']);
            $app->audit()->record($user['username'], 'settings-save-site', 'site', ['rebuild_job' => $job['id']], $req->clientIp());
            Flash::success('Saved site settings. Refreshing adopted pages…');
            return Response::redirect($app->appUrl() . '/index.php?action=settings&tab=site&job=' . rawurlencode($job['id']));
        }, ['methods' => ['POST'], 'auth' => 'admin', 'csrf' => true]);

        $router->add('settings-save-nav', static function (Request $req, ?array $user) use ($app): Response {
            $labels = $req->input('item_label', []);
            $hrefs = $req->input('item_href', []);
            $rawHtml = trim($req->inputString('menu_html'));
            if (is_array($labels) && is_array($hrefs) && $labels !== []) {
                $items = [];
                foreach ($labels as $i => $lbl) {
                    $lblStr = trim((string) $lbl);
                    if ($lblStr !== '') {
                        $items[] = ['label' => $lblStr, 'href' => trim((string) ($hrefs[$i] ?? './')) ?: './'];
                    }
                }
                $menuHtml = NavigationService::buildMenuHtml($items);
            } else {
                $menuHtml = $rawHtml;
            }
            $sync = $app->navigation()->syncMenu($menuHtml);
            $app->audit()->record($user['username'], 'settings-save-nav', 'main-menu', $sync, $req->clientIp());
            Flash::success('Saved shared navigation and propagated to ' . $sync['updated_pages'] . ' adopted page(s).');
            return Response::redirect($app->appUrl() . '/index.php?action=settings&tab=nav');
        }, ['methods' => ['POST'], 'auth' => 'admin', 'csrf' => true]);

        $router->add('settings-user-create', static function (Request $req, ?array $user) use ($app): Response {
            $isAdmin = $req->inputBool('is_admin', false);
            if ($isAdmin && !$app->auth()->verifyPassword($user['username'], $req->inputString('current_password'))) {
                Flash::error('Your current administrator password is required to create an administrator.');
                return Response::redirect($app->appUrl() . '/index.php?action=settings&tab=users');
            }
            try {
                $app->auth()->createUser($req->inputString('username'), $req->inputString('password'), $isAdmin);
                $app->audit()->record($user['username'], 'user-create', $req->inputString('username'), ['admin' => $isAdmin], $req->clientIp());
                Flash::success('Created user "' . $req->inputString('username') . '".');
            } catch (\Throwable $e) {
                Flash::error($e->getMessage());
            }
            return Response::redirect($app->appUrl() . '/index.php?action=settings&tab=users');
        }, ['methods' => ['POST'], 'auth' => 'admin', 'csrf' => true]);

        $router->add('settings-user-password', static function (Request $req, ?array $user) use ($app): Response {
            if (!$app->auth()->verifyPassword($user['username'], $req->inputString('current_password'))) {
                Flash::error('Your current administrator password is incorrect.');
                return Response::redirect($app->appUrl() . '/index.php?action=settings&tab=users');
            }
            try {
                $app->auth()->updatePassword($req->inputString('username'), $req->inputString('new_password'));
                $app->audit()->record($user['username'], 'user-reset-password', $req->inputString('username'), [], $req->clientIp());
                Flash::success('Updated password for "' . $req->inputString('username') . '".');
            } catch (\Throwable $e) {
                Flash::error($e->getMessage());
            }
            return Response::redirect($app->appUrl() . '/index.php?action=settings&tab=users');
        }, ['methods' => ['POST'], 'auth' => 'admin', 'csrf' => true]);

        $router->add('settings-user-role', static function (Request $req, ?array $user) use ($app): Response {
            if (!$app->auth()->verifyPassword($user['username'], $req->inputString('current_password'))) {
                Flash::error('Your current administrator password is incorrect.');
                return Response::redirect($app->appUrl() . '/index.php?action=settings&tab=users');
            }
            try {
                $app->auth()->setRole($req->inputString('username'), $req->inputBool('is_admin', false));
                Flash::success('Updated role for "' . $req->inputString('username') . '".');
            } catch (\Throwable $e) {
                Flash::error($e->getMessage());
            }
            return Response::redirect($app->appUrl() . '/index.php?action=settings&tab=users');
        }, ['methods' => ['POST'], 'auth' => 'admin', 'csrf' => true]);

        $router->add('settings-user-delete', static function (Request $req, ?array $user) use ($app): Response {
            if (!$app->auth()->verifyPassword($user['username'], $req->inputString('current_password'))) {
                Flash::error('Your current administrator password is incorrect.');
                return Response::redirect($app->appUrl() . '/index.php?action=settings&tab=users');
            }
            try {
                $target = $req->inputString('username');
                $app->auth()->deleteUser($target);
                $app->audit()->record($user['username'], 'user-delete', $target, [], $req->clientIp());
                Flash::success('Deleted user "' . $target . '".');
            } catch (\Throwable $e) {
                Flash::error($e->getMessage());
            }
            return Response::redirect($app->appUrl() . '/index.php?action=settings&tab=users');
        }, ['methods' => ['POST'], 'auth' => 'admin', 'csrf' => true]);

        $router->add('settings-change-own-password', static function (Request $req, ?array $user) use ($app): Response {
            if (!$app->auth()->verifyPassword($user['username'], $req->inputString('current_password'))) {
                Flash::error('Your current password is incorrect.');
                return Response::redirect($app->appUrl() . '/index.php?action=settings&tab=account');
            }
            if ($req->inputString('new_password') !== $req->inputString('confirm_password')) {
                Flash::error('New passwords do not match.');
                return Response::redirect($app->appUrl() . '/index.php?action=settings&tab=account');
            }
            try {
                $app->auth()->updatePassword($user['username'], $req->inputString('new_password'));
                Flash::success('Your password has been updated.');
            } catch (\Throwable $e) {
                Flash::error($e->getMessage());
            }
            return Response::redirect($app->appUrl() . '/index.php?action=settings&tab=account');
        }, ['methods' => ['POST'], 'auth' => 'user', 'csrf' => true]);

        $router->add('settings-save-ai', static function (Request $req, ?array $user) use ($app): Response {
            try {
                $app->ai()->saveConfig([
                    'provider' => $req->inputString('provider', 'anthropic'),
                    'base_url' => $req->inputString('base_url'),
                    'api_key' => $req->inputString('api_key'),
                    'clear_key' => $req->inputBool('clear_key', false),
                    'model_fast' => $req->inputString('model_fast'),
                    'model_theme' => $req->inputString('model_theme'),
                ]);
                Flash::success('Saved AI configuration.');
            } catch (\Throwable $e) {
                Flash::error($e->getMessage());
            }
            return Response::redirect($app->appUrl() . '/index.php?action=settings&tab=ai');
        }, ['methods' => ['POST'], 'auth' => 'admin', 'csrf' => true]);

        $router->add('settings-ai-test', static function (Request $req) use ($app): Response {
            try {
                $res = $app->ai()->testConnection();
                return Response::json(['ok' => true, 'message' => $res['message'], 'model' => $res['model']]);
            } catch (\Throwable $e) {
                return Response::json(['ok' => false, 'error' => $e->getMessage()], 400);
            }
        }, ['methods' => ['POST'], 'auth' => 'admin', 'csrf' => true, 'response' => 'json']);

        $router->add('settings-ai-models', static function (Request $req) use ($app): Response {
            try {
                $models = $app->ai()->listModels(
                    $req->inputString('provider') ?: null,
                    $req->inputString('base_url') ?: null,
                    $req->inputString('api_key') ?: null
                );
                return Response::json(['ok' => true, 'models' => $models]);
            } catch (\Throwable $e) {
                return Response::json(['ok' => false, 'error' => $e->getMessage()], 400);
            }
        }, ['methods' => ['POST'], 'auth' => 'admin', 'csrf' => true, 'response' => 'json']);

        // ==================== PLUGINS ====================
        $router->add('settings-plugin-toggle', static function (Request $req, ?array $user) use ($app): Response {
            $id = $req->inputString('plugin_id');
            $enable = $req->inputBool('enable', false);
            try {
                if ($enable) {
                    $app->plugins()->enable($id);
                    Flash::success('Enabled plugin "' . $id . '".');
                } else {
                    $app->plugins()->disable($id);
                    Flash::success('Disabled plugin "' . $id . '".');
                }
                $app->audit()->record($user['username'], $enable ? 'plugin-enable' : 'plugin-disable', $id, [], $req->clientIp());
            } catch (\Throwable $e) {
                Flash::error($e->getMessage());
            }
            return Response::redirect($app->appUrl() . '/index.php?action=settings&tab=plugins');
        }, ['methods' => ['POST'], 'auth' => 'admin', 'csrf' => true]);

        $router->add('plugin-page', static function (Request $req, ?array $user) use ($app): Response {
            $pid = $req->queryString('plugin');
            $slug = $req->queryString('page', 'manage');
            $def = $app->plugins()->adminPage($pid, $slug);
            if ($def === null) {
                Flash::error('Plugin page not found or plugin is disabled.');
                return Response::redirect($app->appUrl() . '/index.php?action=settings&tab=plugins');
            }
            if (($def['auth'] ?? 'admin') === 'admin' && !$user['is_admin']) {
                Flash::error('Administrator access required.');
                return Response::redirect($app->appUrl() . '/index.php?action=pages');
            }
            $ctx = $app->plugins()->contextFor($pid);
            $html = ($def['renderer'])($ctx, $req, $user);
            return Response::html($app->view()->render('settings/plugin-host', ['body_html' => $html, 'plugin_label' => $def['label']], $user, 'plugin:' . $pid . ':' . $slug, $def['label'] . ' — WYSite'));
        }, ['methods' => ['GET'], 'auth' => 'admin']);

        $router->add('plugin-do', static function (Request $req, ?array $user) use ($app): Response {
            $pid = $req->inputString('plugin') ?: $req->queryString('plugin');
            $do = $req->inputString('do') ?: $req->queryString('do');
            $def = $app->plugins()->action($pid, $do);
            if ($def === null) {
                return Response::json(['ok' => false, 'error' => 'Plugin action not found.'], 404);
            }
            if ((($def['opts']['auth'] ?? 'admin') === 'admin') && !$user['is_admin']) {
                return Response::json(['ok' => false, 'error' => 'Administrator privileges required.'], 403);
            }
            $ctx = $app->plugins()->contextFor($pid);
            return ($def['handler'])($ctx, $req, $user);
        }, ['methods' => ['POST'], 'auth' => 'admin', 'csrf' => true]);

        // ==================== UNIFIED RESUMABLE JOBS ====================
        $router->add('job-tick', static function (Request $req) use ($app): Response {
            try {
                $id = $req->inputString('id') ?: $req->queryString('id');
                // Release the session lock: an 8-second tick otherwise blocks every other request from
                // this browser (page loads, previews, saves) while a job runs.
                if (session_status() === PHP_SESSION_ACTIVE) {
                    session_write_close();
                }
                $view = $app->jobs()->tick($id, 8.0);
                return Response::json(['ok' => true, 'job' => $view]);
            } catch (\Throwable $e) {
                return Response::json(['ok' => false, 'error' => $e->getMessage()], 400);
            }
        }, ['methods' => ['POST'], 'auth' => 'admin', 'csrf' => true, 'response' => 'json']);

        $router->add('job-status', static function (Request $req) use ($app): Response {
            try {
                return Response::json(['ok' => true, 'job' => $app->jobs()->status($req->queryString('id'))]);
            } catch (\Throwable $e) {
                return Response::json(['ok' => false, 'error' => $e->getMessage()], 404);
            }
        }, ['methods' => ['GET'], 'auth' => 'admin', 'response' => 'json']);

        $router->add('job-cancel', static function (Request $req) use ($app): Response {
            try {
                return Response::json(['ok' => true, 'job' => $app->jobs()->cancel($req->inputString('id'))]);
            } catch (\Throwable $e) {
                return Response::json(['ok' => false, 'error' => $e->getMessage()], 400);
            }
        }, ['methods' => ['POST'], 'auth' => 'admin', 'csrf' => true, 'response' => 'json']);
    }
}
