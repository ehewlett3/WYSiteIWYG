<?php
declare(strict_types=1);

namespace WYSite\Tools;

use DOMElement;
use DOMText;
use InvalidArgumentException;
use WYSite\Content\NavigationService;
use WYSite\Content\PageIndex;
use WYSite\Html\HtmlParser;
use WYSite\Html\MarkerCodec;
use WYSite\Storage\Backups;
use WYSite\Storage\Filesystem;

/**
 * Accurate DOM-based site-wide Search & Replace across page text nodes and/or attributes (href, src, alt, title).
 * Fixes legacy SearchReplace bugs:
 * - Literal mode NEVER expands $0/$1 (so replacing with "$0.99" works accurately!)
 * - Regex mode properly escapes the delimiter even when the user pattern already contains \~
 * - Previews show exact before -> after replacement snippets
 */
final class SearchReplace
{
    private const URL_ATTRS = ['href', 'src', 'srcset', 'poster', 'action'];
    private const TEXT_ATTRS = ['alt', 'title', 'aria-label'];

    public function __construct(
        private readonly Filesystem $fs,
        private readonly PageIndex $index,
        private readonly NavigationService $navigation,
        private readonly Backups $backups,
        private readonly ?\WYSite\Content\SharedBlocks $shared = null,
    ) {}

    /**
     * Dry-run or apply search & replace across all site pages and drafts, in one call.
     * Used for previews (pass a $deadline so a huge site cannot time out the request: the
     * result then carries `truncated`) and by callers that want everything done at once.
     * The `search-replace` job uses start()/advance() so it can span many requests instead.
     *
     * @param array{
     *   find: string,
     *   replace: string,
     *   regex?: bool,
     *   case_sensitive?: bool,
     *   scope?: 'all'|'text'|'links'|'attrs',
     *   apply?: bool
     * } $opts
     * @return array{total_matches: int, pages_affected: int, matches: list<array<string, mixed>>, backup_id: string, truncated: bool, pages_scanned: int}
     */
    public function run(array $opts, ?float $deadline = null): array
    {
        $st = $this->start($opts, true);
        $this->advance($opts, $st, $deadline ?? PHP_FLOAT_MAX);
        return [
            'total_matches' => $st['total_matches'],
            'pages_affected' => $st['pages_affected'],
            'matches' => $st['matches'],
            'backup_id' => $st['backup_id'],
            'truncated' => $st['cursor'] < count($st['keys']),
            'pages_scanned' => $st['cursor'],
        ];
    }

    /**
     * Reject an empty or invalid pattern up front, so a job is never queued that cannot run.
     *
     * @param array<string, mixed> $opts
     */
    public function validate(array $opts): void
    {
        $this->compile($opts);
    }

    /**
     * Begin a cursor-based run: validates, takes the one backup (apply only), updates the shared
     * menu once, and lists the page keys to visit. Persist the returned state and feed it back to advance().
     *
     * @param array<string, mixed> $opts
     * @param bool $collect keep per-page match details (previews); jobs leave this off so state stays small
     * @return array{keys: list<string>, cursor: int, total_matches: int, pages_affected: int, menu_matches: int, backup_id: string, collect: bool, matches: list<array<string, mixed>>}
     */
    public function start(array $opts, bool $collect = false): array
    {
        $o = $this->compile($opts);
        $apply = !empty($opts['apply']);
        $backupId = $apply ? $this->backups->create('search-replace') : '';

        // The shared menu lives in one place and syncMenu() propagates it to every adopted page,
        // so it is replaced once here and menu blocks are skipped per page in advance().
        $menuMatches = 0;
        if ($apply) {
            $this->fs->withoutRevisions(function () use ($o, &$menuMatches): void {
                // Once per theme: the site's, then each area theme's own menu and shared blocks (THM-A).
                foreach ($this->navigation->scopeDirs() as $dir) {
                    $res = $this->replaceInFragment($this->navigation->currentMenuHtml($dir), $o['find'], $o['replace'], $o['regex'], $o['case'], $o['scope']);
                    if ($res['count'] > 0) {
                        $this->navigation->syncMenu($res['html'], $dir);
                        $menuMatches += $res['count'];
                    }
                    // Shared blocks (the footer…) likewise live in one place and are synced once.
                    foreach (array_keys($this->shared?->names($dir) ?? []) as $name) {
                        $current = $this->shared->current($name, $dir);
                        if ($current === null) {
                            continue;
                        }
                        $sr = $this->replaceInFragment($current, $o['find'], $o['replace'], $o['regex'], $o['case'], $o['scope']);
                        if ($sr['count'] > 0) {
                            $this->shared->sync($name, $sr['html'], false, true, $dir);
                            $menuMatches += $sr['count'];
                        }
                    }
                }
            });
        }

        return [
            'keys' => array_values(array_map(static fn(array $p): string => (string) $p['key'], $this->index->all(false))),
            'cursor' => 0,
            'total_matches' => 0,
            'pages_affected' => 0,
            'menu_matches' => $menuMatches,
            'backup_id' => $backupId,
            'collect' => $collect,
            'matches' => [],
        ];
    }

