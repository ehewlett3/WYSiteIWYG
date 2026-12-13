<?php
declare(strict_types=1);

namespace WYSite\Import;

use DOMElement;
use RuntimeException;
use WYSite\Content\BlogService;
use WYSite\Content\NavigationService;
use WYSite\Content\PageService;
use WYSite\Content\TemplateRenderer;
use WYSite\Html\ContentCleaner;
use WYSite\Html\HtmlParser;
use WYSite\Html\MarkerCodec;
use WYSite\Html\UrlCanonicalizer;
use WYSite\Html\UrlLocalizer;
use WYSite\Jobs\JobRunner;
use WYSite\Security\Sanitizer;
use WYSite\Storage\Filesystem;
use WYSite\Storage\JsonStore;
use WYSite\Storage\SettingsStore;
use WYSite\Storage\SitePath;
use XMLReader;

/**
 * Streaming XMLReader WordPress WXR (.xml) exporter-to-WYSite importer running on the unified JobRunner.
 * - Low memory streaming XML parsing
 * - Resumable parallel media mirroring via AssetMirror (fixes legacy single-request serial bottleneck!)
 * - Supports featured images (_thumbnail_id), podcast enclosures (enclosure / _podcast:enclosure),
 *   FeedWordPress syndication filtering (skips syndicated copies by default!), classic wpautop & Gutenberg,
 *   draft preservation, internal link rewriting, and exact permalink folder output (<path>/index.html)!
 */
final class WxrImporter
{
    public function __construct(
        private readonly Filesystem $fs,
        private readonly JsonStore $store,
        private readonly SitePath $paths,
        private readonly SettingsStore $settings,
        private readonly AssetMirror $assets,
        private readonly TemplateRenderer $renderer,
        private readonly NavigationService $navigation,
        private readonly PageService $pages,
        private readonly BlogService $blog,
        private readonly string $storageDir,
    ) {}

    /**
     * Stream-parse a WXR XML file into a lightweight per-job JSON queue so the JobRunner
     * can import arbitrarily large WordPress exports with parallel media mirroring and zero timeouts!
     *
     * @return array{items_file: string, total_items: int, attachments: int, skipped_syndicated: int, site_url: string, site_name: string}
     */
    public function prepareFromXmlFile(string $xmlPath, bool $skipSyndicated = true): array
    {
        if (!is_file($xmlPath)) {
            throw new RuntimeException('Uploaded WXR XML file not found.');
        }

        $reader = new XMLReader();
        if (!$reader->open($xmlPath, 'UTF-8', LIBXML_NONET | LIBXML_COMPACT)) {
            throw new RuntimeException('Unable to parse WXR XML file.');
        }

        $siteUrl = '';
        $siteName = '';
        $attachments = []; // post_id => attachment_url
        $items = [];
        $skippedSyndicated = 0;

        $inChannel = false;
        while ($reader->read()) {
            if ($reader->nodeType !== XMLReader::ELEMENT) {
                continue;
            }
            $name = $reader->name;
            if ($name === 'channel') {
                $inChannel = true;
                continue;
            }
            if ($inChannel && $name === 'title' && $siteName === '') {
                $siteName = trim($reader->readString());
                continue;
            }
            if ($inChannel && $name === 'link' && $siteUrl === '') {
                $siteUrl = rtrim(trim($reader->readString()), '/');
                continue;
            }
            if ($name === 'item') {
                $xmlStr = $reader->readOuterXML();
                $reader->next();
                $parsed = $this->parseWxrItemXml($xmlStr);
                if ($parsed === null) {
                    continue;
                }
                if ($parsed['post_type'] === 'attachment') {
                    if ($parsed['post_id'] !== '' && $parsed['attachment_url'] !== '') {
                        $attachments[$parsed['post_id']] = $parsed['attachment_url'];
                    }
                    continue;
                }
                if (!in_array($parsed['post_type'], ['post', 'page'], true)) {
                    continue;
                }
                if (!in_array($parsed['status'], ['publish', 'draft', 'private'], true)) {
                    continue;
                }
                if ($skipSyndicated && $parsed['is_syndicated']) {
                    $skippedSyndicated++;
                    continue;
                }
                $items[] = $parsed;
            }
        }
        $reader->close();

        // Resolve featured image URLs from _thumbnail_id -> attachment map
        foreach ($items as &$it) {
            if ($it['thumbnail_id'] !== '' && isset($attachments[$it['thumbnail_id']])) {
                $it['featured_image_url'] = $attachments[$it['thumbnail_id']];
            }
        }
        unset($it);

        $queueFile = rtrim($this->storageDir, '/') . '/jobs/wxr-queue-' . bin2hex(random_bytes(6)) . '.json';
        $this->store->write($queueFile, [
            'site_url' => $siteUrl,
            'site_name' => $siteName,
            'attachments' => $attachments,
            'items' => $items,
        ]);

        return [
            'items_file' => $queueFile,
            'total_items' => count($items),
            'attachments' => count($attachments),
            'skipped_syndicated' => $skippedSyndicated,
            'site_url' => $siteUrl,
            'site_name' => $siteName,
        ];
    }

