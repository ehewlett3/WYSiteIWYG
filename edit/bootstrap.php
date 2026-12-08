<?php
declare(strict_types=1);

namespace WYSite {
    if (!defined('WYSITE_APP')) {
        define('WYSITE_APP', true);
    }

    // Load vendored HTML5 parser (Masterminds\HTML5) without Composer.
    $vendorAutoload = __DIR__ . '/src/vendor/autoload.php';
    if (is_file($vendorAutoload)) {
        require_once $vendorAutoload;
    }

    // PSR-4 autoloader for WYSite\*
    spl_autoload_register(static function (string $class): void {
        $prefix = 'WYSite\\';
        if (!str_starts_with($class, $prefix)) {
            return;
        }
        $relative = substr($class, strlen($prefix));
        $file = __DIR__ . '/src/' . str_replace('\\', '/', $relative) . '.php';
        if (is_file($file)) {
            require_once $file;
        }
    });

    if (!function_exists(__NAMESPACE__ . '\\h')) {
        function h(?string $value): string
        {
            return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        }
    }
}
