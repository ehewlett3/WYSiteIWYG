<?php
declare(strict_types=1);

namespace WYSiteIWYG\PluginGallery;

defined('WYSITE_APP') || exit;

use InvalidArgumentException;
use RuntimeException;
use Throwable;
use WYSiteIWYG\Filesystem;
use WYSiteIWYG\HtmlDocument;
use WYSiteIWYG\HtmlSource;
use WYSiteIWYG\PageVisibility;
use WYSiteIWYG\Plugins\PluginContext;
use WYSiteIWYG\RegionSelector;
use WYSiteIWYG\Revisions;

/**
 * GAL-3: adopt the gallery of an existing page.
 *
 * preview() reads a page and reports exactly what apply() would do; it writes
 * nothing. apply() takes a revision snapshot, creates the gallery from the
 * container's images (media stays where it is), splices the container's outer
 * HTML to the embed placeholder and, for an unmanaged page, adds WYSITE:META
 * (exclude_template, visibility) and BEGIN/END block markers so the text stays
 * editable. Every other byte of the file is kept. undo() restores the page.
 *
 * All changes to the page are byte splices (never a re-serialisation).
 */
final class GalleryAdopter
{
    private const VOID = ['area', 'base', 'br', 'col', 'embed', 'hr', 'img', 'input', 'link', 'meta', 'param', 'source', 'track', 'wbr'];
    /** Elements that only wrap a gallery's images; anything else in the container would be lost. */
    private const STRUCTURAL = ['a', 'img', 'figure', 'figcaption', 'picture', 'source', 'div', 'span', 'ul', 'ol', 'li', 'br'];
    private const SCRIPT_TYPES = ['', 'text/javascript', 'application/javascript', 'module'];
    /** What the embed renders, for checking whether an existing script would also bind to it. */
    private const NEW_MARKUP = '<div class="wysite-embed" data-wysite-embed="gallery" data-embed-id="x"><div class="wysite-gallery wg-cols-3 wg-cols-md-2 wg-cols-sm-1 wg-gap-16" role="group" data-wg-viewer="1"><figure class="wysite-gallery__figure"><a class="wysite-gallery__item" href="x.jpg" data-wg-id="g_x"><img class="wysite-gallery__image" src="x.jpg" alt=""></a><figcaption class="wysite-gallery__caption"></figcaption></figure></div></div>';

    private GalleryService $service;

    public function __construct(private PluginContext $ctx)
    {
        $this->service = GalleryService::for($ctx);
    }

    public static function for(PluginContext $ctx): self
    {
        return new self($ctx);
    }

    // ------------------------------------------------------------ pages

    /** @return array<int, array{path:string, title:string, managed:bool}> HTML pages that could be adopted */
    public function candidatePages(): array
    {
        $root = rtrim(str_replace('\\', '/', $this->ctx->rootPath()), '/');
        $managed = [];
        foreach ($this->ctx->repository()->listPages() as $page) {
            $managed[(string) $page['path']] = true;
        }
        $found = [];
        $walk = static function (string $dir, string $relative) use (&$walk, &$found, $managed): void {
            foreach (@scandir($dir) ?: [] as $name) {
                if ($name === '.' || $name === '..' || $name[0] === '.' || count($found) >= 1000) {
                    continue;
                }
                $path = $dir . '/' . $name;
                $rel = $relative === '' ? $name : $relative . '/' . $name;
                if (is_dir($path)) {
                    if ($relative === '' && in_array($name, ['edit', 'node_modules', 'vendor'], true)) {
                        continue;
                    }
                    if (!is_link($path)) {
                        $walk($path, $rel);
                    }
                } elseif (preg_match('/\.html?$/i', $name) === 1) {
                    $head = (string) file_get_contents($path, false, null, 0, 8192);
                    $title = preg_match('#<title[^>]*>(.*?)</title>#is', $head, $m) === 1 ? trim(html_entity_decode(strip_tags($m[1]), ENT_QUOTES, 'UTF-8')) : '';
                    $found[] = ['path' => $rel, 'title' => $title !== '' ? $title : $rel, 'managed' => isset($managed[$rel])];
                }
            }
        };
        $walk($root, '');
        usort($found, static fn(array $a, array $b): int => strcmp($a['path'], $b['path']));

        return $found;
    }

    // ------------------------------------------------------------ preview / apply / undo

    /**
     * What adopting would do. Writes nothing.
     *
     * @param array{visibility?:string, gallery_title?:string} $options visibility: 'unlisted'|'public' (default: detected)
     * @return array<string, mixed>
     */
    public function preview(string $page, string $selector = '', array $options = []): array
    {
        return $this->plan($page, $selector, $options, '')['preview'];
    }

