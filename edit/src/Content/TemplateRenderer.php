<?php
declare(strict_types=1);

namespace WYSite\Content;

use WYSite\Html\ContentCleaner;
use WYSite\Html\HtmlSplicer;
use WYSite\Html\MarkerCodec;
use WYSite\Html\UrlLocalizer;
use WYSite\Security\CspBuilder;
use WYSite\Storage\SettingsStore;
use WYSite\Storage\SitePath;
use function WYSite\h;

/**
 * Single-pass template engine supporting all 29 WYSite tokens.
 * Substitutes tokens via deferred slot markers so literal {{TOKEN}} strings inside page content
 * are NEVER double-interpolated!
 */
final class TemplateRenderer
{
    public const SUPPORTED_TOKENS = [
        // Escaped plain-text tokens
        'TITLE', 'EXCERPT', 'DATE', 'DATE_HUMAN', 'BODY_CLASS', 'HASHTAGS', 'TAG', 'TAG_LABEL',
        'AUTHOR', 'SITE_NAME', 'SITE_TAGLINE', 'SITE_LANG',
        // HTML / URL tokens
        'THEME_CSS_HREF', 'THEME_ASSET_BASE', 'MAIN_MENU', 'PAGE_CONTENT_BLOCK', 'PAGE_CONTENT_BLOCKS',
        'PAGE_CONTENT', 'PAGE_CONTENT_2', 'PAGE_CONTENT_3', 'BLOG_POST_CONTENT', 'BLOG_INDEX_CONTENT',
        'BLOG_ITEMS', 'TAG_LINKS', 'PAGINATION', 'SITE_LOGO', 'FOOTER', 'HEAD_META', 'WYSITE_PUBLIC_BRIDGE',
    ];

    public function __construct(
        private readonly SettingsStore $settings,
        private readonly SitePath $paths,
        private readonly string $appBaseUrl,
        private readonly string $siteBaseUrl,
        private readonly ?\Closure $footerBlock = null,
    ) {}

