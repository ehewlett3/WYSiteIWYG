<?php
declare(strict_types=1);

namespace WYSite\Content;

use WYSite\Html\HtmlSplicer;
use WYSite\Html\MarkerCodec;
use WYSite\Html\UrlLocalizer;
use WYSite\Security\Csrf;
use WYSite\Security\EditLocks;
use WYSite\Security\PageLocks;
use WYSite\Security\Sanitizer;
use WYSite\Storage\SettingsStore;
use function WYSite\h;

/**
 * Renders any page (theme-adopted OR standalone HTML!) for:
 * 1. Live Visual Editing (injects isolated editor-chrome.css, prosemirror-editor.css,
 *    JSON_HEX_TAG-safe WYSITE_PREVIEW_CONTEXT, nonced editor-shell.js, bottom Studio bar,
 *    block wrappers, and template TIDs on adopted pages).
 * 2. Clean Read-Only Theme Preview (?readonly=1 — zero editor bars, buttons, or scripts!).
 */
final class PreviewRenderer
{
    public function __construct(
        private readonly PageService $pages,
        private readonly SettingsStore $settings,
        private readonly EditLocks $locks,
        private readonly string $appBaseUrl,
        private readonly string $siteBaseUrl,
        private readonly ?PageLocks $pageLocks = null,
    ) {}

    /** @var (\Closure(string, array<string, mixed>): array{ok: bool, code: string, reason: string, signed_in: bool})|null */
    private ?\Closure $areaCheck = null;

    /** Member-area pages (PA-3): who may edit is asked of the membership provider. */
    public function setAreaCheck(\Closure $check): void
    {
        $this->areaCheck = $check;
    }

