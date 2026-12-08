<?php
declare(strict_types=1);

namespace WYSite\Content;

use InvalidArgumentException;
use WYSite\Html\MarkerCodec;
use WYSite\Security\Sanitizer;
use WYSite\Storage\Filesystem;
use WYSite\Storage\JsonStore;
use WYSite\Storage\SettingsStore;
use WYSite\Storage\SitePath;

/**
 * Reusable sections (theme starter components + user-saved sections) and
 * cross-page style-carry CSS (/assets/wysite-components.css).
 *
 * Security fix: CSS selector validator tracks full brace nesting depth (preventing
 * CSS Nesting escapes like `.wy-c-abc123 { :root:has(&) { ... } }`).
 */
final class ComponentService
{
    private const MAX_COMPONENT_CSS_BYTES = 65536;
    private readonly string $componentsDir;
    private readonly string $cssFile;

    public function __construct(
        private readonly Filesystem $fs,
        private readonly JsonStore $store,
        private readonly SitePath $paths,
        private readonly SettingsStore $settings,
        string $storageDir,
    ) {
        $this->componentsDir = rtrim($storageDir, '/') . '/components';
        $this->cssFile = $this->paths->rootPath() . '/assets/wysite-components.css';
    }

    /**
     * List both saved user sections and starter components from the active theme.
     *
     * @return list<array{id: string, name: string, html: string, styles: string, source: 'saved'|'theme'}>
     */
    public function listAll(): array
    {
        $items = [];

        // 1. Saved user sections
        if (is_dir($this->componentsDir)) {
            foreach (glob($this->componentsDir . '/cmp-*.json') ?: [] as $file) {
                $data = $this->store->read($file, []);
                if (!empty($data['id']) && is_string($data['html'] ?? null)) {
                    $items[] = [
                        'id' => (string) $data['id'],
                        'name' => (string) ($data['name'] ?? 'Saved Section'),
                        'html' => (string) $data['html'],
                        'styles' => (string) ($data['styles'] ?? ''),
                        'source' => 'saved',
                    ];
                }
            }
        }

        // 2. Active theme starter components
        $themeId = $this->settings->activeTheme();
        $themeCompDir = $this->paths->editPath() . '/themes/' . $themeId . '/components';
        if (is_dir($themeCompDir)) {
            foreach (glob($themeCompDir . '/*.html') ?: [] as $file) {
                $raw = @file_get_contents($file);
                if (!is_string($raw)) {
                    continue;
                }
                $stem = basename($file, '.html');
                $parsed = MarkerCodec::parseComponent($raw, ucwords(str_replace(['-', '_'], ' ', $stem)));
                $items[] = [
                    'id' => 'theme-' . $stem,
                    'name' => $parsed['name'],
                    'html' => Sanitizer::html($parsed['html']),
                    'styles' => '',
                    'source' => 'theme',
                ];
            }
        }

        return $items;
    }

    /** @return array{id: string, name: string, html: string, styles: string, source: 'saved'} */
    public function save(string $name, string $html, string $styles = ''): array
    {
        $cleanName = trim($name);
        if ($cleanName === '') {
            throw new InvalidArgumentException('Section name is required.');
        }
        $cleanHtml = Sanitizer::html($html, ['embed_hosts' => (array) $this->settings->get('embed_hosts', [])]);
        $cleanStyles = strlen($styles) <= 524288 ? Sanitizer::css($styles) : '';
        $id = 'cmp-' . bin2hex(random_bytes(5));

        $record = [
            'id' => $id,
            'name' => mb_substr($cleanName, 0, 80, 'UTF-8'),
            'html' => $cleanHtml,
            'styles' => $cleanStyles,
            'created_at' => gmdate('Y-m-d\TH:i:s\Z'),
        ];
        $this->store->write($this->componentsDir . '/' . $id . '.json', $record);
        $record['source'] = 'saved';
        return $record;
    }

    public function delete(string $id): void
    {
        if (!preg_match('/^cmp-[a-f0-9]{10}$/', $id)) {
            throw new InvalidArgumentException('Only user-saved sections can be deleted.');
        }
        $file = $this->componentsDir . '/' . $id . '.json';
        if (is_file($file)) {
            @unlink($file);
        }
    }

    /**
     * Save style-carry CSS rules strictly scoped to `.wy-c-<6alnum>` into /assets/wysite-components.css.
     */
    public function saveScopedCss(string $scopeId, string $rawCss): string
    {
        if (!preg_match('/^wy-c-[a-z0-9]{6,10}$/', $scopeId)) {
            throw new InvalidArgumentException('Invalid component CSS scope identifier.');
        }
        if (strlen($rawCss) > self::MAX_COMPONENT_CSS_BYTES) {
            throw new InvalidArgumentException('Component stylesheet exceeds 64 KB limit.');
        }

        if (preg_match('/@import\b/i', $rawCss)) {
            throw new InvalidArgumentException('@import is not permitted in component CSS.');
        }

        $sanitized = Sanitizer::css($rawCss);
        $this->assertStrictScope($sanitized, $scopeId);

        $begin = "/* wy:{$scopeId} begin */";
        $end = "/* wy:{$scopeId} end */";
        $block = $begin . "\n" . trim($sanitized) . "\n" . $end;

        $this->fs->withLock($this->cssFile, function () use ($begin, $end, $block): void {
            $existing = is_file($this->cssFile) ? ((string) @file_get_contents($this->cssFile)) : '';
            $pattern = '/' . preg_quote($begin, '/') . '.*?' . preg_quote($end, '/') . '/s';
            if (preg_match($pattern, $existing)) {
                $next = preg_replace($pattern, str_replace(['\\', '$'], ['\\\\', '\\$'], $block), $existing, 1) ?? $existing;
            } else {
                $next = trim($existing) === '' ? ($block . "\n") : (rtrim($existing) . "\n\n" . $block . "\n");
            }
            $this->fs->atomicWrite($this->cssFile, $next);
        });

        return $scopeId;
    }

