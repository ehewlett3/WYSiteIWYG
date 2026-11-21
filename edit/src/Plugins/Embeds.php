<?php
declare(strict_types=1);

namespace WYSiteIWYG\Plugins;

use Throwable;
use WYSiteIWYG\Filesystem;
use WYSiteIWYG\HtmlSource;
use WYSiteIWYG\SitePath;
use function WYSiteIWYG\h;

/**
 * PLG-2: plugin-rendered islands in page content,
 *   <div class="wysite-embed" data-wysite-embed="gallery" data-embed-id="portfolio">…</div>
 *
 * The server owns the inner HTML: every page write (block save, page create,
 * import, rebuild, theme apply) passes through filter(), which splices a fresh
 * render into each embed's inner byte range and keeps one <head> link/script
 * per needed asset. Nothing outside those ranges changes, and the page is never
 * re-serialized. An embed whose plugin is missing or whose render fails keeps
 * its existing inner HTML and is listed by issuesIn() (shown in the site report).
 */
final class Embeds
{
    /** data-embed-id values a renderer may receive (or none at all). */
    public const ID_PATTERN = '/^[A-Za-z0-9][A-Za-z0-9_-]{0,63}$/';

    private static ?self $active = null;

    /** @var array<string, array<int, array{type:string, id:string, problem:string}>> page path => problems from the last render */
    private array $issues = [];

    public function __construct(private PluginManager $manager)
    {
    }

    /** The instance the page filter and the site report use (set by PluginManager::boot()). */
    public static function setActive(?self $embeds): void
    {
        self::$active = $embeds;
    }

    public static function active(): ?self
    {
        return self::$active;
    }

    /**
     * Filesystem page filter: render embeds for writes to site pages and drafts.
     * Templates, staging and other files under edit/ pass through untouched.
     */
    public function filter(string $absolutePath, string $contents): string
    {
        $pagePath = $this->pagePathFor($absolutePath);
        if ($pagePath === null) {
            return $contents;
        }

        return $this->renderHtml($pagePath, $contents);
    }

    /** Root-relative public page path of a file, or null if it is not a page. */
    public function pagePathFor(string $absolutePath): ?string
    {
        $absolutePath = str_replace('\\', '/', $absolutePath);
        if (preg_match('/\.html?$/i', $absolutePath) !== 1) {
            return null;
        }
        $root = rtrim(str_replace('\\', '/', $this->manager->rootPath()), '/') . '/';
        $drafts = rtrim(str_replace('\\', '/', $this->manager->storageDir()), '/') . '/drafts/';
        if (str_starts_with($absolutePath, $drafts)) {
            return substr($absolutePath, strlen($drafts));
        }
        if (!str_starts_with($absolutePath, $root)) {
            return null;
        }
        $relative = substr($absolutePath, strlen($root));
        if (preg_match('#^edit(?:/|$)#i', $relative) === 1) {
            return null;
        }

        return $relative;
    }

    /**
     * Fresh inner HTML for every embed in $html, plus the head assets they need.
     * Returns $html unchanged when it has no embeds or plugin assets.
     */
    public function renderHtml(string $pagePath, string $html, bool $preview = false): string
    {
        $pagePath = SitePath::publicPath($pagePath);
        unset($this->issues[$pagePath]);
        if (stripos($html, 'data-wysite-embed') === false && stripos($html, 'data-wysite-asset') === false) {
            return $html;
        }

        $hasBase = preg_match('#<base\b[^>]*\bhref\s*=#i', $html) === 1;
        $assets = [];
        $issues = [];
        $failed = [];
        foreach (array_reverse(self::find($html)) as $embed) {
            $type = $embed['attrs']['data-wysite-embed'];
            $id = $embed['attrs']['data-embed-id'] ?? '';
            $definition = $this->manager->embedDefinition($type);
            if ($definition === null) {
                $issues[] = ['type' => $type, 'id' => $id, 'problem' => 'plugin not enabled'];
                continue;
            }
            // The id comes from page content: only plain slugs reach a renderer (which
            // may use it in a file path); anything else keeps the markup and is reported.
            if ($id !== '' && preg_match(self::ID_PATTERN, $id) !== 1) {
                $issues[] = ['type' => $type, 'id' => '', 'problem' => 'render failed: invalid id'];
                $failed[$definition['plugin']] = true;
                continue;
            }
            try {
                $ctx = new EmbedContext($definition['plugin'], $pagePath, $preview, $hasBase, $this->manager->context($definition['plugin']));
                $output = $definition['renderer']->render($embed['attrs'] + ['id' => $id], $ctx);
            } catch (Throwable $error) {
                error_log('WYSiteIWYG: embed ' . $type . ' failed on ' . $pagePath . ': ' . $error->getMessage());
                $issues[] = ['type' => $type, 'id' => $id, 'problem' => 'render failed: ' . $error->getMessage()];
                $failed[$definition['plugin']] = true; // its kept markup still needs the plugin's head assets
                continue;
            }
            $html = substr($html, 0, $embed['inner'][0]) . $output->html . substr($html, $embed['inner'][1]);
            $needed = [];
            foreach ($output->css as $file) {
                $needed[$definition['plugin'] . '/' . $file] = ['css', $definition['plugin'], $ctx->assetUrl($file)];
            }
            foreach ($output->js as $file) {
                $needed[$definition['plugin'] . '/' . $file] = ['js', $definition['plugin'], $ctx->assetUrl($file)];
            }
            $assets[] = $needed;
        }
        if ($issues !== []) {
            $this->issues[$pagePath] = array_reverse($issues);
        }
        // Document order: first use of each asset wins.
        $ordered = [];
        foreach (array_reverse($assets) as $needed) {
            $ordered += $needed;
        }

        return $this->syncHeadAssets($html, $ordered, array_keys($failed));
    }

