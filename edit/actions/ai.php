<?php
declare(strict_types=1);

/**
 * AI assistant settings, model checks, kind suggestions and theme design.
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

$routes['save-ai-settings'] = [
    'methods' => ['POST'],
    'auth' => 'admin',
    'rejectMessage' => 'The AI settings request was rejected.',
    'handler' => static function (array $ctx): void {
        ['ai' => $ai, 'appUrl' => $appUrl] = $ctx;

        $ai->save([
            'provider' => (string) ($_POST['provider'] ?? ''),
            'model' => (string) ($_POST['model'] ?? ''),
            'task_models' => is_array($_POST['task_models'] ?? null) ? $_POST['task_models'] : [],
            'base_url' => (string) ($_POST['base_url'] ?? ''),
            'api_key' => (string) ($_POST['api_key'] ?? ''),
            'clear_key' => !empty($_POST['clear_key']),
            'enabled' => !empty($_POST['enabled']),
        ]);
        Flash::push('success', 'Saved AI assistant settings.');
        redirect_to_view($appUrl, 'ai');
    },
];

$routes['ai-kinds'] = [
    'methods' => ['GET'],
    'auth' => 'admin',
    'response' => 'json',
    'handler' => static function (array $ctx): void {
        ['repository' => $repository, 'ai' => $ai, 'rootPath' => $rootPath] = $ctx;

        $aiCandidates = array_map(
            static fn(array $c): array => [
                'path' => $c['path'],
                'title' => $c['title'],
                'outline' => $c['excerpt'],
                'mtime' => (int) (@filemtime($rootPath . '/' . $c['path']) ?: 0),
            ],
            $repository->listImportCandidates()
        );
        json_response(['ok' => true, 'kinds' => $ai->cachedKinds($aiCandidates, ['home', 'page', 'blog', 'blog-post'])]);
    },
];

$routes['ai-list-models'] = [
    'methods' => ['POST'],
    'auth' => 'admin',
    'response' => 'json',
    'audit' => false,
    'handler' => static function (array $ctx): void {
        ['ai' => $ai] = $ctx;

        $data = request_data();

        try {
            $models = $ai->listModels([
                'provider' => (string) ($data['provider'] ?? ''),
                'base_url' => (string) ($data['base_url'] ?? ''),
                'api_key' => (string) ($data['api_key'] ?? ''),
            ]);
            json_response(['ok' => true, 'models' => $models]);
        } catch (Throwable $error) {
            json_response(['ok' => false, 'message' => $error->getMessage()], 400);
        }
    },
];

$routes['ai-test'] = [
    'methods' => ['POST'],
    'auth' => 'admin',
    'response' => 'json',
    'audit' => false,
    'handler' => static function (array $ctx): void {
        ['ai' => $ai] = $ctx;

        $data = request_data();

        try {
            $count = $ai->testConnection([
                'provider' => (string) ($data['provider'] ?? ''),
                'base_url' => (string) ($data['base_url'] ?? ''),
                'api_key' => (string) ($data['api_key'] ?? ''),
            ]);
            json_response(['ok' => true, 'message' => 'Connection OK — ' . $count . ' model(s) available.']);
        } catch (Throwable $error) {
            json_response(['ok' => false, 'message' => $error->getMessage()], 400);
        }
    },
];

$routes['ai-generate-theme'] = [
    'methods' => ['POST'],
    'auth' => 'admin',
    'rejectMessage' => 'The theme design request was rejected.',
    'handler' => static function (array $ctx): void {
        ['appUrl' => $appUrl] = $ctx;

        // THM-5: the same "ai-theme" job dashboard.js drives with a progress bar; this
        // plain POST (no JavaScript) runs it to the end in one request.
        @set_time_limit(900);
        @ignore_user_abort(true);
        $jobs = \WYSiteIWYG\Jobs::forApp($ctx['app']);
        $done = $jobs->runToEnd($jobs->start('ai-theme', $_POST));
        Flash::push($done['status'] === 'done' ? 'success' : 'error', implode("\n", $done['messages']) ?: ($done['error'] ?? 'The theme could not be designed.'));
        redirect_to_view($appUrl, 'themes');
    },
];

// THM-5: put an earlier version of an AI-designed theme back.
$routes['ai-theme-revert'] = [
    'methods' => ['POST'],
    'auth' => 'admin',
    'rejectMessage' => 'The revert request was rejected.',
    'handler' => static function (array $ctx): void {
        ['themes' => $themes, 'appUrl' => $appUrl] = $ctx;

        $id = trim((string) ($_POST['theme'] ?? ''));
        $version = (int) ($_POST['version'] ?? 0);
        $themes->revertToVersion($id, $version);
        Flash::push('success', 'Restored version ' . $version . ' of ' . $themes->getTheme($id)['name'] . '. The design it replaced is kept as the newest version. Apply the theme again to publish the change.');
        redirect_to_view($appUrl, 'themes');
    },
];

$routes['ai'] = [
    'methods' => ['GET'],
    'auth' => 'admin',
    'adminDenied' => 'redirect', // editors are sent back to the dashboard, as before
    'handler' => static function (array $ctx): void {
        render_dashboard_view('settings', $ctx, ['tab' => 'ai']);
    },
];

return $routes;