    /**
     * Adopt the gallery. Refuses (RuntimeException) when the preview has blockers.
     *
     * @param array{visibility?:string, gallery_title?:string, expect_sha1?:string} $options
     * @return array<string, mixed> the adoption record (id, page, gallery, snapshot, ...)
     */
    public function apply(string $page, string $selector = '', array $options = []): array
    {
        $first = $this->plan($page, $selector, $options, '');
        if ($first['preview']['blockers'] !== []) {
            throw new RuntimeException('Not adopted: ' . implode(' ', $first['preview']['blockers']));
        }
        $expect = (string) ($options['expect_sha1'] ?? '');
        if ($expect !== '' && $expect !== $first['sha1']) {
            throw new RuntimeException('The page changed since it was previewed. Preview it again.');
        }
        $id = $this->service->suggestId($first['preview']['gallery_title']);
        $plan = $this->plan($page, $selector, $options, $id);
        $abs = $plan['abs'];
        $original = $plan['original'];

        $snapshot = $this->revisions()->snapshot($abs);
        $adoptionId = 'a_' . bin2hex(random_bytes(5));
        $storage = $this->ctx->storage();
        $copy = $storage->dir() . '/adoptions/' . $adoptionId . '.original';
        Filesystem::ensureDirectory(dirname($copy));
        Filesystem::atomicWrite($copy, $original, 0600);

        $created = false;
        try {
            $this->service->create($first['preview']['gallery_title'], $plan['items'], ['id' => $id]);
            $created = true;
            Filesystem::withoutRevisions(static function () use ($abs, $plan): void {
                Filesystem::writeSitePage($abs, $plan['html']);
            });
            $written = (string) file_get_contents($abs);
            $rendered = substr_count($written, 'class="wysite-gallery__figure"');
            if ($rendered !== count($plan['items'])) {
                throw new RuntimeException('The page did not render all ' . count($plan['items']) . ' images (found ' . $rendered . ').');
            }
        } catch (Throwable $error) {
            Filesystem::withoutRevisions(static function () use ($abs, $original): void {
                Filesystem::writeSitePage($abs, $original);
            });
            if ($created) {
                try {
                    $this->service->delete($id);
                } catch (Throwable) {
                    // the page no longer embeds it; a leftover gallery file is harmless
                }
            }
            @unlink($copy);
            throw new RuntimeException('Not adopted, the page was left as it was: ' . $error->getMessage(), 0, $error);
        }

        $preview = $plan['preview'];
        $record = [
            'id' => $adoptionId,
            'page' => $preview['page'],
            'gallery' => $id,
            'snapshot' => $snapshot,
            'created' => gmdate('c'),
            'sha1_before' => $plan['sha1'],
            'sha1_after' => sha1($written),
            'items' => count($plan['items']),
            'visibility' => $preview['visibility']['chosen'],
            'meta_added' => $preview['meta'] !== null,
            'blocks_added' => array_column($preview['blocks'], 'name'),
            'scripts_removed' => array_column(array_filter($preview['scripts'], static fn(array $s): bool => $s['action'] === 'remove'), 'tag'),
            'removed_bytes' => $preview['stats']['removed_bytes'],
        ];
        $storage->writeJson('adoptions/' . $adoptionId, $record);
        $this->syncHeaders();

        return $record;
    }

    /** @return array<int, array<string, mixed>> adoptions that can still be undone, newest first */
    public function adoptions(): array
    {
        $out = [];
        foreach ($this->ctx->storage()->listJson('adoptions') as $name) {
            $record = $this->ctx->storage()->readJson('adoptions/' . $name);
            if (is_array($record) && isset($record['id'], $record['page'], $record['gallery'])) {
                $out[] = $record;
            }
        }
        usort($out, static fn(array $a, array $b): int => strcmp((string) $b['created'], (string) $a['created']));

        return $out;
    }

    /**
     * Put the page back as it was and delete the gallery. Refuses when the page
     * was edited since (that would discard the edits) unless $force.
     *
     * @return array<string, mixed> the undone record
     */
    public function undo(string $adoptionId, bool $force = false): array
    {
        if (preg_match('/^a_[0-9a-f]{10}$/', $adoptionId) !== 1) {
            throw new InvalidArgumentException('That is not an adoption id.');
        }
        $storage = $this->ctx->storage();
        $record = $storage->readJson('adoptions/' . $adoptionId);
        if (!is_array($record)) {
            throw new RuntimeException('That adoption is not on record.');
        }
        $abs = $this->resolvePage((string) $record['page']);
        $current = (string) file_get_contents($abs);
        if (!$force && sha1($current) !== $record['sha1_after']) {
            throw new RuntimeException('The page was edited after the gallery was adopted. Undoing would discard those edits.');
        }
        $copy = $storage->dir() . '/adoptions/' . $adoptionId . '.original';
        $original = is_file($copy) ? (string) file_get_contents($copy) : null;
        if ($original === null && is_string($record['snapshot'] ?? null)) {
            $original = $this->revisions()->read((string) $record['page'], (string) $record['snapshot']);
        }
        if ($original === null) {
            throw new RuntimeException('The original page is no longer available.');
        }
        Filesystem::writeSitePage($abs, $original); // the adopted version stays in history
        $gallery = (string) $record['gallery'];
        if ($this->service->exists($gallery)) {
            $this->service->delete($gallery);
        }
        $storage->deleteJson('adoptions/' . $adoptionId);
        @unlink($copy);
        $this->syncHeaders();

        return $record;
    }

    // ------------------------------------------------------------ planning

