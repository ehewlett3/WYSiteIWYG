<?php
declare(strict_types=1);

use WYSiteIWYG\AiAssistant;
use WYSiteIWYG\AuditLog;
use WYSiteIWYG\AuthManager;
use WYSiteIWYG\CoreJobs;
use WYSiteIWYG\Dashboard;
use WYSiteIWYG\ImportDedupe;
use WYSiteIWYG\ImportMap;
use WYSiteIWYG\Jobs;
use WYSiteIWYG\MigrationFlow;
use WYSiteIWYG\Plugins\PluginManager;
use WYSiteIWYG\Router;
use WYSiteIWYG\SiteReport;
use WYSiteIWYG\SystemCheck;
use function WYSiteIWYG\Tests\assert_contains;
use function WYSiteIWYG\Tests\assert_false;
use function WYSiteIWYG\Tests\assert_not_contains;
use function WYSiteIWYG\Tests\assert_same;
use function WYSiteIWYG\Tests\assert_true;
use function WYSiteIWYG\Tests\make_site;
use function WYSiteIWYG\Tests\plugin_manager;
use function WYSiteIWYG\Tests\test;

require_once __DIR__ . '/plugin_helpers.php';

// migrate_fake_site() comes from migration_test.php, plugin_manager() from plugin_helpers.php.

/** The services the dashboard views read, on top of a make_site() site (as bootstrap.php wires them). */
function migrate_app(array $site, ?ImportDedupe $dedupe = null): array
{
    $importer = $site['importer'] ?? new \WYSiteIWYG\ExternalSiteImporter($site['root'], $site['edit']);
    $app = $site + [
        'rootPath' => $site['root'],
        'editPath' => $site['edit'],
        'appUrl' => '/edit',
        'siteBaseUrl' => '/',
        'siteTitle' => 'Test site',
        'siteOrigin' => '',
        'externalImporter' => $importer,
        'auth' => new AuthManager($site['edit'] . '/storage/users.local.php'),
        'ai' => new AiAssistant($site['edit'] . '/storage/ai.local.php'),
        'systemCheck' => new SystemCheck($site['root'], $site['edit']),
        'report' => new SiteReport($site['root'], $site['repository']),
        'audit' => new AuditLog($site['edit'] . '/storage/audit.local.jsonl'),
    ];
    $app['dedupe'] = $dedupe ?? new ImportDedupe($site['root'], $site['edit'], $importer->assetIndex(), static fn(): array => $importer->importedFiles());
    $app['plugins'] = plugin_manager($app + ['importer' => $importer, 'media' => new \WYSiteIWYG\MediaLibrary($site['root'], $site['edit'])]);

    return $app;
}

/** Render ?action=$action through the real route table, as the signed-in admin; returns the page. */
function migrate_get(array $app, string $action, array $query = []): string
{
    $router = new Router([
        'login' => static fn(): array => ['username' => 'root', 'is_admin' => true],
        'adminDenied' => static function (): never {
            throw new RuntimeException('Administrator access is required.');
        },
        'audit' => static function (): void {
        },
        'notFound' => static function (string $name): void {
            throw new RuntimeException('Not found: ' . $name);
        },
    ]);
    foreach (Dashboard::AREAS as $area) {
        $router->addRoutes(Dashboard::loadRouteFile($area), 'core:' . $area);
    }
    $ctx = [
        'app' => $app,
        'user' => ['username' => 'root', 'is_admin' => true],
        'hashSummary' => ['algorithm' => 'test'],
        'installToken' => null,
        'revisions' => $app['revisions'],
        'systemCheck' => $app['systemCheck'],
        'siteReport' => $app['report'],
    ] + $app;

    $saved = [$_SERVER, $_GET, $_POST, $_SESSION ?? null];
    $_SERVER = array_merge($_SERVER, ['REQUEST_METHOD' => 'GET', 'HTTP_SEC_FETCH_SITE' => 'same-origin']);
    $_GET = ['action' => $action] + $query;
    $_POST = [];
    $_SESSION = ['wysite_csrf' => 'migrate-test-token'];
    // The test runner has already printed its progress dots, so header() would warn.
    $previous = null;
    $previous = set_error_handler(static function (int $severity, string $message, string $file, int $line) use (&$previous): bool {
        if (str_contains($message, 'headers already sent')) {
            return true;
        }
        return $previous !== null ? (bool) $previous($severity, $message, $file, $line) : false;
    });
    ob_start();
    try {
        $router->dispatch($action, $ctx);
        return (string) ob_get_contents();
    } finally {
        ob_end_clean();
        restore_error_handler();
        [$_SERVER, $_GET, $_POST, $session] = $saved;
        if ($session === null) {
            unset($_SESSION);
        } else {
            $_SESSION = $session;
        }
    }
}

/** The step header's state for step $number: 'Done' or 'To do'. */
function migrate_step_state(MigrationFlow $flow, int $number): bool
{
    return $flow->steps()[$number]['done'];
}

/** Drop the plugin manager a test site installed. */
function migrate_done(array $app): void
{
    PluginManager::active()?->deactivate();
}

