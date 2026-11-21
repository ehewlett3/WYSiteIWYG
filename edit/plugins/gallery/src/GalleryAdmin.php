<?php
declare(strict_types=1);

namespace WYSiteIWYG\PluginGallery;

defined('WYSITE_APP') || exit;

use InvalidArgumentException;
use RuntimeException;
use Throwable;
use WYSiteIWYG\Plugins\PluginContext;
use WYSiteIWYG\Plugins\Registrar;
use function WYSiteIWYG\h;
use function WYSiteIWYG\json_response;
use function WYSiteIWYG\request_data;

/**
 * GAL-2: the "Galleries" dashboard pages and their actions. The logic lives in
 * methods that return [status, payload] so tests can call them directly; the
 * registered handlers only turn that into a JSON response or a redirect.
 * The router has already checked method, sign-in and CSRF before they run.
 */
final class GalleryAdmin
{
    public static function register(Registrar $r): void
    {
        $r->adminPage('galleries', 'Galleries', [self::class, 'listPage'], ['auth' => 'user', 'nav' => true, 'styles' => ['admin.css']]);
        $r->adminPage('edit', 'Edit gallery', [self::class, 'editPage'], ['auth' => 'user', 'scripts' => ['admin.js'], 'styles' => ['admin.css']]);

        // GAL-3: adopt the gallery of an existing page. Structural, so administrators only.
        $r->adminPage('adopt', 'Adopt a gallery', [self::class, 'adoptPage'], ['auth' => 'admin', 'styles' => ['admin.css']]);
        $r->action('adopt-apply', static function (PluginContext $ctx): void {
            [$ok, $message] = self::adoptApply($ctx, $_POST);
            $ctx->flash($ok ? 'success' : 'error', $message);
            $ctx->redirect($ok ? $ctx->url('galleries') : $ctx->url('adopt', array_filter(['path' => (string) ($_POST['path'] ?? ''), 'selector' => (string) ($_POST['selector'] ?? '')])));
        }, ['auth' => 'admin']);
        $r->action('adopt-undo', static function (PluginContext $ctx): void {
            [$ok, $message] = self::adoptUndo($ctx, (string) ($_POST['id'] ?? ''));
            $ctx->flash($ok ? 'success' : 'error', $message);
            $ctx->redirect($ctx->url('adopt'));
        }, ['auth' => 'admin']);

        $r->action('create', static function (PluginContext $ctx): void {
            [$ok, $message, $id] = self::create($ctx, (string) ($_POST['title'] ?? ''));
            $ctx->flash($ok ? 'success' : 'error', $message);
            $ctx->redirect($ok ? $ctx->url('edit', ['id' => $id]) : $ctx->url('galleries'));
        }, ['auth' => 'user']);

        $r->action('delete', static function (PluginContext $ctx): void {
            [$ok, $message] = self::delete($ctx, (string) ($_POST['id'] ?? ''));
            $ctx->flash($ok ? 'success' : 'error', $message);
            $ctx->redirect($ctx->url('galleries'));
        }, ['auth' => 'user']);

        $json = static function (array $result): array {
            [$status, $payload] = $result;
            if ($status !== 200) {
                json_response($payload, $status);
            }

            return $payload;
        };
        $r->action('save', static fn(PluginContext $ctx): array => $json(self::save($ctx, request_data())), ['auth' => 'user', 'response' => 'json']);
        $r->action('item', static fn(PluginContext $ctx): array => $json(self::item($ctx, request_data())), ['auth' => 'user', 'response' => 'json']);
        $r->action('upload', static fn(PluginContext $ctx): array => $json(self::upload($ctx, $_FILES['image'] ?? null)), ['auth' => 'user', 'response' => 'json']);
        $r->action('media', static fn(PluginContext $ctx): array => $json(self::media($ctx, (string) ($_GET['q'] ?? ''))), ['auth' => 'user', 'response' => 'json', 'methods' => ['GET'], 'csrf' => false]);
    }

    // ---------------------------------------------------------------- pages

    public static function listPage(PluginContext $ctx): string
    {
        $service = GalleryService::for($ctx);
        $entries = $service->all();
        $embeds = [];
        foreach ($entries as $id => $entry) {
            $embeds[$id] = count($service->pagesUsing($id));
        }

        return self::view('list', ['ctx' => $ctx, 'entries' => $entries, 'uses' => $embeds, 'gd' => Variants::gdAvailable()]);
    }

    /** GAL-3: pick a page, preview what adopting changes (GET, writes nothing), then apply or undo (POST). */
    public static function adoptPage(PluginContext $ctx): string
    {
        $adopter = GalleryAdopter::for($ctx);
        $path = trim((string) ($_GET['path'] ?? ''));
        $selector = trim((string) ($_GET['selector'] ?? ''));
        $preview = null;
        $error = '';
        if ($path !== '') {
            try {
                $preview = $adopter->preview($path, $selector);
            } catch (InvalidArgumentException | RuntimeException $problem) {
                $error = $problem->getMessage();
            }
        }

        return self::view('adopt', [
            'ctx' => $ctx, 'pages' => $adopter->candidatePages(), 'adoptions' => $adopter->adoptions(),
            'path' => $path, 'selector' => $selector, 'preview' => $preview, 'error' => $error,
        ]);
    }