    /**
     * @param string $galleryId '' while only previewing
     * @return array{preview:array<string,mixed>, html:string, original:string, abs:string, sha1:string, items:array<int,array<string,mixed>>}
     */
    private function plan(string $page, string $selector, array $options, string $galleryId): array
    {
        $abs = $this->resolvePage($page);
        $page = substr($abs, strlen(rtrim($this->ctx->rootPath(), '/')) + 1);
        $original = (string) file_get_contents($abs);
        $dom = HtmlDocument::parse($original);
        $tokens = HtmlSource::tokens($original);
        $blockers = [];
        $warnings = [];

        $container = $this->findContainer($dom, trim($selector));
        $range = $this->locate($container, $dom, $tokens);
        if ($range === null || $range['close_start'] === null) {
            throw new RuntimeException('The gallery container could not be located byte for byte in the page source (unusual markup). Nothing was changed.');
        }
        $outer = substr($original, $range['start'], $range['end'] - $range['start']);
        if (substr_count($outer, '<img') !== $container->getElementsByTagName('img')->length) {
            throw new RuntimeException('The container markup does not match the parsed page (unusual markup). Nothing was changed.');
        }

        // ---- items
        $dir = dirname($page) === '.' ? '' : dirname($page);
        $extracted = $this->extractItems($container, $dir, $blockers, $warnings);
        $items = $extracted['items'];
        $missing = $extracted['missing'];
        if ($items === []) {
            $blockers[] = 'The container holds no images.';
        }
        if (count($items) > Gallery::MAX_ITEMS) {
            $blockers[] = 'A gallery holds at most ' . Gallery::MAX_ITEMS . ' images; the container has ' . count($items) . '.';
        }
        if ($missing !== []) {
            $blockers[] = count($missing) . ' referenced file(s) are missing from the site, so the gallery would show broken images.';
        }
        foreach ($this->lostContent($container, $extracted['captionNodes']) as $loss) {
            $blockers[] = $loss;
        }

        // ---- title, visibility
        $pageTitle = $this->titleOf($original, $page);
        $galleryTitle = trim((string) ($options['gallery_title'] ?? '')) !== '' ? trim((string) $options['gallery_title']) : $pageTitle;
        $detected = $this->detectNoindex($original, $dir);
        $requested = strtolower(trim((string) ($options['visibility'] ?? '')));
        $chosen = in_array($requested, ['unlisted', 'public'], true) ? $requested : ($detected !== '' ? 'unlisted' : 'public');
        if ($detected !== '' && $chosen === 'public') {
            $warnings[] = 'The page asks search engines not to index it (' . $detected . ') but will be listed publicly as you chose.';
        }

        // ---- edits (byte splices)
        $edits = [];
        $embed = $galleryId === ''
            ? '<div class="wysite-embed" data-wysite-embed="gallery" data-embed-id="(new gallery)"></div>'
            : GalleryService::embedMarkup($galleryId);
        $edits[] = ['start' => $range['start'], 'length' => $range['end'] - $range['start'], 'text' => $embed];

        $hasMeta = preg_match('/<!--\s*WYSITE:META/i', $original) === 1;
        $hasBlocks = preg_match('/<!--\s*WYSITE:BEGIN/i', $original) === 1;
        $metaComment = null;
        if (!$hasMeta) {
            if (preg_match('/<head\b[^>]*>/i', $original, $head, PREG_OFFSET_CAPTURE) !== 1) {
                $blockers[] = 'The page has no <head>, so it cannot be made a managed page without changing it.';
            } else {
                $metaComment = '<!-- WYSITE:META title="' . htmlspecialchars($pageTitle, ENT_QUOTES, 'UTF-8') . '" exclude_template="1"'
                    . ($chosen === 'unlisted' ? ' visibility="unlisted"' : '') . ' -->';
                $edits[] = ['start' => $head[0][1] + strlen($head[0][0]), 'length' => 0, 'text' => "\n  " . $metaComment];
            }
        } elseif (preg_match('/<!--\s*WYSITE:META([^>]*?)-->/is', $original, $m) === 1 && !str_contains($m[1], 'exclude_template="1"')) {
            $warnings[] = 'The page already has WYSITE:META without exclude_template="1", so a theme rebuild would re-template it. It was left as it is.';
        }

        $blocks = [];
        if (!$hasBlocks) {
            foreach ($this->regions($dom, $container, $tokens) as $region) {
                $edits[] = ['start' => $region['open_end'], 'length' => 0, 'text' => '<!-- WYSITE:BEGIN name="' . $region['name'] . '" type="page" label="' . $region['label'] . '" -->'];
                $edits[] = ['start' => $region['close_start'], 'length' => 0, 'text' => '<!-- WYSITE:END name="' . $region['name'] . '" -->'];
                $blocks[] = ['name' => $region['name'], 'label' => $region['label'], 'around' => $region['around']];
            }
            if ($blocks === []) {
                $edits[] = ['start' => $range['start'], 'length' => 0, 'text' => '<!-- WYSITE:BEGIN name="page-content" type="page" label="Page content" -->'];
                $edits[] = ['start' => $range['end'], 'length' => 0, 'text' => '<!-- WYSITE:END name="page-content" -->'];
                $blocks[] = ['name' => 'page-content', 'label' => 'Page content', 'around' => 'the gallery embed'];
            }
        }

        // ---- scripts
        $scripts = $this->scripts($dom, $tokens, $original, $container, $dir);
        foreach ($scripts as $script) {
            if ($script['action'] === 'remove') {
                $edits[] = ['start' => $script['start'], 'length' => $script['end'] - $script['start'], 'text' => ''];
            } else {
                $warnings[] = 'Script ' . $script['tag'] . ': ' . $script['reason'] . '.';
            }
        }

        // Last to first; at one offset the longer edit goes first so inserts land before a replacement.
        usort($edits, static fn(array $a, array $b): int => [$b['start'], $b['length']] <=> [$a['start'], $a['length']]);
        $html = $original;
        foreach ($edits as $edit) {
            $html = substr_replace($html, $edit['text'], $edit['start'], $edit['length']);
        }
        if (PageVisibility::applyRobots($html) !== $html) {
            $warnings[] = 'The robots meta tag will be replaced by "noindex, nofollow" (the page is unlisted).';
        }

        $shownScripts = array_map(static fn(array $s): array => array_diff_key($s, ['start' => 1, 'end' => 1]), $scripts);
        $changes = ['Replace the gallery ' . $this->describe($container) . ' (' . strlen($outer) . ' bytes, ' . count($items) . ' images) with a managed gallery embed.'];
        $changes[] = $metaComment !== null
            ? 'Add ' . $metaComment . ' inside <head>; exclude_template keeps the page looking as it does now.'
            : 'Keep the existing page metadata.';
        foreach ($blocks as $block) {
            $changes[] = 'Add the editable block "' . $block['name'] . '" around ' . $block['around'] . '.';
        }
        foreach ($shownScripts as $script) {
            if ($script['action'] === 'remove') {
                $changes[] = 'Remove the script tag ' . $script['tag'] . ': ' . $script['reason'] . '.';
            }
        }
        $changes[] = 'The server then fills the embed and adds the gallery stylesheet and script to <head>. Nothing else in the file changes.';

        $preview = [
            'page' => $page,
            'managed' => $hasBlocks,
            'container' => ['tag' => strtolower($container->tagName), 'description' => $this->describe($container), 'offset' => $range['start'], 'bytes' => $range['end'] - $range['start'], 'selector' => trim($selector) === '' ? 'automatic' : trim($selector)],
            'count' => count($items),
            'thumbs' => array_map(fn(array $item): array => ['src' => $item['src'], 'alt' => $item['alt'], 'url' => $this->ctx->siteBaseUrl() . implode('/', array_map('rawurlencode', explode('/', $item['src'])))], array_slice($items, 0, 8)),
            'missing' => $missing,
            'blockers' => array_values(array_unique($blockers)),
            'warnings' => array_values(array_unique($warnings)),
            'gallery_title' => $galleryTitle,
            'visibility' => ['detected' => $detected, 'chosen' => $chosen, 'choice' => !$hasMeta],
            'meta' => $metaComment,
            'blocks' => $blocks,
            'scripts' => $shownScripts,
            'changes' => $changes,
            'stats' => ['removed_bytes' => strlen($outer), 'embed_bytes' => strlen($embed), 'file_bytes' => strlen($original), 'new_bytes' => strlen($html)],
            'sha1' => sha1($original),
        ];
        $preview['can_apply'] = $preview['blockers'] === [];

        return ['preview' => $preview, 'html' => $html, 'original' => $original, 'abs' => $abs, 'sha1' => sha1($original), 'items' => $items];
    }

