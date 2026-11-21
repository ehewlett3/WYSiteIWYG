<?php
declare(strict_types=1);

namespace WYSiteIWYG;

/**
 * UI-1: where the Migrate flow stands.
 *
 * What the owner chose (source, look, "finished") is kept in
 * edit/storage/migration.local.json so the flow can be left and resumed. Whether a
 * step is done is never stored: it is computed from the site itself (staged pages,
 * the import map, saved identity, the convert job, the clean-up trash).
 *
 * $app is bootstrap.php's array, or a test site from make_site() wired with the
 * same keys (externalImporter, repository, generator, settings, dedupe optional).
 */
final class MigrationFlow
{
    public const SOURCES = [
        'folder' => 'The pages already in this folder',
        'wordpress' => 'A WordPress site, by its address',
        'wxr' => 'A WordPress export file',
        'website' => 'Any other website, by its address',
    ];

    public const LOOKS = ['original', 'copy', 'ai', 'builtin'];

    /** @var array<int, array{slug:string, title:string}> */
    public const STEPS = [
        1 => ['slug' => 'source', 'title' => 'Source'],
        2 => ['slug' => 'import', 'title' => 'Import'],
        3 => ['slug' => 'review', 'title' => 'Review'],
        4 => ['slug' => 'look', 'title' => 'Look'],
        5 => ['slug' => 'convert', 'title' => 'Convert and apply'],
        6 => ['slug' => 'finish', 'title' => 'Tidy up and go live'],
    ];

    private const DEFAULT_STATE = ['source' => '', 'source_url' => '', 'look' => '', 'finished_at' => ''];

    /** @var array<string, mixed>|null */
    private ?array $facts = null;

    public function __construct(private array $app)
    {
    }

    public function stateFile(): string
    {
        return $this->edit() . '/storage/migration.local.json';
    }

    /** @return array{source:string, source_url:string, look:string, finished_at:string} */
    public function state(): array
    {
        $file = $this->stateFile();
        $data = is_file($file) ? json_decode((string) file_get_contents($file), true) : [];
        $data = is_array($data) ? $data : [];
        $state = self::DEFAULT_STATE;
        foreach (self::DEFAULT_STATE as $key => $default) {
            if (isset($data[$key]) && is_string($data[$key])) {
                $state[$key] = $data[$key];
            }
        }
        if (!isset(self::SOURCES[$state['source']])) {
            $state['source'] = '';
        }
        if ($state['look'] !== '' && !in_array($state['look'], self::LOOKS, true)) {
            $state['look'] = '';
        }

        return $state;
    }

