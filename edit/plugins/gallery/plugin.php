<?php
declare(strict_types=1);

defined('WYSITE_APP') || exit;

use WYSite\Html\UrlLocalizer;
use WYSite\Http\Flash;
use WYSite\Http\Request;
use WYSite\Http\Response;
use WYSite\Plugins\PluginContext;
use WYSite\Plugins\Registrar;
use function WYSite\h;

/**
 * Zero-Database Masonry Gallery Plugin.
 * Stores galleries in edit/storage/plugins/gallery/galleries/<id>.json.
 */
return static function (Registrar $r): void {
    $loadAll = static function (PluginContext $ctx): array {
        $dir = $ctx->dataDir() . '/galleries';
        if (!is_dir($dir)) {
            return [];
        }
        $list = [];
        foreach (glob($dir . '/*.json') ?: [] as $f) {
            $g = $ctx->jsonStore()->read($f, []);
            if (!empty($g['id'])) {
                $list[(string) $g['id']] = $g;
            }
        }
        ksort($list);
        return $list;
    };

    $generateVariants = static function (string $relSrc, PluginContext $ctx): array {
        if (!function_exists('imagecreatefromjpeg') || !function_exists('imagescale')) {
            return [];
        }
        $root = $ctx->app()->rootPath();
        $abs = $root . '/' . ltrim($relSrc, '/');
        if (!is_file($abs)) {
            return [];
        }
        $info = @getimagesize($abs);
        if (!is_array($info) || empty($info[0]) || empty($info[1])) {
            return [];
        }
        [$origW, $origH] = [(int) $info[0], (int) $info[1]];
        $ext = strtolower(pathinfo($abs, PATHINFO_EXTENSION));
        if (!in_array($ext, ['jpg', 'jpeg', 'png', 'webp'], true)) {
            return [];
        }

        $variants = [];
        $baseNoExt = preg_replace('/\.[^.]+$/', '', ltrim($relSrc, '/')) ?? ltrim($relSrc, '/');
        foreach ([480, 960] as $targetW) {
            if ($origW <= $targetW) {
                continue;
            }
            $varRel = $baseNoExt . '-' . $targetW . 'w.' . ($ext === 'jpeg' ? 'jpg' : $ext);
            $varAbs = $root . '/' . $varRel;
            if (!is_file($varAbs)) {
                $srcImg = match ($ext) {
                    'jpg', 'jpeg' => @imagecreatefromjpeg($abs),
                    'png' => @imagecreatefrompng($abs),
                    'webp' => function_exists('imagecreatefromwebp') ? @imagecreatefromwebp($abs) : false,
                    default => false,
                };
                if ($srcImg !== false) {
                    $scaled = @imagescale($srcImg, $targetW);
                    if ($scaled !== false) {
                        if ($ext === 'png') {
                            @imagepng($scaled, $varAbs, 6);
                        } elseif ($ext === 'webp' && function_exists('imagewebp')) {
                            @imagewebp($scaled, $varAbs, 82);
                        } else {
                            @imagejpeg($scaled, $varAbs, 84);
                        }
                        @imagedestroy($scaled);
                    }
                    @imagedestroy($srcImg);
                }
            }
            if (is_file($varAbs)) {
                $variants[] = ['src' => $varRel, 'width' => $targetW];
            }
        }
        return $variants;
    };

    // Register ProseMirror embed: <div class="wysite-embed" data-wysite-embed="gallery" data-embed-id="...">
    $r->embed('gallery', static function (array $attrs, string $pageRelPath, PluginContext $ctx) use ($loadAll): array {
        $id = preg_replace('/[^a-z0-9-]+/', '', strtolower((string) ($attrs['data-embed-id'] ?? ''))) ?? '';
        $all = $loadAll($ctx);
        $gallery = $all[$id] ?? null;
        if (!is_array($gallery)) {
            return ['html' => '<p class="wg-empty">Gallery not found.</p>', 'css' => ['gallery.css'], 'js' => []];
        }

        $prefix = UrlLocalizer::relativePrefix($pageRelPath, 'folder');
        $pre = $prefix === './' ? '' : $prefix;
        $colsD = max(1, min(6, (int) ($gallery['columns_desktop'] ?? 3)));
        $colsT = max(1, min(4, (int) ($gallery['columns_tablet'] ?? 2)));
        $colsM = max(1, min(2, (int) ($gallery['columns_mobile'] ?? 1)));
        $viewer = !empty($gallery['viewer_enabled']);

        $itemsHtml = [];
        foreach ((array) ($gallery['items'] ?? []) as $item) {
            if (!is_array($item) || empty($item['src'])) {
                continue;
            }
            $origSrc = ltrim((string) $item['src'], '/');
            $largeHref = $pre . ltrim((string) ($item['large'] ?? $origSrc), '/');
            $variants = is_array($item['variants'] ?? null) ? $item['variants'] : [];
            $thumbSrc = $pre . ($variants !== [] ? ltrim((string) $variants[0]['src'], '/') : $origSrc);
            $srcsetParts = [];
            foreach ($variants as $v) {
                if (!empty($v['src']) && !empty($v['width'])) {
                    $srcsetParts[] = $pre . ltrim((string) $v['src'], '/') . ' ' . (int) $v['width'] . 'w';
                }
            }
            if ($srcsetParts !== []) {
                $srcsetParts[] = $pre . $origSrc . ' 1600w';
            }
            $alt = (string) ($item['alt'] ?? '');
            $caption = trim((string) ($item['caption'] ?? ''));

            $fig = '<figure class="wg-item">'
                . '<a class="wg-link" href="' . h($largeHref) . '"' . ($caption !== '' ? ' data-caption="' . h($caption) . '"' : '') . '>'
                . '<img src="' . h($thumbSrc) . '"'
                . ($srcsetParts !== [] ? ' srcset="' . h(implode(', ', $srcsetParts)) . '" sizes="(max-width:640px) 100vw, 33vw"' : '')
                . ' alt="' . h($alt) . '" loading="lazy" decoding="async">'
                . '</a>'
                . ($caption !== '' ? '<figcaption class="wg-caption">' . h($caption) . '</figcaption>' : '')
                . '</figure>';
            $itemsHtml[] = $fig;
        }

        $html = '<div class="wysite-gallery wg-cols-' . $colsD . ' wg-md-' . $colsT . ' wg-sm-' . $colsM . '"'
            . ($viewer ? ' data-wg-viewer="1"' : '') . '>'
            . implode("\n", $itemsHtml)
            . '</div>';

        return [
            'html' => $html,
            'css' => ['gallery.css'],
            'js' => $viewer ? ['gallery.js'] : [],
        ];
    }, [
        'label' => 'Masonry Gallery',
        'insertable' => true,
        'editPage' => 'manage',
        'listItems' => static function (PluginContext $ctx) use ($loadAll): array {
            $out = [];
            foreach ($loadAll($ctx) as $id => $g) {
                $out[] = ['id' => (string) $id, 'label' => (string) ($g['title'] ?? $id)];
            }
            return $out;
        },
    ]);

    // Protect all gallery images & variants from unused-media cleanup!
    $r->mediaReferences(static function (PluginContext $ctx) use ($loadAll): array {
        $refs = [];
        foreach ($loadAll($ctx) as $g) {
            foreach ((array) ($g['items'] ?? []) as $it) {
                if (!empty($it['src'])) {
                    $refs[] = (string) $it['src'];
                }
                if (!empty($it['large'])) {
                    $refs[] = (string) $it['large'];
                }
                foreach ((array) ($it['variants'] ?? []) as $v) {
                    if (!empty($v['src'])) {
                        $refs[] = (string) $v['src'];
                    }
                }
            }
        }
        return $refs;
    });

    // Admin management page in Studio sidebar
    $r->adminPage('manage', 'Galleries', static function (PluginContext $ctx, Request $req, array $user) use ($loadAll): string {
        $galleries = $loadAll($ctx);
        $editId = preg_replace('/[^a-z0-9-]+/', '', strtolower($req->queryString('id'))) ?? '';
        $editing = $editId !== '' ? ($galleries[$editId] ?? null) : null;
        $media = array_values(array_filter($ctx->app()->media()->listMedia(false), static fn(array $m): bool => !empty($m['is_image'])));

        ob_start();
        ?>
        <div class="ws-grid ws-grid--2">
          <section class="ws-card">
            <div class="ws-card__head">
              <h2>Galleries</h2>
            </div>
            <?php if ($galleries === []): ?>
              <p class="ws-muted">No galleries yet. Create one to embed responsive masonry galleries in any page.</p>
            <?php else: ?>
              <ul class="ws-list">
                <?php foreach ($galleries as $gid => $g): ?>
                  <li class="ws-list__row">
                    <div>
                      <strong><?= h((string) ($g['title'] ?? $gid)) ?></strong>
                      <div class="ws-muted ws-small">ID: <code><?= h((string) $gid) ?></code> · <?= count((array) ($g['items'] ?? [])) ?> image(s)</div>
                    </div>
                    <div class="ws-row-actions">
                      <a class="ws-btn ws-btn--sm" href="<?= h($ctx->pageUrl('manage', ['id' => (string) $gid])) ?>">Edit</a>
                      <form method="post" action="<?= h($ctx->actionUrl('delete')) ?>" data-ws-confirm="Delete gallery &quot;<?= h((string) ($g['title'] ?? $gid)) ?>&quot;?">
                        <?= $ctx->csrfField() ?>
                        <input type="hidden" name="id" value="<?= h((string) $gid) ?>">
                        <button type="submit" class="ws-btn ws-btn--sm ws-btn--danger">Delete</button>
                      </form>
                    </div>
                  </li>
                <?php endforeach; ?>
              </ul>
            <?php endif; ?>

            <hr class="ws-divider">
            <h3>Create New Gallery</h3>
            <form method="post" action="<?= h($ctx->actionUrl('create')) ?>" class="ws-stack">
              <?= $ctx->csrfField() ?>
              <label class="ws-field">
                <span>Gallery Title</span>
                <input type="text" name="title" required placeholder="e.g. Portfolio Highlights">
              </label>
              <button type="submit" class="ws-btn ws-btn--primary">Create Gallery</button>
            </form>
          </section>

          <section class="ws-card">
            <?php if ($editing === null): ?>
              <h2>Select or Create a Gallery</h2>
              <p class="ws-muted">Choose a gallery on the left to add images, reorder items, set captions/alt text, and configure columns. Once saved, insert it in any page from the ProseMirror editor's <strong>Embed</strong> menu.</p>
            <?php else: ?>
              <h2>Edit: <?= h((string) $editing['title']) ?></h2>
              <form method="post" action="<?= h($ctx->actionUrl('save')) ?>" class="ws-stack">
                <?= $ctx->csrfField() ?>
                <input type="hidden" name="id" value="<?= h((string) $editing['id']) ?>">
                <label class="ws-field">
                  <span>Title</span>
                  <input type="text" name="title" value="<?= h((string) $editing['title']) ?>" required>
                </label>
                <div class="ws-grid ws-grid--3">
                  <label class="ws-field">
                    <span>Desktop cols</span>
                    <input type="number" name="columns_desktop" min="1" max="6" value="<?= (int) ($editing['columns_desktop'] ?? 3) ?>">
                  </label>
                  <label class="ws-field">
                    <span>Tablet cols</span>
                    <input type="number" name="columns_tablet" min="1" max="4" value="<?= (int) ($editing['columns_tablet'] ?? 2) ?>">
                  </label>
                  <label class="ws-field">
                    <span>Mobile cols</span>
                    <input type="number" name="columns_mobile" min="1" max="2" value="<?= (int) ($editing['columns_mobile'] ?? 1) ?>">
                  </label>
                </div>
                <label class="ws-check">
                  <input type="checkbox" name="viewer_enabled" value="1" <?= !empty($editing['viewer_enabled']) ? 'checked' : '' ?>>
                  <span>Enable fullscreen lightbox viewer</span>
                </label>
                <label class="ws-field">
                  <span>Images (one site-relative path per line, optional <code>| alt | caption</code>)</span>
                  <textarea name="items_text" rows="8" class="ws-mono"><?php
                    $lines = [];
                    foreach ((array) ($editing['items'] ?? []) as $it) {
                        $line = (string) ($it['src'] ?? '');
                        if (!empty($it['alt']) || !empty($it['caption'])) {
                            $line .= ' | ' . (string) ($it['alt'] ?? '') . ' | ' . (string) ($it['caption'] ?? '');
                        }
                        $lines[] = $line;
                    }
                    echo h(implode("\n", $lines));
                  ?></textarea>
                </label>
                <?php if ($media !== []): ?>
                  <details class="ws-details">
                    <summary>Available site media paths (<?= count($media) ?>)</summary>
                    <div class="ws-muted ws-small ws-mono" style="max-height:140px;overflow:auto;margin-top:8px;">
                      <?php foreach (array_slice($media, 0, 60) as $m): ?>
                        <div><?= h((string) $m['path']) ?></div>
                      <?php endforeach; ?>
                    </div>
                  </details>
                <?php endif; ?>
                <button type="submit" class="ws-btn ws-btn--primary">Save Gallery &amp; Update Pages</button>
              </form>
            <?php endif; ?>
          </section>
        </div>
        <?php
        return (string) ob_get_clean();
    }, ['auth' => 'user', 'nav' => true]);

    $r->action('create', static function (PluginContext $ctx, Request $req): Response {
        $title = trim($req->inputString('title'));
        if ($title === '') {
            Flash::error('Gallery title is required.');
            return Response::redirect($ctx->pageUrl('manage'));
        }
        $id = preg_replace('/[^a-z0-9-]+/', '-', strtolower($title)) ?? 'gallery';
        $id = trim($id, '-') ?: ('gallery-' . bin2hex(random_bytes(3)));
        $ctx->writeJson('galleries/' . $id . '.json', [
            'id' => $id,
            'title' => $title,
            'columns_desktop' => 3,
            'columns_tablet' => 2,
            'columns_mobile' => 1,
            'viewer_enabled' => true,
            'items' => [],
        ]);
        Flash::success('Created gallery "' . $title . '".');
        return Response::redirect($ctx->pageUrl('manage', ['id' => $id]));
    }, ['methods' => ['POST'], 'auth' => 'user', 'csrf' => true]);

    $r->action('save', static function (PluginContext $ctx, Request $req) use ($generateVariants): Response {
        $id = preg_replace('/[^a-z0-9-]+/', '', strtolower($req->inputString('id'))) ?? '';
        if ($id === '') {
            Flash::error('Invalid gallery id.');
            return Response::redirect($ctx->pageUrl('manage'));
        }
        $items = [];
        $lines = preg_split("/\r\n|\n|\r/", $req->inputString('items_text')) ?: [];
        foreach ($lines as $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            $parts = array_map('trim', explode('|', $line, 3));
            $src = ltrim($parts[0], '/');
            if ($src === '' || str_contains($src, '..')) {
                continue;
            }
            $items[] = [
                'id' => 'g_' . substr(sha1($src), 0, 8),
                'src' => $src,
                'large' => $src,
                'variants' => $generateVariants($src, $ctx),
                'alt' => $parts[1] ?? '',
                'caption' => $parts[2] ?? '',
            ];
        }

        $ctx->writeJson('galleries/' . $id . '.json', [
            'id' => $id,
            'title' => trim($req->inputString('title')) ?: $id,
            'columns_desktop' => max(1, min(6, $req->inputInt('columns_desktop', 3))),
            'columns_tablet' => max(1, min(4, $req->inputInt('columns_tablet', 2))),
            'columns_mobile' => max(1, min(2, $req->inputInt('columns_mobile', 1))),
            'viewer_enabled' => $req->inputBool('viewer_enabled', false),
            'items' => $items,
        ]);

        $rerendered = $ctx->rerenderEmbeds('gallery', $id);
        Flash::success('Saved gallery (' . count($items) . ' images) and refreshed ' . $rerendered . ' page(s).');
        return Response::redirect($ctx->pageUrl('manage', ['id' => $id]));
    }, ['methods' => ['POST'], 'auth' => 'user', 'csrf' => true]);

    $r->action('delete', static function (PluginContext $ctx, Request $req): Response {
        $id = preg_replace('/[^a-z0-9-]+/', '', strtolower($req->inputString('id'))) ?? '';
        $file = $ctx->dataDir() . '/galleries/' . $id . '.json';
        if ($id !== '' && is_file($file)) {
            @unlink($file);
            Flash::success('Deleted gallery.');
        }
        return Response::redirect($ctx->pageUrl('manage'));
    }, ['methods' => ['POST'], 'auth' => 'user', 'csrf' => true]);
};