    // ------------------------------------------------------------ container

    private function findContainer(\DOMDocument $dom, string $selector): \DOMElement
    {
        if ($selector !== '') {
            try {
                $found = RegionSelector::match($selector, $dom);
            } catch (Throwable $error) {
                throw new InvalidArgumentException('That selector is not supported (' . $error->getMessage() . '). Use tags, #id, .class, [attr] and > or space.');
            }
            if ($found === []) {
                throw new InvalidArgumentException('Nothing on the page matches "' . $selector . '".');
            }
            if ($found[0]->getElementsByTagName('img')->length === 0) {
                throw new InvalidArgumentException('The element matching "' . $selector . '" holds no images.');
            }

            return $found[0];
        }

        $best = null;
        $bestScore = 0;
        foreach ($dom->getElementsByTagName('*') as $element) {
            if (in_array(strtolower($element->tagName), ['html', 'head', 'script', 'style', 'picture', 'a', 'figure'], true)) {
                continue;
            }
            $score = 0;
            foreach ($element->childNodes as $child) {
                if (!$child instanceof \DOMElement) {
                    continue;
                }
                $childTag = strtolower($child->tagName);
                if ($childTag === 'img' || (in_array($childTag, ['a', 'figure', 'li', 'picture', 'div'], true) && $child->getElementsByTagName('img')->length === 1)) {
                    $score++;
                }
            }
            if ($score > $bestScore) {
                $best = $element;
                $bestScore = $score;
            }
        }
        if ($best === null || $bestScore < 2) {
            throw new InvalidArgumentException('No gallery was found automatically. Enter a selector such as .gallery or #artwork.');
        }

        return $best;
    }