    /** @param array<string, mixed> $data @return array{0:bool, 1:string} */
    public static function adoptApply(PluginContext $ctx, array $data): array
    {
        try {
            $record = GalleryAdopter::for($ctx)->apply((string) ($data['path'] ?? ''), trim((string) ($data['selector'] ?? '')), [
                'visibility' => (string) ($data['visibility'] ?? ''),
                'gallery_title' => (string) ($data['gallery_title'] ?? ''),
                'expect_sha1' => (string) ($data['expect_sha1'] ?? ''),
            ]);
            $note = $record['scripts_removed'] !== [] ? ' Removed script tag: ' . implode(' ', $record['scripts_removed']) . '.' : '';

            return [true, 'Adopted ' . $record['items'] . ' images from ' . $record['page'] . ' into the gallery "' . $record['gallery'] . '".' . $note . ' You can undo this on the adopt page.'];
        } catch (InvalidArgumentException | RuntimeException $error) {
            return [false, $error->getMessage()];
        }
    }

    /** @return array{0:bool, 1:string} */
    public static function adoptUndo(PluginContext $ctx, string $id): array
    {
        try {
            $record = GalleryAdopter::for($ctx)->undo($id);

            return [true, $record['page'] . ' is back as it was and the gallery "' . $record['gallery'] . '" was deleted.'];
        } catch (InvalidArgumentException | RuntimeException $error) {
            return [false, $error->getMessage()];
        }
    }

    public static function editPage(PluginContext $ctx): string
    {
        $id = (string) ($_GET['id'] ?? '');
        $service = GalleryService::for($ctx);
        try {
            $gallery = $service->get($id);
        } catch (RuntimeException $error) {
            return self::view('missing', ['ctx' => $ctx, 'message' => $error->getMessage()]);
        }

        return self::view('edit', [
            'ctx' => $ctx,
            'gallery' => $gallery,
            'pages' => $service->pagesUsing($id),
            'gd' => Variants::gdAvailable(),
        ]);
    }

    /** @param array<string, mixed> $vars */
    private static function view(string $name, array $vars): string
    {
        extract($vars, EXTR_SKIP);
        ob_start();
        require dirname(__DIR__) . '/views/' . $name . '.php';

        return (string) ob_get_clean();
    }

    // ------------------------------------------------------------ actions

    /** @return array{0:bool, 1:string, 2:string} ok, message, id */
    public static function create(PluginContext $ctx, string $title): array
    {
        try {
            $gallery = GalleryService::for($ctx)->create($title);

            return [true, 'Gallery created. Add images, then save.', $gallery['id']];
        } catch (InvalidArgumentException $error) {
            return [false, $error->getMessage(), ''];
        }
    }

    /** @return array{0:bool, 1:string} */
    public static function delete(PluginContext $ctx, string $id): array
    {
        try {
            GalleryService::for($ctx)->delete($id);

            return [true, 'Gallery deleted. Its images stay in the media library.'];
        } catch (RuntimeException $error) {
            return [false, $error->getMessage()];
        }
    }

    /** @return array{0:int, 1:array<string, mixed>} */
    public static function save(PluginContext $ctx, array $data): array
    {
        $gallery = $data['gallery'] ?? null;
        if (!is_array($gallery)) {
            return [400, ['ok' => false, 'message' => 'No gallery was sent.']];
        }
        $service = GalleryService::for($ctx);
        $id = $gallery['id'] ?? null;
        if (!is_string($id) || !$service->exists($id)) {
            return [404, ['ok' => false, 'message' => 'That gallery does not exist. Create it first.']];
        }
        try {
            $result = $service->save($gallery);
        } catch (InvalidArgumentException $error) {
            return [422, ['ok' => false, 'message' => 'Not saved: ' . $error->getMessage()]];
        } catch (Throwable $error) {
            error_log('WYSiteIWYG: gallery save failed: ' . $error->getMessage());

            return [500, ['ok' => false, 'message' => 'The gallery could not be saved.']];
        }

        return [200, [
            'ok' => true,
            'gallery' => $result['gallery'],
            'pages' => $result['pages'],
            'message' => 'Saved.' . ($result['pages'] > 0 ? ' ' . $result['pages'] . ' page(s) updated.' : ''),
        ]];
    }

    /** A new item for an image already in the site (media library pick, replace). @return array{0:int, 1:array<string, mixed>} */
    public static function item(PluginContext $ctx, array $data): array
    {
        try {
            return [200, ['ok' => true, 'item' => GalleryService::for($ctx)->itemFromPath((string) ($data['path'] ?? ''))]];
        } catch (InvalidArgumentException $error) {
            return [400, ['ok' => false, 'message' => $error->getMessage()]];
        }
    }

    /** @return array{0:int, 1:array<string, mixed>} */
    public static function upload(PluginContext $ctx, mixed $file): array
    {
        if (!is_array($file)) {
            return [400, ['ok' => false, 'message' => 'No image was uploaded successfully.']];
        }
        try {
            $path = \store_uploaded_image($file, $ctx->rootPath(), gmdate('Y/m'));

            return [200, ['ok' => true, 'item' => GalleryService::for($ctx)->itemFromPath($path)]];
        } catch (RuntimeException | InvalidArgumentException $error) {
            return [400, ['ok' => false, 'message' => $error->getMessage()]];
        }
    }

    /** @return array{0:int, 1:array<string, mixed>} */
    public static function media(PluginContext $ctx, string $search): array
    {
        $images = [];
        foreach ($ctx->media()->list('image', false, trim($search), 400)['items'] as $item) {
            // Skip generated and WordPress size copies; the original stands for them.
            if (!Gallery::validPath($item['path']) || preg_match('/-(?:\d+x\d+|\d+w)\.[a-z0-9]+$/i', $item['path']) === 1) {
                continue;
            }
            $images[] = ['path' => $item['path'], 'uses' => $item['uses']];
            if (count($images) >= 200) {
                break;
            }
        }

        return [200, ['ok' => true, 'images' => $images]];
    }

    public static function e(mixed $text): string
    {
        return h((string) $text);
    }
}
