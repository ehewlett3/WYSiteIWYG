<?php
declare(strict_types=1);

namespace WYSiteIWYG;

use RuntimeException;

/**
 * CLI-1: `php edit/cli.php migrate <url> [--theme=keep|<id>] [--api|--crawl]`.
 *
 * One scripted pass through the whole migration: import -> analyse -> theme ->
 * convert (a resumable convert job, run to its end). Used by cli.php; takes the
 * app array (bootstrap.php, or a make_site() array in tests) and an output
 * callable, and returns the process exit code.
 *
 * Theme choices: omitted = create a theme from the imported site and apply it
 * (running the command is taken as the owner's confirmation that they may reuse
 * the site's design); "keep" = leave the current theme and menu alone;
 * "<id>" = apply that existing theme.
 */
final class Migrate
{
    /**
     * @param array<string, mixed> $app
     * @param array<string, mixed> $options theme (string), api (bool), crawl (bool), max-pages (int)
     * @param callable(string): void $out
     */
    public static function run(array $app, string $url, array $options, callable $out): int
    {
        try {
            return self::execute($app, $url, $options, $out);
        } catch (\Throwable $error) {
            $out('Error: ' . $error->getMessage());
            return 1;
        }
    }

    /** @param array<string, mixed> $app */
    private static function execute(array $app, string $url, array $options, callable $out): int
    {
        if ($url === '') {
            throw new RuntimeException('Usage: php edit/cli.php migrate <url> [--theme=keep|<id>] [--api|--crawl]');
        }
        if (!empty($options['api']) && !empty($options['crawl'])) {
            throw new RuntimeException('Choose either --api or --crawl, not both.');
        }
        $root = rtrim((string) ($app['rootPath'] ?? $app['root'] ?? ''), '/');
        $edit = rtrim((string) ($app['editPath'] ?? $app['edit'] ?? $root . '/edit'), '/');
        $generator = $app['generator'];
        $themes = $app['themes'];
        $theme = is_string($options['theme'] ?? null) ? trim((string) $options['theme']) : '';
        if ($theme !== '' && $theme !== 'keep') {
            $themes->assertThemeIsValid($theme); // fail before importing anything
        }
        $importer = $app['externalImporter'] ?? null;
        if (!$importer instanceof ExternalSiteImporter) {
            $importer = $app['externalImporter'] = new ExternalSiteImporter($root, $edit);
        }

        // 1. Import.
        $out('1/4 Importing ' . $url);
        $backups = $app['backups'] ?? new Backups($root, $edit . '/storage/backups');
        $backups->create('site-import');
        $lastLine = 0.0;
        $progress = static function (array $event) use ($out, &$lastLine): void {
            $type = (string) ($event['type'] ?? '');
            if ($type === 'fallback' || in_array($type, ['page_failed', 'asset_failed'], true)) {
                $out('  ' . $type . ' ' . ($event['url'] ?? '') . (isset($event['message']) ? ' - ' . $event['message'] : ''));
            }
            if (isset($event['saved']) && microtime(true) - $lastLine >= 2.0) {
                $lastLine = microtime(true);
                $out(sprintf('  %d page(s) saved, %d asset(s), %d failed', (int) $event['saved'], (int) ($event['assets_saved'] ?? 0), (int) ($event['failed'] ?? 0)));
            }
        };

        $result = null;
        $wpApi = new WordPressApiImporter($generator, $importer, $edit);
        $jobId = '';
        if (empty($options['crawl'])) {
            try {
                $jobId = $wpApi->start($url, ['mirror_media' => true]);
                $out('  using the WordPress REST API');
            } catch (WordPressApiUnavailable $unavailable) {
                if (!empty($options['api'])) {
                    throw $unavailable;
                }
                $out('  ' . $unavailable->getMessage() . ' Crawling the site instead.');
            }
        }
        if ($jobId !== '') {
            do {
                $step = $wpApi->run($jobId, 0, $progress);
            } while (!$step['done']);
            $result = (array) $step['result'];
        } else {
            $jobId = $importer->startImportJob($url, (int) ($options['max-pages'] ?? 0), false, false, []);
            do {
                $step = $importer->runImportJob($jobId, 0, $progress);
            } while (!$step['done']);
            $result = (array) $step['result'];
        }
        $generator->writeMigrationRedirects($importer->queryRedirects());
        $out(sprintf('  imported %d page(s), %d asset(s); %d failed, %d asset(s) failed', count($result['saved'] ?? []), count($result['assets_saved'] ?? []), count($result['failed'] ?? []), count($result['assets_failed'] ?? [])));
        if (($result['saved'] ?? []) === []) {
            throw new RuntimeException('The import saved no pages.');
        }

        // 2. Analyse.
        $out('2/4 Analysing the imported pages');
        $map = new ImportMap($root, $edit, $app['repository'], $generator, $importer);
        $analysis = $map->analyze();
        foreach ((array) ($analysis['clusters'] ?? []) as $cluster) {
            $out('  ' . strtoupper((string) $cluster['id']) . ' ' . $cluster['kind'] . ' (' . count($cluster['pages']) . ' pages)');
        }

        // 3. Theme.
        $jobs = Jobs::forApp($app);
        if ($theme === 'keep') {
            $out('3/4 Keeping the current theme');
        } else {
            $out('3/4 ' . ($theme === '' ? 'Creating a theme from the imported site' : 'Applying the theme ' . $theme));
            $settings = $app['settings'] ?? $generator->settings();
            $identity = $map->applyIdentity($settings, array_keys((array) ($analysis['identity'] ?? [])));
            if ($identity !== []) {
                $out('  site identity: ' . implode(', ', array_map(static fn($field, $state): string => $field . ' ' . $state, array_keys($identity), $identity)));
            }
            if ($theme !== '') {
                self::runJob($jobs, 'apply-theme', ['theme' => $theme], $out);
            }
        }

        // 4. Convert.
        $out('4/4 Converting the pages');
        $host = (string) (parse_url($importer->normalizeSourceUrl($url), PHP_URL_HOST) ?: 'Imported site');
        $progress = self::runJob($jobs, 'convert', [
            'create_theme' => $theme === '',
            'theme_name' => $host,
            'rights_confirmed' => $theme === '',
            'apply_theme' => $theme === '',
            'use_menu' => $theme !== 'keep',
            'convert_pages' => true,
        ], $out);
        $out('Migration ' . $progress['status'] . '.');

        return 0;
    }

    /**
     * @param array<string, mixed> $input
     * @param callable(string): void $out
     * @return array<string, mixed> the job's final progress
     */
    private static function runJob(Jobs $jobs, string $type, array $input, callable $out): array
    {
        $id = $jobs->start($type, $input);
        $lastStep = '';
        do {
            $progress = $jobs->run($id);
            if (!empty($progress['busy'])) {
                throw new RuntimeException('The ' . $type . ' job is running in another request.');
            }
            if ($progress['step_label'] !== $lastStep) {
                $lastStep = (string) $progress['step_label'];
                $out(sprintf('  %3d%%  %s', $progress['percent'], $lastStep));
            }
        } while (!in_array($progress['status'], Jobs::FINISHED, true));
        foreach ($progress['messages'] as $line) {
            $out('  ' . $line);
        }
        if ($progress['status'] !== 'done') {
            throw new RuntimeException('The ' . $type . ' job ' . $progress['status'] . ($progress['error'] !== '' ? ': ' . $progress['error'] : '') . '.');
        }

        return $progress;
    }
}
