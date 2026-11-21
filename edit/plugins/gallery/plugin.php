<?php
defined('WYSITE_APP') || exit;

use WYSiteIWYG\PluginGallery\GalleryAdmin;
use WYSiteIWYG\PluginGallery\GalleryRenderer;
use WYSiteIWYG\PluginGallery\GalleryService;
use WYSiteIWYG\Plugins\PluginContext;
use WYSiteIWYG\Plugins\Registrar;

require_once __DIR__ . '/src/Gallery.php';
require_once __DIR__ . '/src/Variants.php';
require_once __DIR__ . '/src/GalleryStore.php';
require_once __DIR__ . '/src/GalleryRenderer.php';
require_once __DIR__ . '/src/GalleryService.php';
require_once __DIR__ . '/src/GalleryAdopter.php';
require_once __DIR__ . '/src/GalleryAdmin.php';

/*
 * Gallery: masonry galleries with an accessible viewer, inserted into pages as
 * the managed embed <div data-wysite-embed="gallery" data-embed-id="<id>">.
 * Data: edit/storage/plugins/gallery/galleries/<id>.json (version 1).
 */
return static function (Registrar $r): void {
    GalleryAdmin::register($r);

    $r->embed('gallery', new GalleryRenderer(), [
        'label' => 'Gallery',
        'insertable' => true,
        'editPage' => 'edit',
        'items' => static fn(PluginContext $ctx): array => GalleryService::for($ctx)->insertItems(),
    ]);

    // Every src, variant and large path, so media clean-up never trashes them.
    $r->mediaReferences(static fn(PluginContext $ctx): array => GalleryService::for($ctx)->mediaPaths());

    // Other plugins and the page-adoption tool use the same API: $ctx->service('gallery').
    $r->service('gallery', new class {
        public function for(PluginContext $ctx): GalleryService
        {
            return GalleryService::for($ctx);
        }

        /** GAL-3: preview / apply / undo adopting an existing page's gallery. */
        public function adopter(PluginContext $ctx): \WYSiteIWYG\PluginGallery\GalleryAdopter
        {
            return \WYSiteIWYG\PluginGallery\GalleryAdopter::for($ctx);
        }
    });
};