    /**
     * Render a page for the Live Visual Editor.
     *
     * @param array{username: string, is_admin: bool, role: string} $user
     * @return array{html: string, nonce: string}
     */
    public function renderLiveEditor(string $pageKey, array $user, bool $inFrame = false): array
    {
        $page = $this->pages->readForEditing($pageKey, (bool) $user['is_admin']);
        $html = $page['html'];
        $nonce = bin2hex(random_bytes(16));
        // Resolve relative URLs exactly as the live page does (its own <base>, else its folder) — computed
        // before stripPublicCspAndBase() removes the page's <base>.
        $isArea = !empty($page['area']);
        // Member-area pages load their images and styles from the area's URL (served by the membership app).
        $previewBaseHref = $isArea
            ? substr((string) $page['url'], 0, (int) strrpos((string) $page['url'], '/') + 1)
            : $this->pageBaseHref($html, (string) $page['url']);

        // A member-area page in its area's theme is edited in place like any area page: its content blocks, and its
        // shared blocks for the whole area. The rest comes from the area's templates and isn't edited here.
        $isAdopted = ($page['mode'] ?? '') === 'adopted' && !$isArea;
        $templateHash = '';
        $themeScripts = '';

        // Strip public meta CSP & old relative <base> so the preview runs under our nonced preview CSP
        $html = $this->stripPublicCspAndBase($html);

        // On adopted pages, re-render with template element IDs (data-wysite-tid) so admins can edit
        // shared template chrome (header/nav/footer/sections) accurately via byte-splicing, and with
        // data-wysite-field on elements showing per-page/site values (title, footer, logo...). Done for
        // every user: without it a non-admin's click on theme chrome would fall through to a page-scoped
        // edit that the next rebuild silently discards.
        if ($isAdopted) {
            $tplPath = $this->pages->activeTemplatePath((string) $page['kind'], (string) $page['key']);
            if (is_file($tplPath)) {
                $tplRaw = @file_get_contents($tplPath);
                if (is_string($tplRaw)) {
                    $templateHash = sha1($tplRaw);
                    $annotatedTpl = $this->annotateTemplateWithTids($tplRaw);
                    $html = $this->pages->renderExistingPageFromTemplate(
                        $page,
                        $page['meta'],
                        (string) $page['kind'],
                        (array) $page['tags'],
                        $annotatedTpl,
                        null,
                        null,
                        true
                    );
                    $html = $this->stripPublicCspAndBase($html);
                    $html = $this->carryOverStylesheets($page['html'], $html);
                    // The template's menu is page-neutral; this page's own marks the current link.
                    foreach ($page['blocks'] as $b) {
                        if ($b['name'] === 'main-menu') {
                            $html = MarkerCodec::replaceBlock($html, 'main-menu', (string) $b['content']) ?? $html;
                        }
                    }
                    $themeScripts = $this->themeScripts($tplRaw, $nonce);
                }
            }
        }

        // Remove active inline scripts from standalone/imported pages inside the editor preview (CSP defense-in-depth)
        $html = preg_replace('/<script\b[^>]*>.*?<\/script>/si', '', $html) ?? $html;

        // Page locks (LCK-3): a full lock makes the editor read-only; a layout lock only rules out adoption.
        $pageLock = $this->pageLocks?->ruleFor((string) $page['key']);
        if ($pageLock !== null && ($pageLock['level'] ?? 'none') === 'none') {
            $pageLock = null;
        }
        $readOnly = $pageLock !== null && $pageLock['level'] === 'full';
        $readOnlyReason = $readOnly
            ? 'This page is fully locked (rule for ' . PageLocks::describePath((string) $pageLock['path']) . '), so it is read-only.' . (!empty($user['is_admin']) ? ' Unlock it under Settings → Locks.' : ' An administrator can unlock it.')
            : '';
        $areaNotice = '';
        if ($isArea) {
            $check = $this->areaCheck !== null
                ? ($this->areaCheck)((string) $page['key'], $user)
                : ['ok' => false, 'code' => 'no-provider', 'reason' => 'Member-area pages are read-only here.', 'signed_in' => false];
            if (!$check['ok'] && !$readOnly) {
                $readOnly = true;
                $readOnlyReason = $check['reason'];
            }
            if (!$check['signed_in']) {
                $areaNotice = 'Sign in to the portal (in this browser) to see this page\'s images.';
            }
        }

        // Wrap WYSITE:BEGIN/END editable blocks in edit regions (skipping inside <head>)
        $blocksMeta = [];
        $adminBlocks = MarkerCodec::parseAdminBlocks($page['meta']);
        $html = $this->wrapEditableBlocks($html, $blocksMeta, $adminBlocks, $user['is_admin'], $isAdopted, $readOnly, $isArea);
        $bodyEnd = $themeScripts === '' ? false : strripos($html, '</body>');
        if ($bodyEnd !== false) {
            $html = substr_replace($html, $themeScripts, $bodyEnd, 0);
        }

        // Compute base href pointing at the site root so all base-relative assets resolve cleanly
        $siteBaseHref = rtrim($this->siteBaseUrl, '/') . '/';
        $appBase = rtrim($this->appBaseUrl, '/');

        // Acquire/inspect advisory edit lock
        $otherLock = $this->locks->activeFor($page['key'], $user['username']);

        $context = [
            'appUrl' => $appBase,
            'siteBaseUrl' => $siteBaseHref,
            'pageKey' => $page['key'],
            'pagePath' => $page['path'],
            'pageUrl' => $page['url'],
            'pageTitle' => $page['title'],
            'pageKind' => $page['kind'],
            'pageMode' => $page['mode'], // 'adopted' | 'standalone_marked' | 'standalone'
            'isAdopted' => $isAdopted,
            'isDraft' => (bool) $page['is_draft'],
            'isUnlisted' => (bool) $page['is_unlisted'],
            'csrfToken' => Csrf::token(),
            'username' => $user['username'],
            'isAdmin' => (bool) $user['is_admin'],
            'fileHash' => $page['hash'],
            'templateHash' => $templateHash,
            'blocks' => $blocksMeta,
            'lockHolder' => $otherLock['holder'] ?? null,
            'inFrame' => $inFrame,
            'studioTheme' => (string) $this->settings->workspaceTheme(),
            'publicLiveUrl' => $isArea ? (string) $page['url'] : $siteBaseHref . ltrim((string) $page['url'], '/'),
            'detailsUrl' => $appBase . '/index.php?action=page-details&path=' . rawurlencode((string) $page['key']),
            'adoptUrl' => $isArea || !$user['is_admin'] ? '' : $appBase . '/index.php?action=import-adopt&path=' . rawurlencode((string) $page['key']),
            'pageLock' => $pageLock === null ? null : [
                'level' => $pageLock['level'],
                'rule' => PageLocks::describePath((string) $pageLock['path']),
                'note' => (string) ($pageLock['note'] ?? ''),
                'unlockUrl' => $appBase . '/index.php?action=settings&tab=locks&page=' . rawurlencode((string) $page['key']) . '#ws-unlock',
            ],
            'readOnly' => $readOnly,
            'readOnlyReason' => $readOnlyReason,
            'area' => $isArea ? (string) $page['area'] : '',
            'areaNotice' => $areaNotice,
        ];

        // JSON_HEX_TAG prevents </script> breakout!
        $contextJson = json_encode($context, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP);

        $headInjection = "\n  <link rel=\"stylesheet\" href=\"" . h($appBase . '/assets/prosemirror-editor.css') . "\">\n"
            . "  <link rel=\"stylesheet\" href=\"" . h($appBase . '/assets/editor-chrome.css') . "\">\n"
            . "  <script nonce=\"" . h($nonce) . "\">window.WYSITE_PREVIEW_CONTEXT = " . $contextJson . ";</script>\n"
            . "  <script type=\"module\" nonce=\"" . h($nonce) . "\" src=\"" . h($appBase . '/assets/editor-shell.js') . "\"></script>\n";

        if (stripos($html, '</head>') !== false) {
            $html = preg_replace('/<\/head>/i', $headInjection . '</head>', $html, 1) ?? ($headInjection . $html);
        } else {
            $html = $headInjection . $html;
        }
        // <base> must precede every URL-bearing element: browsers fetch a <link>/<img> as soon as it is
        // parsed, so a <base> injected just before </head> left page stylesheets resolving against /edit/.
        $html = $this->injectBaseFirst($html, $previewBaseHref);

        // Inject bottom-docked Studio Editor Bar (never covers fixed top navbars!) unless inside viewport-width iframe
        if (!$inFrame) {
            $barHtml = $this->renderEditorBar($page, $user, $otherLock['holder'] ?? null, $appBase, $siteBaseHref, $pageLock, $readOnly ? $readOnlyReason : '', $areaNotice);
            if (stripos($html, '</body>') !== false) {
                $html = preg_replace('/<\/body>/i', $barHtml . "\n</body>", $html, 1) ?? ($html . $barHtml);
            } else {
                $html .= $barHtml;
            }
        }

        return ['html' => $html, 'nonce' => $nonce];
    }

