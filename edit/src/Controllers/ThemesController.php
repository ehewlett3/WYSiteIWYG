<?php
declare(strict_types=1);

namespace WYSite\Controllers;

use WYSite\App;
use WYSite\Http\Flash;
use WYSite\Http\Request;
use WYSite\Http\Response;
use WYSite\Http\Router;
use WYSite\Themes\ThemeManager;

final class ThemesController
{
    public static function register(Router $router, App $app): void
    {
        $router->add('themes', static function (Request $req, ?array $user) use ($app): Response {
            $themes = $app->themes()->listThemes();
            $activeId = $app->themes()->activeThemeId();
            $activeTheme = $themes[$activeId] ?? reset($themes);
            $savedVars = $app->settings()->themeVariables($activeId);
            $aiCfg = $app->ai()->config(true);

            // Pick up to 4 real site pages for the 4-up preview modal (home, page, post, blog)
            $samplePages = ['home' => null, 'page' => null, 'blog-post' => null, 'blog' => null];
            foreach ($app->pageIndex()->allPublicPages(false) as $p) {
                $k = (string) $p['kind'];
                if (array_key_exists($k, $samplePages) && $samplePages[$k] === null) {
                    $samplePages[$k] = (string) $p['key'];
                }
            }

            return Response::html($app->view()->render('themes/index', [
                'themes' => $themes,
                'active_id' => $activeId,
                'active_theme' => $activeTheme,
                'saved_vars' => $savedVars,
                'ai_configured' => !empty($aiCfg['has_key']),
                'sample_pages' => array_filter($samplePages),
                'standalone_pages' => $app->pageIndex()->standalonePages(),
                'adopted_count' => count($app->pageIndex()->adoptedPages(true, false)),
                'active_job_id' => trim($req->queryString('job')),
                'area_themes' => $app->themeContext()->areas(),
                'member_areas' => $app->memberAreas()->areas(),
                'member_area_themes' => $app->themeContext()->memberAreaThemes(),
            ], $user, 'themes', 'Themes — WYSite'));
        }, ['methods' => ['GET'], 'auth' => 'admin']);

        $router->add('theme-preview-css', static function (Request $req) use ($app): Response {
            try {
                $css = $app->themes()->renderThemeCssForPreview($req->queryString('theme'));
                return new Response(200, $css, ['Content-Type' => 'text/css; charset=UTF-8', 'Cache-Control' => 'no-store']);
            } catch (\Throwable) {
                return new Response(404, '/* Theme not found */', ['Content-Type' => 'text/css; charset=UTF-8']);
            }
        }, ['methods' => ['GET'], 'auth' => 'admin', 'response' => 'raw', 'csp' => 'none']);

        $router->add('theme-apply', static function (Request $req, ?array $user) use ($app): Response {
            $themeId = trim($req->inputString('theme_id'));
            try {
                $job = $app->jobs()->create('apply-theme', 'Apply theme "' . $themeId . '"', ['theme_id' => $themeId], $user['username']);
                $app->audit()->record($user['username'], 'theme-apply', $themeId, ['job_id' => $job['id']], $req->clientIp());
                return Response::redirect($app->appUrl() . '/index.php?action=themes&job=' . rawurlencode($job['id']));
            } catch (\Throwable $e) {
                Flash::error($e->getMessage());
                return Response::redirect($app->appUrl() . '/index.php?action=themes');
            }
        }, ['methods' => ['POST'], 'auth' => 'admin', 'csrf' => true]);

        $router->add('theme-customize', static function (Request $req, ?array $user) use ($app): Response {
            $themeId = trim($req->inputString('theme_id')) ?: $app->themes()->activeThemeId();
            try {
                $theme = $app->themes()->getTheme($themeId);
                $submitted = $req->input('vars', []);
                $clean = [];
                if (is_array($submitted)) {
                    foreach ((array) ($theme['variables'] ?? []) as $def) {
                        $name = (string) $def['name'];
                        if (isset($submitted[$name])) {
                            $val = ThemeManager::sanitizeCssVarValue((string) $submitted[$name]);
                            if ($val !== '') {
                                $clean[$name] = $val;
                            }
                        }
                    }
                }
                $app->settings()->saveThemeVariables($themeId, $clean);
                if ($themeId === $app->themes()->activeThemeId()) {
                    $app->themes()->publishStylesheet($themeId, $theme);
                }
                if (in_array($themeId, $app->themeContext()->areaThemes(), true)) {
                    $app->themes()->publishStylesheet($themeId, $theme, ltrim(\WYSite\Themes\ThemeContext::cssHrefForTheme($themeId), '/'));
                }
                foreach ($app->themeContext()->memberAreaThemes() as $areaId => $usedTheme) {
                    if ($usedTheme === $themeId) {
                        $app->themes()->publishMemberAreaStylesheet($areaId, $themeId, $app->themeContext(), $theme);
                    }
                }
                Flash::success('Saved theme customization (updated /assets/site.css).');
            } catch (\Throwable $e) {
                Flash::error($e->getMessage());
            }
            return Response::redirect($app->appUrl() . '/index.php?action=themes');
        }, ['methods' => ['POST'], 'auth' => 'admin', 'csrf' => true]);

        $router->add('theme-copy', static function (Request $req, ?array $user) use ($app): Response {
            if (!$req->inputBool('rights_confirmed', false)) {
                Flash::error('Please confirm you have permission to reuse this site\'s design.');
                return Response::redirect($app->appUrl() . '/index.php?action=themes');
            }
            try {
                $res = $app->themeCopier()->copyFromUrl($req->inputString('url'), $req->inputString('name', 'Copied Theme'));
                $app->audit()->record($user['username'], 'theme-copy', $res['theme_id'], ['url' => $req->inputString('url')], $req->clientIp());
                Flash::success('Built self-contained theme "' . $res['theme_id'] . '" from ' . $res['pages_sampled'] . ' sampled page(s). Preview it below before applying.');
            } catch (\Throwable $e) {
                Flash::error($e->getMessage());
            }
            return Response::redirect($app->appUrl() . '/index.php?action=themes');
        }, ['methods' => ['POST'], 'auth' => 'admin', 'csrf' => true]);

        $router->add('theme-ai-generate', static function (Request $req, ?array $user) use ($app): Response {
            try {
                $job = $app->jobs()->create('ai-theme', 'AI Theme: ' . $req->inputString('name', 'Custom'), [
                    'mode' => 'generate',
                    'name' => $req->inputString('name', 'AI Studio Theme'),
                    'brief' => $req->inputString('brief'),
                ], $user['username']);
                return Response::redirect($app->appUrl() . '/index.php?action=themes&job=' . rawurlencode($job['id']));
            } catch (\Throwable $e) {
                Flash::error($e->getMessage());
                return Response::redirect($app->appUrl() . '/index.php?action=themes');
            }
        }, ['methods' => ['POST'], 'auth' => 'admin', 'csrf' => true]);

        $router->add('theme-ai-revise', static function (Request $req, ?array $user) use ($app): Response {
            try {
                $themeId = $req->inputString('theme_id');
                $job = $app->jobs()->create('ai-theme', 'AI Revise: ' . $themeId, [
                    'mode' => 'revise',
                    'theme_id' => $themeId,
                    'brief' => $req->inputString('feedback'),
                ], $user['username']);
                return Response::redirect($app->appUrl() . '/index.php?action=themes&job=' . rawurlencode($job['id']));
            } catch (\Throwable $e) {
                Flash::error($e->getMessage());
                return Response::redirect($app->appUrl() . '/index.php?action=themes');
            }
        }, ['methods' => ['POST'], 'auth' => 'admin', 'csrf' => true]);

        $router->add('theme-ai-revert', static function (Request $req, ?array $user) use ($app): Response {
            try {
                $themeId = $req->inputString('theme_id');
                $versions = $app->themes()->listVersions($themeId);
                if ($versions === []) {
                    throw new \RuntimeException('No previous version available.');
                }
                $app->themes()->revertVersion($themeId, $req->inputString('version_id') ?: $versions[0]['id']);
                Flash::success('Reverted theme "' . $themeId . '" to previous version.');
            } catch (\Throwable $e) {
                Flash::error($e->getMessage());
            }
            return Response::redirect($app->appUrl() . '/index.php?action=themes');
        }, ['methods' => ['POST'], 'auth' => 'admin', 'csrf' => true]);

        $router->add('theme-build-local', static function (Request $req, ?array $user) use ($app): Response {
            try {
                $id = $app->themeImporter()->buildSingleTemplateFromLocal(
                    $req->inputString('theme_id', 'custom-theme'),
                    $req->inputString('theme_name', 'Custom Theme'),
                    $req->inputString('page_path'),
                    $req->inputString('kind', 'page'),
                    $req->inputString('menu_selector', 'nav'),
                    $req->inputString('content_selector', 'main')
                );
                Flash::success('Saved template into theme "' . $id . '".');
            } catch (\Throwable $e) {
                Flash::error($e->getMessage());
            }
            return Response::redirect($app->appUrl() . '/index.php?action=themes');
        }, ['methods' => ['POST'], 'auth' => 'admin', 'csrf' => true]);

        $router->add('theme-export', static function (Request $req) use ($app): Response {
            try {
                $id = $req->queryString('theme');
                $zip = $app->themePackage()->exportThemeZip($id);
                return Response::download($zip, 'wysite-theme-' . $id . '.zip', 'application/zip');
            } catch (\Throwable $e) {
                Flash::error($e->getMessage());
                return Response::redirect($app->appUrl() . '/index.php?action=themes');
            }
        }, ['methods' => ['GET'], 'auth' => 'admin', 'response' => 'raw', 'csp' => 'none']);

        $router->add('theme-import', static function (Request $req, ?array $user) use ($app): Response {
            try {
                $file = $req->file('theme_zip');
                if ($file === null || (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
                    throw new \RuntimeException('Please upload a valid theme .zip file.');
                }
                $id = $app->themePackage()->importThemeZip((string) $file['tmp_name'], $req->inputString('theme_id') ?: null);
                $app->audit()->record($user['username'], 'theme-import', $id, [], $req->clientIp());
                Flash::success('Installed theme "' . $id . '". Preview or apply it below.');
            } catch (\Throwable $e) {
                Flash::error($e->getMessage());
            }
            return Response::redirect($app->appUrl() . '/index.php?action=themes');
        }, ['methods' => ['POST'], 'auth' => 'admin', 'csrf' => true]);

        // Area themes (THM-A): a folder of the site uses another theme. Saving publishes and re-renders.
        $router->add('theme-areas-save', static function (Request $req, ?array $user) use ($app): Response {
            $rows = $req->input('areas', []);
            $raw = [];
            foreach (is_array($rows) ? $rows : [] as $row) {
                if (is_array($row) && trim((string) ($row['path'] ?? '')) !== '' && empty($row['remove'])) {
                    $raw[] = ['path' => (string) $row['path'], 'theme' => trim((string) ($row['theme'] ?? ''))];
                }
            }
            $check = \WYSite\Themes\ThemeContext::validate($raw, array_keys($app->themes()->listThemes()), $app->themes()->activeThemeId());
            if ($check['errors'] !== []) {
                Flash::error('Not saved. ' . implode(' ', $check['errors']));
                return Response::redirect($app->appUrl() . '/index.php?action=themes#ws-area-themes');
            }
            try {
                $res = $app->themes()->applyAreaThemes($check['areas'], $app->themeContext());
                $app->audit()->record($user['username'], 'theme-areas-save', 'area themes', ['areas' => $check['areas'], 'backup_id' => $res['backup_id']], $req->clientIp());
                Flash::success('Saved ' . count($check['areas']) . ' area theme(s); re-rendered ' . $res['pages_updated'] . ' page(s). Backup ' . $res['backup_id'] . '.');
            } catch (\Throwable $e) {
                Flash::error($e->getMessage());
            }
            return Response::redirect($app->appUrl() . '/index.php?action=themes#ws-area-themes');
        }, ['methods' => ['POST'], 'auth' => 'admin', 'csrf' => true]);

        // Member-area themes: a member area (PA-1) uses a theme instead of its own look. Saving publishes it into the
        // area and re-renders the pages adopted into it.
        $router->add('theme-member-areas-save', static function (Request $req, ?array $user) use ($app): Response {
            $app->actAs($user);
            $back = Response::redirect($app->appUrl() . '/index.php?action=themes#ws-member-area-themes');
            $check = \WYSite\Themes\ThemeContext::validateMemberThemes(
                $req->input('member_themes', []),
                array_keys($app->memberAreas()->areas()),
                array_keys($app->themes()->listThemes())
            );
            if ($check['errors'] !== []) {
                Flash::error('Not saved. ' . implode(' ', $check['errors']));
                return $back;
            }
            try {
                $res = $app->themes()->applyMemberAreaThemes($check['themes'], $app->themeContext());
                $app->audit()->record($user['username'], 'theme-member-areas-save', 'member-area themes', ['themes' => $check['themes'], 'backup_id' => $res['backup_id']], $req->clientIp());
                Flash::success('Saved the member areas\' themes; re-rendered ' . $res['pages_updated'] . ' page(s)'
                    . ($res['pages_skipped'] > 0 ? ', and left ' . $res['pages_skipped'] . ' as they were (locked, or the portal didn\'t allow the edit: sign in to it in this browser and save again)' : '')
                    . '. Backup ' . $res['backup_id'] . '.');
            } catch (\Throwable $e) {
                Flash::error($e->getMessage());
            }
            return $back;
        }, ['methods' => ['POST'], 'auth' => 'admin', 'csrf' => true]);

        $router->add('theme-delete', static function (Request $req, ?array $user) use ($app): Response {
            try {
                $id = $req->inputString('theme_id');
                $app->themes()->deleteTheme($id);
                $app->audit()->record($user['username'], 'theme-delete', $id, [], $req->clientIp());
                Flash::success('Deleted theme "' . $id . '".');
            } catch (\Throwable $e) {
                Flash::error($e->getMessage());
            }
            return Response::redirect($app->appUrl() . '/index.php?action=themes');
        }, ['methods' => ['POST'], 'auth' => 'admin', 'csrf' => true]);
    }
}
