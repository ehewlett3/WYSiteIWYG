<?php
declare(strict_types=1);

namespace WYSiteIWYG\PluginGallery;

defined('WYSITE_APP') || exit;

use InvalidArgumentException;
use RuntimeException;
use Throwable;
use WYSiteIWYG\Plugins\Embeds;
use WYSiteIWYG\Plugins\EmbedContext;
use WYSiteIWYG\Plugins\EmbedOutput;
use WYSiteIWYG\Plugins\PluginContext;

/**
 * GAL-1: the gallery API for the admin UI and for other code (GAL-3 adopts an
 * existing page through it). Obtain it with `$ctx->service('gallery')` or
 * `GalleryService::for($ctx)`.
 *
 *   $service->create('Portfolio', $items)      // items: [{src, alt?, caption?, width?, height?, variants?, large?}]
 *   $service->save($gallery)                   // validate, write, re-render every page with the embed
 *   $service->render('portfolio', $embedCtx)   // EmbedOutput (html, css, js)
 *   $service->embedMarkup('portfolio')         // the placeholder element to splice into a page
 */
final class GalleryService
{
    private GalleryStore $store;

    public function __construct(private PluginContext $ctx)
    {
        $this->store = new GalleryStore($ctx->storage());
    }

    public static function for(PluginContext $ctx): self
    {
        return new self($ctx);
    }

    public function store(): GalleryStore
    {
        return $this->store;
    }

    public function context(): PluginContext
    {
        return $this->ctx;
    }

    // ------------------------------------------------------------ reading

    /** @return array<string, mixed> */
    public function get(string $id): array
    {
        return $this->store->load($id);
    }

    public function exists(string $id): bool
    {
        return $this->store->exists($id);
    }

    /** @return array<string, array{gallery:?array<string,mixed>, error:string}> */
    public function all(): array
    {
        return $this->store->all();
    }

    /** @return array<int, array{id:string, label:string}> for the editor's insert menu */
    public function insertItems(): array
    {
        $items = [];
        foreach ($this->store->all() as $id => $entry) {
            if ($entry['gallery'] !== null) {
                $items[] = ['id' => $id, 'label' => (string) $entry['gallery']['title']];
            }
        }

        return $items;
    }

    /** @return string[] every media path of every valid gallery */
    public function mediaPaths(): array
    {
        $paths = [];
        foreach ($this->store->all() as $entry) {
            if ($entry['gallery'] !== null) {
                array_push($paths, ...Gallery::mediaPaths($entry['gallery']));
            }
        }

        return array_values(array_unique($paths));
    }

    // ------------------------------------------------------------ writing

    /**
     * Create and save a gallery. $items may be partial; missing ids, sizes and
     * variants are filled in from the files on disk.
     *
     * @param array<int, array<string, mixed>> $items
     * @param array<string, mixed> $options layout (columns, gap), viewer (enabled), id
     * @return array<string, mixed> the saved gallery
     */
    public function create(string $title, array $items = [], array $options = []): array
    {
        $title = trim($title);
        if ($title === '') {
            throw new InvalidArgumentException('A gallery needs a title.');
        }
        $id = isset($options['id']) ? (string) $options['id'] : $this->newId($title);
        if (!Gallery::validId($id)) {
            throw new InvalidArgumentException('The gallery id "' . $id . '" is not valid.');
        }
        if ($this->store->exists($id)) {
            throw new InvalidArgumentException('A gallery "' . $id . '" already exists.');
        }
        $gallery = Gallery::blank($id, $title);
        if (isset($options['layout']) && is_array($options['layout'])) {
            $gallery['layout'] = array_replace_recursive($gallery['layout'], $options['layout']);
        }
        if (isset($options['viewer']) && is_array($options['viewer'])) {
            $gallery['viewer'] = $options['viewer'] + $gallery['viewer'];
        }
        $gallery['items'] = array_map(fn(array $item): array => $this->completeItem($item), array_values($items));

        return $this->save($gallery)['gallery'];
    }

    /**
     * Validate, store and re-render every page that embeds the gallery.
     *
     * @param array<string, mixed> $gallery
     * @return array{gallery:array<string,mixed>, pages:int}
     * @throws InvalidArgumentException when invalid: nothing is written, pages keep their markup
     */
    public function save(array $gallery, bool $rerender = true): array
    {
        $gallery['version'] ??= Gallery::VERSION;
        foreach ($gallery['items'] ?? [] as $index => $item) {
            if (is_array($item)) {
                $gallery['items'][$index] = $this->syncDimensions($item);
            }
        }
        $clean = Gallery::validate($gallery);
        $this->store->write($clean);
        $pages = $rerender ? $this->ctx->embeds()->rerender('gallery', $clean['id']) : 0;

        return ['gallery' => $clean, 'pages' => $pages];
    }

