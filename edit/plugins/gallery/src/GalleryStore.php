<?php
declare(strict_types=1);

namespace WYSiteIWYG\PluginGallery;

defined('WYSITE_APP') || exit;

use InvalidArgumentException;
use RuntimeException;
use WYSiteIWYG\Plugins\PluginStorage;

/** GAL-1: galleries/<id>.json in the plugin's private storage folder. */
final class GalleryStore
{
    public function __construct(private PluginStorage $storage)
    {
    }

    /** @return string[] */
    public function ids(): array
    {
        return array_values(array_filter($this->storage->listJson('galleries'), [Gallery::class, 'validId']));
    }

    public function exists(string $id): bool
    {
        return Gallery::validId($id) && $this->storage->readJson('galleries/' . $id) !== null;
    }

    /**
     * @return array<string, mixed> a validated gallery
     * @throws RuntimeException when missing or invalid (callers keep the last rendered HTML)
     */
    public function load(string $id): array
    {
        if (!Gallery::validId($id)) {
            throw new RuntimeException('The gallery id "' . $id . '" is not valid.');
        }
        $data = $this->storage->readJson('galleries/' . $id);
        if ($data === null) {
            throw new RuntimeException('The gallery "' . $id . '" does not exist or is not readable JSON.');
        }
        try {
            $gallery = Gallery::validate($data);
        } catch (InvalidArgumentException $error) {
            throw new RuntimeException('The gallery "' . $id . '" is invalid: ' . $error->getMessage());
        }
        if ($gallery['id'] !== $id) {
            throw new RuntimeException('The gallery file "' . $id . '" holds the id "' . $gallery['id'] . '".');
        }

        return $gallery;
    }

    /** @param array<string, mixed> $gallery already validated */
    public function write(array $gallery): void
    {
        $this->storage->writeJson('galleries/' . $gallery['id'], $gallery);
    }

    public function delete(string $id): void
    {
        if (Gallery::validId($id)) {
            $this->storage->deleteJson('galleries/' . $id);
        }
    }

    /**
     * Every gallery for lists and media references; broken ones are reported, not hidden.
     *
     * @return array<string, array{gallery:?array<string,mixed>, error:string}>
     */
    public function all(): array
    {
        $out = [];
        foreach ($this->ids() as $id) {
            try {
                $out[$id] = ['gallery' => $this->load($id), 'error' => ''];
            } catch (RuntimeException $error) {
                $out[$id] = ['gallery' => null, 'error' => $error->getMessage()];
            }
        }

        return $out;
    }
}