test('UI-1: every Migrate step renders with the step header and marks the open step', function (): void {
    $site = make_site();
    $app = migrate_app($site);
    try {
        for ($step = 1; $step <= 6; $step++) {
            $html = migrate_get($app, 'migrate', ['step' => (string) $step]);
            assert_contains('aria-label="Migration steps"', $html, 'step ' . $step);
            assert_contains('Step ' . $step . ' of 6', $html, 'step ' . $step);
            assert_same(1, substr_count($html, 'aria-current="step"'), 'exactly one current step on step ' . $step);
            assert_true(preg_match('#aria-current="step">\s*<span class="wysite-steps__number">' . $step . '</span>#', $html) === 1, 'step ' . $step . ' is the current one');
            assert_not_contains('<script', strtolower(str_replace('<script src=', '', $html)), 'no inline script on step ' . $step);
        }
        // No ?step= opens the first step that is not done.
        assert_contains('Step 1 of 6', migrate_get($app, 'migrate'));
    } finally {
        migrate_done($app);
    }
});

test('UI-1: step 1 preselects the source from the detected site type', function (): void {
    $site = make_site();
    $app = migrate_app($site);
    try {
        $wordpress = migrate_get($app, 'migrate', ['step' => '1', 'type' => 'wordpress']);
        assert_true(preg_match('/value="wordpress" checked/', $wordpress) === 1, 'WordPress preselected');
        $static = migrate_get($app, 'migrate', ['step' => '1', 'type' => 'static']);
        assert_true(preg_match('/value="folder" checked/', $static) === 1, 'folder preselected');
        (new MigrationFlow($app))->save(['source' => 'wxr']);
        $saved = migrate_get($app, 'migrate', ['step' => '1', 'type' => 'wordpress']);
        assert_true(preg_match('/value="wxr" checked/', $saved) === 1, 'the saved choice wins over the guess');
        assert_same('wxr', json_decode((string) file_get_contents($site['edit'] . '/storage/migration.local.json'), true)['source']);
        // Step 2 shows the form for the saved source.
        assert_contains('name="wxr"', migrate_get($app, 'migrate', ['step' => '2']));
    } finally {
        migrate_done($app);
    }
});

test('UI-1: step done-states follow the real data: staged pages, analysis, convert job, clean-up', function (): void {
    $site = make_site();
    $app = migrate_app($site);
    try {
        $flow = new MigrationFlow($app);
        foreach ([1, 2, 3, 4, 5, 6] as $step) {
            assert_false(migrate_step_state($flow, $step), 'step ' . $step . ' starts undone');
        }
        assert_same(1, $flow->firstOpenStep());

        // Choosing a source is step 1 only.
        $flow->save(['source' => 'website']);
        assert_true(migrate_step_state($flow, 1));
        assert_false(migrate_step_state($flow, 2));
        assert_same(2, $flow->firstOpenStep());

        // Staged pages make step 2 done.
        $importer = $app['externalImporter'];
        $run = migrate_fake_site(['wp' => ['posts' => 5, 'pages' => 3, 'shortlinks' => false], 'stop_after' => 'crawl', 'job_options' => ['known_urls' => "/nope-one/\n/nope-two/"]]);
        $site = $run;
        $app = migrate_app($run);
        $flow = new MigrationFlow($app);
        $flow->save(['source' => 'website']);
        assert_true(migrate_step_state($flow, 2), 'crawled pages are in: step 2 done');
        assert_false(migrate_step_state($flow, 3), 'not analysed yet');
        $html = migrate_get($app, 'migrate', ['step' => '2']);
        assert_contains('What the last import found', $html);
        assert_contains('/nope-one/', $html, 'the addresses listed by hand show with their result');

        // Analysing makes step 3 done.
        (new ImportMap($run['root'], $run['edit'], $run['repository'], $run['generator'], $run['importer']))->analyze();
        $flow = new MigrationFlow($app);
        assert_true(migrate_step_state($flow, 3), 'analysed: step 3 done');
        assert_false(migrate_step_state($flow, 5));
        $review = migrate_get($app, 'migrate', ['step' => '3']);
        assert_contains('Menu and content regions found', $review);
        assert_contains('name="identity[]"', $review, 'the identity form is part of step 3');
        assert_contains('name="return" value="migrate"', $review);

        // The look is a saved choice.
        assert_false(migrate_step_state($flow, 4));
        $flow->save(['look' => 'builtin']);
        assert_true(migrate_step_state($flow, 4));
        assert_contains('Chosen', migrate_get($app, 'migrate', ['step' => '4']));

        // A finished convert job makes step 5 done and fills in its report.
        $jobs = new Jobs($run['edit'] . '/storage/jobs');
        CoreJobs::register($jobs, $app);
        $id = $jobs->start('convert', ['create_theme' => '1', 'theme_name' => 'Example', 'rights_confirmed' => '1', 'apply_theme' => '1', 'use_menu' => '1', 'convert_pages' => '1']);
        for ($i = 0; $i < 2000; $i++) {
            $progress = $jobs->run($id, 0.0);
            if (in_array($progress['status'], Jobs::FINISHED, true)) {
                break;
            }
        }
        assert_same('done', $progress['status'], $progress['error']);
        $flow = new MigrationFlow($app);
        assert_true(migrate_step_state($flow, 5), 'converted: step 5 done');
        assert_false(migrate_step_state($flow, 6));
        assert_same(6, $flow->firstOpenStep());
        $convert = migrate_get($app, 'migrate', ['step' => '5']);
        assert_contains('Consistency report', $convert);
        assert_contains('page(s) converted', $convert);

        // Step 6: the clean-up and go-live items; finishing is a saved choice.
        $final = migrate_get($app, 'migrate', ['step' => '6']);
        assert_contains('Find duplicate imported files', $final);
        assert_contains('Replace ' . $run['importer']->importedSourceHosts()[0], $final);
        assert_contains('name="canonical_base_url"', $final);
        $flow->save(['finished_at' => '2026-11-21T00:00:00+00:00']);
        assert_true(migrate_step_state($flow, 6));
        assert_contains('Marked as finished', migrate_get($app, 'migrate', ['step' => '6']));
    } finally {
        migrate_done($app);
    }
});