    /**
     * Brace-nesting-aware validator guaranteeing every rule selector targets ONLY `.{$scopeId}`
     * and rejecting CSS nesting inside declarations (defeating `:root:has(&)` selector escapes).
     */
    public function assertStrictScope(string $css, string $scopeId): void
    {
        // Strip comments first
        $stripped = preg_replace('/\/\*.*?\*\//s', '', $css) ?? $css;
        $this->validateCssBlockList($stripped, $scopeId, false);
    }

    private function validateCssBlockList(string $css, string $scopeId, bool $insideAtRule): void
    {
        $len = strlen($css);
        $i = 0;

        while ($i < $len) {
            // Skip whitespace
            while ($i < $len && ctype_space($css[$i])) {
                $i++;
            }
            if ($i >= $len) {
                break;
            }

            // Read prelude up to '{' or ';'
            $preludeStart = $i;
            $inQuote = null;
            while ($i < $len) {
                $ch = $css[$i];
                if ($inQuote !== null) {
                    if ($ch === $inQuote && $css[$i - 1] !== '\\') {
                        $inQuote = null;
                    }
                    $i++;
                    continue;
                }
                if ($ch === '"' || $ch === "'") {
                    $inQuote = $ch;
                    $i++;
                    continue;
                }
                if ($ch === '{' || $ch === ';') {
                    break;
                }
                if ($ch === '}') {
                    throw new InvalidArgumentException('Malformed CSS: unexpected closing brace.');
                }
                $i++;
            }

            $prelude = trim(substr($css, $preludeStart, $i - $preludeStart));
            if ($i >= $len) {
                if ($prelude !== '') {
                    throw new InvalidArgumentException('Malformed CSS: incomplete rule.');
                }
                break;
            }

            if ($css[$i] === ';') {
                // Disallow @import or stray declarations at top level
                if (str_starts_with(strtolower($prelude), '@')) {
                    throw new InvalidArgumentException('At-rule "' . $prelude . '" is not permitted in component CSS.');
                }
                $i++;
                continue;
            }

            // Found '{': locate matching '}' tracking full nesting depth!
            $bodyStart = $i + 1;
            $depth = 1;
            $i++;
            $inQuote = null;
            while ($i < $len && $depth > 0) {
                $ch = $css[$i];
                if ($inQuote !== null) {
                    if ($ch === $inQuote && $css[$i - 1] !== '\\') {
                        $inQuote = null;
                    }
                    $i++;
                    continue;
                }
                if ($ch === '"' || $ch === "'") {
                    $inQuote = $ch;
                } elseif ($ch === '{') {
                    $depth++;
                } elseif ($ch === '}') {
                    $depth--;
                }
                $i++;
            }
            if ($depth !== 0) {
                throw new InvalidArgumentException('Malformed CSS: unbalanced braces.');
            }
            $body = substr($css, $bodyStart, ($i - 1) - $bodyStart);

            if (str_starts_with($prelude, '@')) {
                $atName = strtolower(preg_split('/[\s(]+/', $prelude)[0] ?? '');
                if (!in_array($atName, ['@media', '@supports', '@container'], true)) {
                    throw new InvalidArgumentException('At-rule "' . $atName . '" is not allowed in component CSS.');
                }
                $this->validateCssBlockList($body, $scopeId, true);
                continue;
            }

            // Standard rule block: MUST NOT contain nested `{` or `}` (blocks CSS Nesting escapes!)
            if (str_contains($body, '{') || str_contains($body, '}')) {
                throw new InvalidArgumentException('Nested CSS rules are not permitted in scoped component styles.');
            }

            // Every comma-separated selector MUST start with `.wy-c-<id>` (and never use :root / :has escapes)
            foreach ($this->splitSelectors($prelude) as $sel) {
                $sel = trim($sel);
                if ($sel === '') {
                    continue;
                }
                if (preg_match('/:root\b|:has\s*\(/i', $sel)) {
                    throw new InvalidArgumentException('Selector "' . $sel . '" is not permitted in component styles.');
                }
                $prefixPattern = '/^\.' . preg_quote($scopeId, '/') . '(?:$|[\s>+~.:[#])/';
                if (!preg_match($prefixPattern, $sel)) {
                    throw new InvalidArgumentException('Component CSS selector must be scoped to .' . $scopeId . ' (got: ' . $sel . ').');
                }
            }
        }
    }

    /** @return list<string> */
    private function splitSelectors(string $prelude): array
    {
        $out = [];
        $buf = '';
        $paren = 0;
        $bracket = 0;
        $inQuote = null;
        $len = strlen($prelude);
        for ($i = 0; $i < $len; $i++) {
            $ch = $prelude[$i];
            if ($inQuote !== null) {
                $buf .= $ch;
                if ($ch === $inQuote && $prelude[$i - 1] !== '\\') {
                    $inQuote = null;
                }
                continue;
            }
            if ($ch === '"' || $ch === "'") {
                $inQuote = $ch;
            } elseif ($ch === '(') {
                $paren++;
            } elseif ($ch === ')' && $paren > 0) {
                $paren--;
            } elseif ($ch === '[') {
                $bracket++;
            } elseif ($ch === ']' && $bracket > 0) {
                $bracket--;
            } elseif ($ch === ',' && $paren === 0 && $bracket === 0) {
                $out[] = trim($buf);
                $buf = '';
                continue;
            }
            $buf .= $ch;
        }
        if (trim($buf) !== '') {
            $out[] = trim($buf);
        }
        return $out;
    }
}