    /**
     * Process pages from the state's cursor until the deadline (always at least one, so a tiny
     * deadline still makes progress). Totals accumulate in $state; the caller persists it.
     *
     * @param array<string, mixed> $opts
     * @param array<string, mixed> $state as returned by start()
     */
    public function advance(array $opts, array &$state, float $deadline): void
    {
        $o = $this->compile($opts);
        $apply = !empty($opts['apply']);
        $total = count($state['keys']);

        $work = function () use ($o, $apply, $deadline, $total, &$state): void {
            $first = true;
            while ($state['cursor'] < $total && ($first || microtime(true) < $deadline)) {
                $first = false;
                $key = (string) $state['keys'][$state['cursor']];
                $state['cursor']++;
                $page = $this->index->inspectKey($key);
                if ($page === null) {
                    continue;
                }
                $r = $this->processPage($page, $o, $apply);
                if ($r === null || $r['count'] === 0) {
                    continue;
                }
                $state['total_matches'] += $r['count'];
                $state['pages_affected']++;
                if ($state['collect']) {
                    $state['matches'][] = [
                        'path' => (string) $page['key'],
                        'title' => (string) $page['title'],
                        'count' => $r['count'],
                        'samples' => array_slice($r['samples'], 0, 5),
                    ];
                }
            }
        };

        if ($apply) {
            $this->fs->withoutRevisions($work);
        } else {
            $work();
        }
    }

    /**
     * Search (and, when applying, rewrite) one page.
     *
     * @param array<string, mixed> $page
     * @param array{find: string, replace: string, regex: ?string, case: bool, scope: string} $o
     * @return array{count: int, samples: list<array{before: string, after: string}>}|null null when the file is unreadable
     */
    private function processPage(array $page, array $o, bool $apply): ?array
    {
        $abs = (string) $page['abs_path'];
        // Fully locked pages are left alone, in previews too, so a preview matches what an apply does.
        if (!$this->fs->permitsPage($abs, 'bulk')) {
            return ['count' => 0, 'samples' => []];
        }
        $raw = @file_get_contents($abs);
        if (!is_string($raw)) {
            return null;
        }
        $blocks = MarkerCodec::parseBlocks($raw);
        $adminBlocks = MarkerCodec::parseAdminBlocks((array) ($page['meta'] ?? []));

        $pageCount = 0;
        $samples = [];
        $updatedRaw = $raw;

        if ($blocks !== []) {
            // Replace only inside non-admin, non-menu blocks (the menu is handled once, in start())
            $edits = [];
            foreach ($blocks as $b) {
                if ($b['type'] === 'menu' || $b['name'] === 'main-menu' || $b['type'] === 'shared') {
                    if (!$apply) {
                        $mr = $this->replaceInFragment($b['content'], $o['find'], $o['replace'], $o['regex'], $o['case'], $o['scope']);
                        $pageCount += $mr['count'];
                        $samples = array_merge($samples, $mr['samples']);
                    }
                    continue;
                }
                if (in_array($b['name'], $adminBlocks, true)) {
                    continue;
                }
                $r = $this->replaceInFragment($b['content'], $o['find'], $o['replace'], $o['regex'], $o['case'], $o['scope']);
                if ($r['count'] > 0) {
                    $pageCount += $r['count'];
                    $samples = array_merge($samples, $r['samples']);
                    $edits[] = [
                        'start' => $b['content_start'],
                        'end' => $b['content_end'],
                        'replacement' => "\n" . trim($r['html']) . "\n",
                    ];
                }
            }
            if ($apply && $edits !== []) {
                usort($edits, static fn(array $a, array $b): int => $b['start'] <=> $a['start']);
                foreach ($edits as $e) {
                    $updatedRaw = substr_replace($updatedRaw, $e['replacement'], $e['start'], $e['end'] - $e['start']);
                }
            }
        } else {
            // Standalone page: operate on <body> cleanly
            $dom = HtmlParser::parseDocument($raw);
            $body = $dom->getElementsByTagName('body')->item(0);
            if ($body instanceof DOMElement) {
                $r = $this->walkAndReplace($body, $o['find'], $o['replace'], $o['regex'], $o['case'], $o['scope']);
                $pageCount = $r['count'];
                $samples = $r['samples'];
                if ($apply && $pageCount > 0) {
                    $updatedRaw = HtmlParser::saveDocument($dom);
                }
            }
        }

        if ($apply && $pageCount > 0 && $updatedRaw !== $raw) {
            $this->fs->writeSitePage($abs, $updatedRaw, false);
        }
        return ['count' => $pageCount, 'samples' => $samples];
    }

