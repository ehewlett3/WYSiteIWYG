<?php
declare(strict_types=1);

/**
 * THM-3: start, run, watch and cancel bulk jobs (WYSiteIWYG\Jobs). dashboard.js
 * drives them with a progress bar; without JavaScript the forms post here and
 * each Resume press runs one slice.
 */

use WYSiteIWYG\Flash;
use WYSiteIWYG\Jobs;
use function WYSiteIWYG\json_response;

$routes = [];

/** True when the client asked for JSON (dashboard.js), not an HTML page. */
$wantsJson = static fn(): bool => str_contains((string) ($_SERVER['HTTP_ACCEPT'] ?? ''), 'application/json');

/** Progress plus where the finished job's page is. */
$payload = static function (Jobs $jobs, array $progress, string $appUrl): array {
    return ['ok' => true, 'job' => $progress, 'redirect' => $appUrl . '/index.php?action=' . rawurlencode($jobs->redirectView($progress['id']))];
};

$routes['job-start'] = [
    'methods' => ['POST'],
    'auth' => 'admin',
    'response' => 'json',
    'csrfFrom' => 'post',
    'csrfField' => 'csrf_token',
    'handler' => static function (array $ctx) use ($wantsJson, $payload): void {
        $jobs = Jobs::forApp($ctx['app']);
        $id = $jobs->start((string) ($_POST['job_type'] ?? ''), $_POST, ['user' => (string) ($ctx['user']['username'] ?? '')]);
        if ($wantsJson()) {
            json_response($payload($jobs, $jobs->status($id), $ctx['appUrl']));
        }
        Flash::push('success', 'Started the job. Press Resume to work through it.');
        redirect_to_view($ctx['appUrl'], 'manager');
    },
];

$routes['job-run'] = [
    'methods' => ['POST'],
    'auth' => 'admin',
    'response' => 'json',
    'csrfFrom' => 'post',
    'csrfField' => 'csrf_token',
    'handler' => static function (array $ctx) use ($wantsJson, $payload): void {
        $jobs = Jobs::forApp($ctx['app']);
        $id = (string) ($_POST['job'] ?? '');
        $progress = $jobs->run($id);
        if ($wantsJson()) {
            json_response($payload($jobs, $progress, $ctx['appUrl']));
        }
        $finished = in_array($progress['status'], Jobs::FINISHED, true);
        Flash::push($progress['status'] === 'failed' ? 'error' : 'success', $finished
            ? implode("\n", $progress['messages']) ?: ucfirst($progress['status']) . '.'
            : $progress['label'] . ': ' . $progress['percent'] . '% (' . $progress['step_label'] . '). Press Resume to continue.');
        redirect_to_view($ctx['appUrl'], $finished && $progress['status'] === 'done' ? $jobs->redirectView($id) : 'manager');
    },
];

$routes['job-status'] = [
    'methods' => ['GET'],
    'auth' => 'admin',
    'response' => 'json',
    'handler' => static function (array $ctx) use ($payload): void {
        $jobs = Jobs::forApp($ctx['app']);
        json_response($payload($jobs, $jobs->status((string) ($_GET['job'] ?? '')), $ctx['appUrl']));
    },
];

$routes['job-cancel'] = [
    'methods' => ['POST'],
    'auth' => 'admin',
    'handler' => static function (array $ctx) use ($wantsJson, $payload): void {
        $jobs = Jobs::forApp($ctx['app']);
        $progress = $jobs->cancel((string) ($_POST['job'] ?? ''));
        if ($wantsJson()) {
            json_response($payload($jobs, $progress, $ctx['appUrl']));
        }
        Flash::push('success', !empty($progress['cancel_requested']) ? 'The job stops after its current item.' : 'Cancelled the job. The backup taken at its start is in Manager → Backups.');
        redirect_to_view($ctx['appUrl'], 'manager');
    },
];

return $routes;
