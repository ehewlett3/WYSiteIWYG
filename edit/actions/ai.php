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
        [
            'externalImporter' => $externalImporter,
            'themes' => $themes,
            'ai' => $ai,
            'appUrl' => $appUrl,
            'settings' => $settings,
        ] = $ctx;

        if (!$ai->isConfigured('theme')) {
            Flash::push('error', 'Set up AI assistance (an API key and a theme design model) in Settings → AI first.');
            redirect_to_view($appUrl, 'themes');
        }

        $name = trim((string) ($_POST['name'] ?? ''));
        $themes->assertNewThemeName($name);
        $brief = trim((string) ($_POST['brief'] ?? ''));
        $sampleUrls = array_slice(array_values(array_filter(array_map('trim', preg_split('/\s+/', (string) ($_POST['sample_urls'] ?? '')) ?: []))), 0, 4);
        $images = ai_theme_screenshots($_FILES['screenshots'] ?? null);
        if ($brief === '' && $sampleUrls === [] && $images === []) {
            throw new RuntimeException('Describe the look you want, or give a sample site or screenshot to follow.');
        }

        // Designing a theme with a capable model can take a few minutes.
        @set_time_limit(900);
        @ignore_user_abort(true);

        $samples = [];
        $skippedSamples = [];
        foreach ($sampleUrls as $sampleUrl) {
            try {
                $samples[] = $externalImporter->fetchDesignSample($sampleUrl);
            } catch (Throwable $error) {
                $skippedSamples[] = $sampleUrl . ' (' . $error->getMessage() . ')';
            }
        }
        if ($sampleUrls !== [] && $samples === [] && $brief === '' && $images === []) {
            throw new RuntimeException('None of the sample sites could be fetched: ' . implode('; ', $skippedSamples));
        }

        $design = $ai->generateTheme(
            [
                'name' => $name,
                'brief' => $brief,
                'with_home' => !empty($_POST['with_home']),
                'site_name' => (string) $settings->get('site_name'),
                'site_tagline' => (string) $settings->get('tagline'),
            ],
            $samples,
            $images,
            static fn(string $kind, string $html): array => $themes->templateErrors($kind, \WYSiteIWYG\ThemeManager::sanitizeGeneratedTemplate($html))
        );
        $newThemeId = $themes->createGeneratedTheme($name, $design['meta'], $design['css'], $design['templates']);
        $themes->setBuilderTheme($newThemeId);

        Flash::push('success', 'Designed the theme "' . $themes->getTheme($newThemeId)['name'] . '". Preview it on the Theme page, and apply it when you are happy with it. It is also the build target, so you can replace its templates with ones from your own pages.');
        if ($skippedSamples !== []) {
            Flash::push('error', 'Some sample sites could not be fetched and were not used: ' . implode('; ', $skippedSamples));
        }
        if (str_contains((string) ($_SERVER['HTTP_ACCEPT'] ?? ''), 'application/json')) {
            json_response(['ok' => true, 'redirect' => $appUrl . '/index.php?action=themes']);
        }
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