    /**
     * Render a PURE, read-only preview of a page (optionally under a candidate theme!) with ZERO editor chrome.
     * Used by the 4-up theme preview modal so frames show the true website look cleanly.
     */
    public function renderReadOnlyThemePreview(
        string $pageKey,
        string $themeTemplateHtml,
        string $themeCssHref,
        string $themeAssetBase
    ): string {
        $page = $this->pages->readPage($pageKey);
        $rendered = $this->pages->renderExistingPageFromTemplate(
            $page,
            $page['meta'],
            (string) $page['kind'],
            (array) $page['tags'],
            $themeTemplateHtml,
            $themeCssHref,
            $themeAssetBase,
            true
        );

        $rendered = $this->stripPublicCspAndBase($rendered);
        $rendered = preg_replace('/<script\b[^>]*>.*?<\/script>/si', '', $rendered) ?? $rendered;
        $siteBaseHref = rtrim($this->siteBaseUrl, '/') . '/';
        $baseTag = "\n  <base href=\"" . h($siteBaseHref) . "\">\n";
        if (preg_match('/<head\b[^>]*>/i', $rendered, $m, PREG_OFFSET_CAPTURE)) {
            $pos = $m[0][1] + strlen($m[0][0]);
            $rendered = substr($rendered, 0, $pos) . $baseTag . substr($rendered, $pos);
        }
        return $rendered;
    }

