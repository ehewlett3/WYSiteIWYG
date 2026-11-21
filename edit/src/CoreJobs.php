<?php
declare(strict_types=1);

namespace WYSiteIWYG;

use RuntimeException;

/**
 * THM-3: the core job types run by Jobs.
 *
 *   apply-theme      backup -> scaffold -> pages -> tag pages and feeds -> record theme -> clean up -> check
 *   convert          the Import map chain: backup -> create theme -> apply (as above) -> menu ->
 *                    posts -> pages -> leftovers -> tag pages -> check -> report
 *   rebuild-all      backup -> pages -> tag pages -> check
 *   search-replace   backup -> pages -> shared menu -> report
 *   security-rescan  backup -> targets -> rebuild every page -> report
 *
 * $app is bootstrap.php's array (or a test site from make_site()); services it
 * lacks are built from its paths.
 */
final class CoreJobs
{
    public static function register(Jobs $jobs, array $app): void
    {
        $s = self::services($app);
        $wrap = static fn(callable $work): mixed => Filesystem::withoutRevisions(static fn(): mixed => $s['generator']->bulk($work));

        $jobs->define('apply-theme', [
            'label' => 'Apply theme',
            'params' => static function (array $input) use ($s): array {
                $theme = trim((string) ($input['theme'] ?? ''));
                $s['themes']->assertThemeIsValid($theme);
                return ['theme' => $theme];
            },
            'steps' => static fn(array $params): array => [
                self::backupStep($s, 'apply-theme'),
                ...self::applySteps($s),
                self::consistencyStep($s, false),
                self::summaryStep(static function (JobContext $job) use ($s): void {
                    $job->message('Applied the ' . $s['themes']->getTheme((string) $job->get('theme'))['name'] . ' theme across the site. A backup of the previous look is in Settings → Backups.');
                }),
            ],
            'wrap' => $wrap,
            'redirect' => static fn(): string => 'themes',
        ]);

        $jobs->define('convert', [
            'label' => 'Convert the imported site',
            'params' => static fn(array $input): array => [
                'create_theme' => !empty($input['create_theme']),
                'theme_name' => trim((string) ($input['theme_name'] ?? '')) ?: 'Imported site',
                'rights_confirmed' => !empty($input['rights_confirmed']),
                'apply_theme' => !empty($input['apply_theme']),
                'use_menu' => !empty($input['use_menu']),
                'convert_pages' => !empty($input['convert_pages']),
                'clean_markup' => !empty($input['clean_markup']),
            ],
            'steps' => static fn(array $params): array => self::convertSteps($s, $params),
            'wrap' => $wrap,
            'redirect' => static fn(array $params): string => 'migrate',
        ]);

        AiThemeJob::register($jobs, $s); // THM-5

        $jobs->define('import-cleanup', [
            'label' => 'Clean up imported files',
            'params' => static fn(array $input): array => [],
            'steps' => static fn(array $params): array => [self::importCleanupStep($s), self::missingAssetsStep($s)],
            'wrap' => $wrap,
            'redirect' => static fn(): string => 'import-cleanup',
        ]);

        $jobs->define('rebuild-all', [
            'label' => 'Rebuild every page',
            'params' => static fn(array $input): array => ['backup' => !array_key_exists('backup', $input) || !empty($input['backup'])],
            'steps' => static fn(array $params): array => [
                ...(!empty($params['backup']) ? [self::backupStep($s, 'rebuild-all')] : []),
                ...self::rebuildSteps($s),
                self::consistencyStep($s, true),
                self::summaryStep(static function (JobContext $job): void {
                    $job->message('Rebuilt ' . (int) $job->get('rewritten', 0) . ' page(s).');
                }),
            ],
            'wrap' => $wrap,
            'redirect' => static fn(): string => 'tools',
        ]);

        $jobs->define('search-replace', [
            'label' => 'Search and replace',
            'params' => static function (array $input) use ($s): array {
                $query = [
                    'find' => (string) ($input['find'] ?? ''),
                    'replace' => (string) ($input['replace'] ?? ''),
                    'regex' => !empty($input['regex']),
                    'case' => !empty($input['case']),
                    'text' => !empty($input['text']),
                    'links' => !empty($input['links']),
                ];
                $s['searchReplace']()->assertQuery($query);
                return ['query' => $query];
            },
            'steps' => static fn(array $params): array => self::searchReplaceSteps($s, (array) $params['query']),
            'wrap' => $wrap,
            'redirect' => static fn(): string => 'search-replace',
        ]);

        $jobs->define('security-rescan', [
            'label' => 'Security re-scan',
            'params' => static fn(array $input): array => [],
            'steps' => static fn(array $params): array => self::rescanSteps($s),
            'wrap' => $wrap,
            'redirect' => static fn(): string => 'rescan',
        ]);
    }

