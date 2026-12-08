<?php
declare(strict_types=1);

require __DIR__ . '/src/php-version.php'; // explains an old PHP instead of a blank 500

/**
 * Light public front-controller for plugin-mounted dynamic routes (e.g. /members/, /forum/, /wiki/).
 * Boots only enabled plugins without starting an editor session.
 */
require_once __DIR__ . '/bootstrap.php';

use WYSite\App;
use WYSite\Http\Request;
use WYSite\Http\Response;
use WYSite\Security\CspBuilder;

CspBuilder::sendSecurityHeaders();
CspBuilder::sendDashboardCsp();

$app = new App(dirname(__DIR__), __DIR__);
$request = Request::fromGlobals();
$mount = preg_replace('/[^a-z0-9-]+/', '', strtolower($request->queryString('__wysite_mount'))) ?? '';

$route = $mount !== '' ? $app->plugins()->publicRoute($mount) : null;
if ($route === null) {
    Response::html('<!doctype html><meta charset="utf-8"><title>Not Found</title><p>Route not found.</p>', 404)->send();
    exit;
}

$ctx = $app->plugins()->contextFor($route['plugin']);
$response = ($route['handler'])($request, $ctx);
if ($response instanceof Response) {
    $response->send();
}
