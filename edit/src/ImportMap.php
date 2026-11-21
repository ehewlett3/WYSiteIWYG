<?php
declare(strict_types=1);

namespace WYSiteIWYG;

use RuntimeException;

/**
 * THM-C: the reviewed result of analysing imported pages (SiteStructureAnalyzer)
 * plus the actions that use it: correcting a region selector, creating a theme
 * from the site's layouts, and converting every page into a managed page using
 * the reviewed content region. Stored in edit/storage/import-map.local.json.
 */
final class ImportMap
{
    private string $rootPath;
    private string $file;
    private BlockRepository $repository;
    private SiteGenerator $generator;
    private ExternalSiteImporter $importer;

    public function __construct(string $rootPath, string $editPath, BlockRepository $repository, SiteGenerator $generator, ExternalSiteImporter $importer)
    {
        $this->rootPath = rtrim($rootPath, '/');
        $this->file = rtrim($editPath, '/') . '/storage/import-map.local.json';
        $this->repository = $repository;
        $this->generator = $generator;
        $this->importer = $importer;
    }

    /** @return string[] staged HTML pages (crawled, not published yet), without reading their contents */
    private function stagedPaths(): array
    {
        $base = $this->importer->stagingPath();
        if (!is_dir($base)) {
            return [];
        }
        $paths = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($base, \FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file->isFile() && preg_match('/\.html?$/i', $file->getFilename()) === 1) {
                $paths[] = ltrim(substr(str_replace('\\', '/', $file->getPathname()), strlen($base)), '/');
            }
        }
        sort($paths, SORT_STRING);

