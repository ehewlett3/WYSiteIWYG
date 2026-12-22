<?php
declare(strict_types=1);

namespace WYSite\Content;

use WYSite\Html\MarkerCodec;
use WYSite\Security\Sanitizer;
use WYSite\Storage\Backups;
use WYSite\Storage\Filesystem;
use WYSite\Storage\SettingsStore;
use WYSite\Storage\SitePath;
use function WYSite\h;

/**
 * Shared blocks (FTR-1): marked regions such as the footer that are edited in place on any adopted page
 * and applied to every page in the theme, the way the main menu always has been.
 *
 *   <!-- WYSITE:BEGIN name="site-footer" type="shared" label="Footer" -->…<!-- WYSITE:END name="site-footer" -->
 *
 * The active templates (edit/templates/*.html) hold the canonical copy. sync() writes a new version into every
 * template and every adopted page that carries the block; standalone and exclude_template pages are never
 * touched, and fully locked pages are skipped. Any theme may define more shared blocks (a header strip, a
 * sidebar) with no further core work. In theme source files, {{FOOTER}} marks where the shared footer goes.
 */
final class SharedBlocks
{
    public const TYPE = 'shared';
    public const FOOTER = 'site-footer';
    public const FOOTER_LABEL = 'Footer';

    public function __construct(
        private readonly Filesystem $fs,
        private readonly SitePath $paths,
        private readonly PageIndex $index,
        private readonly SettingsStore $settings,
        private readonly Backups $backups,
    ) {}

    /** @param array<string, mixed> $block a block from MarkerCodec::parseBlocks() */
    public static function isShared(array $block): bool
    {
        return (string) ($block['type'] ?? '') === self::TYPE;
    }

    /** The marked block, inline (no added whitespace, so a page's bytes stay as they were apart from markers). */
    public static function marked(string $name, string $label, string $html): string
    {
        return '<!-- WYSITE:BEGIN name="' . h($name) . '" type="' . self::TYPE . '" label="' . h($label) . '" -->'
            . $html
            . '<!-- WYSITE:END name="' . h($name) . '" -->';
    }

    private ?NavigationService $scope = null;

    /** Area themes (THM-A): each theme's templates hold its own shared blocks; NavigationService knows the scopes. */
    public function setScope(NavigationService $scope): void
    {
        $this->scope = $scope;
    }

    private function scopeDir(?string $dir): string
    {
        return $dir ?? ($this->paths->editPath() . '/templates');
    }

    /** @return list<string> the active template files of a theme (the site's by default) */
    private function templateFiles(?string $dir = null): array
    {
        $dir = $this->scopeDir($dir);
        return is_dir($dir) ? (glob($dir . '/*.html') ?: []) : [];
    }

    /** @param array<string, mixed> $page */
    private function inScope(array $page, ?string $dir): bool
    {
        return $this->scope === null || $this->scope->pageInScope($page, $this->scopeDir($dir));
    }

    /**
     * The canonical content of a shared block: from the active templates, else from the first adopted page that
     * carries it, else null.
     */
    public function current(string $name, ?string $dir = null): ?string
    {
        foreach ($this->templateFiles($dir) as $file) {
            $content = $this->blockIn((string) @file_get_contents($file), $name);
            if ($content !== null) {
                return $content;
            }
        }
        foreach ($this->index->adoptedPages(false, false) as $page) {
            if (!$this->inScope($page, $dir)) {
                continue;
            }
            $content = $this->blockIn((string) @file_get_contents((string) $page['abs_path']), $name);
            if ($content !== null) {
                return $content;
            }
        }
        return null;
    }

    /** The footer: the shared block if there is one, else the old footer setting, else a copyright line. */
    public function footerHtml(?string $dir = null): string
    {
        $block = $this->current(self::FOOTER, $dir);
        if ($block !== null) {
            return $block;
        }
        // Normalized the way every saved block is, so a security rescan finds nothing to change in it.
        return Sanitizer::html($this->legacyFooter());
    }

    /** What {{FOOTER}} rendered before shared blocks: the footer_html setting, else "© year site name". */
    public function legacyFooter(): string
    {
        $custom = trim((string) $this->settings->get('footer_html', ''));
        if ($custom !== '') {
            return $custom;
        }
        return '<p>&copy; ' . gmdate('Y') . ' ' . h((string) $this->settings->get('site_name', 'My Site')) . '</p>';
    }

    /** True for an empty footer or the plain "© <year> <site name>" line WYSite starts with. */
    public static function isDefaultFooter(string $html): bool
    {
        $html = trim($html);
        return $html === '' || preg_match('#^<p>(?:&copy;|©) \d{4} [^<]*</p>$#u', $html) === 1;
    }

    /** The marked footer block, ready to stand in for {{FOOTER}}. */
    public function footerBlock(?string $dir = null): string
    {
        return self::marked(self::FOOTER, self::FOOTER_LABEL, $this->footerHtml($dir));
    }

