<?php
declare(strict_types=1);

namespace WYSite\Jobs;

use WYSite\App;

/**
 * Registers all built-in resumable job handlers onto the unified JobRunner:
 * crawl, wp-api, wxr, adopt, apply-theme, convert-folders, rebuild-all, ai-theme, search-replace, security-rescan.
 */
final class CoreJobs
{
    public static function registerAll(JobRunner $runner, App $app): void
    {
        // 1. Unlimited full-site HTML mirror / crawler
        $runner->registerHandler('crawl', static function (array $job, float $deadline) use ($app): array {
            $job = $app->crawler()->tick($job, $deadline);
            if (($job['status'] ?? '') === 'completed') {
                // Publish recorded WordPress ?p= / ?page_id= permalinks as 301s in the root .htaccess
                // (RootHtaccess probes the site afterwards and rolls back on HTTP 500).
                $redirects = $app->crawler()->queryRedirects();
                if ($redirects !== []) {
                    $probe = $app->absoluteSiteUrl();
                    $ok = $app->rootHtaccess()->syncQueryRedirects($redirects, $probe !== '' ? $probe . '/' : null);
                    $job = JobRunner::appendLog($job, $ok
                        ? 'Published ' . count($redirects) . ' old ?p= / ?page_id= link(s) as 301 redirects in .htaccess.'
                        : 'Could not write the ?p= redirects to .htaccess (rolled back); they are kept in storage.');
                }
                // The crawler writes canonical-mismatch stubs straight to disk (no page hooks), so publish
                // them, and any other moved pages, as 301s now.
                $job = JobRunner::appendLog($job, $app->movedPages()->sync()
                    ? 'Synced moved-page 301 redirects in .htaccess.'
                    : 'Could not write the moved-page 301s to .htaccess (rolled back); the meta-refresh stubs still work.');
            }
            return $job;
        });

        // 2. WordPress REST API importer
        $runner->registerHandler('wp-api', static fn(array $job, float $deadline): array => $app->wpApiImporter()->tick($job, $deadline));

        // 3. WordPress WXR XML export importer
        $runner->registerHandler('wxr', static fn(array $job, float $deadline): array => $app->wxrImporter()->tick($job, $deadline));

        // 4. Optional page adoption (into theme OR in place)
        $runner->registerHandler('adopt', static fn(array $job, float $deadline): array => $app->adoption()->tickAdoptJob($job, $deadline));

        // 5. Resumable theme apply (safe on sites with 1,000+ pages!)
        $runner->registerHandler('apply-theme', static function (array $job, float $deadline) use ($app): array {
            $themeId = (string) ($job['params']['theme_id'] ?? '');
            $st = $job['state'];
            if (empty($st['initialized'])) {
                $app->themes()->getTheme($themeId);
                $backupId = $app->backups()->create('apply-theme-' . $themeId);
                $app->themes()->publishScaffold($themeId);
                $adopted = array_column($app->pageIndex()->adoptedPages(true, false), 'key');
                $st = [
                    'initialized' => true,
                    'backup_id' => $backupId,
                    'pages' => $adopted,
                    'cursor' => 0,
                    'updated' => 0,
                ];
                $job = JobRunner::appendLog($job, 'Backup ' . $backupId . ' created; published theme scaffold for "' . $themeId . '".');
            }

            $job['phase'] = 'Re-rendering adopted pages…';
            $list = (array) $st['pages'];
            $total = count($list);

            $app->fs()->withoutRevisions(static function () use ($app, &$st, $list, $total, $deadline): void {
                while ($st['cursor'] < $total && microtime(true) < $deadline) {
                    $key = (string) $list[$st['cursor']];
                    $st['cursor']++;
                    try {
                        $page = $app->pages()->readPage($key);
                        $rendered = $app->pages()->renderExistingPageFromTemplate($page, $page['meta'], $page['kind'], $page['tags']);
                        $app->fs()->writeSitePage((string) $page['abs_path'], $rendered);
                        $st['updated']++;
                    } catch (\Throwable) {
                        continue;
                    }
                }
            });

            $job['state'] = $st;
            $job['processed'] = (int) $st['cursor'];
            $job['total'] = max(1, $total);

            if ($st['cursor'] >= $total) {
                $app->settings()->stateSave(['theme' => $themeId]);
                $app->blog()->rebuildAll();
                $app->plugins()->emit('theme.applied', ['theme' => $themeId]);
                $job['status'] = 'completed';
                $job['phase'] = 'Completed';
                $job['stats'] = ['theme' => $themeId, 'updated' => $st['updated'], 'backup_id' => $st['backup_id']];
                $job['summary'] = sprintf('Applied theme "%s" to %d adopted page(s) (standalone pages left untouched). Backup: %s.', $themeId, $st['updated'], $st['backup_id']);
                $job = JobRunner::appendLog($job, $job['summary']);
            }
            return $job;
        });

        // 5b. Resumable "Convert to folder URLs" (about.html -> about/index.html, old URL left as a redirect stub)
        $runner->registerHandler('convert-folders', static function (array $job, float $deadline) use ($app): array {
            $st = $job['state'];
            if (empty($st['initialized'])) {
                $backupId = $app->backups()->create('convert-folder-urls');
                $st = [
                    'initialized' => true,
                    'backup_id' => $backupId,
                    'pages' => $app->pages()->flatPagesToConvert(),
                    'cursor' => 0,
                    'moved' => 0,
                    'skipped' => 0,
                    'links' => [],
                    'details' => [],
                ];
                $job = JobRunner::appendLog($job, 'Backup ' . $backupId . ' created.');
            }

            $job['phase'] = 'Moving pages into folders…';
            $list = (array) $st['pages'];
            $total = count($list);

            // The backup covers undo, so skip per-page revisions; the 301 block is synced once at the end.
            // Always move at least one page per tick so a very short deadline still makes progress.
            $app->movedPages()->batch(static function () use ($app, &$st, $list, $total, $deadline): void {
                $app->fs()->withoutRevisions(static function () use ($app, &$st, $list, $total, $deadline): void {
                    $done = 0;
                    while ($st['cursor'] < $total && ($done === 0 || microtime(true) < $deadline)) {
                        $res = $app->pages()->convertFlatPage((string) $list[$st['cursor']]);
                        $st['cursor']++;
                        $done++;
                        if ($res['moved']) {
                            $st['moved']++;
                            $st['links'][$res['old_url']] = $res['new_url'];
                        } else {
                            $st['skipped']++;
                        }
                        if (count($st['details']) < 200) {
                            $st['details'][] = $res['detail'];
                        }
                    }
                });
            }, false);

            $job['state'] = $st;
            $job['processed'] = (int) $st['cursor'];
            $job['total'] = max(1, $total);

            if ($st['cursor'] >= $total) {
                $job['phase'] = 'Updating menu, blog and redirects…';
                $app->pages()->finishFolderConversion((array) $st['links']);
                $synced = $app->movedPages()->sync();
                $job['status'] = 'completed';
                $job['phase'] = 'Completed';
                $job['stats'] = ['moved' => $st['moved'], 'skipped' => $st['skipped'], 'backup_id' => $st['backup_id']];
                $job['summary'] = sprintf(
                    'Converted %d flat page(s) to folder URLs (%d skipped). Old URLs redirect%s. Backup: %s.',
                    $st['moved'],
                    $st['skipped'],
                    $synced ? ' with 301s' : ' via meta-refresh stubs',
                    $st['backup_id']
                );
                $job = JobRunner::appendLog($job, $job['summary']);
            }
            return $job;
        });

        // 6. Rebuild all adopted pages + blog/feeds/sitemap
        $runner->registerHandler('rebuild-all', static function (array $job, float $deadline) use ($app): array {
            $backupId = $app->backups()->create('rebuild-all');
            $count = $app->pages()->rebuildAdoptedPages();
            $app->plugins()->emit('pages.rebuilt', ['count' => $count]);
            $job['status'] = 'completed';
            $job['phase'] = 'Completed';
            $job['processed'] = $count;
            $job['total'] = max(1, $count);
            $job['summary'] = sprintf('Rebuilt %d adopted page(s), blog archives, RSS feeds, and sitemap. Backup: %s.', $count, $backupId);
            return JobRunner::appendLog($job, $job['summary']);
        });

        // 7. AI Theme Designer / Reviser
        $runner->registerHandler('ai-theme', static fn(array $job, float $deadline): array => $app->ai()->tickThemeJob($job, $deadline));

        // 8. Search & Replace
        $runner->registerHandler('search-replace', static function (array $job, float $deadline) use ($app): array {
            $res = $app->searchReplace()->run(array_merge($job['params'], ['apply' => true]));
            $job['status'] = 'completed';
            $job['phase'] = 'Completed';
            $job['processed'] = $res['pages_affected'];
            $job['total'] = max(1, $res['pages_affected']);
            $job['stats'] = $res;
            $job['summary'] = sprintf('Replaced %d occurrence(s) across %d page(s). Backup: %s.', $res['total_matches'], $res['pages_affected'], $res['backup_id']);
            return JobRunner::appendLog($job, $job['summary']);
        });

        // 9. Security Re-scan
        $runner->registerHandler('security-rescan', static function (array $job, float $deadline) use ($app): array {
            $res = $app->securityRescan()->run(!empty($job['params']['apply']), $app->plugins()->enabledIds());
            $job['status'] = 'completed';
            $job['phase'] = 'Completed';
            $job['processed'] = $res['scanned'];
            $job['total'] = max(1, $res['scanned']);
            $job['stats'] = $res;
            $job['summary'] = sprintf('Scanned %d target(s): %d finding(s), %d fixed.', $res['scanned'], count($res['findings']), $res['fixed']);
            return JobRunner::appendLog($job, $job['summary']);
        });
    }
}
