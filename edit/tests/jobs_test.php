<?php
declare(strict_types=1);

use WYSiteIWYG\CoreJobs;
use WYSiteIWYG\JobContext;
use WYSiteIWYG\Jobs;
use function WYSiteIWYG\Tests\assert_contains;
use function WYSiteIWYG\Tests\assert_same;
use function WYSiteIWYG\Tests\assert_throws;
use function WYSiteIWYG\Tests\assert_true;
use function WYSiteIWYG\Tests\copy_tree;
use function WYSiteIWYG\Tests\make_site;
use function WYSiteIWYG\Tests\scratch_dir;
use function WYSiteIWYG\Tests\test;
use function WYSiteIWYG\Tests\wire_site;

// migrate_fake_site() is defined in migration_test.php (loaded by run.php).

/** Stands in for the PHP process dying: thrown from inside a step. */
final class JobsTestKilled extends RuntimeException
{
}

/** A runner for $site with the core job types. */
function jobs_for(array $site): Jobs
{
    $jobs = new Jobs($site['edit'] . '/storage/jobs');
    CoreJobs::register($jobs, $site);
    return $jobs;
}

/** sha1 of every file of the site except the editor's own storage (backups, jobs, revisions). */
function jobs_site_files(string $root): array
{
    $files = [];
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS)) as $file) {
        $relative = substr($file->getPathname(), strlen($root) + 1);
        if (!str_starts_with($relative, 'edit/storage/')) {
            $files[$relative] = sha1_file($file->getPathname());
        }
    }
    ksort($files);
    return $files;
}

/** Run job $id one unit per call until it finishes; returns the last progress. */
function jobs_drain(Jobs $jobs, string $id, int $limit = 2000): array
{
    for ($i = 0; $i < $limit; $i++) {
        $progress = $jobs->run($id, 0.0);
        if (in_array($progress['status'], Jobs::FINISHED, true)) {
            return $progress;
        }
    }
    throw new RuntimeException('Job did not finish in ' . $limit . ' slices.');
}

/**
 * Redefine $type on $jobs so step $stepName dies on its $nth unit, before or
 * after the real work ($when = 'before' | 'after').
 */
function jobs_kill_at(Jobs $jobs, string $type, string $stepName, int $nth, string $when): void
{
    $definition = $jobs->definition($type);
    $count = 0;
    $steps = $definition['steps'];
    $definition['steps'] = static function (array $params) use ($steps, $stepName, $nth, $when, &$count): array {
        return array_map(static function (array $step) use ($stepName, $nth, $when, &$count): array {
            if ($step['name'] !== $stepName) {
                return $step;
            }
            $key = isset($step['each']) ? 'each' : 'run';
            $inner = $step[$key];
            $step[$key] = static function (...$args) use ($inner, $nth, $when, &$count): void {
                if (++$count === $nth && $when === 'before') {
                    throw new JobsTestKilled('killed');
                }
                $inner(...$args);
                if ($count === $nth && $when === 'after') {
                    throw new JobsTestKilled('killed');
                }
            };
            return $step;
        }, $steps($params));
    };
    $jobs->define($type, $definition);
}

/** A converted fake WordPress site plus an identical twin at another path. */
function jobs_twin_sites(): array
{
    $run = migrate_fake_site(['wp' => ['posts' => 12, 'pages' => 3, 'shortlinks' => false]]);
    $twinRoot = scratch_dir();
    copy_tree($run['root'], $twinRoot);
    return [wire_site($run['root']), wire_site($twinRoot)];
}

test('THM-3: an apply killed mid-way and resumed writes the same files as an uninterrupted run', function (): void {
    // [step, unit, die before/after the work, short slices run first, theme]. Re-applying
    // the imported theme is the hard case: rendering a page twice is not always a no-op.
    $cases = [['render', 5, 'after', 2, 'verdant-sanctuary'], ['render', 3, 'before', 2, 'verdant-sanctuary'], ['tags', 1, 'after', 2, 'verdant-sanctuary'], ['scaffold', 1, 'after', 1, 'verdant-sanctuary'], ['render', 0, 'after', 2, '']];
    foreach ($cases as [$step, $nth, $when, $slices, $theme]) {
        [$a, $b] = jobs_twin_sites();
        $theme = $theme !== '' ? $theme : $a['themes']->currentThemeId();
        // 0: die right after rewriting a plain page (about/), whose render is not a fixed point.
        $nth = $nth > 0 ? $nth : 1 + (int) array_search('about/index.html', $b['generator']->applyThemePagePaths(), true);
        assert_same(jobs_site_files($a['root']), jobs_site_files($b['root']), 'twins start identical');

        $jobsA = jobs_for($a);
        $done = $jobsA->runToEnd($jobsA->start('apply-theme', ['theme' => $theme]));
        assert_same('done', $done['status']);

        // Twin: a few short slices, then the process "dies" inside a step.
        $jobsB = jobs_for($b);
        $id = $jobsB->start('apply-theme', ['theme' => $theme]);
        for ($i = 0; $i < $slices; $i++) {
            $jobsB->run($id, 0.0);
        }
        jobs_kill_at($jobsB, 'apply-theme', $step, $nth, $when);
        $dead = $jobsB->run($id, INF);
        assert_same('failed', $dead['status'], 'the kill stopped the job (' . $step . ')');

        // Resume from a fresh request: new objects, nothing in memory carried over.
        $fresh = wire_site($b['root']);
        $progress = jobs_drain(jobs_for($fresh), $id);
        assert_same('done', $progress['status'], 'resumed job finishes: ' . $progress['error']);
        $filesA = jobs_site_files($a['root']);
        $filesB = jobs_site_files($b['root']);
        $differ = array_keys(array_diff_assoc($filesA, $filesB) + array_diff_assoc($filesB, $filesA));
        assert_same([], $differ, 'every file has the same bytes after a kill at ' . $step . ' #' . $nth . ' ' . $when);
        assert_same($theme, $fresh['themes']->currentThemeId());
    }
});

