<?php
declare(strict_types=1);

namespace WYSiteIWYG\Plugins;

/**
 * PLG-2: renders the inner HTML of one <div data-wysite-embed="type"> island.
 * $attrs holds the element's attributes (data-embed-id also as 'id'). Return
 * portable HTML: build URLs with $ctx->url() so they work from any origin.
 */
interface EmbedRenderer
{
    public function render(array $attrs, EmbedContext $ctx): EmbedOutput;
}