    /**
     * Names and labels of the shared blocks in the active templates.
     *
     * @return array<string, string> name => label
     */
    public function names(?string $dir = null): array
    {
        $out = [];
        foreach ($this->templateFiles($dir) as $file) {
            foreach (MarkerCodec::parseBlocks((string) @file_get_contents($file)) as $b) {
                if (self::isShared($b)) {
                    $out[(string) $b['name']] = (string) $b['label'];
                }
            }
        }
        return $out;
    }

    /**
     * Write a new version of a shared block into every active template and every adopted page that carries it.
     * Standalone and exclude_template pages are left alone; fully locked pages are skipped and counted.
     *
     * @return array{updated_pages: int, updated_templates: int, locked_pages: int, backup_id: string}
     */
    public function sync(string $name, string $html, bool $backup = true, bool $pagesToo = true, ?string $dir = null): array
    {
        $backupId = $backup ? $this->backups->create('shared-' . preg_replace('/[^a-z0-9-]+/i', '-', $name)) : '';
        $updatedTemplates = 0;
        $updatedPages = 0;
        $lockedPages = 0;

        $this->fs->withoutRevisions(function () use ($name, $html, $pagesToo, $dir, &$updatedTemplates, &$updatedPages, &$lockedPages): void {
            foreach ($this->templateFiles($dir) as $file) {
                $raw = @file_get_contents($file);
                if (!is_string($raw) || $this->blockIn($raw, $name) === null) {
                    continue;
                }
                $updated = MarkerCodec::replaceBlock($raw, $name, $html);
                if ($updated !== null && $updated !== $raw) {
                    $this->fs->atomicWrite($file, $updated);
                    $updatedTemplates++;
                }
            }
            foreach ($pagesToo ? $this->index->adoptedPages(true, true) : [] as $page) {
                if (!$this->inScope($page, $dir)) {
                    continue; // pages of another theme keep that theme's copy
                }
                $abs = (string) $page['abs_path'];
                $raw = @file_get_contents($abs);
                if (!is_string($raw) || $this->blockIn($raw, $name) === null) {
                    continue;
                }
                $updated = MarkerCodec::replaceBlock($raw, $name, $html);
                if ($updated === null || $updated === $raw) {
                    continue;
                }
                if (!$this->fs->permitsPage($abs, 'shared-sync')) {
                    $lockedPages++;
                    continue;
                }
                $this->fs->writeSitePage($abs, $updated, false);
                $updatedPages++;
            }
        });

        return [
            'updated_pages' => $updatedPages,
            'updated_templates' => $updatedTemplates,
            'locked_pages' => $lockedPages,
            'backup_id' => $backupId,
        ];
    }

    /**
     * A shared block saved on a member-area page (area pages keep their own look, so a "theme" is the area): the
     * same content goes to every other page in the area that carries the block, and to the area's template for
     * new pages. Each page is written on its own, with a revision, and is checked like any other edit: a locked page
     * or one the editor's portal account can't edit is left as it was and counted. Never touches site pages.
     *
     * $themeTemplates are the area theme's own templates (edit/templates/@<area>/, when the area has a theme): written
     * as WYSite's own files, like the site's templates.
     *
     * @param list<string> $files absolute paths: the area's other pages and its _template.html
     * @param list<string> $themeTemplates absolute paths of the area theme's templates
     * @return array{updated_pages: int, updated_templates: int, locked_pages: int}
     */
    public function syncFiles(string $name, string $html, array $files, array $themeTemplates = []): array
    {
        $updatedPages = 0;
        $updatedTemplates = 0;
        $skipped = 0;
        foreach ($themeTemplates as $file) {
            $raw = @file_get_contents($file);
            if (!is_string($raw) || $this->blockIn($raw, $name) === null) {
                continue;
            }
            $updated = MarkerCodec::replaceBlock($raw, $name, $html);
            if ($updated !== null && $updated !== $raw) {
                $this->fs->atomicWrite($file, $updated);
                $updatedTemplates++;
            }
        }
        foreach ($files as $abs) {
            $raw = @file_get_contents($abs);
            if (!is_string($raw) || $this->blockIn($raw, $name) === null) {
                continue;
            }
            $updated = MarkerCodec::replaceBlock($raw, $name, $html);
            if ($updated === null || $updated === $raw) {
                continue;
            }
            if (!$this->fs->permitsPage($abs, 'shared-sync')) {
                $skipped++;
                continue;
            }
            try {
                $this->fs->writeSitePage($abs, $updated, false);
            } catch (\RuntimeException) {
                $skipped++; // refused by its lock or by the membership provider
                continue;
            }
            if (str_starts_with(basename($abs), '_')) {
                $updatedTemplates++;
            } else {
                $updatedPages++;
            }
        }
        return ['updated_pages' => $updatedPages, 'updated_templates' => $updatedTemplates, 'locked_pages' => $skipped];
    }

    public function footerMigrated(): bool
    {
        return (string) $this->settings->stateGet('footer_migrated_at', '') !== '';
    }

