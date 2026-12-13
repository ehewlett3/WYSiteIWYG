<?php
declare(strict_types=1);

namespace WYSite\Tools;

use WYSite\Content\PageIndex;
use WYSite\Html\MarkerCodec;
use WYSite\Security\CspBuilder;
use WYSite\Security\Sanitizer;
use WYSite\Storage\Backups;
use WYSite\Storage\Filesystem;
use WYSite\Storage\SettingsStore;
use WYSite\Storage\SitePath;

/**
 * Dry-run & apply security re-scan across all site pages, drafts, active templates, and footer HTML.
 * Respects admin-only raw HTML blocks and enabled plugin scripts.
 */
final class SecurityRescan
{
    public function __construct(
        private readonly Filesystem $fs,
        private readonly SitePath $paths,
        private readonly PageIndex $index,
        private readonly SettingsStore $settings,
        private readonly Backups $backups,
        private readonly ?\WYSite\Content\SharedBlocks $shared = null,
    ) {}

    /**
     * Scan (and optionally fix) everything in one call. Dry-run callers pass a $deadline so a
     * huge site cannot time out the request: the result then carries `truncated`.
     * The `security-rescan` job uses start()/advance() so it can span many requests instead.
     *
     * @param list<string> $enabledPluginIds
     * @return array{scanned: int, findings: list<array{path: string, kind: string}>, fixed: int, backup_id: string, truncated: bool}
     */
    public function run(bool $apply = false, array $enabledPluginIds = [], ?float $deadline = null): array
    {
        $st = $this->start($apply);
        $this->advance($apply, $enabledPluginIds, $st, $deadline ?? PHP_FLOAT_MAX);
        return [
            'scanned' => $st['scanned'],
            'findings' => $st['findings'],
            'fixed' => $st['fixed'],
            'backup_id' => $st['backup_id'],
            'truncated' => !$st['done'],
        ];
    }

    /**
     * Begin a cursor-based scan: takes the one backup (apply only) and lists the page keys to visit.
     *
     * @return array{keys: list<string>, cursor: int, footer_done: bool, done: bool, scanned: int, fixed: int, findings: list<array{path: string, kind: string}>, backup_id: string}
     */
    public function start(bool $apply): array
    {
        return [
            'keys' => array_values(array_map(static fn(array $p): string => (string) $p['key'], $this->index->all(true))),
            'cursor' => 0,
            'footer_done' => false,
            'done' => false,
            'scanned' => 0,
            'fixed' => 0,
            'findings' => [],
            'backup_id' => $apply ? $this->backups->create('security-rescan') : '',
        ];
    }

    /**
     * Scan pages from the state's cursor until the deadline (always at least one page, so a tiny
     * deadline still makes progress), then the footer setting once. Sets `done` when finished.
     *
     * @param list<string> $enabledPluginIds
     * @param array<string, mixed> $state as returned by start()
     */
    public function advance(bool $apply, array $enabledPluginIds, array &$state, float $deadline): void
    {
        $embedHosts = (array) $this->settings->get('embed_hosts', []);
        $total = count($state['keys']);

        $work = function () use ($apply, $embedHosts, $enabledPluginIds, $deadline, $total, &$state): void {
            $first = true;
            while ($state['cursor'] < $total && ($first || microtime(true) < $deadline)) {
                $first = false;
                $page = $this->index->inspectKey((string) $state['keys'][$state['cursor']]);
                $state['cursor']++;
                if ($page !== null) {
                    $this->scanPage($page, $apply, $embedHosts, $enabledPluginIds, $state);
                }
            }
            if ($state['cursor'] >= $total && !$state['footer_done']) {
                $state['footer_done'] = true;
                $this->scanFooter($apply, $embedHosts, $state);
            }
            $state['done'] = $state['cursor'] >= $total;
        };

        if ($apply) {
            $this->fs->withoutRevisions($work);
        } else {
            $work();
        }
    }