    /**
     * Annotate non-scaffolding, non-block start tags in the active template with `data-wysite-tid="<ordinal>"`.
     * The ordinal matches HtmlSplicer::spliceByStartTagOrdinal() 1-to-1!
     */
    /**
     * Stamp the template's start tags for the visual editor (ordinals count every start tag, matching
     * HtmlSplicer::spliceByStartTagOrdinal()):
     * - data-wysite-tid on elements made only of fixed theme markup: safe to edit as a shared section;
     * - data-wysite-field on elements whose source holds {{TOKENS}} or content blocks: the preview shows
     *   this page's values there, so splicing the rendered element back into the template would copy them
     *   onto every page. "title" (an element holding just {{TITLE}}) is edited inline as the page title;
     *   the others are read-only with a pointer to where they are edited.
     */
    private function annotateTemplateWithTids(string $templateHtml): string
    {
        $tokens = HtmlSplicer::tokenize($templateHtml);
        $skipTags = [
            'html' => true, 'head' => true, 'meta' => true, 'link' => true, 'title' => true,
            'style' => true, 'script' => true, 'base' => true, 'body' => true,
        ];

        // Compute byte ranges occupied by WYSITE:BEGIN..END blocks so we don't stamp inside them
        $blockRanges = [];
        foreach (MarkerCodec::parseBlocks($templateHtml) as $b) {
            $blockRanges[] = [$b['start_offset'], $b['end_offset']];
        }

        $edits = [];
        $ordinal = 0;
        foreach ($tokens as $index => $tok) {
            if ($tok['type'] !== 'start') {
                continue;
            }
            $myOrdinal = $ordinal++;
            if ($tok['self_closing'] || isset($skipTags[$tok['tag']])) {
                continue;
            }
            $insideBlock = false;
            foreach ($blockRanges as [$bs, $be]) {
                if ($tok['start'] >= $bs && $tok['end'] <= $be) {
                    $insideBlock = true;
                    break;
                }
            }
            if ($insideBlock) {
                continue;
            }
            $range = HtmlSplicer::rangeForToken($tokens, (int) $index);
            $outer = $range !== null
                ? substr($templateHtml, $range['outer_start'], $range['outer_end'] - $range['outer_start'])
                : substr($templateHtml, $tok['start'], $tok['end'] - $tok['start']);
            $field = self::templateFieldKind($outer, $range !== null
                ? substr($templateHtml, $range['inner_start'], $range['inner_end'] - $range['inner_start'])
                : '');
            // Insert before the closing '>' (or '/>')
            $insertPos = $tok['end'] - 1;
            $edits[] = ['pos' => $insertPos, 'attr' => $field !== null
                ? ' data-wysite-field="' . $field . '"'
                : ' data-wysite-tid="' . $myOrdinal . '"'];
        }

        usort($edits, static fn(array $a, array $b): int => $b['pos'] <=> $a['pos']);
        foreach ($edits as $e) {
            $templateHtml = substr_replace($templateHtml, $e['attr'], $e['pos'], 0);
        }
        return $templateHtml;
    }

    /**
     * What a template element shows, when it is not fixed theme markup: null (fixed markup), "title" (holds
     * exactly {{TITLE}}), "heading" (wraps the title), "content", "menu", "site", "footer", "details" (dates,
     * author, tags), or "mixed" (several of these).
     */
    private static function templateFieldKind(string $outer, string $inner): ?string
    {
        $hasBlock = preg_match('/<!--\s*WYSITE:BEGIN/', $outer) === 1;
        if (!$hasBlock && !str_contains($outer, '{{')) {
            return null;
        }
        if (preg_match('/^\s*\{\{\s*TITLE\s*\}\}\s*$/', $inner) === 1) {
            return 'title';
        }
        preg_match_all('/\{\{\s*([A-Za-z0-9_]+)\s*\}\}/', $outer, $m);
        $kinds = [];
        foreach (array_unique($m[1]) as $name) {
            $kinds[match (strtoupper($name)) {
                'TITLE' => 'heading', // wraps the title element (only an element holding exactly {{TITLE}} is "title")
                'MAIN_MENU' => 'menu',
                'SITE_LOGO', 'SITE_NAME' => 'site',
                'FOOTER' => 'footer',
                'PAGE_CONTENT_BLOCK', 'BLOG_POST_CONTENT', 'BLOG_INDEX_CONTENT', 'BLOG_ITEMS', 'PAGINATION' => 'content',
                default => 'details',
            }] = true;
        }
        if ($hasBlock && preg_match('/<!--\s*WYSITE:BEGIN\b[^>]*\btype="shared"/', $outer) === 1
            && preg_match('/<!--\s*WYSITE:BEGIN\b(?![^>]*\btype="(?:shared|menu)")/', $outer) !== 1
        ) {
            $kinds['footer'] = true; // a shared block (the footer…): edited in its own block
        } elseif ($hasBlock && !isset($kinds['menu'])) {
            $kinds['content'] = true;
        }
        return count($kinds) === 1 ? (string) array_key_first($kinds) : 'mixed';
    }

