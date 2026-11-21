<?php
declare(strict_types=1);

namespace WYSiteIWYG\Plugins;

use WYSiteIWYG\UrlLocalizer;

/**
 * PLG-2: where an embed is being rendered. url() turns a site-relative path
 * (assets/uploads/a.jpg) into one that works from this page on any origin:
 * unchanged on generated pages (they carry a <base href> to the site root),
 * prefixed with ../ per folder level on pages without one.
 */
final class EmbedContext
{
    public function __construct(
        public readonly string $pluginId,
        public readonly string $pagePath,
        public readonly bool $preview = false,
        public readonly bool $hasBase = true,
        public readonly ?PluginContext $plugin = null,
    ) {
    }

    /** The prefix that turns a site-relative path into a page-relative URL. */
    public function prefix(): string
    {
        if ($this->hasBase) {
            return '';
        }
        $prefix = UrlLocalizer::relativePrefix($this->pagePath);

        return $prefix === './' ? '' : $prefix;
    }

    public function url(string $siteRelativePath): string
    {
        $path = ltrim($siteRelativePath, '/');
        if ($path === '' || preg_match('#^(?:[a-z][a-z0-9+.-]*:|//|\#)#i', $path) === 1) {
            return $siteRelativePath;
        }

        return $this->prefix() . $path;
    }

    /** URL of a file in this plugin's public/ folder. */
    public function assetUrl(string $file): string
    {
        return $this->url('assets/plugins/' . $this->pluginId . '/' . ltrim($file, '/'));
    }
}