    /**
     * Render a page HTML document from a template string and structured context.
     *
     * @param array<string, mixed> $ctx
     */
    public function render(string $templateHtml, array $ctx): string
    {
        $relPath = (string) ($ctx['relative_path'] ?? 'index.html');
        $kind = (string) ($ctx['kind'] ?? 'page');
        $title = (string) ($ctx['title'] ?? 'Untitled');
        $excerpt = (string) ($ctx['excerpt'] ?? '');
        $date = (string) ($ctx['date'] ?? '');
        $author = (string) ($ctx['author'] ?? '');
        $image = (string) ($ctx['image'] ?? '');
        $tag = (string) ($ctx['tag'] ?? '');
        $tags = is_array($ctx['tags'] ?? null) ? $ctx['tags'] : [];
        $hashtags = MarkerCodec::formatHashtags($tags);

        $siteName = (string) $this->settings->get('site_name', 'My Site');
        $tagline = (string) $this->settings->get('tagline', '');
        $siteLang = (string) $this->settings->get('language', 'en');
        $urlStyle = (string) $this->settings->get('url_style', 'folder');
        // A member area's themed page (PA-1): served by the membership app under its own strict CSP, so no inline
        // loader, no public CSP, no site <base> or canonical links; its theme's files are in the area (theme/).
        $memberArea = is_array($ctx['member_area'] ?? null) ? $ctx['member_area'] : null;
        $themeCssHref = (string) ($ctx['theme_css_href'] ?? '/assets/site.css');
        $themeAssetBase = (string) ($ctx['theme_asset_base'] ?? ('/assets/theme/' . $this->settings->activeTheme() . '/'));

        $menuHtml = (string) ($ctx['menu_html'] ?? '');
        $contentBlocks = is_array($ctx['content_blocks'] ?? null) ? $ctx['content_blocks'] : [];
        if ($contentBlocks === []) {
            $contentBlocks = [
                ['name' => 'page-content', 'type' => 'page', 'label' => 'Page Content', 'content' => '<p></p>'],
            ];
        }

        // For blog posts converted from multi-block pages, preserve ALL page-content* blocks in order!
        $blogPostContent = (string) ($ctx['blog_post_content'] ?? '');
        if ($blogPostContent === '' && $kind === 'blog-post') {
            $parts = [];
            foreach ($contentBlocks as $b) {
                if (trim((string) ($b['content'] ?? '')) !== '') {
                    $parts[] = (string) $b['content'];
                }
            }
            $blogPostContent = implode("\n", $parts);
        }

        $blogIndexContent = (string) ($ctx['blog_index_content'] ?? '');
        $blogItemsHtml = (string) ($ctx['blog_items'] ?? '');
        $paginationHtml = (string) ($ctx['pagination'] ?? '');
        $hasPaginationToken = str_contains($templateHtml, '{{PAGINATION}}');
        if (!$hasPaginationToken && $paginationHtml !== '') {
            $blogItemsHtml .= "\n<!-- WYSITE:PAGINATION -->\n" . $paginationHtml;
        }

        $tagLinksHtml = $this->renderTagLinks($tags);
        $siteLogoHtml = $this->renderSiteLogo($siteName);
        $footerHtml = $this->renderFooter($siteName);
        $headMetaHtml = $memberArea !== null ? $this->renderMemberHeadMeta($excerpt) : $this->renderHeadMeta([
            'title' => $title,
            'site_name' => $siteName,
            'excerpt' => $excerpt !== '' ? $excerpt : ContentCleaner::excerptFromHtml($blogPostContent ?: (string) ($contentBlocks[0]['content'] ?? '')),
            'kind' => $kind,
            'date' => $date,
            'author' => $author,
            'image' => $image,
            'relative_path' => $relPath,
            'url_style' => $urlStyle,
        ]);
        $publicBridgeHtml = $memberArea !== null ? '' : $this->renderPublicBridge();

        $dateHuman = $this->formatHumanDate($date);
        $bodyClass = 'wysite-kind-' . preg_replace('/[^a-z0-9-]+/', '-', strtolower($kind));
        $tagLabel = $tag !== '' ? ucwords(str_replace('-', ' ', $tag)) : 'Blog';

        // Build scalar (HTML-escaped) and raw HTML maps
        $scalars = [
            'TITLE' => h($title),
            'EXCERPT' => h($excerpt),
            'DATE' => h($date),
            'DATE_HUMAN' => h($dateHuman),
            'BODY_CLASS' => h($bodyClass),
            'HASHTAGS' => h($hashtags),
            'TAG' => h($tag),
            'TAG_LABEL' => h($tagLabel),
            'AUTHOR' => h($author),
            'SITE_NAME' => h($siteName),
            'SITE_TAGLINE' => h($tagline),
            'SITE_LANG' => h($siteLang),
        ];

        // Expand repeatable {{PAGE_CONTENT_BLOCK}} slots in order
        $blockIdx = 0;
        $rawValues = [
            'THEME_CSS_HREF' => h($themeCssHref),
            'THEME_ASSET_BASE' => h($themeAssetBase),
            'MAIN_MENU' => $menuHtml,
            'PAGE_CONTENT' => (string) ($contentBlocks[0]['content'] ?? ''),
            'PAGE_CONTENT_2' => (string) ($contentBlocks[1]['content'] ?? ''),
            'PAGE_CONTENT_3' => (string) ($contentBlocks[2]['content'] ?? ''),
            'BLOG_POST_CONTENT' => $blogPostContent,
            'BLOG_INDEX_CONTENT' => $blogIndexContent,
            'BLOG_ITEMS' => $blogItemsHtml,
            'TAG_LINKS' => $tagLinksHtml,
            'PAGINATION' => $paginationHtml,
            'SITE_LOGO' => $siteLogoHtml,
            'FOOTER' => $footerHtml,
            'HEAD_META' => $headMetaHtml,
            'WYSITE_PUBLIC_BRIDGE' => $publicBridgeHtml,
        ];

        // Deferred slot replacement: single pass over template ensures content containing {{SITE_NAME}} is untouched!
        $deferredSlots = [];
        $rendered = preg_replace_callback('/\{\{([A-Za-z0-9_]+)\}\}/', function (array $m) use (
            $scalars,
            $rawValues,
            $contentBlocks,
            &$blockIdx,
            &$deferredSlots
        ): string {
            $token = $m[1];
            if (array_key_exists($token, $scalars)) {
                $slotKey = "\x1EWS_" . count($deferredSlots) . "\x1F";
                $deferredSlots[$slotKey] = $scalars[$token];
                return $slotKey;
            }
            if ($token === 'PAGE_CONTENT_BLOCK') {
                $blk = $contentBlocks[$blockIdx] ?? [
                    'name' => $blockIdx === 0 ? 'page-content' : 'page-content-' . ($blockIdx + 1),
                    'type' => 'page',
                    'label' => $blockIdx === 0 ? 'Page Content' : 'Section ' . ($blockIdx + 1),
                    'content' => '',
                ];
                $blockIdx++;
                $slotKey = "\x1EWS_" . count($deferredSlots) . "\x1F";
                $deferredSlots[$slotKey] = MarkerCodec::wrapBlock(
                    (string) $blk['name'],
                    (string) ($blk['type'] ?? 'page'),
                    (string) ($blk['label'] ?? 'Page Content'),
                    (string) ($blk['content'] ?? '')
                );
                return $slotKey;
            }
            if ($token === 'PAGE_CONTENT_BLOCKS') {
                $wrapped = [];
                foreach ($contentBlocks as $i => $blk) {
                    $wrapped[] = '<div class="wysite-page-block">' . MarkerCodec::wrapBlock(
                        (string) ($blk['name'] ?? ($i === 0 ? 'page-content' : 'page-content-' . ($i + 1))),
                        (string) ($blk['type'] ?? 'page'),
                        (string) ($blk['label'] ?? ($i === 0 ? 'Page Content' : 'Section ' . ($i + 1))),
                        (string) ($blk['content'] ?? '')
                    ) . '</div>';
                }
                $slotKey = "\x1EWS_" . count($deferredSlots) . "\x1F";
                $deferredSlots[$slotKey] = implode("\n", $wrapped);
                return $slotKey;
            }
            if (array_key_exists($token, $rawValues)) {
                $slotKey = "\x1EWS_" . count($deferredSlots) . "\x1F";
                $deferredSlots[$slotKey] = $rawValues[$token];
                return $slotKey;
            }
            return $m[0];
        }, $templateHtml) ?? $templateHtml;

        // If template omitted {{HEAD_META}}, inject automatically before </head>
        if (!str_contains($templateHtml, '{{HEAD_META}}') && stripos($rendered, '</head>') !== false) {
            $slotKey = "\x1EWS_" . count($deferredSlots) . "\x1F";
            $deferredSlots[$slotKey] = $headMetaHtml;
            $rendered = preg_replace('/<\/head>/i', "  " . $slotKey . "\n</head>", $rendered, 1) ?? $rendered;
        }

        // If template omitted {{WYSITE_PUBLIC_BRIDGE}}, inject before </body>
        if (!str_contains($templateHtml, '{{WYSITE_PUBLIC_BRIDGE}}') && $publicBridgeHtml !== '' && stripos($rendered, '</body>') !== false) {
            $slotKey = "\x1EWS_" . count($deferredSlots) . "\x1F";
            $deferredSlots[$slotKey] = $publicBridgeHtml;
            $rendered = preg_replace('/<\/body>/i', "  " . $slotKey . "\n</body>", $rendered, 1) ?? $rendered;
        }

        if ($deferredSlots !== []) {
            $rendered = strtr($rendered, $deferredSlots);
        }

        // Write normalized WYSITE:META carrying over all extra metadata keys (visibility, author, image, demo, admin_blocks, etc.)
        $meta = is_array($ctx['meta'] ?? null) ? $ctx['meta'] : [];
        $meta['title'] = $title;
        $meta['kind'] = $kind;
        if ($date !== '') {
            $meta['date'] = $date;
        }
        if ($excerpt !== '') {
            $meta['excerpt'] = $excerpt;
        }
        if ($hashtags !== '') {
            $meta['hashtags'] = $hashtags;
        } else {
            unset($meta['hashtags']);
        }
        if ($tag !== '') {
            $meta['tag'] = $tag;
        }
        if ($author !== '') {
            $meta['author'] = $author;
        }
        if ($image !== '') {
            $meta['image'] = $image;
        }
        $rendered = MarkerCodec::writeMeta($rendered, $meta);

        // Toggle optional empty blocks
        $rendered = HtmlSplicer::applyOptionalSlots($rendered);

        // Link content-compat.css (and wysite-components.css when section styles are used) if present on disk and
        // not yet referenced: the site's copies, or for a member area the copies published with its theme.
        $cssDir = $memberArea !== null ? (string) $memberArea['dir'] : $this->paths->rootPath() . '/assets';
        $cssHref = $memberArea !== null ? (string) $memberArea['href'] : '/assets/';
        foreach (['wysite-content.css' => true, 'wysite-components.css' => str_contains($rendered, 'wy-c-')] as $file => $wanted) {
            if ($wanted && is_file($cssDir . '/' . $file) && !str_contains($rendered, $file) && stripos($rendered, '</head>') !== false) {
                $rendered = preg_replace(
                    '/<\/head>/i',
                    "  <link rel=\"stylesheet\" href=\"" . h($cssHref . $file) . "\">\n</head>",
                    $rendered,
                    1
                ) ?? $rendered;
            }
        }

        if ($memberArea !== null) {
            // The membership app serves the page at its own address: links stay as written, under its CSP.
            return $rendered;
        }

        // Localize URLs (<base href> + base-relative links)
        $rendered = UrlLocalizer::localizeDocument($rendered, $relPath, $this->siteBaseUrl, $urlStyle);

        // Apply unlisted robots meta if needed
        $rendered = PageVisibility::applyRobotsMeta($rendered);

        // Apply public hash-based CSP when enabled (skipped in preview mode when requested)
        if (empty($ctx['skip_csp']) && $this->settings->get('public_csp', true)) {
            $rendered = CspBuilder::applyPublicMetaCsp($rendered);
        }

        return $rendered;
    }

