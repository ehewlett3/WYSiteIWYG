<?php
declare(strict_types=1);

namespace WYSiteIWYG\PluginGallery;

defined('WYSITE_APP') || exit;

use InvalidArgumentException;

/**
 * GAL-1: the gallery data model (version 1) and its strict validation.
 *
 *   {version:1, id, title, layout:{type:'masonry', columns:{desktop,tablet,mobile}, gap},
 *    viewer:{enabled}, items:[{id:'g_…', src, width, height, variants:[{src,width}], large, alt, caption}]}
 *
 * Paths are site-relative (assets/uploads/a.jpg); URLs are only built at render time.
 */
final class Gallery
{
    public const VERSION = 1;
    public const ID_PATTERN = '/^[a-z0-9-]{1,64}$/';
    public const ITEM_ID_PATTERN = '/^g_[a-z0-9]{4,32}$/';
    public const MAX_ITEMS = 500;
    public const MAX_VARIANTS = 8;
    public const MIN_COLUMNS = 1;
    public const MAX_COLUMNS = 6;
    public const MAX_GAP = 64;
    public const IMAGE_EXTENSIONS = ['jpg', 'jpeg', 'png', 'gif', 'webp', 'avif'];

    /** @return array<string, mixed> a new, empty gallery */
    public static function blank(string $id, string $title): array
    {
        return [
            'version' => self::VERSION,
            'id' => $id,
            'title' => $title,
            'layout' => ['type' => 'masonry', 'columns' => ['desktop' => 3, 'tablet' => 2, 'mobile' => 1], 'gap' => 16],
            'viewer' => ['enabled' => true],
            'items' => [],
        ];
    }

    public static function validId(string $id): bool
    {
        return preg_match(self::ID_PATTERN, $id) === 1;
    }

    public static function newItemId(): string
    {
        return 'g_' . bin2hex(random_bytes(6));
    }

    /** A site-relative image path: no scheme, no "..", no leading slash, an image extension. */
    public static function validPath(mixed $path): bool
    {
        if (!is_string($path) || $path === '' || strlen($path) > 500 || preg_match('/[\x00-\x1f\x7f\\\\?#"\'<>]/', $path) === 1) {
            return false;
        }
        if ($path[0] === '/' || preg_match('#^[a-z][a-z0-9+.-]*:#i', $path) === 1 || str_contains($path, '//')) {
            return false;
        }
        foreach (explode('/', $path) as $segment) {
            if ($segment === '' || $segment[0] === '.') {
                return false; // also ".", ".." and hidden folders
            }
        }
        if (strtolower(explode('/', $path)[0]) === 'edit') {
            return false; // the editor's own (private) files are not site media
        }

        return in_array(strtolower(pathinfo($path, PATHINFO_EXTENSION)), self::IMAGE_EXTENSIONS, true);
    }

    /**
     * Validate and normalise decoded JSON. Unknown keys are dropped; anything
     * of the wrong type or range is an error (never silently coerced).
     *
     * @return array<string, mixed>
     * @throws InvalidArgumentException listing the problems found
     */
    public static function validate(mixed $data): array
    {
        $errors = [];
        if (!is_array($data) || array_is_list($data)) {
            throw new InvalidArgumentException('The gallery is not a JSON object.');
        }
        if (($data['version'] ?? null) !== self::VERSION) {
            $errors[] = 'Unsupported version.';
        }
        $id = $data['id'] ?? null;
        if (!is_string($id) || !self::validId($id)) {
            $errors[] = 'The id must be 1-64 characters: lowercase letters, digits and hyphens.';
            $id = '';
        }
        $title = $data['title'] ?? null;
        if (!is_string($title) || trim($title) === '' || mb_strlen($title) > 200) {
            $errors[] = 'The title must be text of 1-200 characters.';
            $title = '';
        }

        $layout = $data['layout'] ?? null;
        $out = ['type' => 'masonry', 'columns' => [], 'gap' => 16];
        if (!is_array($layout) || ($layout['type'] ?? null) !== 'masonry') {
            $errors[] = 'The layout type must be "masonry".';
        } else {
            foreach (['desktop', 'tablet', 'mobile'] as $key) {
                $value = is_array($layout['columns'] ?? null) ? ($layout['columns'][$key] ?? null) : null;
                if (!is_int($value) || $value < self::MIN_COLUMNS || $value > self::MAX_COLUMNS) {
                    $errors[] = 'Columns (' . $key . ') must be a whole number from ' . self::MIN_COLUMNS . ' to ' . self::MAX_COLUMNS . '.';
                } else {
                    $out['columns'][$key] = $value;
                }
            }
            $gap = $layout['gap'] ?? null;
            if (!is_int($gap) || $gap < 0 || $gap > self::MAX_GAP || $gap % 4 !== 0) {
                $errors[] = 'The gap must be a multiple of 4 from 0 to ' . self::MAX_GAP . '.';
            } else {
                $out['gap'] = $gap;
            }
        }

        $viewer = $data['viewer'] ?? null;
        if (!is_array($viewer) || !is_bool($viewer['enabled'] ?? null)) {
            $errors[] = 'viewer.enabled must be true or false.';
            $viewer = ['enabled' => true];
        }

        $items = [];
        $seen = [];
        $rawItems = $data['items'] ?? null;
        if (!is_array($rawItems) || ($rawItems !== [] && !array_is_list($rawItems))) {
            $errors[] = 'items must be a list.';
            $rawItems = [];
        } elseif (count($rawItems) > self::MAX_ITEMS) {
            $errors[] = 'A gallery holds at most ' . self::MAX_ITEMS . ' images.';
            $rawItems = [];
        }
        foreach ($rawItems as $index => $item) {
            $label = 'Image ' . ($index + 1) . ': ';
            $clean = self::validateItem($item, $label, $errors);
            if ($clean === null) {
                continue;
            }
            if (isset($seen[$clean['id']])) {
                $errors[] = $label . 'duplicate id ' . $clean['id'] . '.';
                continue;
            }
            $seen[$clean['id']] = true;
            $items[] = $clean;
        }

        if ($errors !== []) {
            throw new InvalidArgumentException(implode(' ', array_slice($errors, 0, 8)));
        }

        return [
            'version' => self::VERSION,
            'id' => $id,
            'title' => trim($title),
            'layout' => $out,
            'viewer' => ['enabled' => $viewer['enabled']],
            'items' => $items,
        ];
    }

