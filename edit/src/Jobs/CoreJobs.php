<?php
declare(strict_types=1);

namespace WYSite\Jobs;

use WYSite\App;
use WYSite\Import\WordPressMirror;

/**
 * Registers all built-in resumable job handlers onto the unified JobRunner:
 * crawl, wp-api, wxr, adopt, apply-theme, convert-folders, rebuild-all, ai-theme, search-replace, security-rescan.
 */
final class CoreJobs
{
    /** Failed page keys kept in job state / log: enough to diagnose, small enough to stay cheap. */
    private const MAX_FAILED_KEPT = 50;

    /**
     * After an import: the importers write redirect stubs straight to disk (no page hooks), so publish them,
     * and any other moved pages, as 301s, plus 301s from the old site's audio addresses to the mirrored files.
     *
     * @param array<string, mixed> $job
     * @return array<string, mixed>
     */
    private static function publishImportRedirects(App $app, array $job): array
    {
        if (is_file($app->paths()->rootPath() . '/feed/index.xml') && !$app->rootHtaccess()->writeDirectoryIndex(($p = $app->absoluteSiteUrl()) !== '' ? $p . '/' : null)) {
            $job = JobRunner::appendLog($job, 'Could not add the DirectoryIndex rule for /feed/ to .htaccess (rolled back).');
        }
        $job = JobRunner::appendLog($job, $app->movedPages()->sync()
            ? 'Synced moved-page 301 redirects in .htaccess.'
            : 'Could not write the moved-page 301s to .htaccess (rolled back); the meta-refresh stubs still work.');
        // Always in step with the asset index: rules left by an earlier import whose files the index no
        // longer knows (e.g. the site was re-imported from scratch) are removed.
        $legacy = $app->assetMirror()->legacyRedirects();
        $probe = $app->absoluteSiteUrl();
        $synced = $app->rootHtaccess()->syncLegacyMedia($legacy, $probe !== '' ? $probe . '/' : null);
        if (!$synced) {
            $job = JobRunner::appendLog($job, 'Could not write the old audio-address 301s to .htaccess (rolled back).');
        } elseif ($legacy !== []) {
            $job = JobRunner::appendLog($job, 'Published 301 redirects from ' . count($legacy) . ' old audio address(es) to the imported files.');
        }
        return $job;
    }

    /**
     * After mirroring a WordPress site: its name and tagline, its main menu as the shared menu (used by pages
     * adopted into a theme later; the mirrored pages keep their own), blog listings left as mirrored (the
     * WordPress archive pages are the listings: nothing generated over or beside them), and feeds served
     * from <folder>/index.xml.
     *
     * @param array<string, mixed> $job
     * @return array<string, mixed>
     */
    private static function finishWordPressMirror(App $app, array $job): array
    {
        $wp = (array) $job['state']['wp'];
        $app->settings()->applyDiscoveredIdentity([
            'site_name' => (string) ($wp['site_name'] ?? ''),
            'tagline' => (string) ($wp['tagline'] ?? ''),
        ]);
        if ($app->settings()->get('blog_listings', 'generated') !== 'mirror') {
            $app->settings()->save(['blog_listings' => 'mirror'], false);
        }
        $job = JobRunner::appendLog($job, 'Blog listings: the mirrored WordPress pages (home, page/2/, categories, months, authors) are kept as they are; WYSite generates none beside them (Settings → Site to change).');
        $app->settings()->stateSave(['has_migrated_wp' => true]);
        $job = $app->wpApiImporter()->importMenu($job, rtrim((string) ($job['params']['url'] ?? ''), '/'));
        if ((int) ($job['state']['feeds_saved'] ?? 0) > 0) {
            $probe = $app->absoluteSiteUrl();
            $job = JobRunner::appendLog($job, $app->rootHtaccess()->writeDirectoryIndex($probe !== '' ? $probe . '/' : null)
                ? 'Feeds are served from their old addresses (e.g. /feed/).'
                : 'Could not add the DirectoryIndex rule for feeds to .htaccess (rolled back).');
        }
        $res = $app->blog()->rebuildAll();
        foreach ($res['conflicts'] as $c) {
            $job = JobRunner::appendLog($job, $c);
        }
        return $job;
    }

