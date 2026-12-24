<?php
declare(strict_types=1);

namespace WYSite\Controllers;

use WYSite\App;
use WYSite\Http\Flash;
use WYSite\Http\Request;
use WYSite\Http\Response;
use WYSite\Http\Router;
use WYSite\Storage\Revisions;

final class PagesController
{
    public static function register(Router $router, App $app): void
    {
        $router->add('pages', static function (Request $req, ?array $user) use ($app): Response {
            // Lazily publish due scheduled drafts & run due plugin schedules
            $due = $app->ticker()->run('dashboard', true);
            if ($due !== null && $due['drafts'] !== []) {
                Flash::info('Published ' . count($due['drafts']) . ' scheduled draft(s).');
            }
            // One-time upgrades (the footer becomes a shared block); a no-op once done.
            try {
                $upgraded = $user['is_admin'] ? $app->runUpgrades() : null;
                if ($upgraded !== null && !$upgraded['already']) {
                    Flash::info('The footer is now a shared block: edit it on any page. Updated ' . $upgraded['templates'] . ' template(s) and ' . ($upgraded['pages'] + $upgraded['rerendered']) . ' page(s); backup ' . $upgraded['backup_id'] . '.');
                }
            } catch (\Throwable $e) {
                Flash::warning('The footer upgrade did not finish: ' . $e->getMessage());
            }

            $all = $user['is_admin'] ? $app->pageIndex()->all(false) : array_values(array_filter($app->pageIndex()->adoptedPages(), $app->pages()->isEditorPage(...)));
            $counts = [
                'all' => count($all),
                'adopted' => 0,
                'standalone' => 0,
                'posts' => 0,
                'pages' => 0,
                'archives' => 0,
                'drafts' => 0,
                'unlisted' => 0,
                'locked' => 0,
            ];
            $locks = $app->pageLocks();
            foreach ($all as $i => $p) {
                $rule = $locks->ruleFor((string) $p['key']);
                $all[$i]['lock'] = ($rule !== null && $rule['level'] !== 'none') ? $rule : null;
                if ($all[$i]['lock'] !== null) $counts['locked']++;
                if (($p['mode'] ?? '') === 'adopted') $counts['adopted']++;
                else $counts['standalone']++;
                if (($p['kind'] ?? '') === 'blog-post') $counts['posts']++;
                $isArchive = ($p['meta']['wp_archive'] ?? '') !== '';
                if ($isArchive) $counts['archives']++;
                elseif (in_array($p['kind'] ?? '', ['page', 'home'], true)) $counts['pages']++;
                if (!empty($p['is_draft'])) $counts['drafts']++;
                if (!empty($p['is_unlisted'])) $counts['unlisted']++;
            }

            $activeTheme = $app->themes()->getTheme($app->themes()->activeThemeId());
            $homeExists = is_file($app->rootPath() . '/index.html') || is_file($app->rootPath() . '/index.htm');

            return Response::html($app->view()->render('pages/index', [
                'pages' => $all,
                'counts' => $counts,
                'tags' => $app->pageIndex()->allTags(),
                'active_theme' => $activeTheme,
                'home_exists' => $homeExists,
                'url_style' => (string) $app->settings()->get('url_style', 'folder'),
                'permalink_pattern' => (string) $app->settings()->get('permalink_pattern', '{slug}'),
            ], $user, 'pages', 'Pages — WYSite'));
        }, ['methods' => ['GET'], 'auth' => 'user']);

        $router->add('create-page', static function (Request $req, ?array $user) use ($app): Response {
            try {
                $created = $app->pages()->createPage([
                    'title' => $req->inputString('title'),
                    'slug' => $req->inputString('slug'),
                    'kind' => $req->inputString('kind', 'page'),
                    'excerpt' => $req->inputString('excerpt'),
                    'hashtags' => $req->inputString('hashtags'),
                    'date' => $req->inputString('date'),
                    'author' => $req->inputString('author'),
                    'is_draft' => $req->inputBool('is_draft', false),
                    'publish_at' => $req->inputString('publish_at'),
                    'visibility' => $req->inputString('visibility', ''),
                    'add_to_menu' => $req->inputBool('add_to_menu', false),
                    'body' => $req->inputString('body'),
                ], (bool) $user['is_admin']);
                $app->audit()->record($user['username'], 'create-page', $created['key'], ['kind' => $created['kind']], $req->clientIp());
                Flash::success('Created "' . $created['title'] . '" at ' . $created['path'] . '.');
                if ($req->inputBool('open_editor', false)) {
                    return Response::redirect($app->appUrl() . '/index.php?action=preview&path=' . rawurlencode($created['key']));
                }
            } catch (\Throwable $e) {
                Flash::error($e->getMessage());
            }
            return Response::redirect($app->appUrl() . '/index.php?action=pages');
        }, ['methods' => ['POST'], 'auth' => 'user', 'csrf' => true]);

        $router->add('page-details', static function (Request $req, ?array $user) use ($app): Response {
            $key = $req->queryString('path');
            try {
                $page = $app->pages()->readForEditing($key, (bool) $user['is_admin']);
                $revisions = $user['is_admin'] ? $app->revisions()->listFor($page['key']) : [];
                $lock = $app->pageLocks()->ruleFor((string) $page['key']);
                return Response::html($app->view()->render('pages/details', [
                    'page' => $page,
                    'lock' => ($lock !== null && $lock['level'] !== 'none') ? $lock : null,
                    'revisions' => $revisions,
                ], $user, 'pages', $page['title'] . ' — Details'));
            } catch (\Throwable $e) {
                Flash::error($e->getMessage());
                return Response::redirect($app->appUrl() . '/index.php?action=pages');
            }
        }, ['methods' => ['GET'], 'auth' => 'user']);

        $router->add('save-metadata', static function (Request $req, ?array $user) use ($app): Response {
            $key = $req->inputString('path');
            try {
                $updated = $app->pages()->saveMetadata($key, [
                    'title' => $req->inputString('title'),
                    'kind' => $req->inputString('kind'),
                    'excerpt' => $req->inputString('excerpt'),
                    'date' => $req->inputString('date'),
                    'author' => $req->inputString('author'),
                    'image' => $req->inputString('image'),
                    'hashtags' => $req->inputString('hashtags'),
                    'visibility' => $req->inputString('visibility'),
                    'publish_at' => $req->inputString('publish_at'),
                    'exclude_template' => $req->inputBool('exclude_template', false),
                    'admin_blocks' => $req->inputString('admin_blocks'),
                ], (bool) $user['is_admin']);

                if ($user['is_admin']) {
                    // Keep .htaccess unlisted X-Robots-Tag block synchronized
                    $unlistedUrls = array_values(array_map(
                        static fn(array $p): string => (string) $p['url'],
                        array_filter($app->pageIndex()->allPublicPages(false), static fn(array $p): bool => !empty($p['is_unlisted']))
                    ));
                    $app->rootHtaccess()->syncUnlistedHeaders($unlistedUrls);
                }

                $app->audit()->record($user['username'], 'save-metadata', $updated['key'], [], $req->clientIp());
                Flash::success('Saved page details.');
                return Response::redirect($app->appUrl() . '/index.php?action=page-details&path=' . rawurlencode($updated['key']));
            } catch (\Throwable $e) {
                Flash::error($e->getMessage());
                return Response::redirect($app->appUrl() . '/index.php?action=page-details&path=' . rawurlencode($key));
            }
        }, ['methods' => ['POST'], 'auth' => 'user', 'csrf' => true]);

        $router->add('publish-draft', static function (Request $req, ?array $user) use ($app): Response {
            try {
                $pub = $app->pages()->publishDraft($req->inputString('path'), (bool) $user['is_admin']);
                $app->audit()->record($user['username'], 'publish-draft', $pub['key'], [], $req->clientIp());
                Flash::success('Published "' . $pub['title'] . '" live at /' . $pub['url']);
                return Response::redirect($app->appUrl() . '/index.php?action=page-details&path=' . rawurlencode($pub['key']));
            } catch (\Throwable $e) {
                Flash::error($e->getMessage());
                return Response::redirect($app->appUrl() . '/index.php?action=pages');
            }
        }, ['methods' => ['POST'], 'auth' => 'user', 'csrf' => true]);

        $router->add('unpublish-page', static function (Request $req, ?array $user) use ($app): Response {
            try {
                $draft = $app->pages()->unpublishPage($req->inputString('path'));
                $app->audit()->record($user['username'], 'unpublish-page', $draft['key'], [], $req->clientIp());
                Flash::success('Moved "' . $draft['title'] . '" back to private drafts.');
                return Response::redirect($app->appUrl() . '/index.php?action=page-details&path=' . rawurlencode($draft['key']));
            } catch (\Throwable $e) {
                Flash::error($e->getMessage());
                return Response::redirect($app->appUrl() . '/index.php?action=pages');
            }
        }, ['methods' => ['POST'], 'auth' => 'admin', 'csrf' => true]);

        $router->add('move-page', static function (Request $req, ?array $user) use ($app): Response {
            $key = $req->inputString('path');
            try {
                $moved = $app->pages()->movePage($key, $req->inputString('new_slug'));
                $app->audit()->record($user['username'], 'move-page', $key . ' -> ' . $moved['key'], [], $req->clientIp());
                Flash::success('Moved page to ' . $moved['path'] . ' (old address redirects automatically).');
                return Response::redirect($app->appUrl() . '/index.php?action=page-details&path=' . rawurlencode($moved['key']));
            } catch (\Throwable $e) {
                Flash::error($e->getMessage());
                return Response::redirect($app->appUrl() . '/index.php?action=page-details&path=' . rawurlencode($key));
            }
        }, ['methods' => ['POST'], 'auth' => 'admin', 'csrf' => true]);

        $router->add('duplicate-page', static function (Request $req, ?array $user) use ($app): Response {
            try {
                $copy = $app->pages()->duplicatePage($req->inputString('path'), $req->inputString('new_slug'));
                $app->audit()->record($user['username'], 'duplicate-page', $copy['key'], [], $req->clientIp());
                Flash::success('Duplicated page to ' . $copy['path'] . '.');
            } catch (\Throwable $e) {
                Flash::error($e->getMessage());
            }
            return Response::redirect($app->appUrl() . '/index.php?action=pages');
        }, ['methods' => ['POST'], 'auth' => 'admin', 'csrf' => true]);

        $router->add('delete-page', static function (Request $req, ?array $user) use ($app): Response {
            $key = $req->inputString('path');
            try {
                $app->pages()->deletePage($key);
                $app->audit()->record($user['username'], 'delete-page', $key, [], $req->clientIp());
                $app->plugins()->emit('page.deleted', ['path' => $key]);
                Flash::success('Deleted ' . $key . ' (a revision snapshot was saved first).');
            } catch (\Throwable $e) {
                Flash::error($e->getMessage());
            }
            return Response::redirect($app->appUrl() . '/index.php?action=pages');
        }, ['methods' => ['POST'], 'auth' => 'admin', 'csrf' => true]);

        $router->add('adopt-page', static function (Request $req, ?array $user) use ($app): Response {
            $key = $req->inputString('path');
            $mode = $req->inputString('mode', 'theme');
            try {
                if ($mode === 'in_place') {
                    $app->pages()->adoptPageInPlace($key);
                    Flash::success('Added editable block markers in place (original styling preserved).');
                } elseif (\WYSite\Content\MemberAreas::isAreaKey($key)) {
                    // A member-area page joins its area's own theme, never the site's.
                    $app->actAs($user);
                    $app->pages()->adoptAreaPage($key);
                    Flash::success('The page now uses its area\'s theme.');
                } else {
                    $app->pages()->adoptPageIntoTheme($key, null, null, $req->inputBool('clean_markup', false));
                    $app->blog()->rebuildAll();
                    Flash::success('Adopted page into your active theme (URL preserved).');
                }
                $app->audit()->record($user['username'], 'adopt-page', $key, ['mode' => $mode], $req->clientIp());
            } catch (\Throwable $e) {
                Flash::error($e->getMessage());
            }
            $back = $req->inputString('back', 'pages');
            return Response::redirect($app->appUrl() . '/index.php?action=' . ($back === 'details' ? ('page-details&path=' . rawurlencode($key)) : 'pages'));
        }, ['methods' => ['POST'], 'auth' => 'admin', 'csrf' => true]);

        $router->add('detach-page', static function (Request $req, ?array $user) use ($app): Response {
            $key = $req->inputString('path');
            try {
                if (\WYSite\Content\MemberAreas::isAreaKey($key)) {
                    $app->actAs($user);
                    $app->pages()->detachAreaPage($key);
                } else {
                    $app->pages()->detachFromTheme($key);
                }
                $app->audit()->record($user['username'], 'detach-page', $key, [], $req->clientIp());
                Flash::success('Detached page from theme (future theme changes will leave this page untouched).');
            } catch (\Throwable $e) {
                Flash::error($e->getMessage());
            }
            return Response::redirect($app->appUrl() . '/index.php?action=page-details&path=' . rawurlencode($key));
        }, ['methods' => ['POST'], 'auth' => 'admin', 'csrf' => true]);

        $router->add('bulk-pages', static function (Request $req, ?array $user) use ($app): Response {
            $op = $req->inputString('bulk_op');
            $selected = $req->input('paths', []);
            if (!is_array($selected) || $selected === []) {
                Flash::warning('Select at least one page first.');
                return Response::redirect($app->appUrl() . '/index.php?action=pages');
            }

            if ($op === 'adopt' && count($selected) > 1 && $app->importRetirement()->isRetired()) {
                Flash::warning('Use Tools → Import → Adopt to confirm adopting multiple pages.');
                return Response::redirect($app->appUrl() . '/index.php?action=import-adopt');
            }
            $done = 0;
            $errors = 0;
            $locked = 0;
            if (in_array($op, ['delete', 'adopt', 'detach'], true)) {
                $app->backups()->create('bulk-' . $op);
            }
            foreach ($selected as $key) {
                $key = (string) $key;
                try {
                    $acted = true;
                    if ($op === 'delete') {
                        $app->pages()->deletePage($key);
                    } elseif ($op === 'publish' && $app->paths()->isDraftPath($key)) {
                        $app->pages()->publishDraft($key);
                    } elseif ($op === 'unpublish' && !$app->paths()->isDraftPath($key)) {
                        $app->pages()->unpublishPage($key);
                    } elseif ($op === 'adopt' && $user['is_admin']) {
                        $app->pages()->adoptPageIntoTheme($key);
                    } elseif ($op === 'detach' && $user['is_admin']) {
                        $app->pages()->detachFromTheme($key);
                    } else {
                        $acted = false; // not applicable (e.g. publishing a live page, or not an admin)
                    }
                    $acted ? $done++ : $errors++;
                } catch (\WYSite\Security\LockedException) {
                    $locked++;
                } catch (\Throwable) {
                    $errors++;
                }
            }
            if ($op === 'adopt') {
                $app->blog()->rebuildAll();
            }
            Flash::success("Bulk action ({$op}) completed on {$done} page(s)" . ($errors ? " ({$errors} skipped)" : '')
                . ($locked ? " ({$locked} locked, left as they were)" : '') . '.');
            return Response::redirect($app->appUrl() . '/index.php?action=pages');
        }, ['methods' => ['POST'], 'auth' => 'admin', 'csrf' => true]);

        $router->add('revision-diff', static function (Request $req, ?array $user) use ($app): Response {
            $key = $req->queryString('path');
            $revId = $req->queryString('rev');
            try {
                $page = $app->pages()->readForEditing($key, true);
                $oldHtml = $app->revisions()->read($page['key'], $revId);
                $diff = Revisions::diffLines($oldHtml, $page['html']);
                return Response::html($app->view()->render('pages/diff', [
                    'page' => $page,
                    'rev_id' => $revId,
                    'diff' => $diff,
                ], $user, 'pages', 'Revision Diff — ' . $page['title']));
            } catch (\Throwable $e) {
                Flash::error($e->getMessage());
                return Response::redirect($app->appUrl() . '/index.php?action=page-details&path=' . rawurlencode($key));
            }
        }, ['methods' => ['GET'], 'auth' => 'admin']);

        $router->add('revision-restore', static function (Request $req, ?array $user) use ($app): Response {
            $key = $req->inputString('path');
            $revId = $req->inputString('rev');
            try {
                $page = $app->pages()->readForEditing($key, true);
                $oldHtml = $app->revisions()->read($page['key'], $revId);
                $app->fs()->writeSitePage((string) $page['abs_path'], $oldHtml, false);
                $app->audit()->record($user['username'], 'revision-restore', $page['key'], ['rev' => $revId], $req->clientIp());
                Flash::success('Restored revision ' . $revId . '.');
            } catch (\Throwable $e) {
                Flash::error($e->getMessage());
            }
            return Response::redirect($app->appUrl() . '/index.php?action=page-details&path=' . rawurlencode($key));
        }, ['methods' => ['POST'], 'auth' => 'admin', 'csrf' => true]);
    }
}
