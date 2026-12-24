<?php
declare(strict_types=1);

namespace WYSite\Controllers;

use WYSite\App;
use WYSite\Http\Request;
use WYSite\Http\Response;
use WYSite\Http\Router;
use WYSite\Content\MemberAreas;
use WYSite\Security\CspBuilder;

final class EditorController
{
    public static function register(Router $router, App $app): void
    {
        // Live visual editor preview OR clean read-only theme preview (?readonly=1&theme=<id>)
        $router->add('preview', static function (Request $req, ?array $user) use ($app): Response {
            $path = $req->queryString('path', 'index.html');
            $themeId = trim($req->queryString('theme'));
            $readOnly = $req->queryString('readonly') === '1';
            $inFrame = $req->queryString('frame') === '1';

            try {
                if ($themeId !== '' && $readOnly && $user['is_admin']) {
                    $theme = $app->themes()->getTheme($themeId);
                    $page = $app->pages()->readForEditing($path, true);
                    $tpl = $app->themes()->loadTemplate($themeId, (string) $page['kind']);
                    $cssHref = $app->appUrl() . '/index.php?action=theme-preview-css&theme=' . rawurlencode($themeId);
                    $assetBase = $app->appUrl() . '/themes/' . rawurlencode($themeId) . '/assets/';
                    $html = $app->preview()->renderReadOnlyThemePreview($page['key'], $tpl, $cssHref, $assetBase);
                    CspBuilder::sendPreviewCsp(bin2hex(random_bytes(8)));
                    return Response::html($html);
                }

                $res = $app->preview()->renderLiveEditor($path, $user, $inFrame);
                CspBuilder::sendPreviewCsp($res['nonce']);
                return Response::html($res['html']);
            } catch (\Throwable $e) {
                CspBuilder::sendDashboardCsp();
                return Response::html('<!doctype html><meta charset="utf-8"><title>Preview Error</title><p style="font-family:sans-serif;padding:24px;">' . htmlspecialchars($e->getMessage(), ENT_QUOTES, 'UTF-8') . '</p>', 404);
            }
        }, ['methods' => ['GET'], 'auth' => 'user', 'csp' => 'none']);

        $router->add('save-block', static function (Request $req, ?array $user) use ($app): Response {
            try {
                $res = $app->pages()->saveBlock(
                    $req->inputString('path'),
                    $req->inputString('name'),
                    $req->inputString('html'),
                    $req->inputString('baseHash') ?: null,
                    (bool) $user['is_admin']
                );
                $app->audit()->record($user['username'], 'save-block', $req->inputString('path'), ['block' => $req->inputString('name'), 'menu_propagated' => $res['menu_propagated']], $req->clientIp());
                $app->plugins()->emit('page.saved', ['path' => $req->inputString('path')]);
                return Response::json($res);
            } catch (\Throwable $e) {
                $code = str_starts_with($e->getMessage(), 'CONFLICT:') ? 409 : 400;
                return Response::json(['ok' => false, 'error' => $e->getMessage()], $code);
            }
        }, ['methods' => ['POST'], 'auth' => 'user', 'csrf' => true, 'response' => 'json']);

        $router->add('save-selection', static function (Request $req, ?array $user) use ($app): Response {
            try {
                $res = $app->pages()->saveSelection([
                    'path' => $req->inputString('path'),
                    'scope' => $req->inputString('scope', 'page'),
                    'domPath' => $req->inputString('domPath'),
                    'tid' => $req->inputInt('tid', -1),
                    'tag' => $req->inputString('tag'),
                    'propagateAllTemplates' => $req->inputBool('propagateAllTemplates', false),
                    'templateHash' => $req->inputString('templateHash'),
                    'baseHash' => $req->inputString('baseHash'),
                    'html' => $req->inputString('html'),
                    'outer' => $req->inputBool('outer', false),
                ], (bool) $user['is_admin']);
                $app->audit()->record($user['username'], 'save-selection', $req->inputString('path'), ['scope' => $req->inputString('scope'), 'propagated' => $res['propagated_pages']], $req->clientIp());
                $app->plugins()->emit('page.saved', ['path' => $req->inputString('path')]);
                return Response::json($res);
            } catch (\Throwable $e) {
                $code = str_starts_with($e->getMessage(), 'CONFLICT:') ? 409 : 400;
                return Response::json(['ok' => false, 'error' => $e->getMessage()], $code);
            }
        }, ['methods' => ['POST'], 'auth' => 'admin', 'csrf' => true, 'response' => 'json']);

        $router->add('save-title', static function (Request $req, ?array $user) use ($app): Response {
            try {
                $res = $app->pages()->saveTitle($req->inputString('path'), $req->inputString('title'), $req->inputString('baseHash') ?: null, (bool) $user['is_admin']);
                $app->audit()->record($user['username'], 'save-title', $req->inputString('path'), [], $req->clientIp());
                $app->plugins()->emit('page.saved', ['path' => $req->inputString('path')]);
                return Response::json($res);
            } catch (\Throwable $e) {
                $code = str_starts_with($e->getMessage(), 'CONFLICT:') ? 409 : 400;
                return Response::json(['ok' => false, 'error' => $e->getMessage()], $code);
            }
        }, ['methods' => ['POST'], 'auth' => 'user', 'csrf' => true, 'response' => 'json']);

        $router->add('edit-lock', static function (Request $req, ?array $user) use ($app): Response {
            $path = $req->inputString('path');
            if (!$user['is_admin'] && !MemberAreas::isAreaKey($path)
                && !$app->pages()->isEditorPage($app->pageIndex()->inspectKey($path) ?? [])) {
                return Response::json(['ok' => false, 'error' => 'Page unavailable.'], 403);
            }
            if ($req->inputBool('release', false)) {
                $app->locks()->release($path, $user['username']);
                return Response::json(['ok' => true, 'released' => true]);
            }
            $res = $app->locks()->acquire($path, $user['username']);
            return Response::json(['ok' => true, 'acquired' => $res['acquired'], 'holder' => $res['holder']]);
        }, ['methods' => ['POST'], 'auth' => 'user', 'csrf' => true, 'response' => 'json']);

        $router->add('upload-image', static function (Request $req, ?array $user) use ($app): Response {
            try {
                $file = $req->file('image');
                if ($file === null) {
                    return Response::json(['ok' => false, 'error' => 'No image file provided.'], 400);
                }
                // Images for a member-area page go into that area's media/ folder, never the site library (PA-4).
                $pagePath = $req->inputString('path');
                if (MemberAreas::isAreaKey($pagePath)) {
                    $key = $app->paths()->normalizePageKey($pagePath);
                    $app->areaAccess()->assertCanEdit($user, $key);
                    [$area, $rel] = $app->memberAreas()->parseKey($key);
                    $stored = $app->media()->uploadImageToFolder($file, $app->memberAreas()->mediaDir($area['id']));
                    $url = MemberAreas::relativeFromPage($rel, $stored['name']);
                    $app->audit()->record($user['username'], 'upload-image', $key . ' → ' . MemberAreas::MEDIA_DIR . '/' . $stored['name'], ['size' => $stored['size']], $req->clientIp());
                    return Response::json(['ok' => true, 'path' => $url, 'url' => $url]);
                }
                $stored = $app->media()->uploadImage($file);
                $app->audit()->record($user['username'], 'upload-image', $stored['path'], ['size' => $stored['size']], $req->clientIp());
                return Response::json(['ok' => true, 'path' => $stored['path'], 'url' => $stored['url']]);
            } catch (\Throwable $e) {
                return Response::json(['ok' => false, 'error' => $e->getMessage()], 400);
            }
        }, ['methods' => ['POST'], 'auth' => 'user', 'csrf' => true, 'response' => 'json']);

        $router->add('pages-index', static function (Request $req, ?array $user = null) use ($app): Response {
            $pages = [];
            // A member-area page links to its own area's pages first (those in folders the editor's portal account
            // may edit: one question per folder), then to the public site.
            $pagePath = $req->queryString('path');
            if (MemberAreas::isAreaKey($pagePath) && $app->areaAccess()->editCheck($user, $pagePath)['ok']) {
                $pages = $app->memberAreas()->linkablePages(
                    (string) $app->memberAreas()->parseKey($pagePath)[0]['id'],
                    static fn(string $permission, string $folderUrl): bool => $app->areaAccess()->can($permission, $folderUrl) === true,
                );
            }
            foreach ($app->pageIndex()->allPublicPages(false) as $p) {
                $pages[] = [
                    'title' => (string) $p['title'],
                    'url' => (string) ($p['url'] === '' ? './' : $p['url']),
                    'kind' => (string) $p['kind'],
                ];
            }
            return Response::json(['ok' => true, 'pages' => $pages]);
        }, ['methods' => ['GET'], 'auth' => 'user', 'response' => 'json']);

        $router->add('media-index', static function (Request $req, ?array $user) use ($app): Response {
            // A member-area page sees only its own area's media, as URLs relative to the page (PA-4).
            $pagePath = $req->queryString('path');
            if (MemberAreas::isAreaKey($pagePath)) {
                try {
                    [$area, $rel] = $app->memberAreas()->parseKey($pagePath);
                    $app->areaAccess()->assertCanOpen($user, $app->paths()->normalizePageKey($pagePath));
                } catch (\RuntimeException $e) {
                    return Response::json(['ok' => false, 'error' => $e->getMessage()], 403);
                } catch (\InvalidArgumentException $e) {
                    return Response::json(['ok' => false, 'error' => $e->getMessage()], 400);
                }
                $media = [];
                foreach ($app->media()->listFolderImages($app->memberAreas()->mediaDir($area['id'])) as $m) {
                    $url = MemberAreas::relativeFromPage($rel, $m['name']);
                    $media[] = ['path' => $url, 'url' => $url, 'name' => $m['name'], 'is_image' => true];
                }
                return Response::json(['ok' => true, 'media' => $media]);
            }
            $base = rtrim($app->siteUrl(), '/') . '/';
            $media = [];
            foreach (array_slice($app->media()->listMedia(false), 0, 60) as $m) {
                $media[] = [
                    'path' => $m['path'],
                    'url' => $base . ltrim($m['path'], '/'),
                    'name' => $m['name'],
                    'is_image' => $m['is_image'],
                ];
            }
            return Response::json(['ok' => true, 'media' => $media]);
        }, ['methods' => ['GET'], 'auth' => 'user', 'response' => 'json']);

        $router->add('embeds-list', static function (Request $req) use ($app): Response {
            return Response::json(['ok' => true, 'embeds' => $app->embeds()->catalog()]);
        }, ['methods' => ['GET'], 'auth' => 'user', 'response' => 'json']);

        $router->add('components-list', static function (Request $req) use ($app): Response {
            return Response::json(['ok' => true, 'components' => $app->components()->listAll()]);
        }, ['methods' => ['GET'], 'auth' => 'user', 'response' => 'json']);

        $router->add('component-save', static function (Request $req, ?array $user) use ($app): Response {
            try {
                $saved = $app->components()->save($req->inputString('name'), $req->inputString('html'), $req->inputString('styles'));
                $app->audit()->record($user['username'], 'component-save', $saved['id'], ['name' => $saved['name']], $req->clientIp());
                return Response::json(['ok' => true, 'component' => $saved]);
            } catch (\Throwable $e) {
                return Response::json(['ok' => false, 'error' => $e->getMessage()], 400);
            }
        }, ['methods' => ['POST'], 'auth' => 'admin', 'csrf' => true, 'response' => 'json']);

        $router->add('component-delete', static function (Request $req, ?array $user) use ($app): Response {
            try {
                $app->components()->delete($req->inputString('id'));
                return Response::json(['ok' => true]);
            } catch (\Throwable $e) {
                return Response::json(['ok' => false, 'error' => $e->getMessage()], 400);
            }
        }, ['methods' => ['POST'], 'auth' => 'admin', 'csrf' => true, 'response' => 'json']);

        $router->add('save-component-css', static function (Request $req) use ($app): Response {
            try {
                $id = $app->components()->saveScopedCss($req->inputString('id'), $req->inputString('css'));
                return Response::json(['ok' => true, 'id' => $id]);
            } catch (\Throwable $e) {
                return Response::json(['ok' => false, 'error' => $e->getMessage()], 400);
            }
        }, ['methods' => ['POST'], 'auth' => 'admin', 'csrf' => true, 'response' => 'json']);
    }
}