    public static function registerAll(JobRunner $runner, App $app): void
    {
        // 1. Unlimited full-site HTML mirror / crawler
        $runner->registerHandler('crawl', static function (array $job, float $deadline) use ($app): array {
            $job = $app->crawler()->tick($job, $deadline);
            if (($job['status'] ?? '') === 'completed') {
                if (WordPressMirror::isActive((array) ($job['state']['wp'] ?? []))) {
                    $job = self::finishWordPressMirror($app, $job);
                }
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
                $job = self::publishImportRedirects($app, $job);
            }
            return $job;
        });

        // 2. WordPress REST API importer
        $runner->registerHandler('wp-api', static function (array $job, float $deadline) use ($app): array {
            $job = $app->wpApiImporter()->tick($job, $deadline);
            return ($job['status'] ?? '') === 'completed' ? self::publishImportRedirects($app, $job) : $job;
        });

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
                // Record the theme together with its published assets, not at the end: the templates
                // on disk are already the new theme's, so a job abandoned half-way must not leave the
                // settings naming the old one. Any later rebuild-all then completes the switch.
                $app->settings()->stateSave(['theme' => $themeId]);
                $st = self::newRebuildState($app, $backupId);
                $job = JobRunner::appendLog($job, 'Backup ' . $backupId . ' created; published theme scaffold for "' . $themeId . '" and made it the active theme.');
            }

            $job['phase'] = 'Re-rendering adopted pages…';
            self::renderChunk($app, $st, $deadline);
            $total = count($st['pages']);
            $job['state'] = $st;
            $job['processed'] = (int) $st['cursor'];
            $job['total'] = max(1, $total);

