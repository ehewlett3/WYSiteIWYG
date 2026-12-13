<?php
declare(strict_types=1);

namespace WYSite\Tools;

use DOMElement;
use InvalidArgumentException;
use WYSite\Content\PageIndex;
use WYSite\Html\ElementRemoval;
use WYSite\Html\HtmlParser;
use WYSite\Html\HtmlSplicer;
use WYSite\Storage\Backups;
use WYSite\Storage\Filesystem;
use WYSite\Storage\SitePath;
use function WYSite\h;

/**
 * Comprehensive Site Health & Migration Report:
 * - Broken internal links & missing local assets
 * - Accessibility checks (missing lang, missing img alt, empty links/buttons, skipped heading levels)
 * - Migration diagnostics (comment forms, search forms, dynamic forms, external embeds)
 * - One-click byte-splicing quick fixes (remove comment forms, remove or replace search forms, retarget form action)
 */
final class SiteReport
{
    public const FIXES = ['remove-comment-forms', 'remove-search-forms', 'replace-search-forms', 'retarget-forms'];

    public function __construct(
        private readonly Filesystem $fs,
        private readonly SitePath $paths,
        private readonly PageIndex $index,
        private readonly Backups $backups,
    ) {}

    /** @return array<string, mixed> */
    public function scan(): array
    {
        $brokenLinks = [];
        $missingAssets = [];
        $accessibility = [];
        $forms = [];
        $embeds = [];
        $root = $this->paths->rootPath();

        foreach ($this->index->allPublicPages(false) as $page) {
            $abs = (string) $page['abs_path'];
            $rel = (string) $page['path'];
            $raw = @file_get_contents($abs);
            if (!is_string($raw)) {
                continue;
            }
            $dom = HtmlParser::parseDocument($raw);

            // 1. Accessibility: <html lang>
            $lang = trim((string) $dom->documentElement?->getAttribute('lang'));
            if ($lang === '') {
                $accessibility[] = ['page' => $rel, 'issue' => 'Missing lang attribute on <html>'];
            }

            // 2. Broken internal links & empty links
            foreach ($dom->getElementsByTagName('a') as $a) {
                if (!$a instanceof DOMElement) {
                    continue;
                }
                $href = trim($a->getAttribute('href'));
                $label = trim($a->textContent) ?: trim($a->getAttribute('aria-label'));
                if ($label === '' && $a->getElementsByTagName('img')->length === 0 && $a->getElementsByTagName('svg')->length === 0) {
                    $accessibility[] = ['page' => $rel, 'issue' => 'Empty link with no text or aria-label (' . $href . ')'];
                }
                if ($href === '' || str_starts_with($href, '#') || preg_match('/^(?:https?:|mailto:|tel:|javascript:|data:)/i', $href)) {
                    continue;
                }
                $clean = preg_replace('/[?#].*$/', '', $href) ?? $href;
                $clean = ltrim($clean, './');
                if ($clean === '' || str_starts_with($clean, 'edit/')) {
                    continue;
                }
                if (!$this->localTargetExists($root, $clean)) {
                    $brokenLinks[] = ['page' => $rel, 'href' => $href];
                }
            }

            // 3. Missing local images & alt text
            foreach ($dom->getElementsByTagName('img') as $img) {
                if (!$img instanceof DOMElement) {
                    continue;
                }
                if (!$img->hasAttribute('alt')) {
                    $accessibility[] = ['page' => $rel, 'issue' => 'Image missing alt attribute (' . $img->getAttribute('src') . ')'];
                }
                $src = trim($img->getAttribute('src'));
                if ($src !== '' && !preg_match('/^(?:https?:|data:|blob:)/i', $src)) {
                    $clean = ltrim((string) (preg_replace('/[?#].*$/', '', $src) ?? $src), './');
                    if ($clean !== '' && !is_file($root . '/' . $clean)) {
                        $missingAssets[] = ['page' => $rel, 'asset' => $src];
                    }
                }
            }

            // 4. Skipped heading levels (e.g. h1 -> h3)
            $prevLevel = 0;
            foreach ($dom->getElementsByTagName('*') as $el) {
                if (!$el instanceof DOMElement) {
                    continue;
                }
                $t = strtolower($el->tagName);
                if (preg_match('/^h([1-6])$/', $t, $hm)) {
                    $lvl = (int) $hm[1];
                    if ($prevLevel > 0 && $lvl > $prevLevel + 1) {
                        $accessibility[] = ['page' => $rel, 'issue' => "Skipped heading level (h{$prevLevel} → h{$lvl})"];
                        break;
                    }
                    $prevLevel = $lvl;
                }
            }

            // 5. Forms (comment / search / contact forms that won't work statically)
            foreach ($dom->getElementsByTagName('form') as $form) {
                if (!$form instanceof DOMElement) {
                    continue;
                }
                $action = trim($form->getAttribute('action'));
                $id = strtolower($form->getAttribute('id'));
                $cls = strtolower($form->getAttribute('class'));
                $kind = 'form';
                if (str_contains($id, 'comment') || str_contains($cls, 'comment') || str_contains($action, 'wp-comments-post')) {
                    $kind = 'comment';
                } elseif (str_contains($cls, 'search') || str_contains($id, 'search') || strtolower($form->getAttribute('role')) === 'search') {
                    $kind = 'search';
                }
                $forms[] = ['page' => $rel, 'kind' => $kind, 'action' => $action ?: '(self)'];
            }

            // 6. Iframe embeds
            foreach ($dom->getElementsByTagName('iframe') as $ifr) {
                if ($ifr instanceof DOMElement) {
                    $embeds[] = ['page' => $rel, 'src' => trim($ifr->getAttribute('src'))];
                }
            }
        }

        return [
            'pages_scanned' => count($this->index->allPublicPages(false)),
            'broken_links' => $brokenLinks,
            'missing_assets' => $missingAssets,
            'accessibility' => array_slice($accessibility, 0, 200),
            'forms' => $forms,
            'embeds' => $embeds,
        ];
    }

