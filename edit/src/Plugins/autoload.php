<?php
declare(strict_types=1);

/**
 * PLG-1: class loader for the plugin system (namespace WYSiteIWYG\Plugins, one
 * class per file in this folder). Required by bootstrap.php, public.php and the
 * test runner.
 */

defined('WYSITE_APP') || define('WYSITE_APP', true);

spl_autoload_register(static function (string $class): void {
    $prefix = 'WYSiteIWYG\\Plugins\\';
    if (!str_starts_with($class, $prefix)) {
        return;
    }
    $name = substr($class, strlen($prefix));
    if (preg_match('/^[A-Za-z][A-Za-z0-9]*$/', $name) === 1 && is_file(__DIR__ . '/' . $name . '.php')) {
        require_once __DIR__ . '/' . $name . '.php';
    }
});
