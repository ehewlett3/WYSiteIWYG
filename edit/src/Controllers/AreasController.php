<?php
declare(strict_types=1);

namespace WYSite\Controllers;

use WYSite\App;
use WYSite\Content\MemberAreas;
use WYSite\Http\Flash;
use WYSite\Http\Request;
use WYSite\Http\Response;
use WYSite\Http\Router;

/**
 * Member areas and linked accounts (PA-1 … PA-4): the Member areas screen, new pages from an area's template,
 * linking a WYSite user to the membership provider's account, and the admin settings.
 */
final class AreasController
{
    public static function register(Router $router, App $app): void
    {
        $router->add('areas', static function (Request $req, ?array $user) use ($app): Response {
            return Response::html($app->view()->render('areas/index', self::screenData($app, $user), $user, 'areas', 'Member areas — WYSite'));
        }, ['methods' => ['GET'], 'auth' => 'user']);

        $router->add('area-page-create', static function (Request $req, ?array $user) use ($app): Response {
            $areaId = $req->inputString('area');
            $back = $app->appUrl() . '/index.php?action=areas';
            try {
                $app->actAs($user);
                $page = $app->pages()->createAreaPage($areaId, $req->inputString('page_path'), $req->inputString('title'));
                $app->audit()->record((string) $user['username'], 'area-page-create', (string) $page['key'], [], $req->clientIp());
                Flash::success('Created ' . $page['key'] . '.');
                return Response::redirect($app->appUrl() . '/index.php?action=preview&path=' . rawurlencode((string) $page['key']));
            } catch (\Throwable $e) {
                Flash::error(self::plain($e->getMessage()));
                return Response::redirect($back);
            }
        }, ['methods' => ['POST'], 'auth' => 'user', 'csrf' => true]);

        // A page joins its area's theme (or leaves it, keeping its HTML). Admins only, like adopting site pages.
        $router->add('area-page-theme', static function (Request $req, ?array $user) use ($app): Response {
            $key = $req->inputString('path');
            $adopt = $req->inputString('op') === 'adopt';
            try {
                if (!MemberAreas::isAreaKey($key)) {
                    throw new \InvalidArgumentException('Not a member-area page.');
                }
                $app->actAs($user);
                $page = $adopt ? $app->pages()->adoptAreaPage($key) : $app->pages()->detachAreaPage($key);
                $app->audit()->record((string) $user['username'], $adopt ? 'area-page-adopt' : 'area-page-detach', (string) $page['key'], [], $req->clientIp());
                Flash::success($adopt ? 'The page now uses the area\'s theme.' : 'The page keeps its own look from now on.');
            } catch (\Throwable $e) {
                Flash::error(self::plain($e->getMessage()));
            }
            return Response::redirect($app->appUrl() . '/index.php?action=areas');
        }, ['methods' => ['POST'], 'auth' => 'admin', 'csrf' => true]);

        $router->add('account-provider-link', static function (Request $req, ?array $user) use ($app): Response {
            try {
                $link = $app->areaAccess()->link((string) $user['username']);
                $app->audit()->record((string) $user['username'], 'provider-link', (string) $user['username'], ['link_id' => $link['link_id']], $req->clientIp());
                Flash::success('Linked to the portal account of ' . ($link['name'] !== '' ? $link['name'] : $link['email']) . '.');
            } catch (\Throwable $e) {
                Flash::error($e->getMessage());
            }
            return Response::redirect($app->appUrl() . '/index.php?action=settings&tab=account');
        }, ['methods' => ['POST'], 'auth' => 'user', 'csrf' => true]);

        $router->add('account-provider-unlink', static function (Request $req, ?array $user) use ($app): Response {
            $app->areaAccess()->unlink((string) $user['username']);
            $app->audit()->record((string) $user['username'], 'provider-unlink', (string) $user['username'], [], $req->clientIp());
            Flash::success('Your portal account is no longer linked.');
            return Response::redirect($app->appUrl() . '/index.php?action=settings&tab=account');
        }, ['methods' => ['POST'], 'auth' => 'user', 'csrf' => true]);

        $router->add('settings-user-provider-unlink', static function (Request $req, ?array $user) use ($app): Response {
            $target = $req->inputString('username');
            try {
                $app->areaAccess()->unlink($target);
                $app->audit()->record((string) $user['username'], 'provider-unlink', $target, [], $req->clientIp());
                Flash::success('Unlinked the portal account of ' . $target . '.');
            } catch (\Throwable $e) {
                Flash::error($e->getMessage());
            }
            return Response::redirect($app->appUrl() . '/index.php?action=settings&tab=users');
        }, ['methods' => ['POST'], 'auth' => 'admin', 'csrf' => true]);

        $router->add('settings-save-areas', static function (Request $req, ?array $user) use ($app): Response {
            $rows = $req->input('areas', []);
            $areas = [];
            foreach (is_array($rows) ? $rows : [] as $row) {
                if (!is_array($row) || trim((string) ($row['id'] ?? '')) === '' || !empty($row['remove'])) {
                    continue;
                }
                $areas[] = [
                    'id' => strtolower(trim((string) $row['id'])),
                    'label' => trim((string) ($row['label'] ?? '')),
                    'dir' => trim((string) ($row['dir'] ?? '')),
                    'url_prefix' => trim((string) ($row['url_prefix'] ?? '')),
                    'edit_permission' => trim((string) ($row['edit_permission'] ?? '')),
                    'default_lock' => (string) ($row['default_lock'] ?? 'layout'),
                ];
            }
            if ($app->memberAreas()->areasPinned()) {
                $areas = (array) $app->settings()->get('member_areas', []);
            }
            $check = MemberAreas::validate($app->memberAreas()->areasPinned() ? [] : $areas, $app->rootPath(), $app->editPath());
            $provider = [
                'me_url' => trim($req->inputString('me_url')),
                'can_url' => trim($req->inputString('can_url')),
                'cookie_name' => trim($req->inputString('cookie_name')),
                'timeout_s' => max(1, min(10, $req->inputInt('timeout_s', 3))),
            ];
            $errors = $check['errors'];
            foreach (['me_url' => 'The “me” address', 'can_url' => 'The “can” address'] as $k => $label) {
                if ($provider[$k] !== '' && (!preg_match('#^https?://[^\s]+$#i', $provider[$k]) || filter_var($provider[$k], FILTER_VALIDATE_URL) === false)) {
                    $errors[] = $label . ' must be a web address (https://…).';
                }
            }
            if ($provider['cookie_name'] !== '' && !preg_match('/^[A-Za-z0-9!#$%&\'*+.^_`|~-]{1,128}$/', $provider['cookie_name'])) {
                $errors[] = 'The cookie name has characters a cookie name cannot have.';
            }
            if ($errors !== []) {
                Flash::error('Not saved. ' . implode(' ', $errors));
                return Response::redirect($app->appUrl() . '/index.php?action=settings&tab=areas');
            }
            $attribution = $req->inputString('edit_attribution');
            // The provider receives the signed-in person's portal cookie, so changing it needs the password, and a
            // site that pins it in storage/config.local.php can't have it changed here at all.
            $before = (array) $app->settings()->get('membership_provider', []);
            if ($app->memberAreas()->providerPinned()) {
                $provider = $before;
            } elseif ($provider != $before && !$app->auth()->verifyPassword((string) $user['username'], $req->inputString('current_password'))) {
                Flash::error('Not saved. Enter your current password to change the membership provider.');
                return Response::redirect($app->appUrl() . '/index.php?action=settings&tab=areas');
            }
            $app->settings()->save([
                'member_areas' => $areas,
                'membership_provider' => $provider,
                'edit_attribution' => in_array($attribution, ['member-areas', 'all', 'off'], true) ? $attribution : 'member-areas',
            ], true);
            $app->audit()->record((string) $user['username'], 'settings-save-areas', 'member areas', ['areas' => array_column($areas, 'id')], $req->clientIp());
            Flash::success('Saved ' . count($areas) . ' member area(s).');
            return Response::redirect($app->appUrl() . '/index.php?action=settings&tab=areas');
        }, ['methods' => ['POST'], 'auth' => 'admin', 'csrf' => true]);
    }

