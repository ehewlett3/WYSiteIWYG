<?php
declare(strict_types=1);

/**
 * Site settings and the Settings view.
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

$routes['save-settings'] = [
    'methods' => ['POST'],
    'auth' => 'admin',
    'rejectMessage' => 'The settings request was rejected.',
    'handler' => static function (array $ctx): void {
        [
            'generator' => $generator,
            'appUrl' => $appUrl,
            'rootPath' => $rootPath,
            'settings' => $settings,
        ] = $ctx;

        $input = [
            'site_name' => (string) ($_POST['site_name'] ?? ''),
            'tagline' => (string) ($_POST['tagline'] ?? ''),
            'language' => (string) ($_POST['language'] ?? 'en'),
            'canonical_base_url' => (string) ($_POST['canonical_base_url'] ?? ''),
            'footer_html' => (string) ($_POST['footer_html'] ?? ''),
            'live_banner' => !empty($_POST['live_banner']),
            'url_style' => (string) ($_POST['url_style'] ?? 'folder'),
            'post_permalink' => (string) ($_POST['post_permalink'] ?? '{slug}'),
            'posts_per_page' => (int) ($_POST['posts_per_page'] ?? 10),
            'exclude_paths' => (string) ($_POST['exclude_paths'] ?? ''),
            'embed_hosts' => (string) ($_POST['embed_hosts'] ?? ''),
            'import_byte_budget_mb' => (int) ($_POST['import_byte_budget_mb'] ?? 2048),
            'keep_imported_scripts' => !empty($_POST['keep_imported_scripts']),
            'import_ignore_params' => (string) ($_POST['import_ignore_params'] ?? ''),
            'import_prefer_originals' => !empty($_POST['import_prefer_originals']),
            'import_image_variants' => (string) ($_POST['import_image_variants'] ?? 'largest'),
            'public_csp' => !empty($_POST['public_csp']),
            'stage_imports' => !empty($_POST['stage_imports']),
            'search_url' => (string) ($_POST['search_url'] ?? ''),
            'form_endpoint' => (string) ($_POST['form_endpoint'] ?? ''),
        ];

        foreach (['logo' => false, 'favicon' => true] as $field => $allowIcon) {
            $upload = $_FILES[$field . '_file'] ?? null;
            if (is_array($upload) && ($upload['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
                $input[$field] = store_uploaded_image($upload, $rootPath, 'site', $allowIcon);
            } elseif (!empty($_POST['remove_' . $field])) {
                $input[$field] = '';
            }
        }

        $settings->update($input);
        // UI-1: the rebuild is a job (progress bar, resumable) rather than one long request.
        $jobs = \WYSiteIWYG\Jobs::forApp($ctx['app']);
        $jobId = $jobs->start('rebuild-all', ['backup' => 0], ['user' => (string) ($ctx['user']['username'] ?? '')]);
        Flash::push('success', 'Saved the site settings. Every page is being rebuilt.');
        redirect($appUrl . '/index.php?action=settings&tab=site&rebuild=' . rawurlencode($jobId));
    },
];

$routes['htaccess-migrate'] = [
    'methods' => ['POST'],
    'auth' => 'admin',
    'rejectMessage' => 'The .htaccess request was rejected.',
    'handler' => static function (array $ctx): void {
        // An earlier version's root .htaccess, edited on this site: the owner asked
        // for it to become the marked blocks this site needs (the unchanged copy
        // is converted by itself after an update).
        $note = $ctx['generator']->migrateLegacyHtaccess(true);
        if ($note !== null) {
            $ctx['app']['audit']->record((string) ($ctx['user']['username'] ?? ''), 'htaccess-migrate', ['name' => 'root .htaccess (edited copy)']);
        }
        Flash::push('success', $note ?? 'The root .htaccess has no rules from an earlier version. Nothing changed.');
        redirect($ctx['appUrl'] . '/index.php?action=settings&tab=site');
    },
];

$routes['settings'] = [
    'methods' => ['GET'],
    'auth' => 'admin',
    'adminDenied' => 'redirect', // editors are sent back to the dashboard, as before
    'handler' => static function (array $ctx): void {
        $rebuild = (string) ($_GET['rebuild'] ?? '');
        render_dashboard_view('settings', $ctx, [
            'tab' => (string) ($_GET['tab'] ?? 'site'),
            'rebuildJob' => preg_match('/^[0-9]{8}-[0-9]{6}-[a-f0-9]{8}$/', $rebuild) === 1 ? $rebuild : '',
        ]);
    },
];

return $routes;