    /**
     * Delete a gallery. Refused while any page still embeds it.
     *
     * @throws RuntimeException naming the pages
     */
    public function delete(string $id): void
    {
        if (!$this->store->exists($id)) {
            throw new RuntimeException('That gallery does not exist.');
        }
        $pages = $this->pagesUsing($id);
        if ($pages !== []) {
            throw new RuntimeException('Pages still show this gallery: ' . implode(', ', $pages) . '. Remove it from them first.');
        }
        $this->store->delete($id);
    }

    /** @return string[] paths of the pages and drafts whose content embeds the gallery */
    public function pagesUsing(string $id): array
    {
        $repository = $this->ctx->repository();
        $files = [];
        foreach ($repository->listPages() as $page) {
            $files[(string) $page['path']] = $this->ctx->rootPath() . '/' . $page['path'];
        }
        foreach ($repository->listDrafts() as $draft) {
            try {
                $files['draft: ' . $draft['path']] = $repository->resolvePath((string) $draft['path']);
            } catch (Throwable) {
                continue;
            }
        }
        $found = [];
        foreach ($files as $label => $file) {
            $html = is_file($file) ? (string) file_get_contents($file) : '';
            foreach (Embeds::find($html) as $embed) {
                if ($embed['attrs']['data-wysite-embed'] === 'gallery' && ($embed['attrs']['data-embed-id'] ?? '') === $id) {
                    $found[] = $label;
                    break;
                }
            }
        }

        return $found;
    }

    // ------------------------------------------------------------ rendering

    public function render(string $id, EmbedContext $embedContext): EmbedOutput
    {
        return GalleryRenderer::renderGallery($this->store->load($id), $embedContext);
    }

    /** The placeholder element for a page; the server fills it on save. */
    public static function embedMarkup(string $id): string
    {
        if (!Gallery::validId($id)) {
            throw new InvalidArgumentException('The gallery id "' . $id . '" is not valid.');
        }

        return '<div class="wysite-embed" data-wysite-embed="gallery" data-embed-id="' . $id . '"></div>';
    }

    // ------------------------------------------------------------ items

    /**
     * A new item for an image already in the site: real size from the file,
     * existing or generated variants, a fresh stable id.
     *
     * @return array<string, mixed>
     */
    public function itemFromPath(string $path, bool $generateVariants = true): array
    {
        $path = ltrim($path, '/');
        if (!Gallery::validPath($path)) {
            throw new InvalidArgumentException('That is not a site image path.');
        }
        $size = Variants::dimensions($this->ctx->rootPath(), $path);
        if ($size === null) {
            throw new InvalidArgumentException('The image "' . $path . '" could not be read.');
        }

        return [
            'id' => Gallery::newItemId(),
            'src' => $path,
            'width' => $size['width'],
            'height' => $size['height'],
            'variants' => Variants::forImage($this->ctx->rootPath(), $path, $size['width'], $generateVariants),
            'large' => '',
            'alt' => '',
            'caption' => '',
        ];
    }

    /**
     * @param array<string, mixed> $item possibly partial
     * @return array<string, mixed>
     */
    private function completeItem(array $item): array
    {
        $src = ltrim((string) ($item['src'] ?? ''), '/');
        $size = Variants::dimensions($this->ctx->rootPath(), $src);
        $width = (int) ($item['width'] ?? ($size['width'] ?? 0));
        $height = (int) ($item['height'] ?? ($size['height'] ?? 0));

        return [
            'id' => (string) ($item['id'] ?? Gallery::newItemId()),
            'src' => $src,
            'width' => $width,
            'height' => $height,
            'variants' => isset($item['variants']) ? $item['variants']
                : (Gallery::validPath($src) && $width > 0 ? Variants::forImage($this->ctx->rootPath(), $src, $width) : []),
            'large' => (string) ($item['large'] ?? ''),
            'alt' => (string) ($item['alt'] ?? ''),
            'caption' => (string) ($item['caption'] ?? ''),
        ];
    }

    /** The file on disk is the truth about size; unreadable files keep their stated size. */
    private function syncDimensions(array $item): array
    {
        $src = $item['src'] ?? null;
        if (is_string($src) && Gallery::validPath($src) && ($size = Variants::dimensions($this->ctx->rootPath(), $src)) !== null) {
            $item['width'] = $size['width'];
            $item['height'] = $size['height'];
        }

        return $item;
    }

    /** A free gallery id derived from a title ("Holiday Photos" -> holiday-photos, -2, -3 ...). */
    public function suggestId(string $title): string
    {
        return $this->newId($title);
    }

    private function newId(string $title): string
    {
        $slug = trim((string) preg_replace('/[^a-z0-9]+/', '-', strtolower((string) iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $title))), '-');
        $slug = substr($slug !== '' ? $slug : 'gallery', 0, 56);
        $slug = trim($slug, '-') ?: 'gallery';
        $id = $slug;
        for ($n = 2; $this->store->exists($id); $n++) {
            $id = $slug . '-' . $n;
        }

        return $id;
    }
}