        return $paths;
    }

    /** @return string[] unmanaged pages in the site (no staged crawl) */
    private function candidatePaths(): array
    {
        return array_map(static fn(array $candidate): string => (string) $candidate['path'], $this->repository->listImportCandidates());
    }

    private function isRedirectStub(string $html): bool
    {
        return preg_match('/<meta[^>]+http-equiv=["\']?refresh/i', $html) === 1 || str_contains($html, 'WYSITE:REDIRECT');
    }

    /**
     * Analyse the site's unmanaged HTML pages (redirect stubs excluded). Every
     * page is analysed; $limit is only a safety cap. Pages are streamed, one
     * at a time (see SiteStructureAnalyzer::analyzeSource).
     */
    public function analyze(int $limit = 5000): array
    {
        // Staged crawls first (SEC-3b); otherwise unmanaged pages in the site.
        $paths = $this->stagedPaths() ?: $this->candidatePaths();
        $paths = array_slice($paths, 0, max(1, $limit));
        $load = function (string $path): string {
            $html = $this->importer->importedPageHtml($path);
            return $html === '' || $this->isRedirectStub($html) ? '' : $html;
        };

        $analyzer = new SiteStructureAnalyzer(function (string $path, string $html): ?string {
            $lower = strtolower($path);
            if ($lower === 'index.html') {
                return 'home';
            }
            // FIX-1: archives, the /blog/ page and any page that is just a list of posts.
            if ($lower === 'blog/index.html' || preg_match('#(^|/)(category|tag|author|page/\d+)(/|$)#', $lower) === 1) {
                return 'blog';
            }
            if ($this->generator->detectPost($html) !== null) {
                return 'blog-post';
            }

            return $this->looksLikePostListing($lower, $html) ? 'blog' : 'page';
        });
        $previous = $this->load();
        $map = $analyzer->analyzeSource($paths, $load);
        if ($map['pages_total'] === 0) {
            throw new RuntimeException('There are no imported pages to analyse. Import a site first.');
        }
        // THM-1: the footer (offered as a setting) and sidebar (reported) come from the largest layout that has them.
        $map['identity'] ??= [];
        foreach ($map['clusters'] as $cluster) {
            $chrome = (array) ($cluster['chrome'] ?? []);
            if (!isset($map['identity']['footer_html']) && ($chrome['footer']['html'] ?? '') !== '') {
                $map['identity']['footer_html'] = ['value' => (string) $chrome['footer']['html'], 'source' => 'the footer of the ' . $cluster['kind'] . ' layout'];
            }
            if (!isset($map['sidebar']) && isset($chrome['sidebar'])) {
                $map['sidebar'] = ['selector' => (string) $chrome['sidebar']['selector'], 'layout' => (string) $cluster['id']];
            }
        }
        // THM-2: pages the owner picked by hand keep their choice when the site is analysed again.
        foreach ((array) ($previous['clusters'] ?? []) as $old) {
            foreach ((array) ($old['overrides'] ?? []) as $page => $selector) {
                foreach ($map['clusters'] as &$cluster) {
                    if (in_array($page, $cluster['pages'], true)) {
                        $cluster['overrides'][$page] = $selector;
                    }
                }
                unset($cluster);
            }
        }
        $map['inventory'] = $this->contentInventory($map, $load);
        $map['created_at'] = gmdate('c');
        $this->save($map);

        return $map;
    }

    /**
     * THM-2: the class names and tags used inside the content regions, with the
     * number of pages each appears on (streamed, one page in memory at a time).
     * Archives are left out (they are replaced by generated pages).
     *
     * @param callable(string): string $load
     * @return array{pages:int, classes:array<string,int>, tags:array<string,int>}
     */
    private function contentInventory(array $map, callable $load): array
    {
        $classes = [];
        $tags = [];
        $pages = 0;
        foreach ($map['clusters'] as $cluster) {
            $kind = (string) $cluster['kind'];
            $selector = (string) ($cluster['roles'][$kind === 'blog-post' ? 'blog-post-content' : 'page-content']['selector'] ?? '');
            if ($kind === 'blog' || $selector === '') {
                continue;
            }
            foreach ($cluster['pages'] as $path) {
                $html = $load((string) $path);
                if ($html === '') {
                    continue;
                }
                $matches = RegionSelector::match($selector, HtmlDocument::parse($html));
                if (count($matches) !== 1) {
                    continue;
                }
                $pages++;
                $seenClasses = [];
                $seenTags = [];
                foreach ((new \DOMXPath($matches[0]->ownerDocument))->query('descendant-or-self::*', $matches[0]) ?: [] as $node) {
                    if (!$node instanceof \DOMElement) {
                        continue;
                    }
                    $seenTags[strtolower($node->localName ?? $node->tagName)] = true;
                    foreach (preg_split('/\s+/', trim($node->getAttribute('class'))) ?: [] as $class) {
                        if ($class !== '' && strlen($class) <= 80 && preg_match('/^[A-Za-z_][A-Za-z0-9_-]*$/', $class) === 1) {
                            $seenClasses[$class] = true;
                        }
                    }
                }
                foreach (array_keys($seenClasses) as $class) {
                    $classes[$class] = ($classes[$class] ?? 0) + 1;
                }
                foreach (array_keys($seenTags) as $tag) {
                    $tags[$tag] = ($tags[$tag] ?? 0) + 1;
                }
            }
        }
        arsort($classes);
        arsort($tags);

        return ['pages' => $pages, 'classes' => array_slice($classes, 0, 300, true), 'tags' => $tags];
    }

    /**
     * THM-2: use a different content region on one page. The selector must match
     * exactly one element on that page; it is stored in overrides[path] of the
     * page's layout group, which convertPages() prefers over the group selector.
     */
    public function setOverride(string $clusterId, string $page, string $selector): array
    {
        $map = $this->load() ?? throw new RuntimeException('Analyse the imported pages first.');
        $selector = trim($selector);
        RegionSelector::assertValid($selector);
        foreach ($map['clusters'] as &$cluster) {
            if ($cluster['id'] !== $clusterId) {
                continue;
            }
            if (!in_array($page, $cluster['pages'], true)) {
                throw new RuntimeException('That page is not in this layout group.');
            }
            $count = count(RegionSelector::match($selector, $this->parse($page)));
            if ($count !== 1) {
                throw new RuntimeException('That choice does not point at exactly one place on the page.');
            }
            $cluster['overrides'][$page] = $selector;
            $contentRole = $cluster['kind'] === 'blog-post' ? 'blog-post-content' : 'page-content';
            $cluster['attention'] = array_values(array_filter((array) $cluster['attention'], static fn(array $item): bool => !($item['page'] === $page && $item['role'] === $contentRole)));
            $this->save($map);

            return $cluster;
        }
        unset($cluster);

        throw new RuntimeException('Unknown layout group.');
    }

    /**
     * THM-1: save the chosen identity fields to Site settings, except those the
     * owner already changed. Returns field => 'saved' | 'kept' (owner's value)
     * | 'unavailable'.
     *
     * @param string[] $fields
     * @return array<string, string>
     */
    public function applyIdentity(SiteSettings $settings, array $fields): array
    {
        $identity = (array) (($this->load() ?? [])['identity'] ?? []);
        $result = [];
        foreach ($fields as $field) {
            $field = (string) $field;
            if (!isset($identity[$field]['value'])) {
                $result[$field] = 'unavailable';
            } elseif ($settings->isCustomized($field)) {
                $result[$field] = 'kept';
            } else {
                try {
                    $settings->update([$field => $identity[$field]['value']]);
                    $result[$field] = 'saved';
                } catch (RuntimeException) {
                    $result[$field] = 'unavailable';
                }
            }
        }

        return $result;
    }

    /** A top-level folder page whose content is mostly a list of linked post teasers. */
    private function looksLikePostListing(string $path, string $html): bool
    {
        if (preg_match('#^[^/]+/index\.html$#', $path) !== 1 || preg_match_all('#<article\b[^>]*>(.*?)</article>#is', $html, $articles) < 5) {
            return false;
        }
        $teasers = 0;
        foreach ($articles[1] as $inner) {
            if (preg_match('#<h[1-3]\b[^>]*>.*?<a\b[^>]*href=#is', $inner) === 1 && strlen(trim(strip_tags($inner))) < 400) {
                $teasers++;
            }
        }

        return $teasers >= 5 && $teasers >= count($articles[1]) * 0.8;
    }

    public function load(): ?array
    {
        $map = is_file($this->file) ? json_decode((string) file_get_contents($this->file), true) : null;
        return is_array($map) && isset($map['clusters']) ? $map : null;
    }

    public function save(array $map): void
    {
        Filesystem::atomicWrite($this->file, (string) json_encode($map, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE), 0600);
    }

    /** Replace a role's selector and re-check it on every page of its group. */
    public function updateRole(string $clusterId, string $role, string $selector, string $note = ''): array
    {
        $map = $this->load() ?? throw new RuntimeException('Analyse the imported pages first.');
        $selector = trim($selector);
        RegionSelector::assertValid($selector);
        if (preg_match('/^[a-z-]+$/', $role) !== 1) {
            throw new RuntimeException('Unknown region.');
        }

        foreach ($map['clusters'] as &$cluster) {
            if ($cluster['id'] !== $clusterId) {
                continue;
            }
            $ones = 0;
            $attention = array_values(array_filter((array) $cluster['attention'], static fn(array $item): bool => $item['role'] !== $role));
            foreach ($cluster['pages'] as $path) {
                $count = count(RegionSelector::match($selector, $this->parse((string) $path)));
                if ($count === 1) {
                    $ones++;
                } else {
                    $attention[] = ['page' => $path, 'role' => $role, 'matches' => $count];
                }
            }
            $total = max(1, count($cluster['pages']));
            $cluster['roles'][$role] = array_merge((array) ($cluster['roles'][$role] ?? []), [
                'selector' => $selector,
                'confidence' => round($ones / $total, 2),
                'matches' => ['1' => $ones, '0' => 0, 'many' => $total - $ones],
                'reviewed' => true,
            ] + ($note !== '' ? ['note' => $note] : []));
            $cluster['attention'] = $attention;
            $this->save($map);
            return $cluster;
        }
        unset($cluster);

        throw new RuntimeException('Unknown layout group.');
    }

    public function cluster(string $clusterId): array
    {
        foreach (($this->load() ?? ['clusters' => []])['clusters'] as $cluster) {
            if ($cluster['id'] === $clusterId) {
                return $cluster;
            }
        }

        throw new RuntimeException('Unknown layout group.');
    }

    /**
     * One source page per template kind (the largest group of each kind), for
     * ThemeImporter.
     *
     * @return array<string, array{html:string, base:string, local:bool, regions:array<string,string>, title?:string}>
     */
    public function themeSources(): array
    {
        $map = $this->load() ?? throw new RuntimeException('Analyse the imported pages first.');
        $sources = [];
        foreach ($map['clusters'] as $cluster) {
            $kind = (string) $cluster['kind'];
            if (isset($sources[$kind])) {
                continue;
            }
            $regions = [];
            foreach ((array) $cluster['roles'] as $role => $info) {
                if ($role !== 'title' && !empty($info['selector'])) {
                    $regions[$role] = (string) $info['selector'];
                }
            }
            $required = ['blog-post' => ['main-menu', 'blog-post-content'], 'blog' => ['main-menu', 'blog-index-content', 'blog-items']][$kind] ?? ['main-menu', 'page-content'];
            if (array_diff($required, array_keys($regions)) !== []) {
                continue; // incomplete group: the theme falls back to its page template
            }
            $sources[$kind] = [
                'html' => $this->importer->importedPageHtml((string) $cluster['representative']),
                'base' => '',
                'local' => true,
                'regions' => $regions,
                'title' => (string) ($cluster['roles']['title']['selector'] ?? ''),
            ];
        }

        return $sources;
    }

    /**
     * Convert every page of the reviewed groups into managed pages using their
     * content region. Every page is accounted for: converted, skipped with a
     * reason (archives are replaced by the generated blog and tag pages), or
     * failed. Nothing is published as a raw page: archive pages are discarded,
     * and a page that fits no group is converted with the fallback container
     * detection and listed under needs_attention. Redirect stubs are published
     * as they are.
     *
     * @return array{converted:int, skipped:string[], failed:string[], skipped_reasons:array<string,string>, needs_attention:string[], tag_conflicts:string[]}
     */
    public function convertPages(bool $cleanMarkup = false): array
    {
        // IMP-4: the caller took a backup; PERF-1: the shared menu is computed once.
        return Filesystem::withoutRevisions(fn(): array => $this->generator->bulk(function () use ($cleanMarkup): array {
            $result = self::emptyConversionResult();
            $plan = $this->conversionStart();
            foreach (['posts', 'pages'] as $phase) {
                foreach ($this->conversionItems($phase, $plan, $result) as $item) {
                    $this->convertItem($item, $cleanMarkup, $result);
                }
            }
            $this->conversionPublishRest();
            $this->conversionRebuildTags($result);

            return $result;
        }));
    }

    /*
     * THM-3: convertPages() in resumable pieces, run in this order by the convert
     * job (CoreJobs): conversionStart() once, conversionItems('posts') and each
     * item, conversionItems('pages') and each item, conversionPublishRest(),
     * conversionRebuildTags(). Every item is safe to repeat: a page already
     * converted by an interrupted request is counted, not converted twice.
     */

    /** @return array{converted:int, skipped:string[], failed:string[], skipped_reasons:array<string,string>, needs_attention:string[], tag_conflicts:string[]} */
    public static function emptyConversionResult(): array
    {
        return ['converted' => 0, 'skipped' => [], 'failed' => [], 'skipped_reasons' => [], 'needs_attention' => [], 'tag_conflicts' => []];
    }

    /**
     * Fix what the conversion works from: staged pages when there are any, else
     * the unmanaged pages already in the site.
     *
     * @return array{staged:bool}
     */
    public function conversionStart(): array
    {
        $this->load() ?? throw new RuntimeException('Analyse the imported pages first.');

        return ['staged' => $this->stagedPaths() !== []];
    }

    /**
     * The work for one phase, in chunks of up to 50 pages ('posts' first: their
     * tags decide which addresses the generator owns, which 'pages' needs). Pages
     * that need attention are recorded in $result here.
     *
     * @param array{staged:bool} $plan from conversionStart()
     * @return array<int, array{kind:string, pages?:array<string,string>, skip?:array<string,string>}>
     */
    public function conversionItems(string $phase, array $plan, array &$result): array
    {
        $map = $this->load() ?? throw new RuntimeException('Analyse the imported pages first.');
        $items = [];
        if ($phase === 'posts') {
            foreach ($map['clusters'] as $cluster) {
                if ((string) $cluster['kind'] === 'blog-post') {
                    $items = [...$items, ...$this->clusterItems($cluster, null)];
                }
            }
            return $items;
        }

        $owned = $this->generatedPaths();
        $handled = [];
        foreach ($map['clusters'] as $cluster) {
            foreach ($cluster['pages'] as $path) {
                $handled[(string) $path] = true;
            }
            if ((string) $cluster['kind'] !== 'blog-post') {
                $items = [...$items, ...$this->clusterItems($cluster, $owned)];
            }
        }

        // Pages the analysis did not see (added since, or without a body): fallback detection.
        $pending = !empty($plan['staged']) ? $this->stagedPaths() : $this->candidatePaths();
        $loose = [];
        $skip = [];
        foreach ($pending as $path) {
            $path = (string) $path;
            if (isset($handled[$path])) {
                continue;
            }
            $html = $this->importer->importedPageHtml($path);
            if ($html === '' || $this->isRedirectStub($html)) {
                continue; // stubs are published by conversionPublishRest()
            }
            if (isset($owned[strtolower($path)])) {
                $skip[$path] = 'this address belongs to a generated tag page';
                continue;
            }
            $loose[$path] = '';
            $result['needs_attention'][] = $path;
        }
        if ($skip !== []) {
            $items[] = ['kind' => 'skip', 'skip' => $skip];
        }
        foreach (array_chunk($loose, 50, true) as $chunk) {
            $items[] = ['kind' => 'auto', 'pages' => $chunk];
        }

        return $items;
    }

    /**
     * @param array<string, true>|null $owned addresses the generator writes (null while posts are converted)
     * @return array<int, array{kind:string, pages?:array<string,string>, skip?:array<string,string>}>
     */
    private function clusterItems(array $cluster, ?array $owned): array
    {
        $kind = (string) $cluster['kind'];
        $contentRole = $kind === 'blog-post' ? 'blog-post-content' : 'page-content';
        $selector = (string) ($cluster['roles'][$contentRole]['selector'] ?? '');
        $todo = [];
        $skip = [];
        foreach ($cluster['pages'] as $path) {
            $path = (string) $path;
            if ($kind === 'blog') {
                $skip[$path] = 'archive page: replaced by the generated blog and tag pages';
            } elseif ($owned !== null && isset($owned[strtolower($path)])) {
                $skip[$path] = 'this address belongs to a generated tag page';
            } else {
                $override = (string) ($cluster['overrides'][$path] ?? '');
                $todo[$path] = $override !== '' ? $override : $selector;
            }
        }
        $items = $skip !== [] ? [['kind' => 'skip', 'skip' => $skip]] : [];
        foreach (array_chunk($todo, 50, true) as $chunk) {
            $items[] = ['kind' => $kind === 'blog-post' ? 'blog-post' : 'page', 'pages' => $chunk];
        }

        return $items;
    }

    /** Carry out one item from conversionItems(). */
    public function convertItem(array $item, bool $cleanMarkup, array &$result): void
    {
        foreach ((array) ($item['skip'] ?? []) as $path => $reason) {
            $this->skip($result, (string) $path, (string) $reason);
        }
        if (isset($item['pages'])) {
            $this->convertChunk((array) $item['pages'], (string) $item['kind'], $cleanMarkup, $result);
        }
    }

    /** What is left in staging is redirect stubs and non-page files: publish them. */
    public function conversionPublishRest(): void
    {
        $rest = $this->importer->publishStaged(null, true);
        $this->importer->relocalizeImportedOutput($rest['published']);
    }

    public function conversionRebuildTags(array &$result): void
    {
        try {
            $this->generator->rebuildTagPages();
        } catch (RuntimeException $error) {
            $result['tag_conflicts'][] = $error->getMessage();
        }
    }

    /**
     * Addresses the generator writes itself: the blog index and the landing page
     * of every tag the posts use.
     *
     * @return array<string, true>
     */
    private function generatedPaths(): array
    {
        $owned = ['blog/index.html' => true];
        foreach ($this->repository->listBlogPosts() as $post) {
            foreach ((array) ($post['tags'] ?? []) as $tag) {
                $owned[strtolower((string) $tag) . '/index.html'] = true;
            }
        }

        return $owned;
    }

    /**
     * Record a skipped page and take it out of staging. A raw copy already
     * published at the blog index address is removed too: it would block the
     * generated index (the revision history keeps it).
     */
    private function skip(array &$result, string $path, string $reason): void
    {
        if (!in_array($path, $result['skipped'], true)) {
            $result['skipped'][] = $path;
        }
        $result['skipped_reasons'][$path] = $reason;
        $file = $this->importer->stagingPath() . '/' . $path;
        if (is_file($file)) {
            @unlink($file);
        }
        $live = $this->rootPath . '/' . $path;
        if (is_file($live) && !str_contains((string) file_get_contents($live), 'WYSITE:BEGIN') && $path === 'blog/index.html') {
            Filesystem::deleteSitePage($live);
        }
    }

    /**
     * Publish a batch of staged pages, then convert each in place. A page that
     * is no longer staged and is already managed was converted by an earlier,
     * interrupted run of the same chunk: it is counted, not converted again.
     *
     * @param array<string, string> $chunk path => content selector ('' = fallback detection)
     */
    private function convertChunk(array $chunk, string $kind, bool $cleanMarkup, array &$result): void
    {
        $staging = $this->importer->stagingPath();
        $inStaging = array_values(array_filter(array_map('strval', array_keys($chunk)), static fn(string $path): bool => is_file($staging . '/' . $path)));
        if ($inStaging !== []) {
            $published = $this->importer->publishStaged($inStaging, true);
            $this->importer->relocalizeImportedOutput($published['published']);
        }
        foreach ($chunk as $path => $selector) {
            $path = (string) $path;
            if (!in_array($path, $inStaging, true) && $this->isManaged($path)) {
                $result['converted']++;
                continue;
            }
            try {
                $this->generator->importExistingPage($path, [
                    'kind' => $kind,
                    'container_xpath' => $selector !== '' && RegionSelector::match($selector, $this->parse($path)) !== [] ? RegionSelector::toXPath($selector) : '',
                    'clean_markup' => $cleanMarkup,
                ], false);
                $result['converted']++;
            } catch (\Throwable $error) {
                $result['failed'][] = $path . ' - ' . $error->getMessage();
            }
        }
    }

    private function isManaged(string $path): bool
    {
        $file = $this->rootPath . '/' . $path;

        return is_file($file) && str_contains((string) file_get_contents($file), 'WYSITE:BEGIN');
    }

    /** The menu of the largest group, as the site's shared menu HTML. */
    public function menuHtml(): ?string
    {
        $map = $this->load();
        $cluster = $map['clusters'][0] ?? null;
        $selector = (string) ($cluster['roles']['main-menu']['selector'] ?? '');
        if ($selector === '') {
            return null;
        }
        $element = RegionSelector::match($selector, $this->parse((string) $cluster['representative']))[0] ?? null;
        if (!$element instanceof \DOMElement) {
            return null;
        }
        foreach (iterator_to_array((new \DOMXPath($element->ownerDocument))->query('.//*[@class]', $element) ?: []) as $node) {
            $classes = array_filter(preg_split('/\s+/', (string) $node->getAttribute('class')) ?: [], static fn(string $c): bool => preg_match('/^(current|active|selected)/i', $c) !== 1);
            $classes === [] ? $node->removeAttribute('class') : $node->setAttribute('class', implode(' ', $classes));
        }
        $element->removeAttribute('id');

        return Sanitizer::html(HtmlDocument::serialize($element));
    }

    private function parse(string $path): \DOMDocument
    {
        return HtmlDocument::parse($this->importer->importedPageHtml($path));
    }
}
