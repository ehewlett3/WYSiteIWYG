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
    ) {}

    /**
     * @param list<string> $enabledPluginIds
     * @return array{scanned: int, findings: list<array{path: string, kind: string}>, fixed: int, backup_id: string}
     */
    public function run(bool $apply = false, array $enabledPluginIds = []): array
    {
        $embedHosts = (array) $this->settings->get('embed_hosts', []);
        $backupId = $apply ? $this->backups->create('security-rescan') : '';
        $scanned = 0;
        $fixed = 0;
        $findings = [];

        $work = function () use ($apply, $embedHosts, $enabledPluginIds, &$scanned, &$fixed, &$findings): void {
            // 1. Site pages & drafts
            foreach ($this->index->all(true) as $page) {
                $abs = (string) $page['abs_path'];
                $raw = @file_get_contents($abs);
                if (!is_string($raw)) {
                    continue;
                }
                $scanned++;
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
                        $findings[] = ['path' => (string) $page['key'], 'kind' => 'block'];
                        if ($apply) {
                            usort($edits, static fn(array $a, array $b): int => $b['start'] <=> $a['start']);
                            foreach ($edits as $e) {
                                $updated = substr_replace($updated, $e['replacement'], $e['start'], $e['end'] - $e['start']);
                            }
                            if ($this->settings->get('public_csp', true) && !$page['is_draft']) {
                                $updated = CspBuilder::applyPublicMetaCsp($updated);
                            }
                            $this->fs->writeSitePage($abs, $updated, false);
                            $fixed++;
                        }
                    }
                } else {
                    // Standalone HTML page
                    $clean = Sanitizer::document($raw, [
                        'embed_hosts' => $embedHosts,
                        'allowed_plugin_ids' => $enabledPluginIds,
                    ]);
                    if ($clean !== $raw) {
                        $findings[] = ['path' => (string) $page['key'], 'kind' => 'standalone'];
                        if ($apply) {
                            $this->fs->writeSitePage($abs, $clean, false);
                            $fixed++;
                        }
                    }
                }
            }

            // 2. Footer HTML setting
            $footer = (string) $this->settings->get('footer_html', '');
            if ($footer !== '') {
                $scanned++;
                $cleanFooter = Sanitizer::html($footer, ['embed_hosts' => $embedHosts]);
                if (trim($cleanFooter) !== trim($footer)) {
                    $findings[] = ['path' => 'settings:footer_html', 'kind' => 'setting'];
                    if ($apply) {
                        $this->settings->save(['footer_html' => $cleanFooter], false);
                        $fixed++;
                    }
                }
            }
        };

        if ($apply) {
            $this->fs->withoutRevisions($work);
        } else {
            $work();
        }

        return [
            'scanned' => $scanned,
            'findings' => $findings,
            'fixed' => $fixed,
            'backup_id' => $backupId,
        ];
    }
}