    /**
     * @param list<array<string, mixed>> $blocksMeta
     * @param list<string> $adminBlocks
     */
    private function wrapEditableBlocks(
        string $html,
        array &$blocksMeta,
        array $adminBlocks,
        bool $isAdmin,
        bool $isAdopted,
        bool $readOnly = false,
        bool $isArea = false
    ): string {
        $blocks = MarkerCodec::parseBlocks($html);
        if ($blocks === []) {
            return $html;
        }

        $tokens = HtmlSplicer::tokenize($html);
        $triggers = '';
        $edits = [];
        foreach ($blocks as $b) {
            $isRaw = in_array($b['name'], $adminBlocks, true);
            $isShared = $b['type'] === 'shared';
            $sharedSync = $isShared && ($isAdopted || $isArea); // the theme's pages, or the area's
            // Shared blocks (the footer…) appear on every page: admins only (FTR-1).
            $isNav = $b['type'] === 'menu' || $b['name'] === 'main-menu';
            $canEdit = !$readOnly && ($isAdmin || (!$isRaw && !$isShared && !$isNav));
            $readonlyReason = $readOnly ? 'This page is locked.' : ($isShared || $isNav ? 'Only an administrator can edit the shared ' . $b['label'] . ': it appears on every page.' : 'This raw HTML block can only be edited by an administrator.');

            $blocksMeta[] = [
                'name' => $b['name'],
                'type' => $b['type'],
                'label' => $b['label'],
                'isNav' => $isNav,
                'propagates' => $isNav && $isAdopted,
                'shared' => $isShared,
                'sharedPropagates' => $sharedSync,
                'sharedScope' => $sharedSync ? ($isArea ? 'area' : 'theme') : '',
                'rawAdmin' => $isRaw,
                'canEdit' => $canEdit,
            ];

            $tagHint = ($isNav && $isAdopted) ? ' · Syncs all adopted pages' : ($sharedSync ? ' · Shared: updates every page in the ' . ($isArea ? 'area' : 'theme') : ($isRaw ? ' · Raw HTML (Admin)' : ''));
            $regionAttrs = 'data-ws-block="' . h($b['name']) . '" data-ws-type="' . h($b['type']) . '" data-ws-label="' . h($b['label']) . '"'
                . ($isNav && $isAdopted ? ' data-ws-propagates="1"' : '')
                . ($isShared ? ' data-ws-shared="1"' . ($sharedSync ? ' data-ws-shared-propagates="1" data-ws-shared-scope="' . ($isArea ? 'area' : 'theme') . '"' : '') : '')
                . ($canEdit ? '' : ' data-ws-readonly="1" data-ws-readonly-reason="' . h($readonlyReason) . '"');
            $trigger = $canEdit
                    ? '<button type="button" class="ws-block-trigger" data-ws-edit-block="' . h($b['name']) . '" title="Edit ' . h($b['label'] . $tagHint) . '">'
                        . '<span class="ws-block-trigger__dot"></span>'
                        . '<span>' . h($b['label']) . '</span>'
                        . ($isNav && $isAdopted ? '<span class="ws-block-trigger__badge">Shared Nav</span>' : '')
                        . ($isShared && $isAdopted ? '<span class="ws-block-trigger__badge">Shared</span>' : '')
                        . '</button>'
                    : '';

            // A block alone in its element is marked on that element. A wrapper of ours in between would break
            // the theme's child selectors (.prose > .wide), and the editor would not look like the live page.
            $parent = $this->elementHoldingOnly($html, $tokens, $b['start_offset'], $b['end_offset']);
            if ($parent !== null) {
                $edits[] = [
                    'start' => $parent['tag_end'] - 1,
                    'end' => $parent['inner_end'],
                    'replacement' => ' ' . $regionAttrs . ' data-ws-slot="' . h($b['name']) . '">' . $b['content'],
                ];
                $triggers .= $trigger;
                continue;
            }

            $wrapped = '<div class="ws-block-region" ' . $regionAttrs . '>'
                . '<div class="ws-block-slot" data-ws-slot="' . h($b['name']) . '">' . $b['content'] . '</div>'
                . $trigger
                . '</div>';

            $edits[] = [
                'start' => $b['start_offset'],
                'end' => $b['end_offset'],
                'replacement' => $wrapped,
            ];
        }

        usort($edits, static fn(array $a, array $b): int => $b['start'] <=> $a['start']);
        foreach ($edits as $e) {
            $html = substr_replace($html, $e['replacement'], $e['start'], $e['end'] - $e['start']);
        }
        if ($triggers !== '') {
            // Kept out of the page's own elements; editor-shell.js places each button over its block.
            $layer = '<div class="ws-block-triggers">' . $triggers . '</div>';
            $bodyEnd = strripos($html, '</body>');
            $html = $bodyEnd === false ? $html . $layer : substr_replace($html, $layer, $bodyEnd, 0);
        }
        return $html;
    }

