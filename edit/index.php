<?php
declare(strict_types=1);

require __DIR__ . '/src/php-version.php'; // explains an old PHP instead of a blank 500

/**
 * WYSite 2.0 Thin Front Controller (< 45 lines!).
 * All auth, CSRF, HTTP method, and Fetch Metadata enforcement runs declaratively inside Router.
 */
require_once __DIR__ . '/bootstrap.php';

use WYSite\App;
use WYSite\Controllers\AreasController;
use WYSite\Controllers\AuthController;
use WYSite\Controllers\EditorController;
use WYSite\Controllers\ImportController;
use WYSite\Controllers\LocksController;
use WYSite\Controllers\PagesController;
use WYSite\Controllers\ThemesController;
use WYSite\Controllers\TwoStepController;
use WYSite\Controllers\WorkspaceController;
use WYSite\Http\Request;
use WYSite\Http\Response;
use WYSite\Http\Router;

$app = new App(dirname(__DIR__), __DIR__);
$router = new Router();

AuthController::register($router, $app);
PagesController::register($router, $app);
EditorController::register($router, $app);
ImportController::register($router, $app);
ThemesController::register($router, $app);
WorkspaceController::register($router, $app);
LocksController::register($router, $app);
AreasController::register($router, $app);
TwoStepController::register($router, $app);

$request = Request::fromGlobals();
try {
    $response = $router->dispatch($request, $app->auth(), $app->appUrl());
} catch (WYSite\Storage\StateUnreadableException $e) {
    // Never treat a damaged account file as "no accounts": that would reopen first-run setup.
    error_log('WYSite: ' . $e->getMessage());
    $response = Response::html('<!doctype html><meta charset="utf-8"><title>WYSite needs attention</title>'
        . '<p>WYSite cannot read its account file (<code>edit/storage/users.local.json</code>). Nobody can sign in until it is fixed.</p>'
        . '<p>Restore that file from a backup, or check its permissions. To start accounts over, delete it and run first-run setup with the install token (see DEPLOYMENT.md).</p>', 503);
}
$response->send();
