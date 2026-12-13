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
use WYSite\Controllers\WorkspaceController;
use WYSite\Http\Request;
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

$request = Request::fromGlobals();
$response = $router->dispatch($request, $app->auth(), $app->appUrl());
$response->send();