    /** @return array<string, mixed> */
    private static function services(array $app): array
    {
        $root = rtrim((string) ($app['rootPath'] ?? $app['root'] ?? ''), '/');
        $edit = rtrim((string) ($app['editPath'] ?? $app['edit'] ?? $root . '/edit'), '/');
        $generator = $app['generator'];
        $themes = $app['themes'];
        $repository = $app['repository'];
        $importerInstance = $app['externalImporter'] ?? null;
        $importer = static function () use (&$importerInstance, $root, $edit): ExternalSiteImporter {
            return $importerInstance instanceof ExternalSiteImporter ? $importerInstance : $importerInstance = new ExternalSiteImporter($root, $edit);
        };
        $settings = $app['settings'] ?? $generator->settings();

        return [
            'root' => $root,
            'edit' => $edit,
            'generator' => $generator,
            'themes' => $themes,
            'repository' => $repository,
            'backups' => $app['backups'] ?? new Backups($root, $edit . '/storage/backups'),
            'importer' => $importer,
            'importMap' => static fn(): ImportMap => new ImportMap($root, $edit, $repository, $generator, $importer()),
            'themeImporter' => static fn(): ThemeImporter => $app['themeImporter'] ?? new ThemeImporter($root, $importer(), $themes),
            'searchReplace' => static fn(): SearchReplace => new SearchReplace($repository, $generator),
            'importCleanup' => static fn(): ImportCleanup => $app['importCleanup'] ?? new ImportCleanup($root, $edit),
            'settings' => $settings,
            'ai' => static function () use ($app, $edit): AiAssistant {
                static $fallback = null;
                return $app['ai'] ?? ($fallback ??= new AiAssistant($edit . '/storage/ai.local.php'));
            },
            'aiContext' => static fn(): AiThemeContext => new AiThemeContext($root, $repository, $settings, $themes, $importer(), static fn(): ImportMap => $app['importMap'] ?? new ImportMap($root, $edit, $repository, $generator, $importer())),
            'siteReport' => static fn(): SiteReport => $app['report'] ?? new SiteReport($root, $repository),
            'rescan' => static fn(): SecurityRescan => $app['rescan'] ?? new SecurityRescan($root, $edit, $repository, $settings),
        ];
    }

    /** A backup before the job changes anything (a repeat after a crash just takes another). */
    private static function backupStep(array $s, string $name): array
    {
        return ['name' => 'backup', 'label' => 'Taking a backup', 'run' => static function (JobContext $job) use ($s, $name): void {
            if ($job->get('backup') === null) {
                $job->set('backup', $s['backups']->create($name));
                $job->set('themes_before', self::themeIds($s));
            }
        }];
    }