    /**
     * Execute one time-bounded slice of a `wxr` import job.
     *
     * @param array<string, mixed> $job
     * @return array<string, mixed>
     */
    public function tick(array $job, float $deadline): array
    {
        $params = $job['params'];
        $itemsFile = (string) ($params['items_file'] ?? '');
        $mirrorMedia = array_key_exists('mirror_media', $params) ? (bool) $params['mirror_media'] : true;
        $overwrite = !empty($params['overwrite']);

        $payload = $this->store->read($itemsFile, []);
        $items = is_array($payload['items'] ?? null) ? $payload['items'] : [];
        $siteUrl = (string) ($payload['site_url'] ?? '');
        $siteName = (string) ($payload['site_name'] ?? '');
        $sourceApex = $siteUrl !== '' ? UrlCanonicalizer::stripWww((string) parse_url($siteUrl, PHP_URL_HOST)) : null;

        $st = $job['state'];
        if (empty($st['initialized'])) {
            if ($siteName !== '') {
                $this->settings->applyDiscoveredIdentity(['site_name' => $siteName]);
            }
            $st = [
                'initialized' => true,
                'cursor' => 0,
                'posts_imported' => 0,
                'pages_imported' => 0,
                'drafts_imported' => 0,
                'skipped_existing' => 0,
                'assets_downloaded' => 0,
                'enclosures_mirrored' => 0,
                'bytes_downloaded' => 0,
            ];
            $job = JobRunner::appendLog($job, 'Importing ' . count($items) . ' WordPress WXR items…');
        }

        $job['phase'] = 'Importing WXR posts, pages & media…';
        $menuHtml = $this->navigation->currentMenuHtml();
        $pageTpl = $this->pages->loadActiveTemplate('page');
        $postTpl = $this->pages->loadActiveTemplate('blog-post');
        $largestOnly = $this->settings->get('import_image_variants', 'largest') === 'largest';

        try {
            $total = count($items);
            while ($st['cursor'] < $total && microtime(true) < $deadline) {
                // Process in micro-batches of 8 items so media mirroring runs in parallel!
                $batch = array_slice($items, (int) $st['cursor'], 8);
                $batchMedia = [];
                $aliasGroups = [];

                if ($mirrorMedia) {
                    foreach ($batch as $it) {
                        if (!empty($it['featured_image_url'])) {
                            $batchMedia[] = (string) $it['featured_image_url'];
                        }
                        if (!empty($it['enclosure_url'])) {
                            $batchMedia[] = (string) $it['enclosure_url'];
                        }
                        if (preg_match_all('/(?:src|href)\s*=\s*["\'](https?:\/\/[^"\']+)["\']/i', (string) $it['content'], $m)) {
                            foreach ($m[1] as $u) {
                                $ext = strtolower(pathinfo((string) parse_url($u, PHP_URL_PATH), PATHINFO_EXTENSION));
                                if (in_array($ext, ['jpg', 'jpeg', 'png', 'gif', 'webp', 'avif', 'svg', 'pdf', 'mp3', 'm4a', 'ogg', 'mp4'], true)) {
                                    $best = $largestOnly ? UrlCanonicalizer::stripWordPressImageSuffix($u) : $u;
                                    $batchMedia[] = $best;
                                    if ($best !== $u) {
                                        $aliasGroups[$best][] = $u;
                                    }
                                }
                            }
                        }
                    }
                }

                $mirrorRes = $mirrorMedia && $batchMedia !== []
                    ? $this->assets->mirrorBatch(array_values(array_unique($batchMedia)), $sourceApex, $aliasGroups, $deadline, false)
                    : ['mapped' => [], 'downloaded' => 0, 'bytes' => 0];

                $mapped = $mirrorRes['mapped'];
                $st['assets_downloaded'] += (int) ($mirrorRes['downloaded'] ?? 0);
                $st['bytes_downloaded'] += (int) ($mirrorRes['bytes'] ?? 0);

                $this->fs->withoutRevisions(function () use (
                    $batch,
                    $siteUrl,
                    $overwrite,
                    $mapped,
                    $largestOnly,
                    $menuHtml,
                    $pageTpl,
                    $postTpl,
                    &$st
                ): void {
                    foreach ($batch as $it) {
                        $this->writeWxrItem($it, $siteUrl, $overwrite, $mapped, $largestOnly, $menuHtml, $pageTpl, $postTpl, $st);
                        $st['cursor']++;
                    }
                });
            }
        } finally {
            $this->assets->flush();
        }

        $job['state'] = $st;
        $job['processed'] = (int) $st['cursor'];
        $job['total'] = count($items);
        $job['stats'] = [
            'posts_imported' => $st['posts_imported'],
            'pages_imported' => $st['pages_imported'],
            'drafts_imported' => $st['drafts_imported'],
            'skipped_existing' => $st['skipped_existing'],
            'assets_downloaded' => $st['assets_downloaded'],
            'enclosures_mirrored' => $st['enclosures_mirrored'],
            'bytes_mb' => round($st['bytes_downloaded'] / 1048576, 2),
        ];

        if ($st['cursor'] >= count($items)) {
            $this->settings->stateSave(['has_migrated_wp' => true]);
            $this->blog->rebuildAll();
            if (is_file($itemsFile)) {
                @unlink($itemsFile);
            }
            $job['status'] = 'completed';
            $job['phase'] = 'Completed';
            $job['summary'] = sprintf(
                'Imported %d posts, %d pages, and %d drafts from WXR export (%d media files mirrored).',
                $st['posts_imported'],
                $st['pages_imported'],
                $st['drafts_imported'],
                $st['assets_downloaded']
            );
            $job = JobRunner::appendLog($job, $job['summary']);
        }

        return $job;
    }

