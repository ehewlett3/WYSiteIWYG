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
    ) {}

    /**
     * Dry-run or apply search & replace across all site pages and drafts.
     *
     * @param array{
     *   find: string,
     *   replace: string,
     *   regex?: bool,
     *   case_sensitive?: bool,
     *   scope?: 'all'|'text'|'links'|'attrs',
     *   apply?: bool
     * } $opts
     * @return array{total_matches: int, pages_affected: int, matches: list<array{path: string, title: string, count: int, samples: list<array{before: string, after: string}>}>, backup_id: string}
     */
    public function run(array $opts): array
    {
        $find = (string) ($opts['find'] ?? '');
        if ($find === '') {
            throw new InvalidArgumentException('Search pattern cannot be empty.');
        }
        $replace = (string) ($opts['replace'] ?? '');
        $isRegex = !empty($opts['regex']);
        $caseSensitive = !empty($opts['case_sensitive']);
        $scope = (string) ($opts['scope'] ?? 'all');
        $apply = !empty($opts['apply']);

        $compiledRegex = $isRegex ? $this->compileRegex($find, $caseSensitive) : null;
        $backupId = $apply ? $this->backups->create('search-replace') : '';

        $totalMatches = 0;
        $pagesAffected = 0;
        $matchesOut = [];

        $work = function () use ($find, $replace, $compiledRegex, $caseSensitive, $scope, $apply, &$totalMatches, &$pagesAffected, &$matchesOut): void {
            // 1. Check shared menu once if applying
            $menuChanged = false;
            $curMenu = $this->navigation->currentMenuHtml();
            $menuRes = $this->replaceInFragment($curMenu, $find, $replace, $compiledRegex, $caseSensitive, $scope);
            if ($apply && $menuRes['count'] > 0) {
                $this->navigation->syncMenu($menuRes['html']);
                $menuChanged = true;
            }

            // 2. Scan every page & draft
            foreach ($this->index->all(false) as $page) {
                $abs = (string) $page['abs_path'];
                $raw = @file_get_contents($abs);
                if (!is_string($raw)) {
                    continue;
                }
                $blocks = MarkerCodec::parseBlocks($raw);
                $adminBlocks = MarkerCodec::parseAdminBlocks((array) ($page['meta'] ?? []));

                $pageCount = 0;
                $samples = [];
                $updatedRaw = $raw;

                if ($blocks !== []) {
                    // Replace only inside non-admin, non-menu blocks (menu already handled once!)
                    $edits = [];
                    foreach ($blocks as $b) {
                        if ($b['type'] === 'menu' || $b['name'] === 'main-menu') {
                            if (!$menuChanged && !$apply) {
                                $mr = $this->replaceInFragment($b['content'], $find, $replace, $compiledRegex, $caseSensitive, $scope);
                                $pageCount += $mr['count'];
                                $samples = array_merge($samples, $mr['samples']);
                            }
                            continue;
                        }
                        if (in_array($b['name'], $adminBlocks, true)) {
                            continue;
                        }
                        $r = $this->replaceInFragment($b['content'], $find, $replace, $compiledRegex, $caseSensitive, $scope);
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
                        $r = $this->walkAndReplace($body, $find, $replace, $compiledRegex, $caseSensitive, $scope);
                        $pageCount = $r['count'];
                        $samples = $r['samples'];
                        if ($apply && $pageCount > 0) {
                            $updatedRaw = HtmlParser::saveDocument($dom);
                        }
                    }
                }

                if ($pageCount > 0) {
                    $totalMatches += $pageCount;
                    $pagesAffected++;
                    $matchesOut[] = [
                        'path' => (string) $page['key'],
                        'title' => (string) $page['title'],
                        'count' => $pageCount,
                        'samples' => array_slice($samples, 0, 5),
                    ];
                    if ($apply && $updatedRaw !== $raw) {
                        $this->fs->writeSitePage($abs, $updatedRaw, false);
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
            'total_matches' => $totalMatches,
            'pages_affected' => $pagesAffected,
            'matches' => $matchesOut,
            'backup_id' => $backupId,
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
