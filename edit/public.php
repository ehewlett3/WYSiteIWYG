<?php
declare(strict_types=1);

/**
 * PLG-3: entry point for plugin public routes. A mount stub such as
 * <site>/members/index.php requires this file; it boots a light app (settings,
 * plugins, no editor session), finds the plugin that owns the mount and lets
 * it answer. Requested directly (/edit/public.php) it serves nothing.
 */

require __DIR__ . '/src/php-version.php'; // explains an old PHP instead of a blank 500

$stub = str_replace('\\', '/', (string) ($_SERVER['SCRIPT_FILENAME'] ?? ''));
if (PHP_SAPI === 'cli' || realpath($stub) === __FILE__ || basename($stub) !== 'index.php') {
    http_response_code(404);
    exit;
}

$mount = basename(dirname($stub));
$scriptName = str_replace('\\', '/', (string) ($_SERVER['SCRIPT_NAME'] ?? '/' . $mount . '/index.php'));
// The editor script this request stands for, so bootstrap derives the same
// app and site base URLs as the dashboard (/<base>/edit, /<base>/).
define('WYSITE_PUBLIC_SCRIPT', rtrim(dirname($scriptName, 2), '/') . '/' . basename(__DIR__) . '/public.php');

$app = require __DIR__ . '/bootstrap.php';

WYSiteIWYG\Plugins\PublicApp::handle($app['plugins'], $mount, WYSiteIWYG\Plugins\Request::fromGlobals($mount))->send();