    /**
     * The apply-theme steps. The theme comes from the job's data ('theme', set
     * by the convert job's create-theme step) or its parameters.
     *
     * @return array<int, array<string, mixed>>
     */
    private static function applySteps(array $s): array
    {
        $theme = static fn(JobContext $job): string => (string) ($job->get('theme') ?? $job->params['theme'] ?? '');

        return [
            ['name' => 'scaffold', 'label' => 'Publishing the theme’s templates and stylesheet', 'run' => static function (JobContext $job) use ($s, $theme): void {
                $id = $theme($job);
                $job->set('theme', $id);
                $job->set('previous_theme', $job->get('previous_theme') ?? $s['themes']->currentThemeId());
                // The menu is fixed on the first try so a repeat publishes the same scaffold.
                $menu = $job->get('scaffold_menu') ?? $s['generator']->applyThemeBegin($id);
                $job->set('scaffold_menu', $menu);
                $s['generator']->applyThemeScaffold($id, (string) $menu);
            }],
            [
                'name' => 'render',
                'label' => 'Rewriting pages in the new theme',
                'items' => static fn(JobContext $job): array => $s['generator']->applyThemePagePaths(),
                // A page re-rendered twice can differ (the render is not always a
                // fixed point), so a page the interrupted request already wrote is skipped.
                'fingerprint' => static fn(string $path): string => (string) @sha1_file($s['root'] . '/' . $path),
                'each' => static function (string $path, JobContext $job) use ($s, $theme): void {
                    $s['generator']->applyThemeToPage($path, $theme($job));
                    $job->set('rewritten', (int) $job->get('rewritten', 0) + 1);
                },
            ],
            ['name' => 'tags', 'label' => 'Rebuilding tag pages and feeds', 'run' => static function (JobContext $job) use ($s, $theme): void {
                $s['generator']->rebuildTagPages($theme($job), '/assets/site.css');
            }],
            ['name' => 'record', 'label' => 'Recording the new theme', 'run' => static function (JobContext $job) use ($s, $theme): void {
                $s['themes']->setCurrentTheme($theme($job));
            }],
            ['name' => 'cleanup', 'label' => 'Cleaning up', 'run' => static function (JobContext $job) use ($s, $theme): void {
                self::removeUnusedThemeAssets($s, (string) $job->get('previous_theme', ''), $theme($job));
            }],
        ];
    }

    /**
     * The previous theme's published copy (assets/theme/<id>/) once nothing
     * refers to it any more; applying that theme again publishes it again.
     */
    private static function removeUnusedThemeAssets(array $s, string $previous, string $current): void
    {
        if ($previous === '' || $previous === $current || preg_match('/^[a-z0-9-]+$/', $previous) !== 1) {
            return;
        }
        $dir = $s['root'] . '/assets/theme/' . $previous;
        if (!is_dir($dir) || !is_dir($s['edit'] . '/themes/' . $previous)) {
            return;
        }
        $needle = 'assets/theme/' . $previous . '/';
        $pages = array_merge(array_column($s['repository']->listPages(), 'path'), array_column($s['repository']->listDrafts(), 'path'));
        foreach ($pages as $path) {
            try {
                if (str_contains((string) @file_get_contents($s['repository']->resolvePath((string) $path)), $needle)) {
                    return;
                }
            } catch (RuntimeException) {
                return;
            }
        }
        if (str_contains((string) @file_get_contents($s['root'] . '/assets/site.css'), $needle)) {
            return;
        }
        $items = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($items as $item) {
            $item->isDir() && !$item->isLink() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
        }
        @rmdir($dir);
    }

    /** @return array<int, array<string, mixed>> */
    private static function rebuildSteps(array $s): array
    {
        return [
            [
                'name' => 'render',
                'label' => 'Rebuilding pages',
                'items' => static fn(): array => $s['generator']->rebuildablePagePaths(),
                'each' => static function (string $path, JobContext $job) use ($s): void {
                    $s['generator']->rebuildPageForActiveTemplate($path);
                    $job->set('rewritten', (int) $job->get('rewritten', 0) + 1);
                },
            ],
            ['name' => 'tags', 'label' => 'Rebuilding tag pages and feeds', 'run' => static function () use ($s): void {
                $s['generator']->rebuildTagPages();
            }],
        ];
    }

    /**
     * THM-3: render each managed page in memory and compare it with its file.
     *
     * @return array<string, mixed>
     */
    private static function consistencyStep(array $s, bool $activeTemplates): array
    {
        return [
            'name' => 'check',
            'label' => 'Checking every page',
            'items' => static fn(): array => array_map('strval', array_column($s['repository']->listPages(), 'path')),
            'each' => static function (string $path, JobContext $job) use ($s, $activeTemplates): void {
                $counts = (array) $job->get('check', ['same' => 0, 'excluded' => 0, 'generated' => 0, 'differ' => 0, 'differ_paths' => []]);
                try {
                    $result = $s['generator']->consistencyOf($path, $activeTemplates);
                } catch (\Throwable) {
                    $result = 'differ';
                }
                $counts[$result] = (int) ($counts[$result] ?? 0) + 1;
                if ($result === 'differ' && !in_array($path, $counts['differ_paths'], true)) {
                    $counts['differ_paths'][] = $path;
                }
                $job->set('check', $counts);
            },
        ];
    }