    /**
     * One-click quick fix for forms a static site can't serve, on every page:
     * - remove-comment-forms: the whole reply block (heading, notes, form; WordPress's #respond) goes, and the
     *   comments area with it when it held nothing else. Existing comments stay.
     * - remove-search-forms: search forms go, with a widget that held only the search box.
     * - replace-search-forms: a DuckDuckGo search of $param (the site's domain) instead.
     * - retarget-forms: other forms send to $param (an absolute URL) instead.
     * Removals are byte-exact: the rest of each page stays as it was. One backup is taken first.
     *
     * @return array{fixed: int, pages: int, skipped: int, locked: int, backup_id: string}
     */
    public function applyFix(string $fixType, string $param = ''): array
    {
        if (!in_array($fixType, self::FIXES, true)) {
            throw new InvalidArgumentException('Unknown fix: ' . $fixType);
        }
        if ($fixType === 'replace-search-forms' && trim($param) === '') {
            throw new InvalidArgumentException('Give the domain the search should cover.');
        }
        if ($fixType === 'retarget-forms' && preg_match('/^https?:\/\//i', trim($param)) !== 1) {
            throw new InvalidArgumentException('Give the absolute URL the forms should send to.');
        }
        $backupId = $this->backups->create('report-fix-' . $fixType);
        $fixed = 0;
        $pagesChanged = 0;
        $skipped = 0;
        $locked = 0;

        $this->fs->withoutRevisions(function () use ($fixType, $param, &$fixed, &$pagesChanged, &$skipped, &$locked): void {
            foreach ($this->index->allPublicPages(false) as $page) {
                $abs = (string) $page['abs_path'];
                $raw = @file_get_contents($abs);
                if (!is_string($raw) || stripos($raw, '<form') === false) {
                    continue;
                }
                if (!$this->fs->permitsPage($abs, 'bulk')) {
                    $locked++;
                    continue;
                }

                $dom = HtmlParser::parseDocument($raw);
                $pathsToEdit = [];
                $toRemove = [];
                foreach ($dom->getElementsByTagName('form') as $form) {
                    if (!$form instanceof DOMElement) {
                        continue;
                    }
                    $action = trim($form->getAttribute('action'));
                    $id = strtolower($form->getAttribute('id'));
                    $cls = strtolower($form->getAttribute('class'));
                    $isComment = str_contains($id, 'comment') || str_contains($cls, 'comment') || str_contains($action, 'wp-comments-post');
                    $isSearch = str_contains($cls, 'search') || str_contains($id, 'search') || strtolower($form->getAttribute('role')) === 'search';

                    if ($fixType === 'remove-comment-forms' && $isComment) {
                        $toRemove[] = self::replyBlock($form);
                    } elseif ($fixType === 'remove-search-forms' && $isSearch && !$isComment) {
                        $toRemove[] = $form;
                    } elseif ($fixType === 'replace-search-forms' && $isSearch && trim($param) !== '') {
                        $domain = trim(preg_replace('#^https?://#i', '', trim($param)), '/');
                        $rep = '<form class="wysite-search-form" action="https://duckduckgo.com/" method="get" target="_blank" rel="noopener">'
                            . '<input type="hidden" name="sites" value="' . h($domain) . '">'
                            . '<input type="search" name="q" placeholder="Search site…" aria-label="Search site">'
                            . '<button type="submit">Search</button></form>';
                        $pathsToEdit[] = ['path' => HtmlParser::domPath($form), 'replacement' => $rep, 'outer' => true];
                    } elseif ($fixType === 'retarget-forms' && !$isComment && !$isSearch && preg_match('/^https?:\/\//i', trim($param))) {
                        $form->setAttribute('action', trim($param));
                        $pathsToEdit[] = ['path' => HtmlParser::domPath($form), 'replacement' => HtmlParser::outerHtml($form), 'outer' => true];
                    }
                }

                if ($toRemove !== []) {
                    $r = ElementRemoval::remove($raw, $dom, $toRemove);
                    $skipped += $r['skipped'];
                    if ($r['removed'] > 0) {
                        $this->fs->writeSitePage($abs, $r['html'], false);
                        $fixed += $r['removed'];
                        $pagesChanged++;
                    }
                    continue;
                }
                if ($pathsToEdit === []) {
                    continue;
                }
                $current = $raw;
                $changedHere = false;
                foreach (array_reverse($pathsToEdit) as $edit) {
                    $spliced = HtmlSplicer::spliceByDomPath($current, $edit['path'], $edit['replacement'], $edit['outer']);
                    if ($spliced !== null && $spliced !== $current) {
                        $current = $spliced;
                        $fixed++;
                        $changedHere = true;
                    }
                }
                if ($changedHere) {
                    $this->fs->writeSitePage($abs, $current, false);
                    $pagesChanged++;
                }
            }
        });

        return ['fixed' => $fixed, 'pages' => $pagesChanged, 'skipped' => $skipped, 'locked' => $locked, 'backup_id' => $backupId];
    }