    /**
     * @param array<string, mixed> $opts
     * @return array{find: string, replace: string, regex: ?string, case: bool, scope: string}
     */
    private function compile(array $opts): array
    {
        $find = (string) ($opts['find'] ?? '');
        if ($find === '') {
            throw new InvalidArgumentException('Search pattern cannot be empty.');
        }
        $caseSensitive = !empty($opts['case_sensitive']);
        return [
            'find' => $find,
            'replace' => (string) ($opts['replace'] ?? ''),
            'regex' => !empty($opts['regex']) ? $this->compileRegex($find, $caseSensitive) : null,
            'case' => $caseSensitive,
            'scope' => (string) ($opts['scope'] ?? 'all'),
        ];
    }

    /** @return array{html: string, count: int, samples: list<array{before: string, after: string}>} */
    private function replaceInFragment(string $html, string $find, string $replace, ?string $regex, bool $caseSensitive, string $scope): array
    {
        $dom = HtmlParser::parseFragment($html);
        $container = HtmlParser::fragmentContainer($dom);
        if (!$container instanceof DOMElement) {
            return ['html' => $html, 'count' => 0, 'samples' => []];
        }
        $res = $this->walkAndReplace($container, $find, $replace, $regex, $caseSensitive, $scope);
        return [
            'html' => $res['count'] > 0 ? HtmlParser::innerHtml($container) : $html,
            'count' => $res['count'],
            'samples' => $res['samples'],
        ];
    }

    /** @return array{count: int, samples: list<array{before: string, after: string}>} */
    private function walkAndReplace(DOMElement $root, string $find, string $replace, ?string $regex, bool $caseSensitive, string $scope): array
    {
        $count = 0;
        $samples = [];

        $walk = function (\DOMNode $node) use (&$walk, &$count, &$samples, $find, $replace, $regex, $caseSensitive, $scope): void {
            if ($node instanceof DOMText) {
                if ($scope === 'all' || $scope === 'text') {
                    $parentTag = $node->parentNode instanceof DOMElement ? strtolower($node->parentNode->tagName) : '';
                    if ($parentTag !== 'script' && $parentTag !== 'style') {
                        $r = $this->replaceString($node->data, $find, $replace, $regex, $caseSensitive);
                        if ($r['count'] > 0) {
                            $count += $r['count'];
                            if (count($samples) < 5) {
                                $samples[] = ['before' => mb_substr(trim($node->data), 0, 120), 'after' => mb_substr(trim($r['value']), 0, 120)];
                            }
                            $node->data = $r['value'];
                        }
                    }
                }
                return;
            }
            if (!$node instanceof DOMElement) {
                return;
            }
            if ($node->hasAttribute('data-wysite-embed')) {
                return;
            }

            $attrsToCheck = match ($scope) {
                'links' => self::URL_ATTRS,
                'attrs' => array_merge(self::URL_ATTRS, self::TEXT_ATTRS),
                'all' => array_merge(self::URL_ATTRS, self::TEXT_ATTRS),
                default => [],
            };
            foreach ($attrsToCheck as $aName) {
                if (!$node->hasAttribute($aName)) {
                    continue;
                }
                $val = $node->getAttribute($aName);
                $r = $this->replaceString($val, $find, $replace, $regex, $caseSensitive);
                if ($r['count'] > 0) {
                    $count += $r['count'];
                    if (count($samples) < 5) {
                        $samples[] = ['before' => $aName . '="' . mb_substr($val, 0, 90) . '"', 'after' => $aName . '="' . mb_substr($r['value'], 0, 90) . '"'];
                    }
                    $node->setAttribute($aName, $r['value']);
                }
            }

            foreach ($node->childNodes as $child) {
                $walk($child);
            }
        };

        $walk($root);
        return ['count' => $count, 'samples' => $samples];
    }

    /** @return array{value: string, count: int} */
    private function replaceString(string $haystack, string $find, string $replace, ?string $regex, bool $caseSensitive): array
    {
        if ($regex !== null) {
            $c = 0;
            $out = @preg_replace($regex, $replace, $haystack, -1, $c);
            return ['value' => is_string($out) ? $out : $haystack, 'count' => (int) $c];
        }
        $c = 0;
        if ($caseSensitive) {
            $out = str_replace($find, $replace, $haystack, $c);
        } else {
            // UTF-8 case-insensitive literal replacement (NEVER expands $0/$1!)
            $pat = '/' . preg_quote($find, '/') . '/iu';
            $out = preg_replace_callback($pat, static fn(): string => $replace, $haystack, -1, $c) ?? $haystack;
        }
        return ['value' => $out, 'count' => (int) $c];
    }

    private function compileRegex(string $pattern, bool $caseSensitive): string
    {
        // Escape only unescaped delimiters so patterns already containing `\~` stay valid!
        $escaped = preg_replace('/(?<!\\\\)((?:\\\\\\\\)*)~/', '$1\\~', $pattern) ?? $pattern;
        $full = '~' . $escaped . '~u' . ($caseSensitive ? '' : 'i');
        if (@preg_match($full, '') === false) {
            throw new InvalidArgumentException('Invalid regular expression pattern.');
        }
        return $full;
    }
}