            if ($st['cursor'] >= $total) {
                $app->blog()->rebuildAll();
                $app->plugins()->emit('theme.applied', ['theme' => $themeId]);
                $job['status'] = 'completed';
                $job['phase'] = 'Completed';
                $job['stats'] = ['theme' => $themeId, 'updated' => $st['updated'], 'failed' => count($st['failed']), 'backup_id' => $st['backup_id']];
                $job['summary'] = sprintf('Applied theme "%s" to %d adopted page(s) (standalone pages left untouched). Backup: %s.', $themeId, $st['updated'], $st['backup_id']);
                $job = self::logFailures($job, $st);
                $job = JobRunner::appendLog($job, $job['summary']);
            }
            return $job;
        });
        $runner->registerCancelNote('apply-theme', static function (array $job): string {
            if (empty($job['state']['initialized'])) {
                return ''; // cancelled before anything changed
            }
            return sprintf(
                'Cancelled part-way: theme "%s" is already the active theme and its assets are published, but some pages may still use the previous theme\'s markup. Run "Rebuild Site" under Tools (Rebuild Adopted Pages & Feeds) to finish the switch.',
                (string) ($job['params']['theme_id'] ?? '')
            );
        });

        // 6. Rebuild all adopted pages + blog/feeds/sitemap
        $runner->registerHandler('rebuild-all', static function (array $job, float $deadline) use ($app): array {
            $st = $job['state'];
            if (empty($st['initialized'])) {
                $backupId = !empty($job['params']['backup']) ? $app->backups()->create('rebuild-all') : '';
                $st = self::newRebuildState($app, $backupId);
                if ($backupId !== '') {
                    $job = JobRunner::appendLog($job, 'Backup ' . $backupId . ' created.');
                }
            }

            $job['phase'] = 'Re-rendering adopted pages…';
            self::renderChunk($app, $st, $deadline);
            $total = count($st['pages']);
            $job['state'] = $st;
            $job['processed'] = (int) $st['cursor'];
            $job['total'] = max(1, $total);

            if ($st['cursor'] >= $total) {
                // Archives, tag indexes, feeds and sitemap depend on every page, so they run once, last.
                $job['phase'] = 'Rebuilding blog indexes and feeds…';
                $app->blog()->rebuildAll();
                $app->plugins()->emit('pages.rebuilt', ['count' => $st['updated']]);
                $job['status'] = 'completed';
                $job['phase'] = 'Completed';
                $job['stats'] = ['updated' => $st['updated'], 'failed' => count($st['failed']), 'backup_id' => $st['backup_id']];
                $job['summary'] = sprintf('Rebuilt %d adopted page(s), blog archives, RSS feeds, and sitemap.', $st['updated'])
                    . ($st['backup_id'] !== '' ? ' Backup: ' . $st['backup_id'] . '.' : '');
                $job = self::logFailures($job, $st);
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

        // 7. AI Theme Designer / Reviser
        $runner->registerHandler('ai-theme', static fn(array $job, float $deadline): array => $app->ai()->tickThemeJob($job, $deadline));

        // 8. Search & Replace (apply only; previews stay synchronous but time-bounded in the route)
        $runner->registerHandler('search-replace', static function (array $job, float $deadline) use ($app): array {
            $opts = array_merge($job['params'], ['apply' => true]);
            $st = $job['state'];
            if (empty($st['initialized'])) {
                // One backup and one shared-menu pass for the whole run, not per tick.
                $st = $app->searchReplace()->start($opts) + ['initialized' => true];
                $job = JobRunner::appendLog($job, 'Backup ' . $st['backup_id'] . ' created.');
                if ($st['menu_matches'] > 0) {
                    $job = JobRunner::appendLog($job, sprintf('Shared menu: %d replacement(s), propagated to all adopted pages.', $st['menu_matches']));
                }
            }

            $job['phase'] = 'Replacing…';
            $app->searchReplace()->advance($opts, $st, $deadline);
            $total = count($st['keys']);
            $job['state'] = $st;
            $job['processed'] = (int) $st['cursor'];
            $job['total'] = max(1, $total);

            if ($st['cursor'] >= $total) {
                $job['status'] = 'completed';
                $job['phase'] = 'Completed';
                $job['stats'] = [
                    'total_matches' => $st['total_matches'],
                    'pages_affected' => $st['pages_affected'],
                    'menu_matches' => $st['menu_matches'],
                    'backup_id' => $st['backup_id'],
                ];
                $job['summary'] = sprintf('Replaced %d occurrence(s) across %d page(s). Backup: %s.', $st['total_matches'], $st['pages_affected'], $st['backup_id']);
                $job = JobRunner::appendLog($job, $job['summary']);
            }
            return $job;
        });

        // 9. Security Re-scan (apply only; the dry-run stays synchronous but time-bounded in the view)
        $runner->registerHandler('security-rescan', static function (array $job, float $deadline) use ($app): array {
            $apply = !empty($job['params']['apply']);
            $plugins = $app->plugins()->enabledIds();
            $st = $job['state'];
            if (empty($st['initialized'])) {
                $st = $app->securityRescan()->start($apply) + ['initialized' => true];
                if ($st['backup_id'] !== '') {
                    $job = JobRunner::appendLog($job, 'Backup ' . $st['backup_id'] . ' created.');
                }
            }

            $job['phase'] = $apply ? 'Cleaning…' : 'Scanning…';
            $app->securityRescan()->advance($apply, $plugins, $st, $deadline);
            $job['state'] = $st;
            $job['processed'] = (int) $st['cursor'];
            $job['total'] = max(1, count($st['keys']));

            if ($st['done']) {
                $job['status'] = 'completed';
                $job['phase'] = 'Completed';
                $job['stats'] = [
                    'scanned' => $st['scanned'],
                    'findings_total' => count($st['findings']),
                    'findings' => array_slice($st['findings'], 0, 50),
                    'fixed' => $st['fixed'],
                    'backup_id' => $st['backup_id'],
                ];
                $job['summary'] = sprintf('Scanned %d target(s): %d finding(s), %d fixed.', $st['scanned'], count($st['findings']), $st['fixed'])
                    . ($st['backup_id'] !== '' ? ' Backup: ' . $st['backup_id'] . '.' : '');
                $job = JobRunner::appendLog($job, $job['summary']);
            }
            return $job;
        });
    }

    /**
     * Cursor state shared by the jobs that re-render every adopted page.
     *
     * @return array{initialized: true, backup_id: string, pages: list<string>, cursor: int, updated: int, failed: list<string>}
     */
    private static function newRebuildState(App $app, string $backupId): array
    {
        return [
            'initialized' => true,
            'backup_id' => $backupId,
            'pages' => array_values(array_map(static fn(array $p): string => (string) $p['key'], $app->pageIndex()->adoptedPages(true, false))),
            'cursor' => 0,
            'updated' => 0,
            'failed' => [],
        ];
    }

    /**
     * Re-render adopted pages from the state's cursor until the deadline.
     *
     * @param array<string, mixed> $st
     */
    private static function renderChunk(App $app, array &$st, float $deadline): void
    {
        $res = $app->pages()->rebuildAdoptedChunk($st['pages'], (int) $st['cursor'], $deadline);
        $st['cursor'] = $res['cursor'];
        $st['updated'] += $res['rebuilt'];
        $st['failed'] = array_slice(array_merge($st['failed'], $res['failed']), 0, self::MAX_FAILED_KEPT);
    }

    /**
     * @param array<string, mixed> $job
     * @param array<string, mixed> $st
     * @return array<string, mixed>
     */
    private static function logFailures(array $job, array $st): array
    {
        if ($st['failed'] === []) {
            return $job;
        }
        return JobRunner::appendLog($job, 'Could not re-render: ' . implode(', ', array_slice($st['failed'], 0, 10))
            . (count($st['failed']) > 10 ? ', …' : ''));
    }
}