    /**
     * Re-render every page (and draft) holding an embed of $type (optionally only
     * id $id), e.g. after a gallery was saved. Returns the number of pages written.
     */
    public function rerender(string $type, ?string $id = null): int
    {
        return $this->refresh(static function (array $embed) use ($type, $id): bool {
            return $embed['attrs']['data-wysite-embed'] === $type && ($id === null || ($embed['attrs']['data-embed-id'] ?? '') === $id);
        });
    }

    /** Re-render every page with any embed (after rebuilds, for pages the rebuild skips). */
    public function refreshAll(): int
    {
        return $this->refresh(static fn(array $embed): bool => true);
    }

    /** @param callable(array): bool $matches */
    private function refresh(callable $matches): int
    {
        $written = 0;
        foreach ($this->pageFiles() as $absolute) {
            $html = (string) @file_get_contents($absolute);
            if (stripos($html, 'data-wysite-embed') === false) {
                continue;
            }
            $hit = false;
            foreach (self::find($html) as $embed) {
                if ($matches($embed)) {
                    $hit = true;
                    break;
                }
            }
            $pagePath = $this->pagePathFor($absolute);
            if (!$hit || $pagePath === null || ($rendered = $this->renderHtml($pagePath, $html)) === $html) {
                continue;
            }
            Filesystem::writeSitePage($absolute, $rendered);
            $written++;
        }

        return $written;
    }

    /** @return string[] absolute paths of managed pages and drafts */
    private function pageFiles(): array
    {
        $repository = $this->manager->app('repository');
        if ($repository === null) {
            return [];
        }
        $files = [];
        foreach ($repository->listPages() as $page) {
            $files[] = $this->manager->rootPath() . '/' . $page['path'];
        }
        foreach ($repository->listDrafts() as $draft) {
            try {
                $files[] = $repository->resolvePath((string) $draft['path']);
            } catch (Throwable) {
                continue;
            }
        }

        return array_values(array_unique(array_filter($files, 'is_file')));
    }

    /**
     * Problems with the embeds in a page (for the site report): plugin missing or
     * disabled, or the last render failed.
     *
     * @return string[]
     */
    public static function issuesIn(string $html, string $pagePath = ''): array
    {
        if (stripos($html, 'data-wysite-embed') === false) {
            return [];
        }
        $active = self::$active;
        $out = [];
        foreach (self::find($html) as $embed) {
            $type = $embed['attrs']['data-wysite-embed'];
            $id = $embed['attrs']['data-embed-id'] ?? '';
            if ($active === null || $active->manager->embedDefinition($type) === null) {
                $out[] = '"' . $type . '"' . ($id !== '' ? ' (' . $id . ')' : '') . ': the plugin is missing or disabled; the last rendered content is kept.';
            }
        }
        foreach ($active?->issues[SitePath::publicPath($pagePath)] ?? [] as $issue) {
            if (str_starts_with($issue['problem'], 'render failed')) {
                $out[] = '"' . $issue['type'] . '"' . ($issue['id'] !== '' ? ' (' . $issue['id'] . ')' : '') . ': ' . $issue['problem'];
            }
        }

        return $out;
    }

    /** @return array<string, array<int, array{type:string, id:string, problem:string}>> */
    public function lastIssues(): array
    {
        return $this->issues;
    }

