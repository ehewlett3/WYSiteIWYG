<?php
declare(strict_types=1);

namespace WYSiteIWYG;

/**
 * THM-5: automatic checks on a designed stylesheet before it is accepted. A
 * failure is reported to the model once (a repair round); nothing here parses
 * CSS fully, it only looks for what a usable theme must have.
 */
final class ThemeChecks
{
    /** Selectors the builder's markup needs styled. */
    public const REQUIRED_SELECTORS = ['.main-menu', '.wysite-page-block', '.blog-card', '.pagination'];

    /** @return string[] problems, [] when the stylesheet passes */
    public static function check(string $css): array
    {
        $css = (string) preg_replace('#/\*.*?\*/#s', '', $css);
        $errors = [];
        foreach (self::REQUIRED_SELECTORS as $selector) {
            if (!str_contains($css, $selector)) {
                $errors[] = 'SITE.CSS has no rules for ' . $selector . '.';
            }
        }
        if (preg_match('/@media[^{]*\((?:min|max)-width\s*:/i', $css) !== 1) {
            $errors[] = 'SITE.CSS has no width media query (@media (max-width: …) or (min-width: …)); the design must adapt to phones.';
        }
        $contrast = self::bodyContrast($css);
        if ($contrast !== null && $contrast < 4.5) {
            $errors[] = sprintf('Body text contrast is %.1f:1; WCAG AA needs at least 4.5:1 between the body text colour and the page background.', $contrast);
        }

        return $errors;
    }

    /** Contrast of body text vs background when both are plain colours; null when it cannot be told. */
    public static function bodyContrast(string $css): ?float
    {
        $vars = [];
        if (preg_match_all('/(--[a-z0-9_-]+)\s*:\s*([^;}]+)/i', $css, $m, PREG_SET_ORDER) > 0) {
            foreach ($m as $match) {
                $vars[strtolower($match[1])] ??= trim($match[2]);
            }
        }
        $text = null;
        $background = null;
        if (preg_match_all('/(?:^|[}\s,])body\s*\{([^}]*)\}/i', $css, $blocks) > 0) {
            foreach ($blocks[1] as $block) {
                if (preg_match('/(?:^|;|\s)color\s*:\s*([^;}]+)/i', $block, $c) === 1) {
                    $text = self::color(trim($c[1]), $vars) ?? $text;
                }
                if (preg_match('/background(?:-color)?\s*:\s*([^;}]+)/i', $block, $c) === 1) {
                    $background = self::color(trim($c[1]), $vars) ?? $background;
                }
            }
        }
        if ($text === null || $background === null) {
            return null;
        }
        $a = self::luminance($text);
        $b = self::luminance($background);

        return (max($a, $b) + 0.05) / (min($a, $b) + 0.05);
    }

    /** @return array{0:int,1:int,2:int}|null */
    private static function color(string $value, array $vars, int $depth = 0): ?array
    {
        $value = trim((string) preg_replace('/\s*!important$/i', '', $value));
        if (preg_match('/^var\(\s*(--[a-z0-9_-]+)\s*(?:,\s*([^)]+))?\)$/i', $value, $m) === 1 && $depth < 4) {
            $resolved = $vars[strtolower($m[1])] ?? ($m[2] ?? null);
            return $resolved === null ? null : self::color($resolved, $vars, $depth + 1);
        }
        if (preg_match('/^#([0-9a-f]{3,8})$/i', $value, $m) === 1) {
            $hex = $m[1];
            if (strlen($hex) === 3 || strlen($hex) === 4) {
                $hex = $hex[0] . $hex[0] . $hex[1] . $hex[1] . $hex[2] . $hex[2];
            }
            return strlen($hex) >= 6 ? [hexdec(substr($hex, 0, 2)), hexdec(substr($hex, 2, 2)), hexdec(substr($hex, 4, 2))] : null;
        }
        if (preg_match('/^rgba?\(\s*(\d{1,3})[\s,]+(\d{1,3})[\s,]+(\d{1,3})\s*(?:[,\/]\s*([\d.]+%?)\s*)?\)$/i', $value, $m) === 1) {
            if (isset($m[4]) && (float) $m[4] < 1.0 && !str_ends_with($m[4], '%')) {
                return null; // translucent: not a plain colour
            }
            return [min(255, (int) $m[1]), min(255, (int) $m[2]), min(255, (int) $m[3])];
        }

        return ['white' => [255, 255, 255], 'black' => [0, 0, 0]][strtolower($value)] ?? null;
    }

    /** @param array{0:int,1:int,2:int} $rgb */
    private static function luminance(array $rgb): float
    {
        $channel = static function (int $v): float {
            $s = $v / 255;
            return $s <= 0.03928 ? $s / 12.92 : (($s + 0.055) / 1.055) ** 2.4;
        };

        return 0.2126 * $channel($rgb[0]) + 0.7152 * $channel($rgb[1]) + 0.0722 * $channel($rgb[2]);
    }
}