    /**
     * The element whose only content (besides whitespace) is the block at $start..$end, or null.
     *
     * @param list<array{type: string, tag: string, start: int, end: int, self_closing: bool, attrs_raw: string}> $tokens
     * @return array{tag_end: int, inner_end: int}|null
     */
    private function elementHoldingOnly(string $html, array $tokens, int $start, int $end): ?array
    {
        $before = null;
        $after = null;
        foreach ($tokens as $tok) {
            if ($tok['end'] <= $start) {
                $before = $tok;
            } elseif ($tok['start'] >= $end) {
                $after = $tok;
                break;
            }
        }
        if ($before === null || $after === null
            || $before['type'] !== 'start' || $before['self_closing'] || $before['tag'] === 'body'
            || $after['type'] !== 'end' || $after['tag'] !== $before['tag']
            || trim(substr($html, $before['end'], $start - $before['end'])) !== ''
            || trim(substr($html, $end, $after['start'] - $end)) !== ''
        ) {
            return null;
        }
        return ['tag_end' => $before['end'], 'inner_end' => $after['start']];
    }

    /**
     * The template's own inline scripts (a collapsing menu, say), as the public page runs them. Scripts in page
     * content stay out of the editor. The blocks' HTML is kept first, so nothing a script adds is ever saved.
     */
    private function themeScripts(string $template, string $nonce): string
    {
        $blocks = MarkerCodec::parseBlocks($template);
        $open = '<script nonce="' . h($nonce) . '">';
        $out = '';
        preg_match_all('/<script\s*>(.*?)<\/script\s*>/si', $template, $m, PREG_OFFSET_CAPTURE);
        foreach ($m[1] as [$code, $offset]) {
            foreach ($blocks as $b) {
                if ($offset >= $b['start_offset'] && $offset < $b['end_offset']) {
                    continue 2;
                }
            }
            if (!str_contains($code, '{{')) {
                $out .= $open . $code . "</script>\n";
            }
        }
        return $out === '' ? '' : $open
            . 'document.querySelectorAll("[data-ws-slot]").forEach(function (s) { s.wysiteSource = s.innerHTML; });'
            . "</script>\n" . $out;
    }

    /**
     * Stylesheets added to the published page for its content (plugin embeds, pasted section styles) are not in the
     * template, so the re-rendered preview needs them put back.
     */
    private function carryOverStylesheets(string $publishedHtml, string $html): string
    {
        $links = '';
        preg_match_all('/<link\b[^>]*>/i', $publishedHtml, $m);
        foreach ($m[0] as $tag) {
            if (preg_match('/\brel="stylesheet"/i', $tag) === 1
                && (str_contains($tag, 'data-wysite-asset=') || str_contains($tag, 'wysite-components.css'))
                && preg_match('/\bhref="([^"]+)"/i', $tag, $href) === 1
                && !str_contains($html, 'href="' . $href[1] . '"')
            ) {
                $links .= '  ' . $tag . "\n";
            }
        }
        $headEnd = $links === '' ? false : stripos($html, '</head>');
        return $headEnd === false ? $html : substr_replace($html, $links, $headEnd, 0);
    }