    /**
     * @param string[] $blockers
     * @param string[] $warnings
     * @return array{items:array<int,array<string,mixed>>, missing:string[], captionNodes:\DOMNode[]}
     */
    private function extractItems(\DOMElement $container, string $dir, array &$blockers, array &$warnings): array
    {
        $root = $this->ctx->rootPath();
        $items = [];
        $missing = [];
        $captionNodes = [];
        $external = 0;
        $badLinks = 0;
        $trimmed = 0;
        $check = static function (string $path) use ($root, &$missing): void {
            if (!is_file($root . '/' . $path) && !in_array($path, $missing, true)) {
                $missing[] = $path;
            }
        };

        foreach ($container->getElementsByTagName('img') as $img) {
            $raw = trim($img->getAttribute('src'));
            if ($raw === '' || str_starts_with(strtolower($raw), 'data:')) {
                $raw = trim($img->getAttribute('data-src') ?: $img->getAttribute('data-lazy-src'));
            }
            $src = $this->resolveRef($dir, $raw);
            if ($src === null) {
                $external++;
                continue;
            }
            $check($src);

            $variants = [];
            foreach ($this->parseSrcset($img->getAttribute('srcset')) as $candidate) {
                $path = $this->resolveRef($dir, $candidate['url']);
                if ($path === null) {
                    $external++;
                    continue;
                }
                if ($candidate['width'] > 0 && !isset($variants[$path])) {
                    $variants[$path] = ['src' => $path, 'width' => $candidate['width']];
                    $check($path);
                }
            }
            $variants = array_values($variants);
            if (count($variants) > Gallery::MAX_VARIANTS) {
                $trimmed++;
                $variants = array_slice($variants, 0, Gallery::MAX_VARIANTS);
            }

            $large = '';
            $link = $img->parentNode;
            while ($link instanceof \DOMElement && $link !== $container && strtolower($link->tagName) !== 'a') {
                $link = $link->parentNode;
            }
            if ($link instanceof \DOMElement && $link !== $container && trim($link->getAttribute('href')) !== '') {
                $target = $this->resolveRef($dir, trim($link->getAttribute('href')));
                if ($target === null) {
                    $badLinks++;
                } else {
                    $check($target);
                    $large = $target === $src ? '' : $target;
                }
            }

            $caption = '';
            for ($node = $img->parentNode; $node instanceof \DOMElement && $node !== $container; $node = $node->parentNode) {
                if (strtolower($node->tagName) === 'figure') {
                    foreach ($node->getElementsByTagName('figcaption') as $figcaption) {
                        $caption = trim((string) preg_replace('/\s+/', ' ', $figcaption->textContent));
                        $captionNodes[] = $figcaption;
                    }
                    break;
                }
            }

            $item = ['id' => Gallery::newItemId(), 'src' => $src, 'variants' => $variants, 'large' => $large, 'alt' => $img->getAttribute('alt'), 'caption' => $caption];
            foreach (['width', 'height'] as $key) {
                if (ctype_digit($img->getAttribute($key)) && (int) $img->getAttribute($key) > 0) {
                    $item[$key] = (int) $img->getAttribute($key);
                }
            }
            $items[] = $item;
        }

        if ($external > 0) {
            $blockers[] = $external . ' image reference(s) point outside this site or are not local image files; they cannot become gallery items.';
        }
        if ($badLinks > 0) {
            $warnings[] = $badLinks . ' image link(s) do not point to a local image file; those images open themselves in the viewer.';
        }
        if ($trimmed > 0) {
            $warnings[] = $trimmed . ' image(s) list more than ' . Gallery::MAX_VARIANTS . ' responsive sizes; only the first ' . Gallery::MAX_VARIANTS . ' are kept.';
        }

        return ['items' => $items, 'missing' => $missing, 'captionNodes' => $captionNodes];
    }

    /**
     * @param \DOMNode[] $captionNodes
     * @return string[] reasons the container holds more than its images (replacing it would drop content)
     */
    private function lostContent(\DOMElement $container, array $captionNodes): array
    {
        $text = [];
        $others = [];
        $walk = static function (\DOMNode $node) use (&$walk, &$text, &$others, $captionNodes): void {
            foreach ($node->childNodes as $child) {
                if ($child instanceof \DOMElement) {
                    $tag = strtolower($child->tagName);
                    if (!in_array($tag, self::STRUCTURAL, true)) {
                        $others[$tag] = ($others[$tag] ?? 0) + 1;
                    }
                    if (!in_array($child, $captionNodes, true)) {
                        $walk($child);
                    }
                } elseif ($child instanceof \DOMText && trim($child->textContent) !== '') {
                    $text[] = trim((string) preg_replace('/\s+/', ' ', $child->textContent));
                }
            }
        };
        $walk($container);
        $problems = [];
        if ($text !== []) {
            $problems[] = 'The container holds text besides image captions, which the gallery would drop (for example "' . mb_substr($text[0], 0, 60) . '"). Choose a narrower selector.';
        }
        if ($others !== []) {
            $list = [];
            foreach ($others as $tag => $count) {
                $list[] = '<' . $tag . '> x' . $count;
            }
            $problems[] = 'The container holds other elements the gallery would drop: ' . implode(', ', $list) . '. Choose a narrower selector.';
        }

        return $problems;
    }

