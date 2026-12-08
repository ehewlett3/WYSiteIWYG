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
        case 'import':
            $url = $args[1] ?? '';
            if ($url === '') {
                fwrite(STDERR, "Usage: php edit/cli.php import <url> [--api] [--overwrite] [--keep-scripts] [--max-pages=0]\n"
                    . "  Default: an exact mirror (every page, archive and feed at its old address; WordPress sites also get\n"
                    . "  their posts, dates and categories as editing markers). --api rebuilds a WordPress site in a WYSite theme.\n");
                exit(1);
            }
            $useApi = $flag('api') !== null;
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
                $job = $app->jobs()->create('adopt', 'CLI Adopt', [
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
            echo "Pass --apply to adopt pages (with optional --in-place or --derive-theme=\"Name\" or --theme=editorial).\n";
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
            $pub = $app->pages()->publishDueDrafts();
            $ran = $app->plugins()->runDueSchedules();
            echo 'Cron complete: ' . count($pub) . ' scheduled draft(s) published, ' . count($ran) . " plugin task(s) run.\n";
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
            $sub = $args[1] ?? 'check';
            if ($sub === 'apply') {
                $file = $flag('file');
                if ($file !== null) {
                    $r = $app->updater()->applyZip($file);
                    echo "Applied local update: {$r['replaced']} file(s) replaced (backup {$r['backup_id']}).\n";
                } else {
                    $latest = $app->updater()->checkLatest();
                    $tmp = sys_get_temp_dir() . '/wysite-update-' . bin2hex(random_bytes(4)) . '.zip';
                    $dl = $app->http()->downloadToFile($latest['zip_url'], $tmp, 60);
                    if (!$dl['ok']) {
                        throw new RuntimeException('Failed to download update zip: ' . $dl['error']);
                    }
                    $r = $app->updater()->applyZip($tmp, $latest['sha256']);
                    @unlink($tmp);
                    echo "Updated to build {$latest['build']}: {$r['replaced']} file(s) replaced.\n";
                }
            } elseif ($sub === 'rollback') {
                $n = $app->updater()->rollback();
                echo "Rolled back {$n} file(s).\n";
            } else {
                $inst = $app->updater()->installedInfo();
                echo 'Installed: ' . ($inst['version'] ?? '2.0.0') . ' (' . ($inst['build'] ?? 'dev') . ")\n";
            }
            break;

        default:
            echo <<<'HELP'
WYSite 2.0 CLI

Commands:
  import <url> [--api|--crawl] [--overwrite] [--keep-scripts] [--max-pages=0]
  adopt [--apply] [--in-place | --derive-theme="Name" | --theme=<id>] [--clean]
  rebuild
  publish-due
  cron
  rescan [--apply]
  fix remove-comment-forms | remove-search-forms | replace-search-forms --param=<domain> | retarget-forms --param=<url>
  dedupe [--apply]
  job list | job run <id>
  plugins list | enable <id> | disable <id>
  update [check | apply [--file=wysite.zip] | rollback]

HELP;
            break;
    }
} catch (\Throwable $e) {
    fwrite(STDERR, 'Error: ' . $e->getMessage() . "\n");
    exit(1);
}
