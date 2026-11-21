<?php
defined('WYSITE_APP') || exit;

use WYSiteIWYG\PluginGallery\GalleryAdmin as A;

/** @var \WYSiteIWYG\Plugins\PluginContext $ctx */
/** @var string $message */
?>
<main class="wysite-dashboard wg-admin">
  <section class="wysite-panel">
    <h2>Gallery not available</h2>
    <p class="wg-admin__error" role="alert"><?= A::e($message) ?></p>
    <p><a class="wysite-button wysite-button--ghost" href="<?= A::e($ctx->url('galleries')) ?>">Back to galleries</a></p>
  </section>
</main>