    // ------------------------------------------------------------ managed regions

    /** @return array<int, array{name:string, label:string, around:string, open_end:int, close_start:int}> */
    private function regions(\DOMDocument $dom, \DOMElement $container, array $tokens): array
    {
        $main = null;
        for ($node = $container->parentNode; $node instanceof \DOMElement; $node = $node->parentNode) {
            $tag = strtolower($node->tagName);
            if (in_array($tag, ['html', 'body', 'head'], true)) {
                break;
            }
            if (in_array($tag, ['main', 'article'], true) || strtolower($node->getAttribute('role')) === 'main') {
                $main = $node;
                break;
            }
        }
        if ($main === null) {
            $parent = $container->parentNode;
            if ($parent instanceof \DOMElement && !in_array(strtolower($parent->tagName), ['html', 'body'], true)) {
                $main = $parent;
            }
        }

        // The text around the first heading outside the main region: the element that holds the h1.
        $intro = null;
        foreach ($dom->getElementsByTagName('h1') as $h1) {
            if (HtmlDocument::contains($container, $h1) || ($main !== null && HtmlDocument::contains($main, $h1))) {
                continue;
            }
            $parent = $h1->parentNode;
            if ($parent instanceof \DOMElement && !in_array(strtolower($parent->tagName), ['html', 'body', 'head'], true)
                && !HtmlDocument::contains($parent, $container) && ($main === null || !HtmlDocument::contains($parent, $main))) {
                $intro = $parent;
            }
            break;
        }

        $regions = [];
        $number = 1;
        foreach ([[$intro, 'Introduction', 'the introduction text'], [$main, 'Main content', 'the main content with the gallery']] as [$element, $label, $around]) {
            if (!$element instanceof \DOMElement) {
                continue;
            }
            $range = $this->locate($element, $dom, $tokens);
            if ($range === null || $range['close_start'] === null) {
                continue;
            }
            $regions[] = [
                'name' => $number === 1 ? 'page-content' : 'page-content-' . $number,
                'label' => $label,
                'around' => $around . ' (inside ' . $this->describe($element) . ')',
                'open_end' => $range['open_end'],
                'close_start' => $range['close_start'],
            ];
            $number++;
        }

        return $regions;
    }

    // ------------------------------------------------------------ scripts

    /**
     * Existing scripts that also bind to the gallery. One that only drives the
     * gallery (and its viewer dialog) is removed; one that also touches other
     * parts of the page is kept and reported.
     *
     * @return array<int, array{tag:string, action:string, reason:string, selectors:string[], start:int, end:int}>
     */
    private function scripts(\DOMDocument $dom, array $tokens, string $html, \DOMElement $container, string $dir): array
    {
        $fresh = HtmlDocument::parse(self::NEW_MARKUP);
        $report = [];
        foreach ($dom->getElementsByTagName('script') as $script) {
            if (!in_array(strtolower(trim($script->getAttribute('type'))), self::SCRIPT_TYPES, true)) {
                continue;
            }
            $range = $this->locate($script, $dom, $tokens);
            if ($range === null || $range['close_start'] === null) {
                continue;
            }
            $code = $script->textContent;
            $src = trim($script->getAttribute('src'));
            if ($src !== '') {
                $file = $this->localFile($dir, $src);
                if ($file === null) {
                    continue; // not a file of this site: nothing to inspect
                }
                $code = (string) file_get_contents($file);
            }

            $oldHits = [];
            $freshHits = [];
            $others = [];
            foreach ($this->selectorsIn($code) as $selector) {
                foreach ($this->alternatives($selector) as $alternative) {
                    try {
                        $inOld = RegionSelector::match($alternative, $dom);
                        $inNew = RegionSelector::match($alternative, $fresh);
                    } catch (Throwable) {
                        continue; // a selector this checker cannot evaluate
                    }
                    if ($inNew !== []) {
                        $freshHits[] = $alternative;
                    }
                    foreach ($inOld as $element) {
                        if ($element === $container || HtmlDocument::contains($container, $element)) {
                            $oldHits[] = $alternative;
                        } elseif (!$this->insideDialog($element)) {
                            $others[] = $alternative;
                        }
                    }
                }
            }
            if ($oldHits === [] && $freshHits === []) {
                continue;
            }
            $bound = array_values(array_unique(array_merge($oldHits, $freshHits)));
            $others = array_values(array_unique(array_diff($others, $oldHits)));
            $start = $range['start'];
            $end = $range['end'];
            // Take the line break after a script that sits on a line of its own.
            if (($start === 0 || $html[$start - 1] === "\n") && ($html[$end] ?? '') === "\n") {
                $end++;
            }
            $tag = substr($html, $range['start'], $range['open_end'] - $range['start']) . '</script>';
            $list = implode(', ', array_slice($bound, 0, 5));
            $report[] = $others === []
                ? ['tag' => $tag, 'action' => 'remove', 'reason' => 'it binds the old gallery markup (' . $list . '), which the managed gallery and its viewer replace', 'selectors' => $bound, 'start' => $start, 'end' => $end]
                : ['tag' => $tag, 'action' => 'keep', 'reason' => 'it binds the gallery (' . $list . ') but also other parts of the page (' . implode(', ', array_slice($others, 0, 5)) . '); it was kept, so review it by hand', 'selectors' => $bound, 'start' => $start, 'end' => $end];
        }

        return $report;
    }

