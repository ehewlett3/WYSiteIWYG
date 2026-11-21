<?php
declare(strict_types=1);

namespace WYSiteIWYG\PluginMembers;

defined('WYSITE_APP') || exit;

/** Renders views/<name>.php with its variables; every view escapes through $h(). */
final class View
{
    /** @param array<string, mixed> $vars */
    public static function render(string $name, array $vars = []): string
    {
        $file = dirname(__DIR__) . '/views/' . $name . '.php';
        $h = static fn(mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

        return (static function (string $__file, array $__vars, \Closure $h): string {
            extract($__vars, EXTR_SKIP);
            ob_start();
            try {
                require $__file;

                return (string) ob_get_clean();
            } catch (\Throwable $error) {
                ob_end_clean();
                throw $error;
            }
        })($file, $vars, $h);
    }
}