    /**
     * Sleek, bottom-docked Studio Editor Bar (never obscures site top navigation!).
     *
     * @param array<string, mixed> $page
     * @param array<string, mixed> $user
     */
    /** @param array<string, mixed>|null $pageLock the lock rule governing the page (level layout or full) */
    private function renderEditorBar(array $page, array $user, ?string $lockHolder, string $appBase, string $siteBaseHref, ?array $pageLock = null, string $readOnlyReason = '', string $areaNotice = ''): string
    {
        $isAdopted = ($page['mode'] ?? '') === 'adopted';
        $modeLabel = $isAdopted ? 'Adopted' : 'Standalone';
        $modeClass = $isAdopted ? 'ws-pill--adopted' : 'ws-pill--standalone';
        $liveUrl = $siteBaseHref . ltrim((string) $page['url'], '/');
        $detailsUrl = $appBase . '/index.php?action=page-details&path=' . rawurlencode((string) $page['key']);
        $studioTheme = (string) $this->settings->workspaceTheme();

        $lockBanner = $lockHolder !== null
            ? '<span class="ws-bar__lock" title="Another user is currently editing this page">Editing: ' . h($lockHolder) . '</span>'
            : '';

        $adoptBtn = !$isAdopted && !empty($user['is_admin'])
            ? '<a class="ws-bar__btn ws-bar__btn--ghost" href="' . h($appBase . '/index.php?action=import-adopt&path=' . rawurlencode((string) $page['key'])) . '" title="Optionally adopt this page into your theme">Adopt…</a>'
            : '';
        $pageLockBadge = '';
        if ($pageLock !== null) {
            $isFull = $pageLock['level'] === 'full';
            $why = ($isFull ? 'Full lock: read-only' : 'Layout lock: it can be edited in place but not adopted into the theme')
                . ' (rule for ' . PageLocks::describePath((string) $pageLock['path']) . ')'
                . (($pageLock['note'] ?? '') !== '' ? ': ' . $pageLock['note'] : '');
            $unlockHref = $appBase . '/index.php?action=settings&tab=locks&page=' . rawurlencode((string) $page['key']) . '#ws-unlock';
            $pageLockBadge = '<a class="ws-bar__lock ws-bar__lock--page" data-ws-page-lock="' . h((string) $pageLock['level']) . '" href="' . h($unlockHref) . '" title="' . h($why) . '">🔒 ' . ($isFull ? 'Locked · read-only' : 'Layout locked') . '</a>';
            if (!$isAdopted && !empty($user['is_admin'])) {
                $adoptBtn = '<span class="ws-bar__btn ws-bar__btn--ghost" aria-disabled="true" title="' . h('Adopting into the theme is blocked: ' . $why) . '">Adopt…</span>';
            }
        }
        $lockBanner .= $pageLockBadge;
        if (!empty($page['area'])) {
            // Member-area pages: no adoption into the site theme (an area's own theme is chosen under Themes).
            $adoptBtn = '';
            $modeLabel = $isAdopted ? 'Member area · area theme' : 'Member area';
            $lockBanner .= $readOnlyReason !== ''
                ? '<span class="ws-bar__lock ws-bar__lock--page" data-ws-area-readonly title="' . h($readOnlyReason) . '">Read-only: ' . h($readOnlyReason) . '</span>'
                : '';
            $lockBanner .= $areaNotice !== '' ? '<span class="ws-bar__lock" data-ws-area-notice>' . h($areaNotice) . '</span>' : '';
        }

        $modes = !empty($user['is_admin']) ? <<<'MODES'
<div class="ws-bar__modes" role="group" aria-label="Editing mode">
    <button type="button" class="ws-mode-btn is-active" data-ws-mode="edit" aria-pressed="true" title="Edit content blocks or click sections">Edit</button>
    <button type="button" class="ws-mode-btn" data-ws-mode="select" aria-pressed="false" title="Inspect and click any HTML section on the page">Select section</button>
    <button type="button" class="ws-mode-btn" data-ws-mode="arrange" aria-pressed="false" title="Duplicate, reorder, copy/paste, or save sections">Arrange</button>
  </div>
MODES
            : ($readOnlyReason === '' ? '<span class="ws-bar__hint">Double-click content to edit</span>' : '');
        $viewLive = !empty($page['is_draft']) ? '' : '<a class="ws-bar__btn ws-bar__btn--ghost" href="' . h($liveUrl) . '" target="_blank" rel="noopener">View live</a>';

        return <<<HTML
<div class="ws-bar" id="ws-editor-bar" data-ws-theme="{$studioTheme}" role="toolbar" aria-label="WYSite Visual Editor">
  <div class="ws-bar__left">
    <a class="ws-bar__back" href="{$appBase}/index.php?action=pages" title="Back to Pages">
      <svg width="16" height="16" viewBox="0 0 16 16" fill="none" aria-hidden="true"><path d="M10 3L5 8l5 5" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/></svg>
      <span>Pages</span>
    </a>
    <span class="ws-bar__sep" aria-hidden="true"></span>
    <span class="ws-bar__title" title="{$this->esc((string) $page['path'])}">{$this->esc((string) $page['title'])}</span>
    <span class="ws-pill {$modeClass}">{$modeLabel}</span>
    {$lockBanner}
  </div>

  {$modes}

  <div class="ws-bar__right">
    <div class="ws-bar__viewports" role="group" aria-label="Preview width">
      <button type="button" class="ws-icon-btn is-active" data-ws-width="desktop" title="Desktop width" aria-label="Desktop width">
        <svg width="16" height="16" viewBox="0 0 16 16" fill="none"><rect x="1.5" y="2.5" width="13" height="9" rx="1.5" stroke="currentColor" stroke-width="1.4"/><path d="M5.5 13.5h5M8 11.5v2" stroke="currentColor" stroke-width="1.4" stroke-linecap="round"/></svg>
      </button>
      <button type="button" class="ws-icon-btn" data-ws-width="tablet" title="Tablet width (768px)" aria-label="Tablet width">
        <svg width="16" height="16" viewBox="0 0 16 16" fill="none"><rect x="3" y="1.5" width="10" height="13" rx="1.5" stroke="currentColor" stroke-width="1.4"/><circle cx="8" cy="12.5" r=".75" fill="currentColor"/></svg>
      </button>
      <button type="button" class="ws-icon-btn" data-ws-width="mobile" title="Phone width (375px)" aria-label="Phone width">
        <svg width="16" height="16" viewBox="0 0 16 16" fill="none"><rect x="4.5" y="1.5" width="7" height="13" rx="1.5" stroke="currentColor" stroke-width="1.4"/><circle cx="8" cy="12.5" r=".7" fill="currentColor"/></svg>
      </button>
    </div>
    {$adoptBtn}
    <a class="ws-bar__btn ws-bar__btn--ghost" href="{$detailsUrl}">Details</a>
    {$viewLive}
    <button type="button" class="ws-icon-btn" id="ws-shortcuts-btn" title="Keyboard shortcuts (?)" aria-label="Keyboard shortcuts">?</button>
  </div>
</div>
<div class="ws-toast-stack" id="ws-toast-stack" aria-live="polite"></div>
HTML;
    }