    /** @param list<string> $tags */
    public function renderTagLinks(array $tags): string
    {
        if ($tags === []) {
            return '';
        }
        $prefix = trim((string) $this->settings->get('tag_prefix', ''), '/');
        $links = [];
        foreach ($tags as $t) {
            $norm = MarkerCodec::normalizeTag($t);
            if ($norm === '') {
                continue;
            }
            $href = ($prefix !== '' ? '/' . $prefix . '/' : '/') . $norm . '/';
            $links[] = '<a class="wysite-tag" href="' . h($href) . '">#' . h($norm) . '</a>';
        }
        return $links !== [] ? '<div class="wysite-tags">' . implode(' ', $links) . '</div>' : '';
    }

    public function renderPublicBridge(): string
    {
        $base = rtrim($this->appBaseUrl, '/');
        $app = $base !== '' ? $base : '/edit';
        // Page views trigger scheduled work (TICK-1): an external file, so it fits the public CSP ('self').
        $tick = $this->settings->get('page_view_ticks', true)
            ? '<script src="' . h($app . '/assets/tick.js') . '" data-tick="' . h($app . '/tick.php') . '" defer data-wysite="tick"></script>'
            : '';
        if (!$this->settings->get('live_banner', true)) {
            return $tick;
        }
        $cookie = (string) ($this->settings->get('hint_cookie_name', 'wysite_editor') ?: 'wysite_editor');
        $jsUrl = $app . '/assets/live-edit-banner.js';
        // Tiny inline loader: zero network request for ordinary visitors (only loads banner when hint cookie exists!)
        $script = '(function(){if(document.cookie.indexOf("' . $cookie . '=1")===-1)return;'
            . 'var s=document.createElement("script");s.src=' . json_encode($jsUrl, JSON_UNESCAPED_SLASHES) . ';'
            . 's.defer=true;s.dataset.appUrl=' . json_encode($base !== '' ? $base : '/edit', JSON_UNESCAPED_SLASHES) . ';'
            . 'document.head.appendChild(s);})();';
        return '<script data-wysite="bridge">' . $script . '</script>' . $tick;
    }