    /**
     * @param string[] $errors
     * @return array<string, mixed>|null
     */
    private static function validateItem(mixed $item, string $label, array &$errors): ?array
    {
        if (!is_array($item) || array_is_list($item)) {
            $errors[] = $label . 'is not an object.';
            return null;
        }
        $before = count($errors);
        $id = $item['id'] ?? null;
        if (!is_string($id) || preg_match(self::ITEM_ID_PATTERN, $id) !== 1) {
            $errors[] = $label . 'invalid id.';
        }
        if (!self::validPath($item['src'] ?? null)) {
            $errors[] = $label . 'src must be a site-relative image path.';
        }
        foreach (['width', 'height'] as $key) {
            $value = $item[$key] ?? null;
            if (!is_int($value) || $value < 1 || $value > 30000) {
                $errors[] = $label . $key . ' must be a whole number from 1 to 30000.';
            }
        }
        $variants = [];
        $rawVariants = $item['variants'] ?? [];
        if (!is_array($rawVariants) || ($rawVariants !== [] && !array_is_list($rawVariants)) || count($rawVariants) > self::MAX_VARIANTS) {
            $errors[] = $label . 'variants must be a short list.';
            $rawVariants = [];
        }
        foreach ($rawVariants as $variant) {
            if (!is_array($variant) || !self::validPath($variant['src'] ?? null) || !is_int($variant['width'] ?? null) || $variant['width'] < 1 || $variant['width'] > 30000) {
                $errors[] = $label . 'a variant needs a site-relative src and a width.';
                continue;
            }
            $variants[] = ['src' => $variant['src'], 'width' => $variant['width']];
        }
        usort($variants, static fn(array $a, array $b): int => $a['width'] <=> $b['width']);
        $large = $item['large'] ?? '';
        if (!is_string($large) || ($large !== '' && !self::validPath($large))) {
            $errors[] = $label . 'large must be empty or a site-relative image path.';
            $large = '';
        }
        $alt = $item['alt'] ?? '';
        $caption = $item['caption'] ?? '';
        if (!is_string($alt) || mb_strlen($alt) > 500 || !is_string($caption) || mb_strlen($caption) > 1000) {
            $errors[] = $label . 'alt text (500) and caption (1000) must be short text.';
            $alt = $caption = '';
        }
        if (count($errors) > $before) {
            return null;
        }

        return [
            'id' => $id,
            'src' => $item['src'],
            'width' => $item['width'],
            'height' => $item['height'],
            'variants' => $variants,
            'large' => $large,
            'alt' => trim($alt),
            'caption' => trim($caption),
        ];
    }

    /** @return string[] every src, variant and large path of a validated gallery */
    public static function mediaPaths(array $gallery): array
    {
        $paths = [];
        foreach ($gallery['items'] as $item) {
            $paths[] = $item['src'];
            foreach ($item['variants'] as $variant) {
                $paths[] = $variant['src'];
            }
            if ($item['large'] !== '') {
                $paths[] = $item['large'];
            }
        }

        return array_values(array_unique($paths));
    }
}
