<?php
declare(strict_types=1);

namespace WYSite\Themes;

/**
 * Automatic theme validator used before accepting AI-generated or imported themes:
 * checks required CSS rules, responsive media queries, required template tokens, and WCAG AA contrast.
 */
final class ThemeChecks
{
    /**
     * @param array<string, string> $templates
     * @return array{ok: bool, issues: list<string>, contrast_ratio: ?float}
     */
    public static function validate(string $css, array $templates): array
    {
        $issues = [];

        foreach (['.main-menu', '.wysite-page-block', '.blog-card', '.pagination'] as $selector) {
            if (!str_contains($css, $selector)) {
                $issues[] = 'Stylesheet is missing rules for ' . $selector . '.';
            }
        }

        if (!preg_match('/@media[^{]*(?:max-width|min-width)/i', $css)) {
            $issues[] = 'Stylesheet needs at least one responsive @media (max-width/min-width) query.';
        }

        $pageTpl = (string) ($templates['page'] ?? $templates['page.html'] ?? '');
        if ($pageTpl === '') {
            $issues[] = 'Theme must provide a page.html template.';
        } else {
            foreach (['{{TITLE}}', '{{THEME_CSS_HREF}}', '{{MAIN_MENU}}'] as $tok) {
                if (!str_contains($pageTpl, $tok)) {
                    $issues[] = 'page.html is missing required token ' . $tok . '.';
                }
            }
            if (!str_contains($pageTpl, '{{PAGE_CONTENT_BLOCK}}') && !str_contains($pageTpl, '{{PAGE_CONTENT_BLOCKS}}')) {
                $issues[] = 'page.html must include {{PAGE_CONTENT_BLOCK}} or {{PAGE_CONTENT_BLOCKS}}.';
            }
        }

        // Check body background vs text contrast when plain hex colors are declared
        $contrast = self::estimateBodyContrast($css);
        if ($contrast !== null && $contrast < 4.5) {
            $issues[] = sprintf('Body text contrast (%.2f:1) is below WCAG AA (4.5:1).', $contrast);
        }

        return [
            'ok' => $issues === [],
            'issues' => $issues,
            'contrast_ratio' => $contrast,
        ];
    }

    public static function contrastRatio(string $hexA, string $hexB): ?float
    {
        $a = self::hexToRgb($hexA);
        $b = self::hexToRgb($hexB);
        if ($a === null || $b === null) {
            return null;
        }
        $la = self::relativeLuminance($a[0], $a[1], $a[2]);
        $lb = self::relativeLuminance($b[0], $b[1], $b[2]);
        $lighter = max($la, $lb);
        $darker = min($la, $lb);
        return ($lighter + 0.05) / ($darker + 0.05);
    }

    private static function estimateBodyContrast(string $css): ?float
    {
        // Resolve simple :root custom properties if body references var(--...)
        $vars = [];
        if (preg_match('/:root\s*\{([^}]+)\}/s', $css, $rm)) {
            if (preg_match_all('/--([a-z0-9_-]+)\s*:\s*(#[0-9a-f]{3,6})\b/i', $rm[1], $vm, PREG_SET_ORDER)) {
                foreach ($vm as $m) {
                    $vars[$m[1]] = $m[2];
                }
            }
        }
        if (!preg_match('/(?:^|[}\s])body\s*\{([^}]+)\}/is', $css, $bm)) {
            return null;
        }
        $bodyBlock = $bm[1];
        $bg = self::extractColor($bodyBlock, 'background(?:-color)?', $vars);
        $fg = self::extractColor($bodyBlock, 'color', $vars);
        if ($bg === null || $fg === null) {
            return null;
        }
        return self::contrastRatio($bg, $fg);
    }

    /** @param array<string, string> $vars */
    private static function extractColor(string $block, string $propPattern, array $vars): ?string
    {
        if (!preg_match('/(?:^|;)\s*' . $propPattern . '\s*:\s*([^;]+)/i', $block, $m)) {
            return null;
        }
        $val = trim($m[1]);
        if (preg_match('/var\(\s*--([a-z0-9_-]+)\s*\)/i', $val, $vm)) {
            return $vars[$vm[1]] ?? null;
        }
        if (preg_match('/(#[0-9a-f]{3,6})\b/i', $val, $hm)) {
            return $hm[1];
        }
        return null;
    }

    /** @return array{0: int, 1: int, 2: int}|null */
    private static function hexToRgb(string $hex): ?array
    {
        $h = ltrim(trim($hex), '#');
        if (strlen($h) === 3 && ctype_xdigit($h)) {
            return [hexdec($h[0] . $h[0]), hexdec($h[1] . $h[1]), hexdec($h[2] . $h[2])];
        }
        if (strlen($h) === 6 && ctype_xdigit($h)) {
            return [hexdec(substr($h, 0, 2)), hexdec(substr($h, 2, 2)), hexdec(substr($h, 4, 2))];
        }
        return null;
    }

    private static function relativeLuminance(int $r, int $g, int $b): float
    {
        $conv = static function (int $c): float {
            $s = $c / 255.0;
            return $s <= 0.03928 ? ($s / 12.92) : ((($s + 0.055) / 1.055) ** 2.4);
        };
        return 0.2126 * $conv($r) + 0.7152 * $conv($g) + 0.0722 * $conv($b);
    }
    /**
     * Why a template can't be used for a member area: membership apps serve their pages under a strict CSP
     * (script-src 'self'), which blocks inline scripts, event-handler attributes and javascript: links. Scripts
     * must be files (<script src>); JSON data blocks are fine.
     *
     * @return list<string>
     */
    public static function inlineScriptProblems(string $template): array
    {
        $problems = [];
        $html = preg_replace('/<!--.*?-->/s', '', $template) ?? $template;
        if (preg_match_all('/<script\b([^>]*)>(.*?)<\/script\s*>/is', $html, $m, PREG_SET_ORDER)) {
            foreach ($m as $script) {
                $isData = (bool) preg_match('/\btype\s*=\s*["\']?application\/(?:ld\+)?json/i', $script[1]);
                if (!$isData && (!preg_match('/\bsrc\s*=/i', $script[1]) || trim($script[2]) !== '')) {
                    $problems[] = 'its template has an inline <script> (move it to a file in the theme\'s assets and load it with <script src>).';
                    break;
                }
            }
        }
        if (preg_match('/<[a-z][^>]*\son[a-z]+\s*=/i', $html)) {
            $problems[] = 'its template has event-handler attributes such as onclick= (handle events from a script file instead).';
        }
        if (preg_match('/\b(?:href|src|action)\s*=\s*["\']?\s*javascript:/i', $html)) {
            $problems[] = 'its template has javascript: links.';
        }
        return $problems;
    }
}
