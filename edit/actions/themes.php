<?php
declare(strict_types=1);

/**
 * Themes: apply, customise, build templates, import packages, and the Theme view.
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

$routes['save-theme-variables'] = [
    'methods' => ['POST'],
    'auth' => 'admin',
    'rejectMessage' => 'The theme customization request was rejected.',
    'handler' => static function (array $ctx): void {
        [
            'generator' => $generator,
            'themes' => $themes,
            'appUrl' => $appUrl,
            'settings' => $settings,
        ] = $ctx;

        $themeId = $themes->currentThemeId();
        $values = [];
        foreach ($themes->variables($themeId) as $variable) {
            $raw = (string) ($_POST['var'][$variable['name']] ?? '');
            if (!empty($_POST['reset'])) {
                continue;
            }
            $clean = \WYSiteIWYG\ThemeManager::cleanVariableValue($variable['type'], $raw);
            if ($raw !== '' && $clean === '') {
                throw new RuntimeException('"' . $raw . '" is not a valid value for ' . $variable['label'] . '.');
            }
            $values[$variable['name']] = $clean;
        }

        $all = (array) $settings->get('theme_variables');
        $all[$themeId] = $values;
        $settings->update(['theme_variables' => $all]);
        $generator->publishStylesheet($themeId);
        Flash::push('success', !empty($_POST['reset']) ? 'Restored the theme\'s default look.' : 'Saved your theme customizations.');
        redirect_to_view($appUrl, 'themes');
    },
];

$routes['apply-theme'] = [
    'methods' => ['POST'],
    'auth' => 'admin',
    'rejectMessage' => 'The theme change request was rejected.',
    'handler' => static function (array $ctx): void {
        ['appUrl' => $appUrl] = $ctx;

        // THM-3: one job, run to the end here (dashboard.js runs it in slices
        // through job-run instead); if this request dies it can be resumed.
        $jobs = \WYSiteIWYG\Jobs::forApp($ctx['app']);
        $done = $jobs->runToEnd($jobs->start('apply-theme', $_POST));
        Flash::push($done['status'] === 'done' ? 'success' : 'error', implode("\n", $done['messages']));
        redirect_to_view($appUrl, 'themes');
    },
];

// THM-4: copy another site's look in one step.
$routes['theme-copy'] = [
    'methods' => ['POST'],
    'auth' => 'admin',
    'rejectMessage' => 'The copy-a-look request was rejected.',
    'handler' => static function (array $ctx): void {
        ['app' => $app, 'appUrl' => $appUrl] = $ctx;

        @set_time_limit(180);
        $back = (string) ($_POST['return'] ?? '') === 'migrate'
            ? static fn(string $id): string => $appUrl . '/index.php?action=migrate&step=4&copied=' . rawurlencode($id) . '#look-copy'
            : static fn(string $id): string => $appUrl . '/index.php?action=themes&copied=' . rawurlencode($id) . '#copied';
        try {
            $copier = new \WYSiteIWYG\ThemeCopier($app['externalImporter'], $app['themeImporter'], $app['themes']);
            $result = $copier->copy((string) ($_POST['url'] ?? ''), trim((string) ($_POST['name'] ?? '')) ?: 'Copied look', !empty($_POST['rights_confirmed']));
        } catch (RuntimeException $e) {
            Flash::push('error', $e->getMessage());
            redirect((string) ($_POST['return'] ?? '') === 'migrate' ? $appUrl . '/index.php?action=migrate&step=4#look-copy' : $appUrl . '/index.php?action=themes#copy-look');
        }
        redirect($back($result['theme']));
    },
];

// THM-4: open the manual designer on one weak region of a copied theme.
$routes['theme-copy-fix'] = [
    'methods' => ['POST'],
    'auth' => 'admin',
    'rejectMessage' => 'The designer request was rejected.',
    'handler' => static function (array $ctx): void {
        ['externalImporter' => $externalImporter, 'themes' => $themes, 'appUrl' => $appUrl] = $ctx;

        $themeId = trim((string) ($_POST['theme'] ?? ''));
        $themes->assertThemeIsValid($themeId);
        $kind = (string) ($_POST['kind'] ?? '');
        $role = (string) ($_POST['role'] ?? '');
        if (!in_array($role, array_column($externalImporter->templateRoles($kind), 'id'), true)) {
            throw new RuntimeException('Unknown region.');
        }
        $themes->setBuilderTheme($themeId);
        $source = $externalImporter->cacheTemplateSource((string) ($_POST['url'] ?? ''), $kind);
        redirect($appUrl . '/index.php?action=external-template-preview&id=' . rawurlencode((string) $source['id']) . '&region=' . rawurlencode($role));
    },
];

$routes['delete-theme'] = [
    'methods' => ['POST'],
    'auth' => 'admin',
    'rejectMessage' => 'The delete-theme request was rejected.',
    'handler' => static function (array $ctx): void {
        ['themes' => $themes, 'appUrl' => $appUrl] = $ctx;

        $themeId = trim((string) ($_POST['theme'] ?? ''));
        $themeName = $themes->getTheme($themeId)['name'] ?? $themeId;
        $themes->deleteTheme($themeId);
        Flash::push('success', 'Deleted the "' . $themeName . '" theme.');
        redirect_to_view($appUrl, 'themes');
    },
];

$routes['set-dashboard-theme'] = [
    'methods' => ['POST'],
    'auth' => 'admin',
    'rejectMessage' => 'The dashboard appearance request was rejected.',
    'handler' => static function (array $ctx): void {
        ['themes' => $themes, 'appUrl' => $appUrl] = $ctx;

        $themeId = trim((string) ($_POST['dashboard_theme'] ?? ''));
        $themes->setDashboardTheme($themeId);
        Flash::push(
            'success',
            $themeId === '' || $themeId === 'default'
                ? 'Dashboard appearance reset to the built-in default.'
                : 'Dashboard now uses the ' . $themes->getTheme($themeId)['name'] . ' appearance.'
        );
        redirect_to_view($appUrl, 'themes');
    },
];

$routes['create-theme'] = [
    'methods' => ['POST'],
    'auth' => 'admin',
    'rejectMessage' => 'The create-theme request was rejected.',
    'handler' => static function (array $ctx): void {
        ['themes' => $themes, 'appUrl' => $appUrl] = $ctx;

        $newThemeId = $themes->createTheme((string) ($_POST['name'] ?? ''));
        $themes->setBuilderTheme($newThemeId);
        Flash::push('success', 'Created theme "' . $themes->getTheme($newThemeId)['name'] . '" and selected it as the build target. Add templates by choosing "Use as template" on imported pages.');
        redirect_to_view($appUrl, 'themes');
    },
];

$routes['set-builder-theme'] = [
    'methods' => ['POST'],
    'auth' => 'admin',
    'rejectMessage' => 'The build-target request was rejected.',
    'handler' => static function (array $ctx): void {
        ['themes' => $themes, 'appUrl' => $appUrl] = $ctx;

        $themeId = trim((string) ($_POST['theme'] ?? ''));
        $themes->setBuilderTheme($themeId);
        Flash::push(
            'success',
            $themeId === ''
                ? 'Cleared the template build target.'
                : 'Now building templates into the "' . $themes->getTheme($themeId)['name'] . '" theme.'
        );
        redirect_to_view($appUrl, 'themes');
    },
];

$routes['template-from-page'] = [
    'methods' => ['POST'],
    'auth' => 'admin',
    'rejectMessage' => 'The template request was rejected.',
    'handler' => static function (array $ctx): void {
        [
            'externalImporter' => $externalImporter,
            'themes' => $themes,
            'ai' => $ai,
            'appUrl' => $appUrl,
            'siteBaseUrl' => $siteBaseUrl,
        ] = $ctx;

        if ($themes->builderThemeId() === '') {
            Flash::push('error', 'Create or select a build-target theme on the Themes page (Advanced) before adding templates.');
            redirect_to_view($appUrl, 'themes');
        }

        $source = $externalImporter->cacheLocalTemplateSource(
            (string) ($_POST['path'] ?? ''),
            (string) ($_POST['kind'] ?? 'page'),
            $siteBaseUrl
        );

        maybe_attach_ai_suggestions($ai, $externalImporter, (string) $source['id'], (string) $source['kind']);

        redirect($appUrl . '/index.php?action=external-template-preview&id=' . rawurlencode((string) $source['id']));
    },
];

$routes['clear-template'] = [
    'methods' => ['POST'],
    'auth' => 'admin',
    'rejectMessage' => 'The clear-template request was rejected.',
    'handler' => static function (array $ctx): void {
        [
            'repository' => $repository,
            'themes' => $themes,
            'appUrl' => $appUrl,
            'rootPath' => $rootPath,
        ] = $ctx;

        $builderTheme = $themes->builderThemeId();
        if ($builderTheme === '') {
            Flash::push('error', 'No build-target theme selected.');
            redirect_to_view($appUrl, 'themes');
        }

        $kind = (string) ($_POST['kind'] ?? '');
        $filename = basename($repository->activeTemplateRelativePath($kind)); // validates kind
        $relative = 'edit/themes/' . $builderTheme . '/' . $filename;
        $full = $rootPath . '/' . $relative;
        if (is_file($full) && @unlink($full)) {
            Flash::push('success', 'Cleared the ' . $kind . ' template from ' . $relative . '.');
        } else {
            Flash::push('error', 'No ' . $kind . ' template to clear in the selected theme.');
        }
        redirect_to_view($appUrl, 'themes');
    },
];

$routes['external-template-fetch'] = [
    'methods' => ['POST'],
    'auth' => 'admin',
    'rejectMessage' => 'The external template import request was rejected.',
    'handler' => static function (array $ctx): void {
        [
            'externalImporter' => $externalImporter,
            'themes' => $themes,
            'ai' => $ai,
            'appUrl' => $appUrl,
        ] = $ctx;

        if ($themes->builderThemeId() === '') {
            Flash::push('error', 'Create or select a build-target theme in the Template manager before fetching a template source.');
            redirect_to_view($appUrl, 'themes');
        }

        $source = $externalImporter->cacheTemplateSource(
            (string) ($_POST['url'] ?? ''),
            (string) ($_POST['kind'] ?? 'page')
        );

        maybe_attach_ai_suggestions($ai, $externalImporter, (string) $source['id'], (string) $source['kind']);

        redirect($appUrl . '/index.php?action=external-template-preview&id=' . rawurlencode((string) $source['id']));
    },
];

$routes['external-template-preview'] = [
    'methods' => ['GET'],
    'auth' => 'admin',
    'handler' => static function (array $ctx): void {
        ['externalImporter' => $externalImporter, 'appUrl' => $appUrl, 'user' => $user] = $ctx;

        \WYSiteIWYG\send_csp('preview');
        $source = $externalImporter->getCachedTemplateSource((string) ($_GET['id'] ?? ''));
        $region = (string) ($_GET['region'] ?? '');
        if ($region !== '') {
            $source['preselect'] = $region; // THM-4: open on the region the analysis was unsure about
        }
        echo $externalImporter->renderTemplateDesignerHtml($source, $appUrl, Csrf::token(), $user['username'], \WYSiteIWYG\csp_nonce());
        return;
    },
];

$routes['external-template-save'] = [
    'methods' => ['POST'],
    'auth' => 'admin',
    'response' => 'json',
    'handler' => static function (array $ctx): void {
        ['app' => $app, 'externalImporter' => $externalImporter, 'themes' => $themes] = $ctx;

        $data = request_data();

        $builderTheme = $themes->builderThemeId();
        if ($builderTheme === '') {
            json_response(['ok' => false, 'message' => 'Select or create a build-target theme before saving templates.'], 400);
        }

        $kind = (string) ($data['kind'] ?? 'page');
        // THM-1: build the template with its assets copied into the theme, and
        // store the regions as selectors that work on every page.
        $templatePath = $app['themeImporter']->addTemplateFromSelections(
            $builderTheme,
            $kind,
            $externalImporter->getCachedTemplateSource((string) ($data['importId'] ?? '')),
            is_array($data['selections'] ?? null) ? $data['selections'] : []
        );

        json_response([
            'ok' => true,
            'message' => 'Added the ' . $kind . ' template to the "' . $themes->getTheme($builderTheme)['name'] . '" theme (' . $templatePath . '). Apply the theme when it is complete to make it live.',
            'templatePath' => $templatePath,
        ]);
    },
];

$routes['theme-import'] = [
    'methods' => ['POST'],
    'auth' => 'admin',
    'rejectMessage' => 'The theme import request was rejected.',
    'handler' => static function (array $ctx): void {
        ['app' => $app, 'themes' => $themes, 'appUrl' => $appUrl] = $ctx;

        $upload = $_FILES['theme_zip'] ?? null;
        if (!is_array($upload) || ($upload['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_uploaded_file((string) $upload['tmp_name'])) {
            throw new RuntimeException('Choose a theme .zip file exported from WYSiteIWYG.');
        }
        $installed = $app['packages']->import((string) $upload['tmp_name']);
        Flash::push('success', 'Installed the "' . $themes->getTheme($installed)['name'] . '" theme. Preview it below, then apply it.');
        redirect_to_view($appUrl, 'themes');
    },
];

$routes['themes'] = [
    'methods' => ['GET'],
    'auth' => 'user',
    'handler' => static function (array $ctx): void {
        render_dashboard_view('themes', $ctx);
    },
];

return $routes;