    /**
     * Settings data: the "Member areas" tab (admins) and the account-link card (everyone).
     *
     * @param array<string, mixed>|null $user
     * @return array<string, mixed>
     */
    public static function settingsData(App $app, string $tab, ?array $user): array
    {
        $raw = $app->memberAreas()->raw();
        return [
            'areas_raw' => $tab === 'areas' && is_array($raw) ? $raw : [],
            'areas_errors' => $tab === 'areas' && is_array($raw) ? MemberAreas::validate($raw, $app->rootPath(), $app->editPath())['errors'] : [],
            'provider_raw' => $tab === 'areas' ? ($app->memberAreas()->provider() ?? (array) $app->settings()->get('membership_provider', [])) : [],
            'areas_pinned' => $app->memberAreas()->areasPinned(),
            'provider_pinned' => $app->memberAreas()->providerPinned(),
            'edit_attribution' => (string) $app->settings()->get('edit_attribution', 'member-areas'),
            'provider_configured' => $app->areaAccess()->configured(),
            'provider_link' => $user !== null ? $app->auth()->providerLink((string) $user['username']) : null,
        ];
    }

    /**
     * @param array<string, mixed>|null $user
     * @return array<string, mixed>
     */
    private static function screenData(App $app, ?array $user): array
    {
        $areas = [];
        foreach ($app->memberAreas()->areas() as $area) {
            $theme = $app->themeContext()->memberAreaTheme($area['id']);
            $areas[] = $area + [
                // Titles and addresses are the area's content too: only for people the provider lets in.
                'pages' => $app->areaAccess()->editCheck($user, MemberAreas::KEY_PREFIX . $area['id'] . '/index.html')['ok']
                    ? $app->pageIndex()->areaPages($area['id']) : [],
                'theme' => $theme,
                'theme_name' => $theme !== null ? (string) ($app->themes()->listThemes()[$theme]['name'] ?? $theme) : '',
                'has_template' => $app->memberAreas()->templatePath($area['id']) !== null
                    || ($theme !== null && is_file($app->themeContext()->templatesDirForMemberArea($area['id']) . '/page.html')),
                'writable' => is_writable($area['dir']),
            ];
        }
        $link = $user !== null ? $app->auth()->providerLink((string) $user['username']) : null;
        $me = $link !== null && $app->areaAccess()->configured() ? $app->areaAccess()->me() : null;
        return [
            'areas' => $areas,
            'provider_configured' => $app->areaAccess()->configured(),
            'provider_link' => $link,
            'provider_me' => $me,
            'is_admin' => !empty($user['is_admin']),
        ];
    }

    private static function plain(string $message): string
    {
        return str_starts_with($message, 'READ-ONLY: ') ? substr($message, 11) : $message;
    }
}