    /**
     * @param array<string, mixed> $it
     * @param array<string, string> $mapped
     * @param array<string, mixed> $st
     */
    private function writeWxrItem(
        array $it,
        string $siteUrl,
        bool $overwrite,
        array $mapped,
        bool $largestOnly,
        string $menuHtml,
        string $pageTpl,
        string $postTpl,
        array &$st
    ): void {
        $isDraft = $it['status'] !== 'publish';
        $isPost = $it['post_type'] === 'post';

        $path = trim((string) parse_url((string) $it['link'], PHP_URL_PATH), '/');
        if ($path === '' && !empty($it['slug'])) {
            $path = (string) $it['slug'];
        }
        $relPath = $path === '' ? 'index.html' : (preg_match('/\.html?$/i', $path) ? $this->paths->normalizeRelative($path) : $this->paths->relativeForSlug($path, 'folder'));
        $targetKey = $isDraft ? $this->paths->toDraftPath($relPath) : $relPath;
        $absPath = $this->paths->resolvePage($targetKey, false);

        if (!$overwrite && is_file($absPath)) {
            $st['skipped_existing']++;
            return;
        }
        if (!$isDraft && !$this->fs->permitsImportWrite($absPath)) {
            $st['skipped_existing']++;
            return;
        }

        $body = ContentCleaner::wpautop((string) $it['content']);
        $body = ContentCleaner::stripPodcastPluginBloat($body);

        // Rewrite mirrored media URLs (including -WxH variants!) and internal site links
        $dom = HtmlParser::parseFragment($body);
        $container = HtmlParser::fragmentContainer($dom);
        if ($container instanceof DOMElement) {
            foreach ($container->getElementsByTagName('img') as $img) {
                if (!$img instanceof DOMElement) {
                    continue;
                }
                $src = trim($img->getAttribute('src'));
                $best = $largestOnly ? UrlCanonicalizer::stripWordPressImageSuffix($src) : $src;
                $local = $mapped[$src] ?? $mapped[$best] ?? null;
                if ($local !== null) {
                    $img->setAttribute('src', '/' . ltrim($local, '/'));
                    if ($largestOnly) {
                        $img->removeAttribute('srcset');
                        $img->removeAttribute('sizes');
                    }
                }
            }
            foreach ($container->getElementsByTagName('a') as $a) {
                if (!$a instanceof DOMElement) {
                    continue;
                }
                $href = trim($a->getAttribute('href'));
                if ($href === '' || str_starts_with($href, '#')) {
                    continue;
                }
                if (isset($mapped[$href])) {
                    $a->setAttribute('href', '/' . ltrim($mapped[$href], '/'));
                } elseif ($siteUrl !== '' && UrlCanonicalizer::sameSite($siteUrl, $href)) {
                    $lp = trim((string) parse_url($href, PHP_URL_PATH), '/');
                    $a->setAttribute('href', $lp === '' ? '/' : ('/' . $lp . '/'));
                }
            }
            $body = HtmlParser::innerHtml($container);
        }

        if (!empty($it['enclosure_url'])) {
            $encUrl = (string) $it['enclosure_url'];
            $audioSrc = isset($mapped[$encUrl]) ? ('/' . ltrim($mapped[$encUrl], '/')) : $encUrl;
            if (isset($mapped[$encUrl])) {
                $st['enclosures_mirrored']++;
            }
            $body = ContentCleaner::renderAudioBlock($audioSrc, (string) ($it['enclosure_duration'] ?? '')) . "\n" . $body;
        }

        $body = Sanitizer::html($body, ['embed_hosts' => (array) $this->settings->get('embed_hosts', [])]);

        $excerpt = trim((string) $it['excerpt']);
        if ($excerpt === '' || preg_match('/^https?:\/\//i', $excerpt)) {
            $excerpt = ContentCleaner::excerptFromHtml($body, 180);
        }

        $featured = '';
        if (!empty($it['featured_image_url']) && isset($mapped[(string) $it['featured_image_url']])) {
            $featured = $mapped[(string) $it['featured_image_url']];
        }

        $kind = $relPath === 'index.html' ? 'home' : ($isPost ? 'blog-post' : 'page');
        $meta = $isDraft ? ['status' => 'draft'] : [];
        $tpl = $kind === 'blog-post' ? $postTpl : $pageTpl;

        $html = $this->renderer->render($tpl, [
            'relative_path' => $relPath,
            'kind' => $kind,
            'title' => (string) $it['title'],
            'excerpt' => $excerpt,
            'date' => (string) $it['date'],
            'author' => (string) $it['author'],
            'image' => $featured,
            'tags' => (array) $it['tags'],
            'menu_html' => $this->navigation->renderForPage($menuHtml, $relPath),
            'content_blocks' => [
                ['name' => 'page-content', 'type' => 'page', 'label' => 'Page Content', 'content' => $body],
            ],
            'blog_post_content' => $body,
            'meta' => $meta,
        ]);

        $this->fs->writeSitePage($absPath, $html);

        if ($isDraft) {
            $st['drafts_imported']++;
        } elseif ($isPost) {
            $st['posts_imported']++;
        } else {
            $st['pages_imported']++;
        }
    }