    /** Turn the check counts into the report and messages (run as the last step). */
    private static function summaryStep(?callable $more = null): array
    {
        return ['name' => 'report', 'label' => 'Writing the report', 'run' => static function (JobContext $job) use ($more): void {
            if ($more !== null) {
                $more($job);
            }
            self::reportConsistency($job);
        }];
    }

    public static function reportConsistency(JobContext $job): void
    {
        $check = $job->get('check');
        if (!is_array($check)) {
            return;
        }
        $differ = array_values((array) $check['differ_paths']);
        $job->report([
            'rewritten' => (int) $job->get('rewritten', 0),
            'excluded' => (int) $check['excluded'],
            'differ' => (int) $check['differ'],
            'differ_paths' => $differ,
            'checked' => (int) $check['same'] + (int) $check['differ'],
        ]);
        $job->message('Check: ' . (int) $job->get('rewritten', 0) . ' page(s) rewritten, ' . (int) $check['excluded'] . ' excluded by their own setting, ' . (int) $check['differ'] . ' differ from a fresh render.');
        if ($differ !== []) {
            $job->message('- Differ: ' . implode(', ', array_slice($differ, 0, 10)) . (count($differ) > 10 ? ' and ' . (count($differ) - 10) . ' more' : ''));
        }
    }

    /** @return array<int, array<string, mixed>> */
    private static function convertSteps(array $s, array $params): array
    {
        $steps = [self::backupStep($s, 'import-map')];
        if (!empty($params['create_theme'])) {
            $steps[] = ['name' => 'create-theme', 'label' => 'Creating the theme from the imported pages', 'run' => static function (JobContext $job) use ($s, $params): void {
                $id = $job->resumed ? self::themeCreatedSince($s, (array) $job->get('themes_before', [])) : null;
                $id ??= $s['themeImporter']()->importFromPages((string) $params['theme_name'], $s['importMap']()->themeSources(), [
                    'rights_confirmed' => !empty($params['rights_confirmed']),
                    'source_url' => implode(', ', $s['importer']()->importedSourceHosts()),
                ]);
                $s['themes']->setBuilderTheme($id);
                $job->set('theme', $id);
                $job->message('Created the theme "' . $s['themes']->getTheme($id)['name'] . '".');
            }];
            if (!empty($params['apply_theme'])) {
                $steps = [...$steps, ...self::applySteps($s)];
                $steps[] = ['name' => 'applied', 'label' => 'Theme applied', 'run' => static function (JobContext $job): void {
                    $job->message('Applied it to the site.');
                }];
            }
        }
        if (!empty($params['use_menu'])) {
            $steps[] = ['name' => 'menu', 'label' => 'Setting the imported menu', 'run' => static function (JobContext $job) use ($s): void {
                if (($menu = $s['importMap']()->menuHtml()) !== null) {
                    $s['generator']->syncMenu($s['generator']->normalizeMenuHtml($menu));
                    $job->message('Set the imported menu as the site menu.');
                }
            }];
        }
        if (!empty($params['convert_pages'])) {
            $clean = !empty($params['clean_markup']);
            $steps[] = ['name' => 'convert-start', 'label' => 'Planning the conversion', 'run' => static function (JobContext $job) use ($s): void {
                $job->set('plan', $job->get('plan') ?? $s['importMap']()->conversionStart());
                $job->set('result', $job->get('result') ?? ImportMap::emptyConversionResult());
            }];
            foreach (['posts' => 'Converting posts', 'pages' => 'Converting pages'] as $phase => $label) {
                $steps[] = [
                    'name' => 'convert-' . $phase,
                    'label' => $label,
                    'items' => static function (JobContext $job) use ($s, $phase): array {
                        $result = (array) $job->get('result');
                        $items = $s['importMap']()->conversionItems($phase, (array) $job->get('plan'), $result);
                        $job->set('result', $result);
                        return $items;
                    },
                    'each' => static function (array $item, JobContext $job) use ($s, $clean): void {
                        $result = (array) $job->get('result');
                        $before = (int) $result['converted'];
                        $s['importMap']()->convertItem($item, $clean, $result);
                        $job->set('result', $result);
                        $job->set('rewritten', (int) $job->get('rewritten', 0) + (int) $result['converted'] - $before);
                    },
                ];
            }
            $steps[] = ['name' => 'convert-rest', 'label' => 'Publishing redirects and other files', 'run' => static function () use ($s): void {
                $s['importMap']()->conversionPublishRest();
            }];
            $steps[] = ['name' => 'convert-tags', 'label' => 'Building the blog index, tag pages and feeds', 'run' => static function (JobContext $job) use ($s): void {
                $result = (array) $job->get('result');
                $result['tag_conflicts'] = [];
                $s['importMap']()->conversionRebuildTags($result);
                $job->set('result', $result);
            }];
        }
        if (!empty($params['convert_pages']) || !empty($params['apply_theme'])) {
            // Converted pages are written through the active templates.
            $steps[] = self::consistencyStep($s, !empty($params['convert_pages']));
        }
        if (!empty($params['convert_pages'])) {
            $steps[] = self::importCleanupStep($s);
            $steps[] = self::missingAssetsStep($s);
        }
        $steps[] = self::summaryStep(static function (JobContext $job) use ($params): void {
            $converted = $job->get('result');
            if (!empty($params['convert_pages']) && is_array($converted)) {
                foreach (self::conversionMessages($converted) as $line) {
                    $job->message($line);
                }
                $job->report(['conversion' => [
                    'converted' => (int) $converted['converted'],
                    'skipped' => count($converted['skipped']),
                    'failed' => count($converted['failed']),
                    'needs_attention' => count($converted['needs_attention'] ?? []),
                ]]);
            }
            if ($job->messages === []) {
                $job->message('Nothing was selected.');
            }
        });

        return $steps;
    }

