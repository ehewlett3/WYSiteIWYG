<?php
declare(strict_types=1);

namespace WYSite\Plugins;

use WYSite\Content\PageIndex;
use WYSite\Html\HtmlSplicer;
use WYSite\Html\UrlLocalizer;
use WYSite\Storage\Filesystem;
use WYSite\Storage\SettingsStore;
use WYSite\Storage\SitePath;
use function WYSite\h;

/**
 * Server-owned `[data-wysite-embed]` rendering & byte-splicing engine.
 * Injects required plugin CSS/JS assets page-relatively into `<head>` (with `data-wysite-asset="<plugin>"`
 * so the sanitizer and CSP accept them cleanly) and never blanks a page if a plugin is disabled!
 */
final class EmbedEngine
{
    public function __construct(
        private readonly Filesystem $fs,
        private readonly SitePath $paths,
        private readonly PageIndex $index,
        private readonly SettingsStore $settings,
        private readonly PluginManager $plugins,
    ) {}

    /**
     * Render all `[data-wysite-embed]` elements inside $html and inject required plugin assets into `<head>`.
     */
    public function processPageHtml(string $absPath, string $html): string
    {
        if (!str_contains($html, 'data-wysite-embed')) {
            return $html;
        }

        $relPath = ltrim(str_replace($this->paths->rootPath(), '', str_replace('\\', '/', $absPath)), '/');
        if (str_starts_with($relPath, 'edit/storage/drafts/')) {
            $relPath = substr($relPath, strlen('edit/storage/drafts/'));
        }
        $urlStyle = (string) $this->settings->get('url_style', 'folder');
        $prefix = UrlLocalizer::relativePrefix($relPath, $urlStyle);
        $prefixStr = $prefix === './' ? '' : $prefix;

        $neededCss = [];
        $neededJs = [];

        $rendered = HtmlSplicer::spliceEmbeds($html, function (array $attrs, string $existingInner) use ($relPath, &$neededCss, &$neededJs): ?string {
            $type = trim((string) ($attrs['data-wysite-embed'] ?? ''));
            if ($type === '') {
                return null;
            }
            $reg = $this->plugins->embed($type);
            if ($reg === null) {
                return null; // Unknown or disabled plugin -> leave existing rendered HTML untouched!
            }
            try {
                $ctx = $this->plugins->contextFor($reg['plugin']);
                $out = ($reg['renderer'])($attrs, $relPath, $ctx);
                if (!is_array($out) || !is_string($out['html'] ?? null)) {
                    return null;
                }
                foreach ((array) ($out['css'] ?? []) as $cssFile) {
                    $neededCss[$reg['plugin'] . ':' . $cssFile] = ['plugin' => $reg['plugin'], 'file' => ltrim((string) $cssFile, '/')];
                }
                foreach ((array) ($out['js'] ?? []) as $jsFile) {
                    $neededJs[$reg['plugin'] . ':' . $jsFile] = ['plugin' => $reg['plugin'], 'file' => ltrim((string) $jsFile, '/')];
                }
                return $out['html'];
            } catch (\Throwable $e) {
                error_log('[WYSite Embed] Failed rendering ' . $type . ': ' . $e->getMessage());
                return null;
            }
        });

        // Inject each required plugin CSS/JS asset once into <head>
        $injectTags = [];
        foreach ($neededCss as $asset) {
            $href = $prefixStr . 'assets/plugins/' . $asset['plugin'] . '/' . $asset['file'];
            if (!str_contains($rendered, 'assets/plugins/' . $asset['plugin'] . '/' . $asset['file'])) {
                $injectTags[] = '<link rel="stylesheet" href="' . h($href) . '" data-wysite-asset="' . h($asset['plugin']) . '">';
            }
        }
        foreach ($neededJs as $asset) {
            $src = $prefixStr . 'assets/plugins/' . $asset['plugin'] . '/' . $asset['file'];
            if (!str_contains($rendered, 'assets/plugins/' . $asset['plugin'] . '/' . $asset['file'])) {
                $injectTags[] = '<script src="' . h($src) . '" defer data-wysite-asset="' . h($asset['plugin']) . '"></script>';
            }
        }

        if ($injectTags !== [] && stripos($rendered, '</head>') !== false) {
            $rendered = preg_replace('/<\/head>/i', "  " . implode("\n  ", $injectTags) . "\n</head>", $rendered, 1) ?? $rendered;
        }

        return $rendered;
    }

    /**
     * Re-render every page containing an embed of $embedType (optionally filtered to $embedId).
     */
    public function rerender(string $embedType, ?string $embedId = null): int
    {
        $updated = 0;
        $needle = 'data-wysite-embed="' . $embedType . '"';
        $this->fs->withoutRevisions(function () use ($needle, $embedId, &$updated): void {
            foreach ($this->index->all(true) as $page) {
                $abs = (string) $page['abs_path'];
                $raw = @file_get_contents($abs);
                if (!is_string($raw) || !str_contains($raw, $needle)) {
                    continue;
                }
                if ($embedId !== null && !str_contains($raw, 'data-embed-id="' . $embedId . '"')) {
                    continue;
                }
                $next = $this->processPageHtml($abs, $raw);
                if ($next !== $raw) {
                    if (!$this->fs->permitsPage($abs, 'plugin')) {
                        continue;
                    }
                    $this->fs->writeSitePage($abs, $next, false);
                    $updated++;
                }
            }
        });
        return $updated;
    }

    /**
     * Return catalog of insertable embeds for the ProseMirror editor's Insert menu.
     *
     * @return list<array{type: string, label: string, insertable: bool, editUrl: string, items: list<array{id: string, label: string}>}>
     */
    public function catalog(): array
    {
        $out = [];
        foreach ($this->plugins->allEmbeds() as $type => $reg) {
            $ctx = $this->plugins->contextFor($reg['plugin']);
            $items = [];
            if (is_callable($reg['listItems'] ?? null)) {
                try {
                    $items = (array) ($reg['listItems'])($ctx);
                } catch (\Throwable) {
                    $items = [];
                }
            }
            $out[] = [
                'type' => $type,
                'label' => $reg['label'],
                'insertable' => (bool) $reg['insertable'],
                'editUrl' => $reg['editPage'] !== '' ? $ctx->pageUrl($reg['editPage']) : '',
                'items' => $items,
            ];
        }
        return $out;
    }
}
