<?php
declare(strict_types=1);

namespace WYSiteIWYG\PluginGallery;

defined('WYSITE_APP') || exit;

use WYSiteIWYG\Filesystem;

/**
 * GAL-1: responsive variants of an image. Existing WordPress-style files
 * (name-300x200.jpg next to name.jpg) are used when present; otherwise, with
 * GD, 480w and 960w copies are written next to the original (name-480w.jpg),
 * only when the original is wider. Without GD nothing is generated and the
 * gallery simply uses the original.
 */
final class Variants
{
    public const WIDTHS = [480, 960];

    public static function gdAvailable(): bool
    {
        return extension_loaded('gd') && function_exists('imagecreatetruecolor') && function_exists('imagescale');
    }

    /** @return array{width:int, height:int}|null intrinsic size of a site file, null if it is not a readable image */
    public static function dimensions(string $root, string $path): ?array
    {
        $file = self::resolve($root, $path);
        if ($file === null) {
            return null;
        }
        $info = @getimagesize($file);
        if (!is_array($info) || $info[0] < 1 || $info[1] < 1) {
            return null;
        }

        return ['width' => (int) $info[0], 'height' => (int) $info[1]];
    }

    /**
     * Variants for an image: existing ones first, generated otherwise.
     *
     * @return array<int, array{src:string, width:int}> ascending by width
     */
    public static function forImage(string $root, string $src, int $width, bool $generate = true): array
    {
        $existing = self::existing($root, $src, $width);
        if ($existing !== []) {
            return $existing;
        }

        return $generate ? self::generate($root, $src, $width) : [];
    }

    /** @return array<int, array{src:string, width:int}> */
    public static function existing(string $root, string $src, int $width): array
    {
        $file = self::resolve($root, $src);
        if ($file === null) {
            return [];
        }
        $dir = dirname($file);
        $base = pathinfo($file, PATHINFO_FILENAME);
        $extension = pathinfo($file, PATHINFO_EXTENSION);
        $out = [];
        foreach (glob($dir . '/' . self::escapeGlob($base) . '-*x*.' . $extension) ?: [] as $candidate) {
            if (preg_match('/^' . preg_quote($base, '/') . '-(\d+)x(\d+)\.' . preg_quote($extension, '/') . '$/i', basename($candidate), $m) !== 1) {
                continue;
            }
            $w = (int) $m[1];
            if ($w >= 1 && $w < $width) {
                $out[$w] = ['src' => dirname($src) === '.' ? basename($candidate) : dirname($src) . '/' . basename($candidate), 'width' => $w];
            }
        }
        ksort($out);

        return array_slice(array_values($out), 0, Gallery::MAX_VARIANTS);
    }

    /** @return array<int, array{src:string, width:int}> */
    public static function generate(string $root, string $src, int $width): array
    {
        if (!self::gdAvailable()) {
            return [];
        }
        $file = self::resolve($root, $src);
        $extension = strtolower((string) pathinfo($src, PATHINFO_EXTENSION));
        $loader = ['jpg' => 'imagecreatefromjpeg', 'jpeg' => 'imagecreatefromjpeg', 'png' => 'imagecreatefrompng', 'webp' => 'imagecreatefromwebp'][$extension] ?? null;
        if ($file === null || $loader === null || !function_exists($loader)) {
            return [];
        }
        $out = [];
        $image = null;
        foreach (self::WIDTHS as $target) {
            if ($width <= $target) {
                continue;
            }
            $variantSrc = (dirname($src) === '.' ? '' : dirname($src) . '/') . pathinfo($src, PATHINFO_FILENAME) . '-' . $target . 'w.' . $extension;
            $variantFile = self::resolve($root, $variantSrc, true);
            if ($variantFile === null) {
                continue;
            }
            $known = is_file($variantFile) ? @getimagesize($variantFile) : false;
            if (!(is_array($known) && (int) $known[0] === $target)) {
                $image ??= @$loader($file);
                if (!$image instanceof \GdImage) {
                    return $out;
                }
                $scaled = imagescale($image, $target, -1, IMG_BICUBIC);
                if (!$scaled instanceof \GdImage) {
                    continue;
                }
                if ($extension !== 'jpg' && $extension !== 'jpeg') {
                    imagealphablending($scaled, false);
                    imagesavealpha($scaled, true);
                }
                ob_start();
                $ok = match ($extension) {
                    'png' => imagepng($scaled, null, 6),
                    'webp' => imagewebp($scaled, null, 82),
                    default => imagejpeg($scaled, null, 82),
                };
                $bytes = (string) ob_get_clean();
                imagedestroy($scaled);
                if (!$ok || $bytes === '') {
                    continue;
                }
                Filesystem::atomicWrite($variantFile, $bytes);
            }
            $out[] = ['src' => $variantSrc, 'width' => $target];
        }
        if ($image instanceof \GdImage) {
            imagedestroy($image);
        }

        return $out;
    }

    /** Absolute path of a site-relative file inside $root (the file may not exist yet when $forWrite). */
    private static function resolve(string $root, string $path, bool $forWrite = false): ?string
    {
        if (!Gallery::validPath($path)) {
            return null;
        }
        $root = rtrim($root, '/');
        $full = $root . '/' . $path;
        if ($forWrite) {
            $dir = realpath(dirname($full));
            $realRoot = realpath($root);

            return $dir !== false && $realRoot !== false && ($dir === $realRoot || str_starts_with($dir, $realRoot . '/')) ? $dir . '/' . basename($full) : null;
        }
        $real = realpath($full);
        $realRoot = realpath($root);
        if ($real === false || $realRoot === false || !str_starts_with($real, $realRoot . '/') || !is_file($real)) {
            return null;
        }

        return $real;
    }

    private static function escapeGlob(string $text): string
    {
        return (string) preg_replace('/([\[\]*?\\\\])/', '[$1]', $text);
    }
}