    /**
     * One line for the dashboard and the CLI.
     *
     * @param array{fixed: int, pages: int, skipped: int, locked?: int, backup_id: string} $res
     */
    public static function fixSummary(string $fixType, array $res): string
    {
        $what = match ($fixType) {
            'remove-comment-forms' => sprintf('Removed %d comment form(s) from %d page(s).', $res['fixed'], $res['pages']),
            'remove-search-forms' => sprintf('Removed %d search box(es) from %d page(s).', $res['fixed'], $res['pages']),
            default => sprintf('Updated %d form(s) on %d page(s).', $res['fixed'], $res['pages']),
        };
        if ($res['skipped'] > 0) {
            $what .= sprintf(' %d could not be located exactly in their page and were left as they were.', $res['skipped']);
        }
        if ((int) ($res['locked'] ?? 0) > 0) {
            $what .= sprintf(' %d locked page(s) were left as they were.', (int) $res['locked']);
        }
        return $what . ' Backup: ' . $res['backup_id'] . '.';
    }

    /** A comment form's reply block (WordPress: div#respond.comment-respond, with its heading and notes), else the form. */
    private static function replyBlock(DOMElement $form): DOMElement
    {
        for ($a = $form->parentNode; $a instanceof DOMElement && strtolower($a->tagName) !== 'body'; $a = $a->parentNode) {
            if ($a->getAttribute('id') === 'respond' || preg_match('/(?:^|\s)comment-respond(?:\s|$)/', $a->getAttribute('class')) === 1) {
                return $a;
            }
        }
        return $form;
    }

    private function localTargetExists(string $root, string $cleanRel): bool
    {
        $trimmed = trim($cleanRel, '/');
        if ($trimmed === '') {
            return is_file($root . '/index.html') || is_file($root . '/index.htm');
        }
        return is_file($root . '/' . $trimmed)
            || is_file($root . '/' . $trimmed . '/index.html')
            || is_file($root . '/' . $trimmed . '/index.htm')
            || is_file($root . '/' . $trimmed . '.html');
    }
}