    /**
     * For the editor's insert menu (?action=embeds-list).
     *
     * @return array<int, array{type:string, plugin:string, label:string, insertable:bool, editPage:string, items:array}>
     */
    public function listForEditor(?array $user = null): array
    {
        $out = [];
        foreach ($this->manager->embedDefinitions() as $type => $definition) {
            $ctx = $this->manager->context($definition['plugin'], $user);
            $items = [];
            if ($definition['items'] !== null) {
                try {
                    foreach ((array) ($definition['items'])($ctx) as $item) {
                        $items[] = ['id' => (string) ($item['id'] ?? ''), 'label' => (string) ($item['label'] ?? ($item['id'] ?? ''))];
                    }
                } catch (Throwable $error) {
                    error_log('WYSiteIWYG: embed items for ' . $type . ' failed: ' . $error->getMessage());
                }
            }
            $out[] = [
                'type' => $type,
                'plugin' => $definition['plugin'],
                'label' => $definition['label'],
                'insertable' => $definition['insertable'],
                'editPage' => $definition['editPage'] !== '' ? $ctx->url($definition['editPage']) : '',
                'items' => $items,
            ];
        }

        return $out;
    }

    /**
     * Outermost embed elements in document order: attributes and the byte range
     * of their inner HTML.
     *
     * @return array<int, array{attrs:array<string,string>, inner:array{0:int,1:int}}>
     */
    public static function find(string $html): array
    {
        if (stripos($html, 'data-wysite-embed') === false) {
            return [];
        }
        $found = [];
        $ordinals = [];
        $coveredUntil = -1;
        foreach (HtmlSource::tokens($html) as $token) {
            if ($token['type'] !== 'start') {
                continue;
            }
            $ordinal = $ordinals[$token['name']] = ($ordinals[$token['name']] ?? -1) + 1;
            if ($token['start'] < $coveredUntil) {
                continue; // inside an embed already found
            }
            $tag = substr($html, $token['start'], $token['end'] - $token['start']);
            if (stripos($tag, 'data-wysite-embed') === false) {
                continue;
            }
            $attrs = self::attributes($tag);
            $type = $attrs['data-wysite-embed'] ?? '';
            if (preg_match(Registrar::NAME_PATTERN, $type) !== 1) {
                continue;
            }
            $range = HtmlSource::innerRange($html, $token['name'], $ordinal);
            if ($range === null) {
                continue;
            }
            $found[] = ['attrs' => $attrs, 'inner' => $range];
            $coveredUntil = $range[1];
        }

        return $found;
    }

    /** @return array<string, string> lowercase attribute names, decoded values */
    public static function attributes(string $tag): array
    {
        $tag = (string) preg_replace('#^<[A-Za-z][A-Za-z0-9:-]*#', '', $tag);
        $tag = rtrim($tag, "/> \t\r\n");
        $attrs = [];
        preg_match_all('/([^\s"\'>\/=]+)(?:\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s>]+)))?/', $tag, $matches, PREG_SET_ORDER);
        foreach ($matches as $m) {
            $name = strtolower($m[1]);
            if (!isset($attrs[$name])) {
                $value = ($m[2] ?? '') !== '' ? $m[2] : (($m[3] ?? '') !== '' ? $m[3] : ($m[4] ?? ''));
                $attrs[$name] = html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
            }
        }

        return $attrs;
    }

    /**
     * Keep exactly one tag per needed asset of an enabled embed plugin, just
     * before </head>. Tags of plugins that are not enabled are left alone (their
     * embeds keep their old HTML, so they keep their old assets too).
     *
     * Plugins in $keep had an embed whose render failed: their existing tags stay as they are.
     *
     * @param array<string, array{0:string, 1:string, 2:string}> $assets
     * @param string[] $keep
     */
    private function syncHeadAssets(string $html, array $assets, array $keep = []): string
    {
        $managed = array_values(array_diff($this->manager->embedPluginIds(), $keep));
        $assets = array_filter($assets, static fn(array $asset): bool => !in_array($asset[1], $keep, true));
        if ($managed !== [] && stripos($html, 'data-wysite-asset') !== false) {
            $ids = implode('|', array_map(static fn(string $id): string => preg_quote($id, '#'), $managed));
            $html = (string) preg_replace('#<link rel="stylesheet" href="[^"<>]*" data-wysite-asset="(?:' . $ids . ')">\n?#', '', $html);
            $html = (string) preg_replace('#<script src="[^"<>]*" defer data-wysite-asset="(?:' . $ids . ')"></script>\n?#', '', $html);
        }
        if ($assets === [] || preg_match('#</head\s*>#i', $html, $m, PREG_OFFSET_CAPTURE) !== 1) {
            return $html;
        }
        $tags = '';
        foreach ($assets as [$kind, $plugin, $url]) {
            $tags .= $kind === 'css'
                ? '<link rel="stylesheet" href="' . h($url) . '" data-wysite-asset="' . h($plugin) . '">' . "\n"
                : '<script src="' . h($url) . '" defer data-wysite-asset="' . h($plugin) . '"></script>' . "\n";
        }
        $at = (int) $m[0][1];

        return substr($html, 0, $at) . $tags . substr($html, $at);
    }
}