    /**
     * IMP-3: move the crawl's files nothing references to the trash. One-shot
     * and repeat-safe: a second run finds nothing left to move and keeps the
     * first run's id and counts.
     */
    private static function importCleanupStep(array $s): array
    {
        return ['name' => 'import-cleanup', 'label' => 'Removing imported files nothing uses', 'run' => static function (JobContext $job) use ($s): void {
            if ($job->get('cleanup') !== null) {
                return;
            }
            $cleanup = $s['importCleanup']();
            $scan = $cleanup->scan();
            if ($scan['count'] === 0) {
                $job->set('cleanup', ['run' => '', 'files_moved' => 0, 'bytes' => 0]);
                return;
            }
            $done = $cleanup->apply($scan);
            $job->set('cleanup', $done);
            if ($done['files_moved'] > 0) {
                $job->message('Reclaimed ' . $done['files_moved'] . ' files, ' . ImportCleanup::formatBytes((int) $done['bytes']) . ' (imported copies nothing uses; Tools -> Import clean-up can undo this).');
                $job->report(['cleanup' => ['files' => (int) $done['files_moved'], 'bytes' => (int) $done['bytes'], 'run' => (string) $done['run']]]);
            }
        }];
    }

    /** IMP-3: list references to local files that do not exist (the asset manifest check). */
    private static function missingAssetsStep(array $s): array
    {
        return ['name' => 'missing-assets', 'label' => 'Checking for missing files', 'run' => static function (JobContext $job) use ($s): void {
            $missing = $s['siteReport']()->missingAssets();
            if ($missing === []) {
                return;
            }
            $job->report(['missing_assets' => count($missing), 'missing_asset_list' => array_slice($missing, 0, 200)]);
            $job->message(count($missing) . ' reference(s) point at files that are missing, e.g. ' . $missing[0]['target'] . ' on ' . $missing[0]['page'] . '.');
        }];
    }

