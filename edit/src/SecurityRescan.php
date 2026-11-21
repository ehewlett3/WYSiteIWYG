<?php
declare(strict_types=1);

namespace WYSiteIWYG;

use RuntimeException;

/**
 * SEC-1d: re-run the sanitizer over content saved or imported before a
 * sanitizer fix. Only blocks/files where the sanitizer removes active content
 * (scripts, handlers, unsafe URLs, parser-differential constructs) are reported
 * or rewritten; formatting-only differences are ignored, so a dry run lists real
 * problems and an apply run leaves clean content byte-for-byte alone.
 */
final class SecurityRescan
{
    private string $rootPath;
    private string $editPath;
    private BlockRepository $repository;
    private SiteSettings $settings;

    public function __construct(string $rootPath, string $editPath, BlockRepository $repository, SiteSettings $settings)
    {
        $this->rootPath = rtrim($rootPath, '/');
        $this->editPath = rtrim($editPath, '/');
        $this->repository = $repository;
        $this->settings = $settings;
    }

    /**
     * @param string[] $importedFiles root-relative unmanaged files created by the crawler
     * @return array{blocks: array<int, array{path:string, block:string, removed:string[]}>, files: array<int, array{path:string, removed:string[]}>, skipped: string[], templates: array<int, array{path:string, removed:string[]}>, footer: string[]}
     */
    public function run(array $importedFiles, bool $apply): array
    {
        $report = self::emptyReport();
        foreach ($this->targets($importedFiles) as $target) {
            $this->scanTarget($target, $apply, $report);
        }

        return $report;
    }

    /*
     * THM-3: run() in resumable pieces for the security-rescan job (CoreJobs):
     * targets(), then scanTarget() for each. Repeating a target is harmless:
     * cleaned content has nothing left to remove.
     */

    /** @return array{blocks: array, files: array, skipped: string[], templates: array, footer: string[]} */
    public static function emptyReport(): array
    {
        return ['blocks' => [], 'files' => [], 'skipped' => [], 'templates' => [], 'footer' => []];
    }

    /**
     * Everything run() checks, in order: pages and drafts, crawled HTML files,
     * the active templates, and the footer setting.
     *
     * @param string[] $importedFiles
     * @return array<int, array{kind:string, path:string}>
     */
    public function targets(array $importedFiles): array
    {
        $paths = array_column($this->repository->listPages(), 'path');
        foreach ($this->repository->listDrafts() as $draft) {
            $paths[] = (string) $draft['path'];
        }
        $targets = [];
        foreach (array_unique(array_map('strval', $paths)) as $path) {
            $targets[] = ['kind' => 'page', 'path' => $path];
        }
        foreach ($importedFiles as $relative) {
            $targets[] = ['kind' => 'file', 'path' => (string) $relative];
        }
        foreach (glob($this->editPath . '/templates/*.html') ?: [] as $template) {
            $targets[] = ['kind' => 'template', 'path' => basename($template)];
        }
        $targets[] = ['kind' => 'footer', 'path' => ''];

        return $targets;
    }

    /** Check (and with $apply, clean) one target from targets(), adding findings to $report. */
    public function scanTarget(array $target, bool $apply, array &$report): void
    {
        $path = (string) $target['path'];
        switch ((string) $target['kind']) {
            case 'page':
                try {
                    $page = $this->repository->getPage($path);
                } catch (RuntimeException) {
                    return;
                }
                $adminOnly = $this->repository->adminOnlyBlocks($page['meta']);
                foreach ($page['blocks'] as $block) {
                    if (in_array($block['name'], $adminOnly, true)) {
                        continue; // raw-HTML blocks are deliberately unsanitized
                    }
                    $clean = Sanitizer::html((string) $block['content']);
                    if (!Sanitizer::lastRemovedActiveContent()) {
                        continue;
                    }
                    $report['blocks'][] = ['path' => $path, 'block' => (string) $block['name'], 'removed' => array_values(array_unique(Sanitizer::lastFindings()))];
                    if ($apply) {
                        $this->repository->updateBlock($path, (string) $block['name'], $clean);
                    }
                }
                return;

            case 'file':
                if (preg_match('/\.html?$/i', $path) !== 1 || !is_file($this->rootPath . '/' . $path)) {
                    return;
                }
                $html = (string) file_get_contents($this->rootPath . '/' . $path);
                if (str_contains($html, 'WYSITE:BEGIN')) {
                    return; // became a managed page; covered above
                }
                if ((bool) $this->settings->get('keep_imported_scripts')) {
                    $report['skipped'][] = $path;
                    return;
                }
                try {
                    $clean = Sanitizer::document($html);
                } catch (RuntimeException) {
                    $clean = '';
                }
                if (!Sanitizer::lastRemovedActiveContent() && $clean !== '') {
                    return;
                }
                $report['files'][] = ['path' => $path, 'removed' => array_values(array_unique(Sanitizer::lastFindings())) ?: ['unparseable markup']];
                if ($apply && $clean !== '') {
                    Filesystem::writeSitePage($this->rootPath . '/' . $path, $clean);
                }
                return;

            case 'template':
                $template = $this->editPath . '/templates/' . basename($path);
                if (!is_file($template)) {
                    return;
                }
                $clean = Sanitizer::document((string) file_get_contents($template));
                if (!Sanitizer::lastRemovedActiveContent()) {
                    return;
                }
                $report['templates'][] = ['path' => 'edit/templates/' . basename($template), 'removed' => array_values(array_unique(Sanitizer::lastFindings()))];
                if ($apply) {
                    Filesystem::writeSitePage($template, $clean);
                }
                return;

            case 'footer':
                $cleanFooter = Sanitizer::html((string) $this->settings->get('footer_html'));
                if (Sanitizer::lastRemovedActiveContent()) {
                    $report['footer'] = array_values(array_unique(Sanitizer::lastFindings()));
                    if ($apply) {
                        $this->settings->update(['footer_html' => $cleanFooter]);
                    }
                }
                return;
        }
    }

    public static function count(array $report): int
    {
        return count($report['blocks']) + count($report['files']) + count($report['templates']) + ($report['footer'] !== [] ? 1 : 0);
    }
}