    /**
     * The URL a live page resolves its relative links against: its own `<base href>` resolved against
     * the folder it is served from, or that folder when it has none (hand-made standalone pages).
     */
    private function pageBaseHref(string $rawHtml, string $pageUrl): string
    {
        $siteBaseHref = rtrim($this->siteBaseUrl, '/') . '/';
        $pageUrl = ltrim($pageUrl, '/');
        $slash = strrpos($pageUrl, '/');
        $dirUrl = $siteBaseHref . ($slash === false ? '' : substr($pageUrl, 0, $slash + 1));

        $head = preg_split('/<\/head\s*>/i', $rawHtml, 2)[0] ?? $rawHtml;
        if (!preg_match('/<base\b[^>]*?\bhref\s*=\s*(["\'])(.*?)\1/is', $head, $m)) {
            return $dirUrl;
        }
        $own = html_entity_decode(trim($m[2]), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        if ($own === '' || preg_match('#^(?:[a-z][a-z0-9+.-]*:|//)#i', $own)) {
            return $dirUrl; // absolute bases point at another host: keep the preview on local files
        }
        $origin = 'http://wysite.invalid';
        $absoluteDir = preg_match('#^https?://#i', $dirUrl) === 1;
        $resolved = UrlLocalizer::resolveUrl($absoluteDir ? $dirUrl : $origin . $dirUrl, $own);
        if ($resolved === null) {
            return $dirUrl;
        }
        if (!$absoluteDir) {
            if (!str_starts_with($resolved, $origin)) {
                return $dirUrl;
            }
            $resolved = substr($resolved, strlen($origin));
        }
        return $resolved !== '' ? $resolved : '/';
    }

    private function injectBaseFirst(string $html, string $href): string
    {
        $tag = "\n  <base href=\"" . h($href) . "\">";
        if (preg_match('/<head\b[^>]*>/i', $html, $m, PREG_OFFSET_CAPTURE)) {
            $pos = $m[0][1] + strlen($m[0][0]);
            if (preg_match('/^\s*<meta\s+charset=[^>]*>/i', substr($html, $pos, 300), $cs)) {
                $pos += strlen($cs[0]);
            }
            return substr($html, 0, $pos) . $tag . substr($html, $pos);
        }
        return ltrim($tag) . "\n" . $html;
    }

    private function stripPublicCspAndBase(string $html): string
    {
        $html = preg_replace('/\s*<meta\s+http-equiv=["\']Content-Security-Policy["\'][^>]*>\s*/i', "\n", $html) ?? $html;
        $html = preg_replace('/\s*<base\b[^>]*>\s*/i', "\n", $html) ?? $html;
        return $html;
    }

    private function esc(string $v): string
    {
        return h($v);
    }
}
