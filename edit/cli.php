<?php
declare(strict_types=1);

/**
 * UX-8: WYSiteIWYG from the command line, without web request time limits.
 *
 *   php edit/cli.php import <url> [--max-pages=500] [--overwrite] [--keep-scripts]
 *   php edit/cli.php migrate <url> [--theme=keep|<id>] [--api|--crawl]
 *                                            import, analyse, theme and convert in one go
 *   php edit/cli.php analyze                 analyse imported pages (Import map)
 *   php edit/cli.php publish-due             publish scheduled drafts (for cron)
 *   php edit/cli.php rescan [--apply]        security re-scan of saved content
 *   php edit/cli.php dedupe [--apply]        merge duplicate imported files
 *   php edit/cli.php rebuild                 re-render every page
 *   php edit/cli.php plugins list            installed plugins and their status
 *   php edit/cli.php plugins enable <id>     enable a plugin (disable <id> to turn it off)
 *   php edit/cli.php cron                    run due plugin schedules and scheduled drafts
 *   php edit/cli.php job list                bulk jobs (apply, convert, …) and their state
 *   php edit/cli.php job run <id>            run or resume a job to the end
 *   php edit/cli.php update                  check GitHub for a newer release
 *   php edit/cli.php update apply [--file=<zip>]   install it (or a release zip on disk)
 *   php edit/cli.php update rollback [<backup>]    undo the last (or the named) update
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require __DIR__ . '/src/php-version.php'; // explains an old PHP instead of failing part-way

$app = require __DIR__ . '/bootstrap.php';
$args = array_slice($argv, 1);
$command = (string) array_shift($args);
$options = [];
$positional = [];
foreach ($args as $arg) {
    if (preg_match('/^--([a-z-]+)(?:=(.*))?$/', $arg, $m) === 1) {
        $options[$m[1]] = $m[2] ?? true;
    } else {
        $positional[] = $arg;
    }
}
$out = static function (string $line): void {
    fwrite(STDOUT, $line . PHP_EOL);
};

try {
    switch ($command) {
        case 'import':
            $url = (string) ($positional[0] ?? '');
            if ($url === '') {
                throw new RuntimeException('Usage: php edit/cli.php import <url> [--max-pages=500] [--overwrite] [--keep-scripts]');
            }
            $app['backups']->create('site-import');
            $importer = $app['externalImporter'];
            $result = $importer->importSite($url, (int) ($options['max-pages'] ?? 500), !empty($options['overwrite']), static function (array $event) use ($out): void {
                if (in_array($event['type'] ?? '', ['page_saved', 'page_failed', 'page_duplicate', 'resource_saved'], true)) {
                    $out(str_pad((string) $event['type'], 16) . ' ' . ($event['path'] ?? $event['url'] ?? '') . (isset($event['message']) ? ' — ' . $event['message'] : ''));
                }
            }, isset($options['keep-scripts']) ? true : null);
            $app['generator']->writeMigrationRedirects($importer->queryRedirects());
            $out(sprintf('Saved %d page(s)%s, %d asset(s); %d failed, %d duplicate(s) folded, %d left after the page limit.',
                count($result['saved']), !empty($result['staged']) ? ' to staging (review them in Manager → Import map)' : '',
                count($result['assets_saved']), count($result['failed']), count($result['duplicates']), count($result['limit_skipped'])));
            break;

        case 'migrate':
            require_once __DIR__ . '/src/WordPressApiImporter.php';
            require_once __DIR__ . '/src/Migrate.php';
            exit(WYSiteIWYG\Migrate::run($app, (string) ($positional[0] ?? ''), $options, $out));

        case 'analyze':
            $map = (new WYSiteIWYG\ImportMap($app['rootPath'], $app['editPath'], $app['repository'], $app['generator'], $app['externalImporter']))->analyze();
            foreach ($map['clusters'] as $cluster) {
                $out(strtoupper((string) $cluster['id']) . ' ' . $cluster['kind'] . ' (' . count($cluster['pages']) . ' pages)');
                foreach ($cluster['roles'] as $role => $info) {
                    $out('  ' . str_pad((string) $role, 20) . ' ' . $info['selector'] . '  ' . round(100 * (float) ($info['confidence'] ?? 0)) . '%');
                }
            }
            break;

        case 'publish-due':
            $published = $app['generator']->publishDueDrafts();
            $out('Published ' . count($published) . ' scheduled draft(s).' . ($published !== [] ? ' ' . implode(', ', $published) : ''));
            break;

        case 'rescan':
            $apply = !empty($options['apply']);
            if ($apply) {
                $app['backups']->create('rescan');
            }
            $report = $app['rescan']->run($app['externalImporter']->importedFiles(), $apply);
            foreach ($report['blocks'] as $row) {
                $out($row['path'] . ' [' . $row['block'] . ']: ' . implode(', ', $row['removed']));
            }
            foreach (array_merge($report['files'], $report['templates']) as $row) {
                $out($row['path'] . ': ' . implode(', ', $row['removed']));
            }
            if ($apply) {
                $app['generator']->rebuildAllPages();
            }
            $out(WYSiteIWYG\SecurityRescan::count($report) . ' item(s) ' . ($apply ? 'cleaned.' : 'need cleaning (run with --apply).'));
            break;

        case 'dedupe':
            $scan = $app['dedupe']->scan();
            $count = array_sum(array_map(static fn(array $g): int => count($g['duplicates']), $scan['groups']));
            $out($count . ' duplicate file(s), ' . count($scan['pages']) . ' duplicate page(s), ' . round($scan['reclaimable'] / 1048576, 1) . ' MB reclaimable.');
            if (!empty($options['apply'])) {
                $app['backups']->create('dedupe');
                $done = $app['dedupe']->apply($scan);
                $out('Moved ' . $done['files_moved'] . ' file(s) to trash ' . $done['trash'] . ', updated ' . $done['files_rewritten'] . ' file(s), redirected ' . $done['pages_redirected'] . ' page(s).');
            }
            break;

        case 'rebuild':
            $out('Rebuilt ' . $app['generator']->rebuildAllPages() . ' page(s).');
            break;

        case 'plugins':
            $sub = (string) ($positional[0] ?? 'list');
            $id = (string) ($positional[1] ?? '');
            if ($sub === 'list') {
                $list = $app['plugins']->plugins();
                foreach ($list as $plugin) {
                    $out(str_pad($plugin['id'], 20) . ' ' . str_pad($plugin['version'], 10) . ' ' . str_pad($plugin['status'], 13) . ' ' . $plugin['name'] . ($plugin['error'] !== '' ? ' — ' . $plugin['error'] : ''));
                }
                $out(count($list) . ' plugin(s) in ' . WYSiteIWYG\Filesystem::displayPath($app['plugins']->pluginsDir()) . '.');
            } elseif (in_array($sub, ['enable', 'disable'], true) && $id !== '') {
                $app['plugins']->{$sub}($id);
                $out(($sub === 'enable' ? 'Enabled ' : 'Disabled ') . $id . '.');
            } else {
                throw new RuntimeException('Usage: php edit/cli.php plugins list|enable <id>|disable <id>');
            }
            break;

        case 'cron':
            $published = $app['generator']->publishDueDrafts();
            $ran = $app['plugins']->runDueSchedules();
            $out('Published ' . count($published) . ' scheduled draft(s); ran ' . count($ran) . ' plugin task(s).' . ($ran !== [] ? ' ' . implode(', ', $ran) : ''));
            break;

        // THM-3: resumable bulk jobs.
        case 'job':
            $jobs = WYSiteIWYG\Jobs::forApp($app);
            $sub = (string) ($positional[0] ?? '');
            if ($sub === 'list') {
                foreach ($jobs->all() as $job) {
                    $out(sprintf('%s  %-11s %3d%%  %s — %s%s', $job['id'], $job['status'], $job['percent'], $job['label'], $job['step_label'], $job['error'] !== '' ? ' (' . $job['error'] . ')' : ''));
                }
                break;
            }
            if ($sub !== 'run' || ($id = (string) ($positional[1] ?? '')) === '') {
                throw new RuntimeException('Usage: php edit/cli.php job list | job run <id>');
            }
            do {
                $progress = $jobs->run($id);
                if (!empty($progress['busy'])) {
                    throw new RuntimeException('That job is running in another request.');
                }
                $out(sprintf('%3d%%  %s%s', $progress['percent'], $progress['step_label'], $progress['total'] > 0 ? ' (' . $progress['done'] . '/' . $progress['total'] . ')' : ''));
            } while (!in_array($progress['status'], WYSiteIWYG\Jobs::FINISHED, true));
            foreach ($progress['messages'] as $line) {
                $out($line);
            }
            $out('Job ' . $progress['status'] . '.');
            if ($progress['status'] !== 'done') {
                exit(1);
            }
            break;

        case 'update':
            require_once __DIR__ . '/src/Updater.php';
            $updater = WYSiteIWYG\Updater::forApp($app);
            $sub = (string) ($positional[0] ?? 'check');
            if ($sub === 'check') {
                $installed = $updater->installed();
                $out('Installed: ' . ($installed !== null ? 'build ' . $installed['build'] . ' (' . $installed['date'] . ')' : 'no release.json (installed from Git or by hand)'));
                foreach ($updater->blockers() as $problem) {
                    $out('Cannot update here: ' . $problem);
                }
                $latest = $updater->check();
                $out('Latest:    build ' . $latest['build'] . ' (' . $latest['date'] . ') from ' . $updater->repository() . ' ' . $updater->branch());
                $out($latest['update_available'] ? 'An update is available: php edit/cli.php update apply' : 'Up to date.');
                break;
            }
            if ($sub === 'apply') {
                $file = isset($options['file']) && is_string($options['file']) ? $options['file'] : null;
                if ($file !== null && !is_file($file)) {
                    throw new RuntimeException('No such file: ' . $file);
                }
                $report = $updater->apply($file);
                $out(WYSiteIWYG\Updater::summary($report));
                foreach ($report['notes'] as $note) {
                    $out('Note: ' . $note);
                }
                foreach ($report['kept'] as $path) {
                    $out('Kept (changed on this site): ' . $path);
                }
                foreach ($report['replaced_changes'] as $path) {
                    $out('Replaced a local change:     ' . $path);
                }
                if ($report['backup'] !== '') {
                    $out('Backup: edit/storage/updates/backups/' . $report['backup']);
                }
                break;
            }
            if ($sub === 'rollback') {
                $out(WYSiteIWYG\Updater::summary($updater->rollback(isset($positional[1]) ? (string) $positional[1] : null)));
                break;
            }
            throw new RuntimeException('Usage: php edit/cli.php update [check] | update apply [--file=<zip>] | update rollback [<backup>]');

        default:
            $out((string) preg_replace('/^.*?\/\*\*\n|\*\/.*$/s', '', (string) file_get_contents(__FILE__, false, null, 0, 2400)));
            exit($command === '' || $command === 'help' ? 0 : 1);
    }
} catch (Throwable $error) {
    fwrite(STDERR, 'Error: ' . $error->getMessage() . PHP_EOL);
    exit(1);
}