    private function insideDialog(\DOMElement $element): bool
    {
        for ($node = $element; $node instanceof \DOMElement; $node = $node->parentNode) {
            if (strtolower($node->tagName) === 'dialog') {
                return true;
            }
        }

        return false;
    }

    /** @return string[] selector literals a script hands to querySelector, closest, jQuery, getElementById ... */
    private function selectorsIn(string $code): array
    {
        $found = [];
        if (preg_match_all('/\b(?:querySelectorAll|querySelector|closest|matches)\(\s*([\'"`])((?:\\\\.|(?!\1).)*)\1/s', $code, $m)) {
            array_push($found, ...$m[2]);
        }
        if (preg_match_all('/\$\(\s*([\'"])((?:\\\\.|(?!\1).)*)\1/s', $code, $m)) {
            array_push($found, ...$m[2]);
        }
        if (preg_match_all('/getElementById\(\s*([\'"])([^\'"]+)\1/', $code, $m)) {
            foreach ($m[2] as $id) {
                $found[] = '#' . $id;
            }
        }
        if (preg_match_all('/getElementsByClassName\(\s*([\'"])([^\'"]+)\1/', $code, $m)) {
            foreach ($m[2] as $class) {
                $found[] = '.' . implode('.', preg_split('/\s+/', trim($class)) ?: []);
            }
        }
        if (preg_match_all('/getElementsByTagName\(\s*([\'"])([^\'"]+)\1/', $code, $m)) {
            array_push($found, ...$m[2]);
        }

        return array_values(array_unique(array_filter(array_map('trim', $found), static fn(string $s): bool => $s !== '' && !str_contains($s, '${'))));
    }

    /** @return string[] */
    private function alternatives(string $selector): array
    {
        return array_values(array_filter(array_map('trim', preg_split('/,(?![^\[]*\])/', $selector) ?: [])));
    }

    /** Absolute path of a script file of this site, or null (external, outside the root, missing). */
    private function localFile(string $dir, string $src): ?string
    {
        $src = (string) preg_replace('/[?#].*$/s', '', trim($src));
        if ($src === '' || preg_match('#^[a-z][a-z0-9+.-]*:|^//#i', $src) === 1) {
            return null;
        }
        $segments = $src[0] === '/' ? [] : ($dir === '' ? [] : explode('/', $dir));
        foreach (explode('/', rawurldecode($src)) as $segment) {
            if ($segment === '' || $segment === '.') {
                continue;
            }
            if ($segment === '..') {
                if ($segments === []) {
                    return null;
                }
                array_pop($segments);
                continue;
            }
            $segments[] = $segment;
        }
        $file = rtrim($this->ctx->rootPath(), '/') . '/' . implode('/', $segments);

        return is_file($file) ? $file : null;
    }

    // ------------------------------------------------------------ source mapping

    /**
     * Byte positions of an element in the source, found by its position among
     * same-named elements; null when the parsed page and the source disagree.
     *
     * @return array{start:int, open_end:int, close_start:?int, end:int}|null
     */
    private function locate(\DOMElement $element, \DOMDocument $dom, array $tokens): ?array
    {
        $tag = strtolower($element->tagName);
        $ordinal = null;
        $count = 0;
        foreach ($dom->getElementsByTagName($tag) as $index => $candidate) {
            if ($candidate->isSameNode($element)) {
                $ordinal = $index;
            }
            $count++;
        }
        $starts = [];
        foreach ($tokens as $index => $token) {
            if ($token['type'] === 'start' && $token['name'] === $tag) {
                $starts[] = $index;
            }
        }
        if ($ordinal === null || count($starts) !== $count) {
            return null;
        }
        $open = $tokens[$starts[$ordinal]];
        if ($open['selfClosing'] || in_array($tag, self::VOID, true)) {
            return ['start' => $open['start'], 'open_end' => $open['end'], 'close_start' => null, 'end' => $open['end']];
        }
        $depth = 0;
        for ($i = $starts[$ordinal] + 1, $n = count($tokens); $i < $n; $i++) {
            $token = $tokens[$i];
            if ($token['name'] !== $tag) {
                continue;
            }
            if ($token['type'] === 'start' && !$token['selfClosing']) {
                $depth++;
            } elseif ($token['type'] === 'end') {
                if ($depth === 0) {
                    return ['start' => $open['start'], 'open_end' => $open['end'], 'close_start' => $token['start'], 'end' => $token['end']];
                }
                $depth--;
            }
        }

        return null;
    }

    // ------------------------------------------------------------ small helpers

    /** @return array<int, array{url:string, width:int}> */
    private function parseSrcset(string $srcset): array
    {
        $out = [];
        foreach (preg_split('/,\s+|,(?=\S+\s+\d+[wx]\b)/', trim($srcset)) ?: [] as $entry) {
            $parts = preg_split('/\s+/', trim($entry)) ?: [];
            if ($parts === [] || $parts[0] === '') {
                continue;
            }
            $out[] = ['url' => $parts[0], 'width' => preg_match('/^(\d+)w$/', $parts[1] ?? '', $m) === 1 ? (int) $m[1] : 0];
        }

        return $out;
    }