    /**
     * Remember a choice. Unknown keys and values are dropped.
     *
     * @param array<string, string> $patch
     * @return array<string, string> the new state
     */
    public function save(array $patch): array
    {
        $state = $this->state();
        foreach (array_intersect_key($patch, self::DEFAULT_STATE) as $key => $value) {
            $state[$key] = trim((string) $value);
        }
        if (!isset(self::SOURCES[$state['source']])) {
            $state['source'] = '';
        }
        if ($state['look'] !== '' && !in_array($state['look'], self::LOOKS, true)) {
            $state['look'] = '';
        }
        $state['source_url'] = mb_substr($state['source_url'], 0, 500);
        Filesystem::atomicWrite($this->stateFile(), json_encode($state, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n", 0600);

        return $state;
    }

    /**
     * Everything the steps are judged by, read from the site.
     *
     * @return array<string, mixed>
     */
    public function facts(): array
    {
        if ($this->facts !== null) {
            return $this->facts;
        }
        $importer = $this->app['externalImporter'];
        $repository = $this->app['repository'];
        $settings = $this->app['settings'];
        $map = (new ImportMap($this->root(), $this->edit(), $repository, $this->app['generator'], $importer))->load();
        $jobs = Jobs::forApp($this->app);
        $convert = null;
        foreach ($jobs->all() as $job) {
            if ($job['type'] === 'convert' && $job['status'] === 'done') {
                $convert = $job;
                break;
            }
        }
        $dedupe = $this->app['dedupe'] ?? null;

        return $this->facts = [
            'staged' => $importer->stagedPageCount(),
            'candidates' => count($repository->listImportCandidates()),
            'hosts' => $importer->importedSourceHosts(),
            'map' => $map,
            'identity_saved' => $settings->isCustomized('site_name'),
            'convert' => $convert,
            'cleanup_run' => $dedupe !== null ? $dedupe->lastRun() : null,
            'public_url' => (string) $settings->get('canonical_base_url'),
        ];
    }

    /**
     * The six steps with their computed state.
     *
     * @return array<int, array{number:int, slug:string, title:string, done:bool, summary:string}>
     */
    public function steps(): array
    {
        $state = $this->state();
        $f = $this->facts();
        $converted = $f['convert'] !== null;
        $hasPages = $f['staged'] > 0 || $f['candidates'] > 0 || $f['hosts'] !== [];

        $done = [
            1 => $state['source'] !== '' || $hasPages || $converted,
            2 => $hasPages || $converted,
            3 => $f['map'] !== null || $converted,
            4 => $state['look'] !== '' || $converted,
            5 => $converted,
            6 => $f['cleanup_run'] !== null || $state['finished_at'] !== '',
        ];
        $summary = [
            1 => $state['source'] !== '' ? self::SOURCES[$state['source']] : ($hasPages ? 'Pages found' : 'Not chosen yet'),
            2 => $f['staged'] > 0 ? $f['staged'] . ' page(s) staged' : ($f['candidates'] > 0 ? $f['candidates'] . ' page(s) found' : ($hasPages || $converted ? 'Imported' : 'Nothing imported yet')),
            3 => $f['map'] !== null ? (int) $f['map']['pages_total'] . ' page(s) in ' . count($f['map']['clusters']) . ' layout(s)' : 'Not analysed yet',
            4 => ['original' => 'Keep the original look', 'copy' => 'Copy another site\'s look', 'ai' => 'Design with AI', 'builtin' => 'A built-in theme'][$state['look']] ?? ($converted ? 'Chosen' : 'Not chosen yet'),
            5 => $converted ? 'Converted' : 'Not run yet',
            6 => $done[6] ? 'Clean-up done' : 'Not done yet',
        ];
        $steps = [];
        foreach (self::STEPS as $number => $step) {
            $steps[$number] = ['number' => $number, 'slug' => $step['slug'], 'title' => $step['title'], 'done' => $done[$number], 'summary' => $summary[$number]];
        }

        return $steps;
    }

    /** The first step that is not done (6 when everything is). */
    public function firstOpenStep(): int
    {
        foreach ($this->steps() as $step) {
            if (!$step['done']) {
                return $step['number'];
            }
        }

        return 6;
    }

    /** The source to preselect in step 1: the saved choice, else a guess from the detected site type. */
    public function suggestedSource(?string $siteType = null): string
    {
        $saved = $this->state()['source'];
        if ($saved !== '') {
            return $saved;
        }
        $siteType ??= SiteType::load($this->edit())['type'];

        return match ($siteType) {
            SiteType::WORDPRESS => 'wordpress',
            SiteType::STATIC_HTML => 'folder',
            default => 'website',
        };
    }

    /** Newest crawl import job (finished or not) that has an inventory, or ''. */
    public function latestCrawlJobId(): string
    {
        $files = glob($this->edit() . '/storage/import-jobs/*.json') ?: [];
        rsort($files);
        foreach ($files as $file) {
            $id = basename($file, '.json');
            if (preg_match('/^[a-z0-9-]+$/', $id) === 1) {
                return $id;
            }
        }

        return '';
    }

    private function root(): string
    {
        return rtrim((string) ($this->app['rootPath'] ?? $this->app['root'] ?? ''), '/');
    }

    private function edit(): string
    {
        return rtrim((string) ($this->app['editPath'] ?? $this->app['edit'] ?? $this->root() . '/edit'), '/');
    }
}