    /**
     * @param array<string, mixed> $page
     * @param list<string> $embedHosts
     * @param list<string> $enabledPluginIds
     * @param array<string, mixed> $state
     */
    private function scanPage(array $page, bool $apply, array $embedHosts, array $enabledPluginIds, array &$state): void
    {
        $abs = (string) $page['abs_path'];
        if ($apply && !$this->fs->permitsPage($abs, 'bulk')) {
            $state['locked'] = (int) ($state['locked'] ?? 0) + 1;
            return;
        }
        $raw = @file_get_contents($abs);
        if (!is_string($raw)) {
            return;
        }
        $state['scanned']++;
        $blocks = MarkerCodec::parseBlocks($raw);
        $adminBlocks = MarkerCodec::parseAdminBlocks((array) ($page['meta'] ?? []));

        if ($blocks !== []) {
            $updated = $raw;
            $edits = [];
            foreach ($blocks as $b) {
                if (in_array($b['name'], $adminBlocks, true)) {
                    continue;
                }
                $clean = Sanitizer::html($b['content'], ['embed_hosts' => $embedHosts]);
                if (trim($clean) !== trim($b['content'])) {
                    $edits[] = [
                        'start' => $b['content_start'],
                        'end' => $b['content_end'],
                        'replacement' => "\n" . trim($clean) . "\n",
                    ];
                }
            }
            if ($edits !== []) {
                $state['findings'][] = ['path' => (string) $page['key'], 'kind' => 'block'];
                if ($apply) {
                    usort($edits, static fn(array $a, array $b): int => $b['start'] <=> $a['start']);
                    foreach ($edits as $e) {
                        $updated = substr_replace($updated, $e['replacement'], $e['start'], $e['end'] - $e['start']);
                    }
                    if ($this->settings->get('public_csp', true) && !$page['is_draft']) {
                        $updated = CspBuilder::applyPublicMetaCsp($updated);
                    }
                    $this->fs->writeSitePage($abs, $updated, false);
                    $state['fixed']++;
                }
            }
            return;
        }

        // Standalone HTML page
        $clean = Sanitizer::document($raw, [
            'embed_hosts' => $embedHosts,
            'allowed_plugin_ids' => $enabledPluginIds,
        ]);
        if ($clean !== $raw) {
            $state['findings'][] = ['path' => (string) $page['key'], 'kind' => 'standalone'];
            if ($apply) {
                $this->fs->writeSitePage($abs, $clean, false);
                $state['fixed']++;
            }
        }
    }

    /**
     * @param list<string> $embedHosts
     * @param array<string, mixed> $state
     */
    private function scanFooter(bool $apply, array $embedHosts, array &$state): void
    {
        // The shared footer block (FTR-2) is the footer once a template carries it.
        $block = $this->shared?->current(\WYSite\Content\SharedBlocks::FOOTER);
        if ($block !== null) {
            $state['scanned']++;
            $cleanBlock = Sanitizer::html($block, ['embed_hosts' => $embedHosts]);
            if (trim($cleanBlock) !== trim($block)) {
                $state['findings'][] = ['path' => 'shared:site-footer', 'kind' => 'shared-block'];
                if ($apply) {
                    $this->shared->sync(\WYSite\Content\SharedBlocks::FOOTER, $cleanBlock, false);
                    $state['fixed']++;
                }
            }
            return;
        }
        $footer = (string) $this->settings->get('footer_html', '');
        if ($footer === '') {
            return;
        }
        $state['scanned']++;
        $cleanFooter = Sanitizer::html($footer, ['embed_hosts' => $embedHosts]);
        if (trim($cleanFooter) !== trim($footer)) {
            $state['findings'][] = ['path' => 'settings:footer_html', 'kind' => 'setting'];
            if ($apply) {
                $this->settings->save(['footer_html' => $cleanFooter], false);
                $state['fixed']++;
            }
        }
    }
}