test('THM-3: applyTheme() still runs every step inline and matches the job', function (): void {
    [$a, $b] = jobs_twin_sites();
    $a['generator']->applyTheme('verdant-sanctuary');
    jobs_for($b)->runToEnd(jobs_for($b)->start('apply-theme', ['theme' => 'verdant-sanctuary']));
    // The job also removes the previous theme's unused published assets.
    $filesA = array_filter(jobs_site_files($a['root']), static fn(string $k): bool => !str_starts_with($k, 'assets/theme/'), ARRAY_FILTER_USE_KEY);
    $filesB = array_filter(jobs_site_files($b['root']), static fn(string $k): bool => !str_starts_with($k, 'assets/theme/'), ARRAY_FILTER_USE_KEY);
    assert_same($filesA, $filesB);
});

test('THM-3: the Manager partial lists unfinished jobs with Resume and Cancel', function (): void {
    $site = make_site();
    $site['generator']->createPage('One', 'one');
    $app = $site + ['editPath' => $site['edit'], 'rootPath' => $site['root']];
    Jobs::reset();
    $jobs = Jobs::forApp($app);
    $id = $jobs->start('rebuild-all', ['backup' => '0']);
    $jobs->run($id, 0.0);
    $appUrl = '/edit';
    $_SESSION = $_SESSION ?? [];
    ob_start();
    include dirname(__DIR__) . '/views/partials/jobs.php';
    $html = (string) ob_get_clean();
    Jobs::reset();
    assert_contains('Rebuild every page', $html);
    assert_contains('name="job" value="' . $id . '"', $html);
    assert_contains('action=job-run', $html);
    assert_contains('action=job-cancel', $html);
    assert_contains('data-wysite-job-progress', $html);
});

test('THM-3: two requests never run one job at once', function (): void {
    $site = make_site();
    $dir = $site['edit'] . '/storage/jobs';
    $seen = [];
    $other = new Jobs($dir);
    $define = static function (Jobs $jobs) use (&$seen, $other): void {
        $jobs->define('probe', ['steps' => static function () use (&$seen, $other): array {
            return [['name' => 'one', 'run' => static function (JobContext $job) use (&$seen, $other): void {
                $seen[] = $other->run($job->id, INF);
                $seen[] = $other->status($job->id);
            }]];
        }]);
    };
    $first = new Jobs($dir);
    $define($first);
    $define($other);
    $id = $first->start('probe');
    $result = $first->run($id, INF);
    assert_same('done', $result['status']);
    assert_true($seen[0]['busy'], 'the second request is turned away');
    assert_same('running', $seen[1]['status'], 'and sees the job running, not interrupted');
    assert_same('done', $other->run($id)['status'], 'once released, the other runner sees it finished');
    // Nor does a new job start while one is running.
    $first->define('blocker', ['steps' => static function () use ($other, &$seen): array {
        return [['name' => 'one', 'run' => static function () use ($other, &$seen): void {
            $seen[] = assert_throws(static fn() => $other->start('probe'), 'Another job')->getMessage();
        }]];
    }]);
    assert_same('done', $first->runToEnd($first->start('blocker'))['status']);
    assert_same(3, count($seen));
});

test('THM-3: cancel stops a job now, or at the next item while it runs', function (): void {
    $site = make_site();
    foreach (['One', 'Two', 'Three', 'Four'] as $title) {
        $site['generator']->createPage($title, strtolower($title));
    }
    $jobs = jobs_for($site);
    $id = $jobs->start('rebuild-all', ['backup' => '0']);
    $jobs->run($id, 0.0);
    $cancelled = $jobs->cancel($id);
    assert_same('cancelled', $cancelled['status']);
    assert_same('cancelled', $jobs->run($id)['status'], 'a cancelled job does not run again');
    assert_same([], $jobs->unfinished());

    // While running: the flag is picked up between items.
    $definition = $jobs->definition('rebuild-all');
    $steps = $definition['steps'];
    $definition['steps'] = static fn(array $params): array => array_map(static function (array $step) use ($jobs): array {
        if (isset($step['each'])) {
            $inner = $step['each'];
            $step['each'] = static function (string $path, JobContext $job) use ($inner, $jobs): void {
                $inner($path, $job);
                assert_true(!empty($jobs->cancel($job->id)['cancel_requested']));
            };
        }
        return $step;
    }, $steps($params));
    $jobs->define('rebuild-all', $definition);
    $id = $jobs->start('rebuild-all', ['backup' => '0']);
    $progress = $jobs->run($id, INF);
    assert_same('cancelled', $progress['status']);
    assert_same(1, $progress['done'], 'stopped after the first page');
    assert_contains('Cancelled', implode("\n", $progress['messages']));
});

