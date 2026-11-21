<?php
declare(strict_types=1);

/**
 * In-page editing: blocks, template sections, edit locks and saved sections.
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

$routes['edit-lock'] = [
    'methods' => ['POST'],
    'auth' => 'user',
    'response' => 'json',
    'handler' => static function (array $ctx): void {
        ['app' => $app, 'repository' => $repository, 'user' => $user] = $ctx;

        $data = request_data();
        $lockPath = $repository->getPage((string) ($data['path'] ?? ''))['path'];
        if (!empty($data['release'])) {
            $app['locks']->release($lockPath, (string) $user['username']);
            json_response(['ok' => true]);
        }
        json_response(['ok' => true, 'holder' => $app['locks']->acquire($lockPath, (string) $user['username'])]);
    },
];

$routes['block'] = [
    'methods' => ['GET'],
    'auth' => 'user',
    'response' => 'json',
    'handler' => static function (array $ctx): void {
        ['repository' => $repository] = $ctx;

        $path = (string) ($_GET['path'] ?? '');
        $name = (string) ($_GET['name'] ?? '');
        json_response(['ok' => true, 'block' => $repository->getBlock($path, $name)]);
    },
];

$routes['save-block'] = [
    'methods' => ['POST'],
    'auth' => 'user',
    'response' => 'json',
    'handler' => static function (array $ctx): void {
        [
            'app' => $app,
            'repository' => $repository,
            'generator' => $generator,
            'user' => $user,
        ] = $ctx;

        $data = request_data();

        $path = (string) ($data['path'] ?? '');
        $name = (string) ($data['name'] ?? '');
        $block = $repository->getBlock($path, $name);
        if (!empty($block['admin_only'])) {
            // Raw-HTML block (SEC-4 step 4): only admins may change it, and their
            // markup is kept as written apart from PHP tags and marker comments.
            if (empty($user['is_admin'])) {
                json_response(['ok' => false, 'message' => 'This block holds raw HTML and is admin-only.'], 403);
            }
            $html = str_replace(['<?', '?>'], ['&lt;?', '?&gt;'], (string) ($data['html'] ?? ''));
            $html = preg_replace('/<!--\s*WYSITE:.*?-->/s', '', $html) ?? $html;
        } else {
            // Never trust the browser-side schema: strip scripts, handlers, unsafe
            // URLs and marker comments before anything reaches a public page.
            $html = \WYSiteIWYG\Sanitizer::html((string) ($data['html'] ?? ''));
        }
        // Preview-only template ids never belong in saved content.
        $html = (string) preg_replace('/\sdata-wysite-tid="\d+"/', '', $html);
        assert_page_unchanged($repository, $path, $data);

        if (($block['type'] ?? '') === 'menu' || $name === 'main-menu') {
            $generator->syncMenu($html);
            json_response(['ok' => true, 'message' => 'The shared menu was updated across pages and templates.', 'fileHash' => sha1($repository->getPage($path)['html'])]);
        }

        $html = $generator->normalizeEditableBlockHtml((string) ($block['type'] ?? ''), $html);
        $repository->updateBlock($path, $name, $html);
        $app['componentStyles']->ensureLinked($repository->resolvePath($path));
        $generator->refreshOptionalSlots($path);
        json_response(['ok' => true, 'message' => 'The page was saved.', 'fileHash' => sha1($repository->getPage($path)['html'])]);
    },
];

$routes['save-selection'] = [
    'methods' => ['POST'],
    'auth' => 'user',
    'response' => 'json',
    'handler' => static function (array $ctx): void {
        [
            'repository' => $repository,
            'generator' => $generator,
            'backups' => $backups,
            'user' => $user,
        ] = $ctx;

        $data = request_data();

        // Selector edits only change template chrome (admin-only). Page content is
        // edited through its block (save-block), which enforces admin-only blocks
        // and keeps the block markers intact (SEC-4).
        if ((string) ($data['scope'] ?? 'template') !== 'template') {
            json_response(['ok' => false, 'message' => 'Page sections are edited through their content block.'], 400);
        }
        if (empty($user['is_admin'])) {
            json_response(['ok' => false, 'message' => 'Template sections are admin-only. Ask an administrator to change the site-wide header, footer, or layout.'], 403);
        }

        $path = (string) ($data['path'] ?? '');
        $html = \WYSiteIWYG\Sanitizer::html((string) ($data['html'] ?? ''), 'import');
        $domPath = $data['domPath'] ?? null;
        $page = $repository->getPage($path);
        $kind = (string) ($page['kind'] ?? 'page');

        if (!is_array($domPath) && !isset($data['tid'])) {
            json_response(['ok' => false, 'message' => 'The selected section path was invalid.'], 400);
        }

        $backups->create('template-edit');
        $templatePath = isset($data['tid']) && is_numeric($data['tid'])
            ? $repository->updateActiveTemplateElementByTid($kind, (int) $data['tid'], $html, (string) ($data['templateHash'] ?? ''))
            : $repository->updateSelectedElementInActiveTemplate($kind, $domPath, $html);
        $updatedPages = $generator->rebuildPagesUsingTemplate($kind);
        json_response([
            'ok' => true,
            'message' => 'The active template was saved and ' . $updatedPages . ' page(s) using it were rebuilt.',
            'templatePath' => $templatePath,
            'updatedPages' => $updatedPages,
        ]);
    },
];

$routes['save-component-css'] = [
    'methods' => ['POST'],
    'auth' => 'user',
    'response' => 'json',
    'handler' => static function (array $ctx): void {
        [
            'app' => $app,
            'repository' => $repository,
            'action' => $action,
            'user' => $user,
        ] = $ctx;

        $data = request_data();
        if ($action === 'save-component-css') {
            // EDT-C (editors too): only rules for this copied section's own classes pass.
            $page = $repository->getPage((string) ($data['path'] ?? ''));
            $app['componentStyles']->save((string) ($data['id'] ?? ''), (string) ($data['css'] ?? ''));
            json_response(['ok' => true, 'message' => 'Saved the section\'s look.']);
        }
        if ($action === 'component-save') {
            $saved = $app['components']->save((string) ($data['name'] ?? ''), (string) ($data['html'] ?? ''), is_array($data['styles'] ?? null) ? $data['styles'] : [], (string) $user['username'], (string) ($data['path'] ?? ''));
            json_response(['ok' => true, 'id' => $saved['id'], 'message' => 'Saved.']);
        }
        $app['components']->delete((string) ($data['id'] ?? ''), (string) $user['username'], !empty($user['is_admin']));
        json_response(['ok' => true, 'message' => 'Deleted.']);
    },
];
$routes['component-save'] = $routes['save-component-css'];
$routes['component-delete'] = $routes['save-component-css'];

$routes['components-list'] = [
    'methods' => ['GET'],
    'auth' => 'user',
    'response' => 'json',
    'handler' => static function (array $ctx): void {
        ['app' => $app] = $ctx;

        json_response(['ok' => true] + $app['components']->all());
    },
];

$routes['section-styles-gc'] = [
    'methods' => ['POST'],
    'auth' => 'admin',
    'rejectMessage' => 'The request was rejected.',
    'handler' => static function (array $ctx): void {
        ['app' => $app, 'repository' => $repository, 'appUrl' => $appUrl] = $ctx;

        $pageFiles = [];
        foreach (array_merge($repository->listPages(), $repository->listDrafts()) as $listed) {
            $pageFiles[] = $repository->resolvePath((string) $listed['path']);
        }
        $removed = !empty($_POST['reset']) ? $app['componentStyles']->reset() : count($app['componentStyles']->garbageCollect($pageFiles, true));
        Flash::push('success', !empty($_POST['reset'])
            ? 'Copied sections now follow the current theme (' . $removed . ' saved look(s) removed).'
            : 'Removed ' . $removed . ' unused section style group(s).');
        redirect_to_view($appUrl, 'manager');
    },
];

return $routes;