    private function renderSiteLogo(string $siteName): string
    {
        $logo = trim((string) $this->settings->get('logo', ''));
        if ($logo !== '') {
            $src = str_starts_with($logo, '/') || str_starts_with($logo, 'http') ? $logo : '/' . ltrim($logo, '/');
            return '<img class="site-logo" src="' . h($src) . '" alt="' . h($siteName) . '">';
        }
        return '<span class="site-brand-text">' . h($siteName) . '</span>';
    }

    private function renderFooter(string $siteName): string
    {
        // {{FOOTER}} is where a theme puts the shared footer block (FTR-1).
        if ($this->footerBlock !== null) {
            return (string) ($this->footerBlock)();
        }
        $custom = trim((string) $this->settings->get('footer_html', ''));
        if ($custom !== '') {
            return $custom;
        }
        return '<p>&copy; ' . gmdate('Y') . ' ' . h($siteName) . '</p>';
    }

    /** A member area's page: a description and the site's icon, nothing for search engines or feeds. */
    private function renderMemberHeadMeta(string $excerpt): string
    {
        $lines = [];
        if ($excerpt !== '') {
            $lines[] = '<meta name="description" content="' . h($excerpt) . '">';
        }
        $favicon = trim((string) $this->settings->get('favicon', ''));
        if ($favicon !== '') {
            $lines[] = '<link rel="icon" href="' . h(str_starts_with($favicon, '/') || str_starts_with($favicon, 'http') ? $favicon : '/' . ltrim($favicon, '/')) . '">';
        }
        return implode("\n  ", $lines);
    }

