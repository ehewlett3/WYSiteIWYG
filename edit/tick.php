<?php
declare(strict_types=1);

/**
 * Page-view trigger for scheduled work (scheduled drafts, plugin schedules). The public bridge on adopted pages
 * sends a beacon here at most once per browser every 15 minutes; server cron (`php edit/cli.php cron`) still works.
 *
 * Always answers 204 with no body: requests carry no input, and the response never says what ran. When nothing
 * is due (the usual case) it reads one small file and stops, without loading the app, settings or plugins.
 */

require __DIR__ . '/src/php-version.php';
require_once __DIR__ . '/src/Jobs/Ticker.php';

use WYSite\Jobs\Ticker;

header('Cache-Control: no-store');
header('X-Robots-Tag: noindex');
http_response_code(204);

$storage = __DIR__ . '/storage';
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || !is_file($storage . '/config.php') || !Ticker::isDue($storage)) {
    exit;
}

// Work is due: answer first, then run it.
ignore_user_abort(true);
if (function_exists('fastcgi_finish_request')) {
    fastcgi_finish_request();
} else {
    header('Content-Length: 0');
    header('Connection: close');
    flush();
}
@set_time_limit(120);

require_once __DIR__ . '/bootstrap.php';

try {
    (new \WYSite\App(dirname(__DIR__), __DIR__))->ticker()->run('page view');
} catch (\Throwable $e) {
    error_log('[WYSite] tick: ' . $e->getMessage());
}
