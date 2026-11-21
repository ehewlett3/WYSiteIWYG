<?php
declare(strict_types=1);

namespace WYSiteIWYG\PluginGallery;

defined('WYSITE_APP') || exit;

use RuntimeException;
use WYSiteIWYG\Plugins\EmbedContext;
use WYSiteIWYG\Plugins\EmbedOutput;
use WYSiteIWYG\Plugins\EmbedRenderer;

/**
 * GAL-1: the `gallery` embed. Renders portable, semantic HTML from the gallery
 * JSON: no inline styles or scripts, page-relative URLs, links that work
 * without JavaScript. A missing or invalid gallery throws, so the page keeps its
 * last rendered markup and the problem is reported (Embeds does both).
 *
 *   <div class="wysite-gallery wg-cols-3 wg-cols-md-2 wg-cols-sm-1 wg-gap-16" role="group" aria-label="…" data-wg-viewer="1">
 *     <figure class="wysite-gallery__figure">
 *       <a class="wysite-gallery__item" href="LARGE" data-wg-id="g_…"><img … loading="lazy"></a>
 *       <figcaption class="wysite-gallery__caption">…</figcaption>
 *     </figure> …
 *   </div>
 */
final class GalleryRenderer implements EmbedRenderer
{
    public function render(array $attrs, EmbedContext $ctx): EmbedOutput
    {
        $id = (string) ($attrs['id'] ?? $attrs['data-embed-id'] ?? '');
        if (!Gallery::validId($id)) {
            throw new RuntimeException('The gallery id "' . $id . '" is not valid.');
        }
        if ($ctx->plugin === null) {
            throw new RuntimeException('The gallery plugin context is missing.');
        }
        $gallery = (new GalleryStore($ctx->plugin->storage()))->load($id);

        return self::renderGallery($gallery, $ctx);
    }

    /** @param array<string, mixed> $gallery a validated gallery */
    public static function renderGallery(array $gallery, EmbedContext $ctx): EmbedOutput
    {
        $columns = $gallery['layout']['columns'];
        $viewer = (bool) $gallery['viewer']['enabled'];
        $sizes = self::sizes($columns);
        $html = '<div class="wysite-gallery wg-cols-' . $columns['desktop'] . ' wg-cols-md-' . $columns['tablet'] . ' wg-cols-sm-' . $columns['mobile']
            . ' wg-gap-' . $gallery['layout']['gap'] . '" role="group" aria-label="' . self::e($gallery['title']) . '" data-wg-viewer="' . ($viewer ? '1' : '0') . "\">\n";
        foreach ($gallery['items'] as $item) {
            $html .= self::item($item, $viewer, $sizes, $ctx);
        }
        $html .= "</div>\n";

        return new EmbedOutput($html, ['gallery.css'], $viewer && $gallery['items'] !== [] ? ['gallery.js'] : []);
    }

    /** @param array<string, mixed> $item */
    private static function item(array $item, bool $viewer, string $sizes, EmbedContext $ctx): string
    {
        $variants = $item['variants'];
        $src = $item['src'];
        $width = $item['width'];
        $height = $item['height'];
        $srcset = '';
        if ($variants !== []) {
            // Never point a thumbnail at the full original when a variant exists.
            $chosen = $variants[0];
            foreach ($variants as $variant) {
                if ($variant['width'] <= 960) {
                    $chosen = $variant;
                }
            }
            $src = $chosen['src'];
            $height = max(1, (int) round($chosen['width'] * $item['height'] / $item['width']));
            $width = $chosen['width'];
            $srcset = implode(', ', array_map(static fn(array $v): string => self::url($ctx, $v['src']) . ' ' . $v['width'] . 'w', $variants));
        }
        $img = '<img class="wysite-gallery__image" src="' . self::e(self::url($ctx, $src)) . '"'
            . ($srcset !== '' ? ' srcset="' . self::e($srcset) . '" sizes="' . self::e($sizes) . '"' : '')
            . ' width="' . $width . '" height="' . $height . '" alt="' . self::e($item['alt']) . '" loading="lazy" decoding="async">';
        $href = $item['large'] !== '' ? $item['large'] : $item['src'];
        $body = $viewer
            ? '<a class="wysite-gallery__item" href="' . self::e(self::url($ctx, $href)) . '" data-wg-id="' . self::e($item['id']) . '">' . $img . '</a>'
            : $img;
        $caption = $item['caption'] !== '' ? '<figcaption class="wysite-gallery__caption">' . self::e($item['caption']) . '</figcaption>' : '';

        return '<figure class="wysite-gallery__figure">' . $body . $caption . "</figure>\n";
    }

    /** @param array<string, int> $columns */
    private static function sizes(array $columns): string
    {
        $share = static fn(int $n): string => rtrim(rtrim(number_format(100 / $n, 1, '.', ''), '0'), '.') . 'vw';

        return '(max-width: 640px) ' . $share($columns['mobile']) . ', (max-width: 1000px) ' . $share($columns['tablet']) . ', ' . $share($columns['desktop']);
    }

    private static function url(EmbedContext $ctx, string $path): string
    {
        return $ctx->url(implode('/', array_map('rawurlencode', explode('/', $path))));
    }

    private static function e(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