    /** @param array<string, string> $meta */
    private function renderHeadMeta(array $meta): string
    {
        $lines = [];
        $title = $meta['title'];
        $siteName = $meta['site_name'];
        $excerpt = $meta['excerpt'];
        $kind = $meta['kind'];

        if ($excerpt !== '') {
            $lines[] = '<meta name="description" content="' . h($excerpt) . '">';
        }

        $favicon = trim((string) $this->settings->get('favicon', ''));
        if ($favicon !== '') {
            $favHref = str_starts_with($favicon, '/') || str_starts_with($favicon, 'http') ? $favicon : '/' . ltrim($favicon, '/');
            $lines[] = '<link rel="icon" href="' . h($favHref) . '">';
        }

        $canonicalBase = $this->settings->canonicalBaseUrl('');
        $publicRel = $this->paths->publicUrlForRelative($meta['relative_path'], $meta['url_style']);
        $canonicalUrl = $canonicalBase !== '' ? ($canonicalBase . '/' . ltrim($publicRel, '/')) : '';
        if ($canonicalUrl !== '') {
            $lines[] = '<link rel="canonical" href="' . h($canonicalUrl) . '">';
            $lines[] = '<meta property="og:url" content="' . h($canonicalUrl) . '">';
        }

        $lines[] = '<meta property="og:site_name" content="' . h($siteName) . '">';
        $lines[] = '<meta property="og:title" content="' . h($title) . '">';
        if ($excerpt !== '') {
            $lines[] = '<meta property="og:description" content="' . h($excerpt) . '">';
        }
        $lines[] = '<meta property="og:type" content="' . ($kind === 'blog-post' ? 'article' : 'website') . '">';

        if ($meta['image'] !== '') {
            $img = $meta['image'];
            if (!preg_match('/^https?:\/\//i', $img) && $canonicalBase !== '') {
                $img = $canonicalBase . '/' . ltrim($img, '/');
            }
            $lines[] = '<meta property="og:image" content="' . h($img) . '">';
            $lines[] = '<meta name="twitter:card" content="summary_large_image">';
        } else {
            $lines[] = '<meta name="twitter:card" content="summary">';
        }

        if ($kind === 'blog-post' && $meta['date'] !== '') {
            $lines[] = '<meta property="article:published_time" content="' . h($meta['date']) . '">';
        }

        $lines[] = '<link rel="alternate" type="application/rss+xml" title="' . h($siteName) . ' Feed" href="/blog/feed.xml">';

        return implode("\n  ", $lines);
    }

    private function formatHumanDate(string $date): string
    {
        $trimmed = trim($date);
        if ($trimmed === '') {
            return '';
        }
        $ts = strtotime($trimmed);
        return $ts !== false ? gmdate('F j, Y', $ts) : $trimmed;
    }
}