    /** The lines the Import map's apply used to flash. @return string[] */
    public static function conversionMessages(array $converted): array
    {
        $messages = ['Converted ' . $converted['converted'] . ' page(s)'
            . ($converted['skipped'] !== [] ? ', skipped ' . count($converted['skipped']) : '')
            . ($converted['failed'] !== [] ? ', ' . count($converted['failed']) . ' failed' : '') . '.'];
        $reasons = array_count_values(array_values($converted['skipped_reasons'] ?? []));
        foreach (array_slice($reasons, 0, 5, true) as $reason => $count) {
            $messages[] = '- Skipped ' . $count . ': ' . $reason;
        }
        foreach (array_slice($converted['failed'], 0, 5) as $failure) {
            $messages[] = '- Failed: ' . $failure;
        }
        $attention = $converted['needs_attention'] ?? [];
        if ($attention !== []) {
            $messages[] = '- Needs attention (no layout matched, content picked automatically): '
                . implode(', ', array_slice($attention, 0, 5)) . (count($attention) > 5 ? ' and ' . (count($attention) - 5) . ' more' : '');
        }
        foreach (array_slice($converted['tag_conflicts'] ?? [], 0, 3) as $conflict) {
            $messages[] = '- Tag page not built: ' . $conflict;
        }

        return $messages;
    }

    /** @return array<int, array<string, mixed>> */
    private static function searchReplaceSteps(array $s, array $query): array
    {
        return [
            self::backupStep($s, 'search-replace'),
            [
                'name' => 'replace',
                'label' => 'Replacing on every page',
                'items' => static fn(): array => $s['searchReplace']()->paths(),
                // Replacing twice is not a no-op ("a" -> "aa"): skip a page the
                // interrupted request already changed.
                'fingerprint' => static function (string $path) use ($s): string {
                    try {
                        return (string) @sha1_file($s['repository']->resolvePath($path));
                    } catch (RuntimeException) {
                        return '';
                    }
                },
                'each' => static function (string $path, JobContext $job) use ($s, $query): void {
                    $menu = $job->get('menu');
                    $done = $s['searchReplace']()->runOnPage($query, $path, true, $menu);
                    $job->set('menu', $menu);
                    $job->set('replaced', (int) $job->get('replaced', 0) + array_sum(array_column($done, 'count')));
                    $job->set('blocks', (int) $job->get('blocks', 0) + count($done));
                },
            ],
            ['name' => 'menu', 'label' => 'Updating the shared menu', 'run' => static function (JobContext $job) use ($s): void {
                if (is_string($menu = $job->get('menu'))) {
                    $s['searchReplace']()->applyMenu($menu);
                }
            }],
            self::summaryStep(static function (JobContext $job): void {
                $job->report(['replaced' => (int) $job->get('replaced', 0), 'blocks' => (int) $job->get('blocks', 0)]);
                $job->message('Replaced ' . (int) $job->get('replaced', 0) . ' occurrence(s) in ' . (int) $job->get('blocks', 0) . ' block(s). A backup is in Settings → Backups.');
            }),
        ];
    }

    /** @return array<int, array<string, mixed>> */
    private static function rescanSteps(array $s): array
    {
        return [
            self::backupStep($s, 'rescan'),
            [
                'name' => 'scan',
                'label' => 'Cleaning unsafe markup',
                'items' => static fn(): array => $s['rescan']()->targets($s['importer']()->importedFiles()),
                'each' => static function (array $target, JobContext $job) use ($s): void {
                    $report = (array) ($job->get('rescan') ?? SecurityRescan::emptyReport());
                    $s['rescan']()->scanTarget($target, true, $report);
                    $job->set('rescan', $report);
                },
            ],
            // Rebuilding also gives every page the public Content-Security-Policy.
            ...self::rebuildSteps($s),
            self::summaryStep(static function (JobContext $job): void {
                $report = (array) ($job->get('rescan') ?? SecurityRescan::emptyReport());
                $job->report(['cleaned' => SecurityRescan::count($report)]);
                $job->message('Security re-scan cleaned ' . SecurityRescan::count($report) . ' item(s). Earlier versions are in Settings → Backups.');
            }),
        ];
    }

    /** @return string[] */
    private static function themeIds(array $s): array
    {
        return array_values(array_map('basename', glob($s['edit'] . '/themes/*', GLOB_ONLYDIR) ?: []));
    }

    private static function themeCreatedSince(array $s, array $before): ?string
    {
        foreach (self::themeIds($s) as $id) {
            if (!in_array($id, $before, true) && is_file($s['edit'] . '/themes/' . $id . '/theme.json')) {
                return $id;
            }
        }

        return null;
    }
}
