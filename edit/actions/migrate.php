<?php
declare(strict_types=1);

/**
 * UI-1: the Migrate flow (six steps) that replaced the Manager's panels.
 *
 * The steps themselves are views (edit/views/migrate/step-N.php); the import,
 * import-map and job actions they post to are the existing ones. This file only
 * renders a step and keeps the owner's choices (WYSiteIWYG\MigrationFlow).
 */

use WYSiteIWYG\Flash;
use WYSiteIWYG\MigrationFlow;
use function WYSiteIWYG\redirect;

$routes = [];

$routes['migrate'] = [
    'methods' => ['GET'],
    'auth' => 'admin',
    'adminDenied' => 'redirect', // editors are sent back to the dashboard, as before
    'handler' => static function (array $ctx): void {
        $flow = new MigrationFlow($ctx['app']);
        $step = (int) ($_GET['step'] ?? 0);
        if (!isset(MigrationFlow::STEPS[$step])) {
            $step = $flow->firstOpenStep();
        }
        render_dashboard_view('migrate', $ctx, [
            'flow' => $flow,
            'step' => $step,
            'steps' => $flow->steps(),
            'migration' => $flow->state(),
            // A source suggested by the installer (INST-2) or by the detected site type.
            'suggestedSource' => in_array((string) ($_GET['type'] ?? ''), ['wordpress', 'static'], true)
                ? $flow->suggestedSource((string) $_GET['type'])
                : $flow->suggestedSource(),
        ]);
    },
];

$routes['migrate-save'] = [
    'methods' => ['POST'],
    'auth' => 'admin',
    'rejectMessage' => 'The migration request was rejected.',
    'handler' => static function (array $ctx): void {
        $flow = new MigrationFlow($ctx['app']);
        $appUrl = $ctx['appUrl'];
        $to = static fn(int $step): string => $appUrl . '/index.php?action=migrate&step=' . $step;
        $what = (string) ($_POST['what'] ?? '');

        switch ($what) {
            case 'source':
                $source = (string) ($_POST['source'] ?? '');
                if (!isset(MigrationFlow::SOURCES[$source])) {
                    throw new RuntimeException('Choose where the site comes from.');
                }
                $flow->save(['source' => $source]);
                redirect($to(2));
            case 'look':
                $look = (string) ($_POST['look'] ?? '');
                if (!in_array($look, MigrationFlow::LOOKS, true)) {
                    throw new RuntimeException('Choose a look.');
                }
                $flow->save(['look' => $look]);
                Flash::push('success', 'Look chosen. Next: convert the pages.');
                redirect($to(5));
            case 'public-url':
                $url = trim((string) ($_POST['canonical_base_url'] ?? ''));
                $ctx['settings']->update(['canonical_base_url' => $url]);
                Flash::push('success', $url === '' ? 'Cleared the public site address.' : 'Saved the public site address.');
                redirect($to(6));
            case 'serve-index-html':
                // IMP-9 go-live: the new index.html answers the home page instead of
                // WordPress's index.php (a directory-index block in the root .htaccess).
                $result = $ctx['generator']->syncDirectoryIndex(true);
                if ($result === 'reverted') {
                    Flash::push('error', 'This server refused the DirectoryIndex rule (the site answered HTTP 500), so it was taken out again. Ask your host to allow it, or move WordPress\'s index.php aside.');
                } else {
                    $ctx['app']['audit']->record((string) ($ctx['user']['username'] ?? ''), 'go-live', ['name' => 'DirectoryIndex index.html']);
                    Flash::push('success', 'The site address now opens the new index.html. WordPress\'s files are still there; nothing was deleted.');
                }
                redirect($to(6));
            case 'finish':
                $flow->save(['finished_at' => gmdate('c')]);
                Flash::push('success', 'Marked the migration as finished.');
                redirect($to(6));
            case 'reopen':
                $flow->save(['finished_at' => '']);
                redirect($to(6));
            default:
                throw new RuntimeException('Unknown migration action.');
        }
    },
];

return $routes;