    /**
     * One-time upgrade (FTR-2), idempotent: the active templates' {{FOOTER}} becomes the marked footer block
     * holding today's footer, and adopted pages get the markers around their footer. A page whose footer can't
     * be found exactly once is re-rendered from its template instead. The footer_html setting is kept for
     * rollback but no longer read once a template carries the block.
     *
     * @param callable(string): void|null $rerender re-renders one adopted page from its template (by key)
     * @return array{templates: int, pages: int, rerendered: int, locked: int, backup_id: string, already: bool}
     */
    public function migrateFooter(?callable $rerender = null): array
    {
        $result = ['templates' => 0, 'pages' => 0, 'rerendered' => 0, 'locked' => 0, 'backup_id' => '', 'already' => false];
        $needsTemplates = [];
        foreach ($this->templateFiles() as $file) {
            if (str_contains((string) @file_get_contents($file), '{{FOOTER}}')) {
                $needsTemplates[] = $file;
            }
        }
        // Only pages whose template has (or is about to get) the footer block need it.
        $dir = $this->paths->editPath() . '/templates';
        $kindHasFooter = [];
        foreach (['home' => 'home.html', 'page' => 'page.html', 'blog-post' => 'blog-post.html', 'blog' => 'blog-index.html'] as $kind => $f) {
            $file = is_file($dir . '/' . $f) ? $dir . '/' . $f : ($kind === 'home' ? $dir . '/page.html' : '');
            $raw = $file !== '' ? (string) @file_get_contents($file) : '';
            $kindHasFooter[$kind] = str_contains($raw, '{{FOOTER}}') || $this->blockIn($raw, self::FOOTER) !== null;
        }
        $needsPages = [];
        foreach ($this->index->adoptedPages(true, true) as $page) {
            if (empty($kindHasFooter[(string) ($page['kind'] ?? 'page')])) {
                continue;
            }
            $raw = (string) @file_get_contents((string) $page['abs_path']);
            if ($this->blockIn($raw, self::FOOTER) === null) {
                $needsPages[] = $page;
            }
        }
        if ($needsTemplates === [] && $needsPages === []) {
            if (!$this->footerMigrated()) {
                $this->settings->stateSave(['footer_migrated_at' => gmdate('c')]);
            }
            $result['already'] = true;
            return $result;
        }

        $footer = $this->footerHtml();
        $legacy = $this->legacyFooter();
        $result['backup_id'] = $this->backups->create('footer-shared-block');

        $this->fs->withoutRevisions(function () use ($needsTemplates, $needsPages, $footer, $legacy, $rerender, &$result): void {
            $block = self::marked(self::FOOTER, self::FOOTER_LABEL, $footer);
            foreach ($needsTemplates as $file) {
                $raw = (string) @file_get_contents($file);
                $this->fs->atomicWrite($file, str_replace('{{FOOTER}}', $block, $raw));
                $result['templates']++;
            }
            foreach ($needsPages as $page) {
                $abs = (string) $page['abs_path'];
                if (!$this->fs->permitsPage($abs, 'shared-sync')) {
                    $result['locked']++;
                    continue;
                }
                $raw = (string) @file_get_contents($abs);
                $spliced = $this->wrapFooterInPage($raw, $legacy, $footer) ?? ($legacy !== $footer ? $this->wrapFooterInPage($raw, $footer, $footer) : null);
                if ($spliced !== null) {
                    $this->fs->writeSitePage($abs, $spliced, false);
                    $result['pages']++;
                } elseif ($rerender !== null) {
                    try {
                        $rerender((string) $page['key']);
                        $result['rerendered']++;
                    } catch (\Throwable) {
                        // A page that can't be re-rendered keeps its old footer and is retried next time.
                    }
                }
            }
        });

        $this->settings->stateSave(['footer_migrated_at' => gmdate('c')]);
        return $result;
    }

    /**
     * Replace the footer's exact HTML ($footer) with the marked shared block holding $canonical, if it occurs
     * exactly once inside the page's last <footer> (or, without one, in the whole page). Nothing else in the page
     * changes. Returns null when it can't be found exactly once.
     */
    private function wrapFooterInPage(string $html, string $footer, string $canonical): ?string
    {
        $footer = trim($footer);
        if ($footer === '') {
            return null;
        }
        $start = 0;
        $end = strlen($html);
        if (preg_match_all('/<footer\b[^>]*>/i', $html, $m, PREG_OFFSET_CAPTURE) && count($m[0]) >= 1) {
            $last = end($m[0]);
            $start = (int) $last[1];
            $close = stripos($html, '</footer>', $start);
            $end = $close === false ? $end : $close;
        }
        $region = substr($html, $start, $end - $start);
        if (substr_count($region, $footer) !== 1) {
            return null;
        }
        $pos = $start + strpos($region, $footer);
        return substr($html, 0, $pos)
            . self::marked(self::FOOTER, self::FOOTER_LABEL, $canonical)
            . substr($html, $pos + strlen($footer));
    }

    private function blockIn(string $html, string $name): ?string
    {
        if (!str_contains($html, 'WYSITE:BEGIN')) {
            return null;
        }
        foreach (MarkerCodec::parseBlocks($html) as $b) {
            // A member area's themed pages share their menu block the same way (PageService::saveBlock()).
            if ((string) $b['name'] === $name && (self::isShared($b) || (string) ($b['type'] ?? '') === 'menu')) {
                return trim((string) $b['content']);
            }
        }
        return null;
    }
}
