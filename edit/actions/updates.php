<?php
declare(strict_types=1);

/**
 * UPD-1: install the newest release from GitHub, or roll an update back.
 * Administrators only; the page is Settings → Updates (views/settings/updates.php).
 */

use WYSiteIWYG\Flash;
use WYSiteIWYG\Updater;
use function WYSiteIWYG\redirect;

require_once dirname(__DIR__) . '/src/Updater.php';

$routes = [];

$routes['update-apply'] = [
    'methods' => ['POST'],
    'auth' => 'admin',
    'rejectMessage' => 'The update request was rejected. Reload the page and try again.',
    'handler' => static function (array $ctx): void {
        try {
            $report = Updater::forApp($ctx['app'])->apply();
            Flash::push('success', Updater::summary($report));
        } catch (Throwable $error) {
            Flash::push('error', 'The update did not install: ' . $error->getMessage());
        }
        redirect($ctx['appUrl'] . '/index.php?action=settings&tab=updates');
    },
];

$routes['update-rollback'] = [
    'methods' => ['POST'],
    'auth' => 'admin',
    'rejectMessage' => 'The rollback request was rejected. Reload the page and try again.',
    'handler' => static function (array $ctx): void {
        try {
            $report = Updater::forApp($ctx['app'])->rollback((string) ($_POST['name'] ?? ''));
            Flash::push('success', Updater::summary($report));
        } catch (Throwable $error) {
            Flash::push('error', 'The rollback did not run: ' . $error->getMessage());
        }
        redirect($ctx['appUrl'] . '/index.php?action=settings&tab=updates');
    },
];

return $routes;