test('UI-1: staging pages by hand (no crawl) is enough for step 2', function (): void {
    $site = make_site();
    $app = migrate_app($site);
    try {
        $importer = $app['externalImporter'];
        $dir = $importer->stagingPath();
        mkdir($dir, 0775, true);
        file_put_contents($dir . '/about.html', '<html><head><title>About</title></head><body><p>Hello</p></body></html>');
        $flow = new MigrationFlow($app);
        assert_true(migrate_step_state($flow, 2));
        assert_contains('1 page(s) staged', $flow->steps()[2]['summary']);
    } finally {
        migrate_done($app);
    }
});

test('UI-1: Tools and every Settings tab render; old URLs map to the matching tab', function (): void {
    $site = make_site();
    $app = migrate_app($site);
    try {
        $tools = migrate_get($app, 'tools');
        foreach (['Site report', 'Search &amp; replace', 'Security re-scan', 'Download the public site', 'Convert to clean addresses', 'Danger zone', 'Delete all pages'] as $needle) {
            assert_contains($needle, $tools);
        }
        // The danger zone comes last, after the ordinary tools.
        assert_true(strpos($tools, 'Danger zone') > strpos($tools, 'Convert to clean addresses'));
        assert_true(strpos($tools, 'Delete all pages') > strpos($tools, 'Danger zone'));

        $tabs = [
            'site' => 'name="site_name"',
            'users' => 'Create a user',
            'ai' => 'AI assistance',
            'plugins' => 'Installed plugins',
            'system' => 'System status',
            'backups' => 'Site snapshots',
            'activity' => 'Who changed what',
        ];
        foreach ($tabs as $tab => $needle) {
            $html = migrate_get($app, 'settings', ['tab' => $tab]);
            assert_contains($needle, $html, 'settings tab ' . $tab);
            assert_contains('aria-current="page">', $html);
        }
        assert_contains('name="site_name"', migrate_get($app, 'settings', ['tab' => 'nonsense']), 'an unknown tab falls back to Site');
        // The old pages render their tab.
        assert_contains('Create a user', migrate_get($app, 'users'));
        assert_contains('AI assistance', migrate_get($app, 'ai'));
        assert_contains('Who changed what', migrate_get($app, 'activity'));
        assert_contains('Installed plugins', migrate_get($app, 'plugins'));

        // Themes carries the template builder under Advanced.
        $themes = migrate_get($app, 'themes');
        assert_contains('id="advanced"', $themes);
        assert_contains('Build a theme from your pages', $themes);
    } finally {
        migrate_done($app);
    }
});

test('UI-1: the nav is Dashboard, Migrate, Themes, Media, Tools, Settings, Docs and the dashboard pages carry no inline script', function (): void {
    $site = make_site();
    $app = migrate_app($site);
    try {
        $html = migrate_get($app, 'tools');
        $labels = [];
        preg_match_all('/<a class="wysite-nav__link[^"]*" href="[^"]*">([^<]+)<\/a>/', $html, $found);
        $labels = $found[1];
        assert_same(['Dashboard', 'Migrate', 'Themes', 'Media', 'Tools', 'Settings', 'Docs'], $labels);
        foreach (['tools', 'migrate', 'settings', 'themes'] as $page) {
            $page = migrate_get($app, $page);
            assert_same(0, preg_match('/<script(?![^>]*\bsrc=)/i', $page), 'no inline <script> on the dashboard pages');
            assert_same(0, preg_match('/\son[a-z]+="/i', $page), 'no inline event handlers');
        }
    } finally {
        migrate_done($app);
    }
});

test('UI-1: Manager is a redirect to Tools, and the first-run URL opens step 1', function (): void {
    $route = Dashboard::router()->route('manager');
    assert_same('admin', $route['auth']);
    assert_same('/edit/index.php?action=migrate&step=1&type=static', Dashboard::firstRunUrl('/edit', 'static'));
    assert_same('/edit/index.php?action=migrate&step=1', Dashboard::firstRunUrl('/edit', 'empty'));
});
