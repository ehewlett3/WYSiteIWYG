#!/usr/bin/env php
<?php
declare(strict_types=1);

require __DIR__ . '/src/php-version.php'; // explains an old PHP instead of a blank 500

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("CLI only.\n");
}

require_once __DIR__ . '/bootstrap.php';

use WYSite\App;

$app = new App(dirname(__DIR__), __DIR__, '/edit', '');
$args = array_slice($argv, 1);
$cmd = $args[0] ?? 'help';

/** Every value of a repeatable --name=value flag. @return list<string> */
$flags = static function (string $name) use ($args): array {
    $out = [];
    foreach ($args as $a) {
        if (str_starts_with($a, '--' . $name . '=')) {
            $out[] = substr($a, strlen($name) + 3);
        }
    }
    return $out;
};

$flag = static function (string $name, ?string $default = null) use ($args): ?string {
    foreach ($args as $a) {
        if ($a === '--' . $name) {
            return '1';
        }
        if (str_starts_with($a, '--' . $name . '=')) {
            return substr($a, strlen($name) + 3);
        }
    }
    return $default;
};

try {
    switch ($cmd) {
        case 'import-done':
            $retirement = $app->importRetirement();
            if ($retirement->isRetired()) {
                echo 'Import was already marked as used on ' . $retirement->retiredDate() . ' (' . $retirement->retiredHow() . ").\n";
                break;
            }
            $retirement->markDone('marked done from the CLI');
            $app->audit()->record('cli', 'import-mark-done', 'import');
            echo "Import is marked as done: it moves under Tools and asks for confirmation before running again.\n";
            break;

        case 'upgrade':
            $res = $app->runUpgrades(true);
            if ($res === null || $res['already']) {
                echo "Nothing to upgrade.\n";
            } else {
                printf("Footer is now a shared block: %d template(s), %d page(s) marked, %d re-rendered, %d locked page(s) skipped. Backup: %s\n",
                    $res['templates'], $res['pages'], $res['rerendered'], $res['locked'], $res['backup_id']);
            }
            break;

        case 'locks':
            $rules = $app->pageLocks()->rules();
            if ($rules === []) {
                echo "No locks.\n";
                break;
            }
            $keys = array_values(array_map(static fn(array $p): string => (string) $p['key'], $app->pageIndex()->all(false)));
            foreach ($rules as $r) {
                $cov = $app->pageLocks()->coverage($r['path'], $keys);
                printf("%-7s %-40s %4d page(s)%s\n", $r['level'], $r['path'] === '' ? '(whole site)' : $r['path'], $cov['governed'], $r['note'] !== '' ? '  ' . $r['note'] : '');
            }
            break;

        case 'lock':
            $path = $args[1] ?? null;
            $level = $args[2] ?? null;
            if ($path === null || $level === null) {
                fwrite(STDERR, "Usage: php edit/cli.php lock <path> layout|full|none [--note=…]   (path: \"\" or / for the whole site, folder/ or page.html)\n");
                exit(1);
            }
            $locks = $app->pageLocks();
            $norm = \WYSite\Security\PageLocks::normalizePath($path);
            $strength = ['none' => 0, 'layout' => 1, 'full' => 2];
            $probe = $norm === '' ? '.site-probe.html' : (str_ends_with($norm, '/') ? $norm . '.probe.html' : $norm);
            $current = $locks->levelFor($probe);
            if (($strength[$level] ?? -1) < ($strength[$current] ?? 0) && $flag('confirm') === null) {
                fwrite(STDERR, 'This weakens the ' . $current . ' lock on ' . \WYSite\Security\PageLocks::describePath($norm) . '. '
                    . \WYSite\Controllers\LocksController::unlockEffect($current) . "\nRun again with --confirm to go ahead.\n");
                exit(1);
            }
            $rule = $locks->set($norm, $level, (string) $flag('note', ''), 'cli');
            $app->audit()->record('cli', 'lock-set', \WYSite\Security\PageLocks::describePath($norm), ['path' => $norm, 'level' => $level, 'previous' => $current]);
            echo 'Set a ' . $rule['level'] . ' rule for ' . \WYSite\Security\PageLocks::describePath($norm) . ".\n";
            break;

        case 'unlock':
            $path = $args[1] ?? null;
            if ($path === null) {
                fwrite(STDERR, "Usage: php edit/cli.php unlock <path> --confirm\n");
                exit(1);
            }
            $locks = $app->pageLocks();
            $norm = \WYSite\Security\PageLocks::normalizePath($path);
            $rule = $locks->ruleAt($norm);
            if ($rule === null) {
                fwrite(STDERR, 'There is no rule for ' . \WYSite\Security\PageLocks::describePath($norm) . ".\n");
                exit(1);
            }
            $warning = 'Removing the ' . $rule['level'] . ' lock on ' . \WYSite\Security\PageLocks::describePath($norm) . '. '
                . \WYSite\Controllers\LocksController::unlockEffect((string) $rule['level']);
            if ($flag('confirm') === null) {
                fwrite(STDERR, $warning . "\nRun again with --confirm to go ahead.\n");
                exit(1);
            }
            echo $warning . "\n";
            $locks->remove($norm);
            $app->audit()->record('cli', 'lock-remove', \WYSite\Security\PageLocks::describePath($norm), ['path' => $norm, 'level' => $rule['level']]);
            echo "Removed.\n";
            break;

        case 'import':
            $url = $args[1] ?? '';
            if ($url === '') {
                fwrite(STDERR, "Usage: php edit/cli.php import <url> [--api] [--overwrite] [--keep-scripts] [--max-pages=0]\n"
                    . "  Default: an exact mirror (every page, archive and feed at its old address; WordPress sites also get\n"
                    . "  their posts, dates and categories as editing markers). --api rebuilds a WordPress site in a WYSite theme.\n");
                exit(1);
            }
            $useApi = $flag('api') !== null;
            $retirement = $app->importRetirement();
            if ($retirement->isRetired()) {
                $warning = $retirement->warning($url, $useApi ? 'rebuild in a WYSite theme' : 'exact mirror', $flag('overwrite') !== null);
                if ($flag('confirm') === null) {
                    fwrite(STDERR, $warning . "\nRun again with --confirm to go ahead.\n");
                    exit(1);
                }
                echo $warning . "\n";
            }
            echo $useApi
                ? "Rebuilding the WordPress posts and pages in the active WYSite theme.\n"
                : "Mirroring the site exactly (WordPress is detected and read automatically).\n";
            $jobType = $useApi ? 'wp-api' : 'crawl';
            $job = $app->jobs()->create($jobType, 'CLI Import ' . $url, [
                'url' => $url,
                'overwrite' => $flag('overwrite') !== null,
                'keep_scripts' => $flag('keep-scripts') !== null,
                'max_pages' => (int) ($flag('max-pages', '0') ?? '0'),
            ], 'cli');
            $app->audit()->record('cli', 'import-start-' . $jobType, $url, ['job_id' => $job['id']] + ($retirement->isRetired() ? ['retired_override' => true] : []));
            echo "Started job {$job['id']} ({$jobType})…\n";
            $final = $app->jobs()->runToCompletion($job['id'], 20.0, static function (array $st): void {
                echo sprintf("\r[%3d%%] %s (%d/%d)   ", $st['percent'], $st['phase'], $st['processed'], $st['total']);
            });
            echo "\n" . ($final['summary'] ?: $final['error']) . "\n";
            exit($final['status'] === 'completed' ? 0 : 1);

        case 'adopt':
            echo "Analyzing standalone pages…\n";
            $map = $app->adoption()->analyzeStandalonePages();
            echo "Found {$map['pages_total']} standalone page(s) in " . count($map['clusters']) . " layout cluster(s).\n";
            if ($flag('apply') !== null) {
                $paths = $flags('path');
                $all = $flag('all') !== null;
                if ($paths === [] && !$all) {
                    fwrite(STDERR, "Choose what to adopt: --path=<page> (repeatable), or --all for every standalone page ({$map['pages_total']}).\n");
                    exit(1);
                }
                if (($all || count($paths) > 1) && $app->importRetirement()->isRetired() && $flag('confirm') === null) {
                    fwrite(STDERR, 'Bulk adoption was retired with Import (' . $app->importRetirement()->retiredDate() . "). Run again with --confirm to adopt several pages at once.\n");
                    exit(1);
                }
                $job = $app->jobs()->create('adopt', 'CLI Adopt', [
                    'paths' => $paths,
                    'all' => $all && $paths === [],
                    'mode' => $flag('in-place') !== null ? 'in_place' : 'theme',
                    'derive_theme_name' => (string) ($flag('derive-theme', '') ?? ''),
                    'theme_id' => (string) ($flag('theme', '') ?? ''),
                    'clean_markup' => $flag('clean') !== null,
                    'apply_identity' => true,
                ], 'cli');
                $final = $app->jobs()->runToCompletion($job['id'], 20.0);
                echo ($final['summary'] ?: $final['error']) . "\n";
                exit($final['status'] === 'completed' ? 0 : 1);
            }
            echo "Pass --apply with --path=<page> (repeatable) or --all to adopt pages (with optional --in-place or --derive-theme=\"Name\" or --theme=editorial).\n";
            break;

        case 'rebuild':
            $n = $app->pages()->rebuildAdoptedPages();
            echo "Rebuilt {$n} adopted page(s), blog indexes, RSS feeds, and sitemap.\n";
            break;

        case 'publish-due':
            $pub = $app->pages()->publishDueDrafts();
            echo 'Published ' . count($pub) . " scheduled draft(s).\n";
            break;

        case 'cron':
            $res = $app->ticker()->run('cron', true);
            if ($res === null) {
                echo "Scheduled work is already running (a page view or the dashboard started it).\n";
                break;
            }
            echo 'Cron complete: ' . count($res['drafts']) . ' scheduled draft(s) published, ' . count($res['tasks']) . " plugin task(s) run.\n";
            break;

        case 'rescan':
            $apply = $flag('apply') !== null;
            $res = $app->securityRescan()->run($apply, $app->plugins()->enabledIds());
            echo "Scanned {$res['scanned']} target(s): " . count($res['findings']) . " finding(s), {$res['fixed']} fixed.\n";
            break;

        case 'fix':
            $fix = $args[1] ?? '';
            if (!in_array($fix, \WYSite\Tools\SiteReport::FIXES, true)) {
                fwrite(STDERR, "Usage: php edit/cli.php fix <remove-comment-forms | remove-search-forms | replace-search-forms --param=example.org | retarget-forms --param=https://…>\n"
                    . "  The Site Health quick fixes for forms a static site can't serve, on every page (a backup is taken first).\n");
                exit(1);
            }
            $res = $app->siteReport()->applyFix($fix, (string) ($flag('param', '') ?? ''));
            $app->audit()->record('cli', 'report-fix', $fix, ['fixed' => $res['fixed'], 'pages' => $res['pages'], 'backup_id' => $res['backup_id']]);
            echo \WYSite\Tools\SiteReport::fixSummary($fix, $res) . "\n";
            break;

        case 'dedupe':
            if ($flag('apply') !== null) {
                $res = $app->media()->deduplicate();
                echo "Deduplicated {$res['groups']} group(s): trashed {$res['files_trashed']} duplicate file(s) (" . round($res['bytes_reclaimed'] / 1048576, 2) . " MB), updated {$res['pages_updated']} page(s).\n";
            } else {
                $groups = $app->media()->findDuplicates();
                echo 'Found ' . count($groups) . " duplicate asset group(s). Pass --apply to deduplicate.\n";
            }
            break;

        case 'job':
            $sub = $args[1] ?? 'list';
            if ($sub === 'run' && !empty($args[2])) {
                $final = $app->jobs()->runToCompletion($args[2], 20.0, static function (array $st): void {
                    echo sprintf("\r[%3d%%] %s   ", $st['percent'], $st['phase']);
                });
                echo "\n" . ($final['summary'] ?: $final['error']) . "\n";
                exit($final['status'] === 'completed' ? 0 : 1);
            }
            foreach ($app->jobs()->listRecent(20) as $j) {
                echo sprintf("%s  %-14s %-10s %3d%%  %s\n", $j['id'], $j['type'], $j['status'], $j['percent'], $j['label']);
            }
            break;

        case 'plugins':
            $sub = $args[1] ?? 'list';
            if ($sub === 'enable' && !empty($args[2])) {
                $app->plugins()->enable($args[2]);
                echo "Enabled plugin {$args[2]}.\n";
            } elseif ($sub === 'disable' && !empty($args[2])) {
                $app->plugins()->disable($args[2]);
                echo "Disabled plugin {$args[2]}.\n";
            } else {
                foreach ($app->plugins()->listAll() as $p) {
                    echo sprintf("%-18s %-10s v%-8s %s\n", $p['id'], $p['status'], $p['version'], $p['name']);
                }
            }
            break;

        case 'update':
            // The same checks as Settings → System → Updates, which this mirrors.
            $sub = $args[1] ?? 'check';
            $updater = $app->updater();
            if ($sub === 'apply') {
                $file = $flag('file');
                if ($file !== null) {
                    $r = $updater->applyZip($file);
                    $app->audit()->record('cli', 'settings-update-apply', 'local zip', ['replaced' => $r['replaced'], 'backup_id' => $r['backup_id']]);
                    echo "Applied local update: {$r['replaced']} file(s) replaced (backup {$r['backup_id']}).\n";
                } else {
                    if ($updater->isGitCheckout()) {
                        throw new RuntimeException('This is a Git checkout; update with git pull instead.');
                    }
                    $latest = $updater->checkLatest();
                    // Refuse before downloading; applyZip() re-checks against the zip's own manifest.
                    $updater->assertCompatibleVersion((string) ($latest['version'] ?? ''));
                    if (!$latest['update_available']) {
                        echo 'Already up to date (build ' . $latest['build'] . ").\n";
                        break;
                    }
                    $tmp = $app->storageDir() . '/update-' . bin2hex(random_bytes(6)) . '.zip';
                    try {
                        $dl = $app->http()->downloadToFile((string) $latest['zip_url'], $tmp, 60);
                        if (!$dl['ok']) {
                            throw new RuntimeException('Could not download the update (' . $dl['error'] . ').');
                        }
                        $r = $updater->applyZip($tmp, (string) $latest['sha256']);
                    } finally {
                        @unlink($tmp);
                    }
                    $app->audit()->record('cli', 'settings-update-apply', (string) $latest['build'], [
                        'version' => $latest['version'] ?? '',
                        'replaced' => $r['replaced'],
                        'backup_id' => $r['backup_id'],
                    ]);
                    echo "Updated to build {$latest['build']}: {$r['replaced']} file(s) replaced (backup {$r['backup_id']}).\n";
                }
            } elseif ($sub === 'rollback') {
                $n = $updater->rollback();
                $app->audit()->record('cli', 'settings-update-rollback', 'update', ['files' => $n]);
                echo "Rolled back {$n} file(s).\n";
            } elseif ($sub === 'check') {
                $inst = $updater->installedInfo();
                echo 'Installed: ' . ($inst['version'] ?? '2.0.0') . ' (build ' . ($inst['build'] ?? 'dev') . ")\n";
                $src = $updater->source();
                $latest = $updater->checkLatest();
                echo 'Latest:    ' . ($latest['version'] ?? '?') . ' (build ' . $latest['build']
                    . (!empty($latest['date']) ? ', ' . $latest['date'] : '') . ') on ' . $src['repository'] . ' ' . $src['branch'] . "\n";
                if (!$latest['compatible']) {
                    echo "It is a different major version and cannot be installed over this site.\n";
                } elseif ($latest['update_available']) {
                    echo $updater->isGitCheckout()
                        ? "An update is available. This is a Git checkout: update with git pull.\n"
                        : "An update is available: php edit/cli.php update apply\n";
                } else {
                    echo "Up to date.\n";
                }
            } else {
                fwrite(STDERR, "Usage: php edit/cli.php update [check | apply [--file=wysite.zip] | rollback]\n");
                exit(1);
            }
            break;

        case 'two-step-reset':
            $who = strtolower(trim($args[1] ?? ''));
            if ($who === '') {
                fwrite(STDERR, "Usage: php edit/cli.php two-step-reset <username>\n");
                exit(1);
            }
            $app->auth()->resetTwoStep($who);
            $app->audit()->record('cli', 'two-step-reset', $who);
            echo "Authenticator codes, recovery codes and passkeys are removed for {$who}, who is signed out everywhere\nand can sign in with the password alone.\n";
            break;

        default:
            echo <<<'HELP'
WYSite 2.0 CLI

Commands:
  import <url> [--api|--crawl] [--overwrite] [--keep-scripts] [--max-pages=0] [--confirm (once Import was used)]
  import-done (mark the import as used: it moves under Tools, behind a confirmation)
  adopt [--apply (--path=<page> ... | --all)] [--in-place | --derive-theme="Name" | --theme=<id>] [--clean]
  upgrade (one-time content upgrades, e.g. footer → shared block)
  locks | lock <path> layout|full|none [--note=…] [--confirm] | unlock <path> --confirm
  rebuild
  publish-due
  cron
  rescan [--apply]
  fix remove-comment-forms | remove-search-forms | replace-search-forms --param=<domain> | retarget-forms --param=<url>
  dedupe [--apply]
  job list | job run <id>
  plugins list | enable <id> | disable <id>
  two-step-reset <username> (lost phone: back to signing in with the password alone)
  update [check | apply [--file=wysite.zip] | rollback]

HELP;
            break;
    }
} catch (\Throwable $e) {
    fwrite(STDERR, 'Error: ' . $e->getMessage() . "\n");
    exit(1);
}
