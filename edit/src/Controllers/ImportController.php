<?php
declare(strict_types=1);

namespace WYSite\Controllers;

use WYSite\App;
use WYSite\Http\Flash;
use WYSite\Http\Request;
use WYSite\Http\Response;
use WYSite\Http\Router;

final class ImportController
{
    public static function register(Router $router, App $app): void
    {
        $router->add('import', static function (Request $req, ?array $user) use ($app): Response {
            $recentJobs = array_values(array_filter(
                $app->jobs()->listRecent(12),
                static fn(array $j): bool => in_array($j['type'], ['crawl', 'wp-api', 'wxr', 'adopt'], true)
            ));
            $activeJobId = trim($req->queryString('job'));
            $standalone = $app->pageIndex()->standalonePages();
            $publicUrl = trim((string) $app->settings()->get('public_url', ''));

            return Response::html($app->view()->render('import/index', [
                'recent_jobs' => $recentJobs,
                'active_job_id' => $activeJobId,
                'standalone_count' => count($standalone),
                'public_url_warning' => $publicUrl === '',
                'keep_scripts_default' => (bool) $app->settings()->get('keep_imported_scripts', false),
            ], $user, 'import', 'Import Website — WYSite'));
        }, ['methods' => ['GET'], 'auth' => 'admin']);

        $router->add('import-detect', static function (Request $req) use ($app): Response {
            $url = trim($req->inputString('url'));
            if (!preg_match('/^https?:\/\//i', $url)) {
                return Response::json(['ok' => false, 'error' => 'Enter a valid http:// or https:// URL.'], 400);
            }
            try {
                $info = $app->wpApiImporter()->detect($url);
                return Response::json(['ok' => true, 'info' => $info]);
            } catch (\Throwable $e) {
                return Response::json(['ok' => false, 'error' => $e->getMessage()], 400);
            }
        }, ['methods' => ['POST'], 'auth' => 'admin', 'csrf' => true, 'response' => 'json']);

        $router->add('import-start-crawl', static function (Request $req, ?array $user) use ($app): Response {
            $url = trim($req->inputString('url'));
            $knownRaw = trim($req->inputString('known_urls'));
            $knownUrls = $knownRaw !== '' ? array_values(array_filter(array_map('trim', preg_split("/\r\n|\n|\r/", $knownRaw) ?: []))) : [];
            try {
                $job = $app->jobs()->create('crawl', 'Mirror ' . $url, [
                    'url' => $url,
                    'overwrite' => $req->inputBool('overwrite', false),
                    'keep_scripts' => $req->inputBool('keep_scripts', false),
                    'max_pages' => max(0, $req->inputInt('max_pages', 0)),
                    'known_urls' => $knownUrls,
                ], $user['username']);
                $app->audit()->record($user['username'], 'import-start-crawl', $url, ['job_id' => $job['id']], $req->clientIp());
                if ($req->expectsJson()) {
                    return Response::json(['ok' => true, 'job' => $job]);
                }
                return Response::redirect($app->appUrl() . '/index.php?action=import&job=' . rawurlencode($job['id']));
            } catch (\Throwable $e) {
                if ($req->expectsJson()) {
                    return Response::json(['ok' => false, 'error' => $e->getMessage()], 400);
                }
                Flash::error($e->getMessage());
                return Response::redirect($app->appUrl() . '/index.php?action=import');
            }
        }, ['methods' => ['POST'], 'auth' => 'admin', 'csrf' => true]);

        $router->add('import-start-wp-api', static function (Request $req, ?array $user) use ($app): Response {
            $url = trim($req->inputString('url'));
            try {
                $job = $app->jobs()->create('wp-api', 'WordPress REST ' . $url, [
                    'url' => $url,
                    'overwrite' => $req->inputBool('overwrite', false),
                    'import_enclosures' => $req->inputBool('import_enclosures', true),
                    'enclosure_before' => trim($req->inputString('enclosure_before')),
                ], $user['username']);
                $app->audit()->record($user['username'], 'import-start-wp-api', $url, ['job_id' => $job['id']], $req->clientIp());
                if ($req->expectsJson()) {
                    return Response::json(['ok' => true, 'job' => $job]);
                }
                return Response::redirect($app->appUrl() . '/index.php?action=import&job=' . rawurlencode($job['id']));
            } catch (\Throwable $e) {
                if ($req->expectsJson()) {
                    return Response::json(['ok' => false, 'error' => $e->getMessage()], 400);
                }
                Flash::error($e->getMessage());
                return Response::redirect($app->appUrl() . '/index.php?action=import');
            }
        }, ['methods' => ['POST'], 'auth' => 'admin', 'csrf' => true]);

        $router->add('import-start-wxr', static function (Request $req, ?array $user) use ($app): Response {
            try {
                $file = $req->file('wxr_file');
                if ($file === null || (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
                    throw new \RuntimeException('Please upload a valid WordPress .xml export file.');
                }
                $prep = $app->wxrImporter()->prepareFromXmlFile((string) $file['tmp_name'], $req->inputBool('skip_syndicated', true));
                $job = $app->jobs()->create('wxr', 'WordPress WXR (' . $prep['total_items'] . ' items)', [
                    'items_file' => $prep['items_file'],
                    'mirror_media' => $req->inputBool('mirror_media', true),
                    'overwrite' => $req->inputBool('overwrite', false),
                ], $user['username']);
                $app->audit()->record($user['username'], 'import-start-wxr', (string) ($file['name'] ?? 'export.xml'), ['job_id' => $job['id'], 'items' => $prep['total_items']], $req->clientIp());
                return Response::redirect($app->appUrl() . '/index.php?action=import&job=' . rawurlencode($job['id']));
            } catch (\Throwable $e) {
                Flash::error($e->getMessage());
                return Response::redirect($app->appUrl() . '/index.php?action=import');
            }
        }, ['methods' => ['POST'], 'auth' => 'admin', 'csrf' => true]);

        // Optional Adopt & Retheme screen
        $router->add('import-adopt', static function (Request $req, ?array $user) use ($app): Response {
            $standalone = $app->pageIndex()->standalonePages();
            $map = $app->adoption()->currentMap();
            $preselectPath = trim($req->queryString('path'));
            $activeJobId = trim($req->queryString('job'));
            return Response::html($app->view()->render('import/adopt', [
                'standalone' => $standalone,
                'map' => $map,
                'themes' => $app->themes()->listThemes(),
                'active_theme_id' => $app->themes()->activeThemeId(),
                'preselect_path' => $preselectPath,
                'active_job_id' => $activeJobId,
            ], $user, 'import', 'Adopt & Retheme (Optional) — WYSite'));
        }, ['methods' => ['GET'], 'auth' => 'admin']);

        $router->add('adopt-analyze', static function (Request $req, ?array $user) use ($app): Response {
            try {
                $map = $app->adoption()->analyzeStandalonePages();
                Flash::success('Analyzed ' . $map['pages_total'] . ' standalone page(s) into ' . count($map['clusters']) . ' layout cluster(s).');
            } catch (\Throwable $e) {
                Flash::error($e->getMessage());
            }
            return Response::redirect($app->appUrl() . '/index.php?action=import-adopt');
        }, ['methods' => ['POST'], 'auth' => 'admin', 'csrf' => true]);

        $router->add('adopt-override', static function (Request $req, ?array $user) use ($app): Response {
            try {
                $clusterId = trim($req->inputString('cluster_id'));
                $pagePath = trim($req->inputString('page_path'));
                if ($clusterId !== '') {
                    $app->adoption()->updateClusterSelector($clusterId, $req->inputString('role', 'content'), $req->inputString('selector'));
                    Flash::success('Updated layout selector for ' . $clusterId . '.');
                } elseif ($pagePath !== '') {
                    $app->adoption()->setPageOverride($pagePath, $req->inputString('selector'));
                    Flash::success('Saved selector override for ' . $pagePath . '.');
                }
            } catch (\Throwable $e) {
                Flash::error($e->getMessage());
            }
            return Response::redirect($app->appUrl() . '/index.php?action=import-adopt');
        }, ['methods' => ['POST'], 'auth' => 'admin', 'csrf' => true]);

        $router->add('adopt-start', static function (Request $req, ?array $user) use ($app): Response {
            $paths = $req->input('paths', []);
            if (!is_array($paths) || $paths === []) {
                Flash::warning('Choose at least one standalone page to adopt.');
                return Response::redirect($app->appUrl() . '/index.php?action=import-adopt');
            }
            try {
                $job = $app->jobs()->create('adopt', 'Adopt ' . count($paths) . ' page(s)', [
                    'paths' => array_values(array_map('strval', $paths)),
                    'mode' => $req->inputString('adopt_mode', 'theme'),
                    'derive_theme_name' => trim($req->inputString('derive_theme_name')),
                    'theme_id' => trim($req->inputString('theme_id')),
                    'clean_markup' => $req->inputBool('clean_markup', true),
                    'apply_identity' => $req->inputBool('apply_identity', true),
                ], $user['username']);
                $app->audit()->record($user['username'], 'adopt-start', count($paths) . ' pages', ['job_id' => $job['id']], $req->clientIp());
                return Response::redirect($app->appUrl() . '/index.php?action=import-adopt&job=' . rawurlencode($job['id']));
            } catch (\Throwable $e) {
                Flash::error($e->getMessage());
                return Response::redirect($app->appUrl() . '/index.php?action=import-adopt');
            }
        }, ['methods' => ['POST'], 'auth' => 'admin', 'csrf' => true]);
    }
}