    /** @return array<string, mixed>|null */
    private function parseWxrItemXml(string $xml): ?array
    {
        $prev = libxml_use_internal_errors(true);
        // Ensure common WordPress XML namespaces are declared on standalone <item> fragment
        $wrapped = '<rss xmlns:wp="http://wordpress.org/export/1.2/" '
            . 'xmlns:content="http://purl.org/rss/1.0/modules/content/" '
            . 'xmlns:excerpt="http://wordpress.org/export/1.2/excerpt/" '
            . 'xmlns:dc="http://purl.org/dc/elements/1.1/">' . $xml . '</rss>';
        $sxml = @simplexml_load_string($wrapped, 'SimpleXMLElement', LIBXML_NONET | LIBXML_NOCDATA);
        libxml_clear_errors();
        libxml_use_internal_errors($prev);

        if ($sxml === false || !isset($sxml->item)) {
            return null;
        }
        $item = $sxml->item;
        $wp = $item->children('http://wordpress.org/export/1.2/');
        $contentNs = $item->children('http://purl.org/rss/1.0/modules/content/');
        $excerptNs = $item->children('http://wordpress.org/export/1.2/excerpt/');
        $dc = $item->children('http://purl.org/dc/elements/1.1/');

        $postType = trim((string) ($wp->post_type ?? ''));
        $status = trim((string) ($wp->status ?? 'publish'));
        $postId = trim((string) ($wp->post_id ?? ''));
        $slug = trim((string) ($wp->post_name ?? ''));
        $dateRaw = trim((string) ($wp->post_date_gmt ?? $wp->post_date ?? ''));
        $date = preg_match('/^(\d{4}-\d{2}-\d{2})/', $dateRaw, $dm) ? $dm[1] : '';

        $tags = [];
        foreach ($item->category as $cat) {
            $domain = (string) ($cat['domain'] ?? '');
            if ($domain === 'category' || $domain === 'post_tag') {
                $norm = MarkerCodec::normalizeTag((string) ($cat['nicename'] ?? $cat));
                if ($norm !== '' && $norm !== 'uncategorized') {
                    $tags[$norm] = true;
                }
            }
        }

        $thumbnailId = '';
        $enclosureUrl = '';
        $enclosureDuration = '';
        $isSyndicated = false;

        foreach ($wp->postmeta as $pm) {
            $k = trim((string) ($pm->meta_key ?? ''));
            $v = trim((string) ($pm->meta_value ?? ''));
            if ($k === '_thumbnail_id') {
                $thumbnailId = $v;
            } elseif (in_array($k, ['syndication_feed', 'syndication_permalink', 'syndication_source'], true)) {
                if ($v !== '') {
                    $isSyndicated = true;
                }
            } elseif ($k === 'enclosure' || str_ends_with($k, ':enclosure')) {
                $lines = preg_split("/\r\n|\n|\r/", $v) ?: [];
                $firstLine = trim((string) ($lines[0] ?? ''));
                if (preg_match('/^https?:\/\//i', $firstLine) && $enclosureUrl === '') {
                    $enclosureUrl = $firstLine;
                    if (preg_match('/"duration";s:\d+:"([^"]+)"/', $v, $durM)) {
                        $enclosureDuration = $durM[1];
                    }
                }
            }
        }

        return [
            'post_id' => $postId,
            'post_type' => $postType,
            'status' => $status,
            'title' => trim((string) $item->title) ?: ucwords(str_replace('-', ' ', $slug ?: 'Untitled')),
            'link' => trim((string) $item->link),
            'slug' => $slug,
            'date' => $date,
            'author' => trim((string) ($dc->creator ?? '')),
            'content' => (string) ($contentNs->encoded ?? ''),
            'excerpt' => (string) ($excerptNs->encoded ?? ''),
            'tags' => array_keys($tags),
            'attachment_url' => trim((string) ($wp->attachment_url ?? '')),
            'thumbnail_id' => $thumbnailId,
            'featured_image_url' => '',
            'enclosure_url' => $enclosureUrl,
            'enclosure_duration' => $enclosureDuration,
            'is_syndicated' => $isSyndicated,
        ];
    }
}