test('THM-3: the convert job on the fake WordPress site builds the blog index and feed', function (): void {
    $run = migrate_fake_site(['wp' => ['posts' => 8, 'pages' => 3, 'shortlinks' => false], 'stop_after' => 'analyze']);
    $jobs = jobs_for($run + ['externalImporter' => $run['importer']]);
    $id = $jobs->start('convert', [
        'create_theme' => '1', 'theme_name' => 'Example', 'rights_confirmed' => '1', 'apply_theme' => '1',
        'use_menu' => '1', 'convert_pages' => '1',
    ]);
    $progress = jobs_drain($jobs, $id);
    assert_same('done', $progress['status'], $progress['error']);
    $root = $run['root'];
    assert_contains('generated="tag-index"', (string) file_get_contents($root . '/blog/index.html'));
    assert_true(is_file($root . '/blog/feed.xml'), 'feed exists');
    assert_same([], $run['repository']->listImportCandidates(), 'no unmanaged page remains');
    assert_same([], $run['importer']->stagedPages(), 'staging is empty');
    $report = $progress['report'];
    assert_true($report['conversion']['converted'] >= 11, 'converted ' . $report['conversion']['converted']);
    assert_same(0, $report['conversion']['failed']);
    $messages = implode("\n", $progress['messages']);
    assert_contains('Created the theme "Example"', $messages);
    assert_contains('Converted ', $messages);
    assert_contains('Check: ', $messages);
    assert_same(0, count(glob($run['edit'] . '/storage/revisions/*') ?: []), 'conversion takes no per-page revisions');
    assert_same(0, $report['differ'], 'converted pages equal a fresh render: ' . implode(', ', $report['differ_paths']));
});

test('THM-3: a search and replace killed mid-way never replaces twice on resume', function (): void {
    $site = make_site();
    $paths = [];
    foreach (['One', 'Two', 'Three'] as $title) {
        $path = $site['generator']->createPage($title, strtolower($title));
        $site['repository']->updateBlock($path, 'page-content', '<p>apple</p>');
        $paths[] = $path;
    }
    $jobs = jobs_for($site);
    $id = $jobs->start('search-replace', ['find' => 'apple', 'replace' => 'apple pie', 'text' => '1']);
    $jobs->run($id, 0.0); // backup
    $index = array_search($paths[1], (new WYSiteIWYG\SearchReplace($site['repository'], $site['generator']))->paths(), true);
    jobs_kill_at($jobs, 'search-replace', 'replace', (int) $index + 1, 'after');
    assert_same('failed', $jobs->run($id, INF)['status']);
    $progress = jobs_drain(jobs_for(wire_site($site['root'])), $id);
    assert_same('done', $progress['status'], $progress['error']);
    foreach ($paths as $path) {
        assert_same('<p>apple pie</p>', trim((string) $site['repository']->getBlock($path, 'page-content')['content']), $path);
    }
});

test('THM-3: the consistency check counts rewritten, excluded and differing pages', function (): void {
    $site = make_site();
    $paths = [];
    foreach (['One', 'Two', 'Three'] as $title) {
        $paths[] = $site['generator']->createPage($title, strtolower($title));
    }
    $site['repository']->updateMetadata($paths[2], ['exclude_template' => '1']);
    $tagPages = count(array_filter($site['repository']->listPages(), static fn(array $p): bool => ($p['generated'] ?? '') === 'tag-index'));
    $jobs = jobs_for($site);
    $id = $jobs->start('apply-theme', ['theme' => 'vivid-nocturne']);
    do {
        $progress = $jobs->run($id, 0.0);
    } while ($progress['step_name'] !== 'check');
    // Someone changes a page behind the job's back.
    file_put_contents($site['root'] . '/' . $paths[1], (string) file_get_contents($site['root'] . '/' . $paths[1]) . "<!-- hand edit -->\n");
    $progress = jobs_drain($jobs, $id);
    $report = $progress['report'];
    assert_same(2 + $tagPages, $report['rewritten'], 'pages rewritten (tag pages are rewritten too)');
    assert_same(1, $report['excluded']);
    assert_same(1, $report['differ']);
    assert_same([$paths[1]], $report['differ_paths']);
    assert_contains('excluded by their own setting, 1 differ', implode("\n", $progress['messages']));
});
