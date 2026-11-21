<?php
declare(strict_types=1);

/**
 * Media library and image uploads.
 *
 * PLG-0: route definitions for WYSiteIWYG\Router (see edit/src/Router.php for the
 * route keys). Handler bodies moved unchanged from the old edit/index.php; the
 * router has already enforced method, sign-in/admin and CSRF before they run.
 */

use WYSiteIWYG\Csrf;
use WYSiteIWYG\Filesystem;
use WYSiteIWYG\Flash;
use function WYSiteIWYG\h;
use function WYSiteIWYG\is_post;
use function WYSiteIWYG\json_response;
use function WYSiteIWYG\redirect;
use function WYSiteIWYG\request_data;

$routes = [];

$routes['upload-image'] = [
    'methods' => ['POST'],
    'auth' => 'user',
    'response' => 'json',
    'csrfFrom' => 'post',
    'handler' => static function (array $ctx): void {
        ['rootPath' => $rootPath, 'siteBaseUrl' => $siteBaseUrl] = $ctx;

        $upload = $_FILES['image'] ?? null;
        if (!is_array($upload)) {
            json_response(['ok' => false, 'message' => 'No image was uploaded successfully.'], 400);
        }

        try {
            $relativePath = store_uploaded_image($upload, $rootPath, gmdate('Y/m'));
        } catch (RuntimeException $error) {
            json_response(['ok' => false, 'message' => $error->getMessage()], 400);
        }

        $publicUrl = $siteBaseUrl . ltrim($relativePath, '/');
        json_response([
            'ok' => true,
            'url' => $publicUrl,
            'path' => $relativePath,
            'message' => 'Image uploaded.',
        ]);
    },
];

$routes['media-trash'] = [
    'methods' => ['POST'],
    'auth' => 'admin',
    'rejectMessage' => 'The request was rejected.',
    'handler' => static function (array $ctx): void {
        ['app' => $app, 'appUrl' => $appUrl] = $ctx;

        $moved = $app['media']->trashUnused(array_values(array_filter((array) ($_POST['files'] ?? []), 'is_string')));
        Flash::push('success', 'Moved ' . $moved . ' unused file(s) to edit/storage/trash/. Files still in use were left alone.');
        redirect($appUrl . '/index.php?action=media&unused=1');
    },
];

$routes['media'] = [
    'methods' => ['GET'],
    'auth' => 'user',
    'handler' => static function (array $ctx): void {
        [
            'app' => $app,
            'appUrl' => $appUrl,
            'siteBaseUrl' => $siteBaseUrl,
            'siteTitle' => $siteTitle,
            'user' => $user,
        ] = $ctx;

        $mediaType = in_array($_GET['type'] ?? '', ['image', 'document', 'media', 'code', 'other'], true) ? (string) $_GET['type'] : '';
        $unusedOnly = !empty($_GET['unused']);
        $search = trim((string) ($_GET['q'] ?? ''));
        $media = $app['media']->list($mediaType, $unusedOnly, $search);
        ob_start();
        ?>
        <main class="wysite-dashboard">
          <section class="wysite-panel">
            <div class="wysite-panel__heading">
              <div>
                <p class="wysite-kicker">Media</p>
                <h2><?= (int) $media['total'] ?> file(s)<?= $unusedOnly ? ' not used anywhere' : '' ?></h2>
              </div>
            </div>
            <form method="get" class="wysite-form wysite-grid">
              <input type="hidden" name="action" value="media">
              <label><span>Name contains</span><input type="search" name="q" value="<?= h($search) ?>"></label>
              <label><span>Type</span><select name="type" class="wysite-theme-select"><option value="">All</option><?php foreach (['image' => 'Images', 'document' => 'Documents', 'media' => 'Audio and video', 'code' => 'Styles, scripts and fonts', 'other' => 'Other'] as $value => $label): ?><option value="<?= h($value) ?>"<?= $mediaType === $value ? ' selected' : '' ?>><?= h($label) ?></option><?php endforeach; ?></select></label>
              <label class="wysite-checkbox"><input type="checkbox" name="unused" value="1"<?= $unusedOnly ? ' checked' : '' ?>><span>Only files no page uses</span></label>
              <div><button class="wysite-button wysite-button--ghost" type="submit">Show</button> <a class="wysite-button wysite-button--ghost" href="<?= h($appUrl) ?>/index.php?action=import-dedupe">Find duplicates</a></div>
            </form>
            <form method="post" action="<?= h($appUrl) ?>/index.php?action=media-trash" data-wysite-confirm="Move the selected unused files out of the site (to edit/storage/trash/)?">
              <input type="hidden" name="csrf_token" value="<?= h(Csrf::token()) ?>">
              <div class="wysite-media-grid">
                <?php foreach ($media['items'] as $item): ?>
                  <figure class="wysite-media-item">
                    <?php if ($item['type'] === 'image'): ?><img src="<?= h($siteBaseUrl . $item['path']) ?>" alt="" loading="lazy"><?php else: ?><div class="wysite-media-item__type"><?= h(strtoupper((string) pathinfo($item['path'], PATHINFO_EXTENSION))) ?></div><?php endif; ?>
                    <figcaption>
                      <a href="<?= h($siteBaseUrl . $item['path']) ?>" target="_blank" rel="noreferrer"><?= h(basename($item['path'])) ?></a>
                      <span class="wysite-muted"><?= h(number_format($item['bytes'] / 1024, 0)) ?> KB · <?= $item['uses'] > 0 ? 'used ' . (int) $item['uses'] . '×' : ($item['type'] === 'code' ? 'theme file' : 'unused') ?></span>
                      <span class="wysite-media-item__actions">
                        <a href="<?= h($appUrl) ?>/index.php?action=search-replace&find=<?= rawurlencode($item['path']) ?>">Replace everywhere</a>
                        <?php if ($item['uses'] === 0 && $item['type'] !== 'code' && !empty($user['is_admin'])): ?><label class="wysite-checkbox"><input type="checkbox" name="files[]" value="<?= h($item['path']) ?>"><span>Select</span></label><?php endif; ?>
                      </span>
                    </figcaption>
                  </figure>
                <?php endforeach; ?>
              </div>
              <?php if (!empty($user['is_admin'])): ?><button class="wysite-button wysite-button--ghost" type="submit">Move selected unused files out of the site</button><?php endif; ?>
            </form>
          </section>
        </main>
        <?php
        layout('Media', (string) ob_get_clean(), $appUrl, $siteTitle, $user, 'media');
        return;
    },
];

return $routes;