    /** Site-relative path of a reference found on a page in $dir, or null when it is not a local image path. */
    private function resolveRef(string $dir, string $ref): ?string
    {
        $ref = (string) preg_replace('/[?#].*$/s', '', trim($ref));
        if ($ref === '' || preg_match('#^[a-z][a-z0-9+.-]*:|^//#i', $ref) === 1) {
            return null;
        }
        $ref = rawurldecode($ref);
        if ($ref[0] === '/') {
            $base = '/' . trim($this->ctx->siteBaseUrl(), '/');
            $ref = $base !== '/' && str_starts_with($ref, $base . '/') ? substr($ref, strlen($base) + 1) : ltrim($ref, '/');
            $dir = '';
        }
        $segments = $dir === '' ? [] : explode('/', $dir);
        foreach (explode('/', $ref) as $segment) {
            if ($segment === '' || $segment === '.') {
                continue;
            }
            if ($segment === '..') {
                if ($segments === []) {
                    return null;
                }
                array_pop($segments);
                continue;
            }
            $segments[] = $segment;
        }
        $path = implode('/', $segments);

        return Gallery::validPath($path) ? $path : null;
    }

    private function titleOf(string $html, string $page): string
    {
        foreach (['title', 'h1'] as $tag) {
            if (preg_match('#<' . $tag . '\b[^>]*>(.*?)</' . $tag . '>#is', $html, $m) === 1) {
                $title = trim((string) preg_replace('/\s+/', ' ', html_entity_decode(strip_tags($m[1]), ENT_QUOTES, 'UTF-8')));
                if ($title !== '') {
                    return mb_substr($title, 0, 200);
                }
            }
        }
        $name = preg_match('/^index\.html?$/i', basename($page)) === 1 && dirname($page) !== '.' ? basename(dirname($page)) : (string) preg_replace('/\.html?$/i', '', basename($page));

        return ucfirst(str_replace(['-', '_'], ' ', $name));
    }

    /** @return string '' or where the page already asks not to be indexed */
    private function detectNoindex(string $html, string $dir): string
    {
        if (preg_match_all('#<meta\b[^>]*>#i', $html, $metas)) {
            foreach ($metas[0] as $meta) {
                if (preg_match('/\bname\s*=\s*["\']robots["\']/i', $meta) === 1 && preg_match('/content\s*=\s*["\'][^"\']*noindex/i', $meta) === 1) {
                    return 'robots meta tag';
                }
            }
        }
        $root = rtrim($this->ctx->rootPath(), '/');
        for ($folder = $dir; ; $folder = dirname($folder) === '.' ? '' : dirname($folder)) {
            $file = $root . ($folder === '' ? '' : '/' . $folder) . '/.htaccess';
            if (is_file($file) && preg_match('/^\s*Header\b[^\n]*X-Robots-Tag[^\n]*noindex/mi', (string) file_get_contents($file)) === 1) {
                return 'X-Robots-Tag header in ' . ($folder === '' ? '' : $folder . '/') . '.htaccess';
            }
            if ($folder === '') {
                break;
            }
        }

        return '';
    }

    private function describe(\DOMElement $element): string
    {
        $text = '<' . strtolower($element->tagName);
        foreach (['id', 'class'] as $attribute) {
            if ($element->getAttribute($attribute) !== '') {
                $text .= ' ' . $attribute . '="' . mb_substr($element->getAttribute($attribute), 0, 60) . '"';
            }
        }

        return $text . '>';
    }

    private function resolvePage(string $page): string
    {
        $page = trim(str_replace('\\', '/', $page), '/');
        if ($page === '' || preg_match('/\.html?$/i', $page) !== 1 || preg_match('#(^|/)\.#', $page) === 1 || preg_match('#^edit(/|$)#i', $page) === 1) {
            throw new InvalidArgumentException('Choose an HTML page of the site.');
        }
        $abs = rtrim($this->ctx->rootPath(), '/') . '/' . $page;
        if (!is_file($abs)) {
            throw new InvalidArgumentException('That page does not exist.');
        }
        $real = realpath($abs);
        $root = realpath($this->ctx->rootPath());
        if ($real === false || $root === false || !str_starts_with($real, $root . DIRECTORY_SEPARATOR)) {
            throw new InvalidArgumentException('Choose an HTML page of the site.');
        }

        return $abs;
    }

    private function revisions(): Revisions
    {
        $revisions = $this->ctx->app('revisions');
        if ($revisions instanceof Revisions) {
            return $revisions;
        }

        return new Revisions($this->ctx->rootPath(), (string) $this->ctx->app('editPath') . '/storage/revisions');
    }

    private function syncHeaders(): void
    {
        try {
            $this->ctx->generator()->syncVisibilityHeaders();
        } catch (Throwable $error) {
            error_log('WYSiteIWYG: gallery adoption could not refresh the unlisted header block: ' . $error->getMessage());
        }
    }
}
