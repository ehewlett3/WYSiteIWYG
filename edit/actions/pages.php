<?php
declare(strict_types=1);

/**
 * Pages: preview, details, create/move/publish/delete, revisions, and the Dashboard view.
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

$routes['preview'] = [
    'methods' => ['GET'],
    'auth' => 'user',
    'handler' => static function (array $ctx): void {
        [
            'app' => $app,
            'repository' => $repository,
            'generator' => $generator,
            'themes' => $themes,
            'appUrl' => $appUrl,
            'rootPath' => $rootPath,
            'siteBaseUrl' => $siteBaseUrl,
            'user' => $user,
        ] = $ctx;

        $path = (string) ($_GET['path'] ?? 'index.html');
        $previewTheme = trim((string) ($_GET['theme'] ?? ''));

        // The preview renders the site's own (possibly imported) HTML in the app
        // origin; a strict nonce/strict-dynamic CSP stops any script that arrives
        // with that HTML from running with the session/CSRF token in reach.
        \WYSiteIWYG\send_csp('preview');
        $nonce = \WYSiteIWYG\csp_nonce();

        if ($previewTheme !== '') {
            $page = $repository->getPage($path);
            $themes->assertThemeIsValid($previewTheme);
            $theme = $themes->getTheme($previewTheme);
            $html = $generator->renderPageForTheme($path, $previewTheme, $themes->previewStylesheetHref($previewTheme, $appUrl));
            echo $repository->renderPreviewHtmlFromSource(
                $path,
                $html,
                $appUrl,
                $siteBaseUrl,
                Csrf::token(),
                $user['username'],
                [
                    'previewThemeId' => $previewTheme,
                    'previewThemeName' => $theme['name'],
                    'pageKind' => $page['kind'],
                    'activeTemplatePath' => $repository->activeTemplateRelativePath($page['kind']),
                    'selectionSaveEnabled' => false,
                    'isAdmin' => !empty($user['is_admin']),
                ],
                $nonce
            );
        } else {
            // THM-H: admins get template elements tagged with ids, so a selected
            // header/footer section is saved to the right template element.
            $page = $repository->getPage($path);
            $annotated = !empty($user['is_admin']) && $page['blocks'] !== [] ? $generator->renderPageWithTemplateIds($page['path']) : null;
            if ($annotated !== null) {
                $templateFile = $rootPath . '/' . $repository->activeTemplateRelativePath($repository->effectiveTemplateKind($page['kind']));
                echo $repository->renderPreviewHtmlFromSource($page['path'], $annotated, $appUrl, $siteBaseUrl, Csrf::token(), $user['username'], [
                    'pageKind' => $page['kind'],
                    'activeTemplatePath' => $repository->activeTemplateRelativePath($repository->effectiveTemplateKind($page['kind'])),
                    'selectionSaveEnabled' => true,
                    'fileHash' => sha1($page['html']),
                    'templateHash' => is_file($templateFile) ? sha1((string) file_get_contents($templateFile)) : '',
                    'isAdmin' => true,
                    'lockHolder' => $app['locks']->holder($page['path'], (string) $user['username']),
                ], $nonce);
            } else {
                echo $repository->renderPreviewHtml($path, $appUrl, $siteBaseUrl, Csrf::token(), $user['username'], $nonce, [
                    'isAdmin' => !empty($user['is_admin']),
                    'lockHolder' => $app['locks']->holder($page['path'], (string) $user['username']),
                ]);
            }
        }
        return;
    },
];

$routes['pages-index'] = [
    'methods' => ['GET'],
    'auth' => 'user',
    'response' => 'json',
    'handler' => static function (array $ctx): void {
        ['repository' => $repository] = $ctx;

        // Published pages for the editor's link picker, as base-relative URLs.
        $index = [];
        foreach ($repository->listPages() as $indexPage) {
            if (($indexPage['paged'] ?? '') !== '') {
                continue;
            }
            $url = ltrim((string) $indexPage['url'], '/');
            $index[] = ['title' => (string) $indexPage['title'], 'url' => $url === '' ? './' : $url, 'kind' => $indexPage['kind']];
        }
        usort($index, static fn(array $a, array $b): int => strcasecmp($a['title'], $b['title']));
        json_response(['ok' => true, 'pages' => $index]);
    },
];

$routes['create-page'] = [
    'methods' => ['POST'],
    'auth' => 'user',
    'rejectMessage' => 'The page creation request was rejected.',
    'handler' => static function (array $ctx): void {
        ['generator' => $generator, 'appUrl' => $appUrl] = $ctx;

        $title = trim((string) ($_POST['title'] ?? ''));
        $isDraft = !empty($_POST['draft']);
        $path = $generator->createPage($title, (string) ($_POST['slug'] ?? ''), $isDraft);
        if (!empty($_POST['add_to_menu'])) {
            $generator->addMenuLink($path, $title);
        }
        Flash::push('success', ($isDraft ? 'Created a draft of ' : 'Created ') . \WYSiteIWYG\SitePath::publicPath($path) . ($isDraft ? ' — it stays private until you publish it from Page details.' : '.'));
        redirect($appUrl . '/index.php?action=preview&path=' . rawurlencode($path));
    },
];

$routes['create-post'] = [
    'methods' => ['POST'],
    'auth' => 'user',
    'rejectMessage' => 'The blog creation request was rejected.',
    'handler' => static function (array $ctx): void {
        ['generator' => $generator, 'appUrl' => $appUrl] = $ctx;

        $isDraft = !empty($_POST['draft']);
        $path = $generator->createBlogPost(
            (string) ($_POST['title'] ?? ''),
            (string) ($_POST['slug'] ?? ''),
            (string) ($_POST['excerpt'] ?? ''),
            (string) ($_POST['hashtags'] ?? '#blog'),
            null,
            $isDraft
        );
        if (!empty($_POST['add_to_menu'])) {
            $generator->addMenuLink($path, trim((string) ($_POST['title'] ?? '')));
        }
        Flash::push('success', $isDraft
            ? 'Created a draft post. It stays off the blog and feeds until you publish it from Page details.'
            : 'Created ' . $path . ' and refreshed the hashtag landing pages.');
        redirect($appUrl . '/index.php?action=preview&path=' . rawurlencode($path));
    },
];

$routes['bulk-pages'] = [
    'methods' => ['POST'],
    'auth' => 'user',
    'rejectMessage' => 'The request was rejected.',
    'handler' => static function (array $ctx): void {
        [
            'repository' => $repository,
            'generator' => $generator,
            'appUrl' => $appUrl,
            'backups' => $backups,
        ] = $ctx;

        $bulk = (string) ($_POST['bulk'] ?? '');
        $paths = array_values(array_filter((array) ($_POST['paths'] ?? []), 'is_string'));
        if ($paths === [] || !in_array($bulk, ['rebuild', 'exclude', 'include', 'delete'], true)) {
            throw new RuntimeException('Select at least one page and an action.');
        }
        $backups->create('bulk-' . $bulk);
        $done = 0;
        foreach ($paths as $bulkPath) {
            $bulkPage = $repository->getPage($bulkPath);
            if ($bulk === 'delete') {
                if ($bulkPage['path'] === 'index.html') {
                    continue;
                }
                $generator->deletePage($bulkPage['path']);
            } elseif ($bulk === 'rebuild') {
                $generator->rebuildPage($bulkPage['path']);
            } else {
                $repository->updateMetadata($bulkPage['path'], ['exclude_template' => $bulk === 'exclude' ? '1' : '']);
            }
            $done++;
        }
        if ($bulk === 'delete') {
            $generator->rebuildTagPages();
        }
        Flash::push('success', ucfirst($bulk === 'rebuild' ? 'rebuilt' : ($bulk === 'delete' ? 'deleted' : ($bulk === 'exclude' ? 'excluded' : 'included'))) . ' ' . $done . ' page(s).');
        redirect_to_view($appUrl, 'dashboard');
    },
];

$routes['dismiss-checklist'] = [
    'methods' => ['POST'],
    'auth' => 'admin',
    'rejectMessage' => 'The request was rejected.',
    'handler' => static function (array $ctx): void {
        ['appUrl' => $appUrl, 'settings' => $settings] = $ctx;

        $settings->update(['checklist_dismissed' => true]);
        redirect_to_view($appUrl, 'dashboard');
    },
];

$routes['set-block-access'] = [
    'methods' => ['POST'],
    'auth' => 'admin',
    'rejectMessage' => 'The request was rejected.',
    'handler' => static function (array $ctx): void {
        ['repository' => $repository, 'appUrl' => $appUrl] = $ctx;

        $path = (string) ($_POST['path'] ?? '');
        $page = $repository->getPage($path);
        $names = array_column($page['blocks'], 'name');
        $chosen = array_values(array_intersect($names, (array) ($_POST['admin_blocks'] ?? [])));
        $repository->updateMetadata($page['path'], ['admin_blocks' => implode(',', $chosen)]);
        Flash::push('success', $chosen === [] ? 'All blocks are editable by editors again.' : 'Raw-HTML (admin-only) blocks: ' . implode(', ', $chosen) . '.');
        redirect($appUrl . '/index.php?action=metadata&path=' . rawurlencode($page['path']));
    },
];

$routes['publish-page'] = [
    'methods' => ['POST'],
    'auth' => 'user',
    'rejectMessage' => 'The page request was rejected.',
    'handler' => static function (array $ctx): void {
        ['generator' => $generator, 'appUrl' => $appUrl, 'action' => $action] = $ctx;

        $path = (string) ($_POST['path'] ?? '');
        if ($action === 'publish-page') {
            $public = $generator->publishDraft($path);
            Flash::push('success', 'Published ' . $public . '.');
            redirect($appUrl . '/index.php?action=metadata&path=' . rawurlencode($public));
        }
        if ($action === 'unpublish-page') {
            $draft = $generator->unpublishPage($path);
            Flash::push('success', 'Unpublished. The page is now a private draft.');
            redirect($appUrl . '/index.php?action=metadata&path=' . rawurlencode($draft));
        }
        if ($action === 'move-page') {
            $moved = $generator->movePage($path, (string) ($_POST['slug'] ?? ''));
            Flash::push('success', 'Moved to ' . \WYSiteIWYG\SitePath::publicPath($moved) . (\WYSiteIWYG\SitePath::isDraft($moved) ? '.' : '. The old address redirects to the new one and menu links were updated.'));
            redirect($appUrl . '/index.php?action=metadata&path=' . rawurlencode($moved));
        }

        $warning = $generator->deletePage($path);
        Flash::push($warning === null ? 'success' : 'error', 'Deleted ' . \WYSiteIWYG\SitePath::publicPath($path) . '. Its last version is kept in the page history.' . ($warning !== null ? "\n- " . $warning : ''));
        redirect_to_view($appUrl, 'dashboard');
    },
];
$routes['unpublish-page'] = $routes['publish-page'];
$routes['move-page'] = $routes['publish-page'];
$routes['delete-page'] = $routes['publish-page'];

$routes['metadata'] = [
    'methods' => ['GET'],
    'auth' => 'user',
    'handler' => static function (array $ctx): void {
        [
            'repository' => $repository,
            'appUrl' => $appUrl,
            'siteBaseUrl' => $siteBaseUrl,
            'siteTitle' => $siteTitle,
            'revisions' => $revisions,
            'user' => $user,
        ] = $ctx;

        $path = (string) ($_GET['path'] ?? '');
        $page = $repository->getPage($path);
        $meta = $page['meta'];

        ob_start();
        ?>
        <main class="wysite-dashboard">
          <section class="wysite-panel">
            <div class="wysite-panel__heading">
              <div>
                <p class="wysite-kicker">Page details</p>
                <h2><?= h($meta['title'] ?? $page['path']) ?></h2>
              </div>
              <a class="wysite-button wysite-button--ghost" href="<?= h($appUrl) ?>/index.php?action=preview&path=<?= rawurlencode($page['path']) ?>">Back to page</a>
            </div>
            <?php $isTagIndex = ($meta['generated'] ?? '') === 'tag-index'; ?>
            <?php $publicUrl = public_page_url($siteBaseUrl, \WYSiteIWYG\SitePath::publicPath($page['path'])); ?>
            <p class="wysite-muted">Public URL<?= \WYSiteIWYG\SitePath::isDraft($page['path']) ? ' (once published)' : '' ?>: <a href="<?= h($publicUrl) ?>" target="_blank" rel="noreferrer"><code><?= h($publicUrl) ?></code></a> · File: <code><?= h($page['path']) ?></code></p>

            <form method="post" action="<?= h($appUrl) ?>/index.php?action=save-metadata" class="wysite-form">
              <input type="hidden" name="csrf_token" value="<?= h(Csrf::token()) ?>">
              <input type="hidden" name="path" value="<?= h($page['path']) ?>">
              <label>
                <span>Title</span>
                <input type="text" name="title" required value="<?= h((string) ($meta['title'] ?? '')) ?>">
              </label>
              <?php if ($isTagIndex): ?>
                <p class="wysite-muted">Type: <?= h(kind_label('blog')) ?> (generated from hashtags)</p>
              <?php else: ?>
              <label>
                <span>Type</span>
                <select name="kind" class="wysite-theme-select">
                  <?php $typeOptions = $page['path'] === 'index.html' ? ['home', 'page', 'blog-post'] : ['page', 'blog-post']; ?>
                  <?php foreach ($typeOptions as $option): ?>
                    <option value="<?= h($option) ?>"<?= $page['kind'] === $option ? ' selected' : '' ?>><?= h(kind_label($option)) ?></option>
                  <?php endforeach; ?>
                </select>
              </label>
              <p class="wysite-muted">Blog posts show a date and appear on <code>/blog/</code> and on a landing page for each hashtag (e.g. <code>#launch</code> → <code>/launch/</code>). Pages ignore hashtags. Changing the type re-renders this page with the matching template; its content is kept.</p>
              <?php endif; ?>
              <label>
                <span>Excerpt / snippet</span>
                <textarea name="excerpt" rows="3"><?= h((string) ($meta['excerpt'] ?? '')) ?></textarea>
              </label>
              <label>
                <span>Date</span>
                <input type="date" name="date" value="<?= h((string) ($meta['date'] ?? '')) ?>">
              </label>
              <label>
                <span>Hashtags</span>
                <input type="text" name="hashtags" placeholder="#blog #launch" value="<?= h((string) ($meta['hashtags'] ?? '')) ?>">
              </label>
              <label>
                <span>Author <em>(optional; shown on blog cards)</em></span>
                <input type="text" name="author" maxlength="120" value="<?= h((string) ($meta['author'] ?? '')) ?>">
              </label>
              <label>
                <span>Featured image <em>(optional; an assets/… path or https:// URL, used on blog cards and link previews)</em></span>
                <input type="text" name="image" placeholder="assets/uploads/2026/09/photo.jpg" value="<?= h((string) ($meta['image'] ?? '')) ?>">
              </label>
              <?php if (!$isTagIndex): ?>
              <label>
                <span>Visibility</span>
                <select name="visibility" class="wysite-theme-select">
                  <option value=""<?= \WYSiteIWYG\PageVisibility::normalize((string) ($meta['visibility'] ?? '')) === '' ? ' selected' : '' ?>>Public</option>
                  <option value="unlisted"<?= \WYSiteIWYG\PageVisibility::normalize((string) ($meta['visibility'] ?? '')) === 'unlisted' ? ' selected' : '' ?>>Unlisted</option>
                </select>
              </label>
              <p class="wysite-muted">Anyone with the link can open an unlisted page. It is not a password. Saving a page as Unlisted removes its link from the site menu (you can still add it back by hand), and unlisted pages are never added to menus automatically. They are also left out of the sitemap, feeds, the blog and tag pages, and ask search engines not to index them.</p>
              <?php endif; ?>
              <label class="wysite-checkbox">
                <input type="checkbox" name="exclude_template" value="1" <?= (($meta['exclude_template'] ?? '') === '1') ? 'checked' : '' ?>>
                <span>Exclude this page from template rebuilds and theme apply operations</span>
              </label>
              <div class="wysite-hero-actions">
                <button class="wysite-button" type="submit">Save details</button>
                <a class="wysite-button wysite-button--ghost" href="<?= h($appUrl) ?>/index.php">Back to dashboard</a>
              </div>
            </form>
          </section>

          <?php $isDraftPage = \WYSiteIWYG\SitePath::isDraft($page['path']); ?>
          <?php if (!$isTagIndex): ?>
          <section class="wysite-panel">
            <div class="wysite-panel__heading">
              <div>
                <p class="wysite-kicker">Status &amp; address</p>
                <h3><?= $isDraftPage ? 'Draft — not public yet' : 'Published' ?></h3>
              </div>
            </div>
            <div class="wysite-grid">
              <article>
                <?php if ($isDraftPage): ?>
                  <p class="wysite-muted">Only signed-in editors can see this page. Publishing makes it live at <code><?= h(public_page_url($siteBaseUrl, \WYSiteIWYG\SitePath::publicPath($page['path']))) ?></code> and adds it to the blog and feeds if it is a post.</p>
                  <form method="post" action="<?= h($appUrl) ?>/index.php?action=publish-page">
                    <input type="hidden" name="csrf_token" value="<?= h(Csrf::token()) ?>">
                    <input type="hidden" name="path" value="<?= h($page['path']) ?>">
                    <button class="wysite-button" type="submit">Publish now</button>
                  </form>
                  <form method="post" action="<?= h($appUrl) ?>/index.php?action=save-metadata" class="wysite-form">
                    <input type="hidden" name="csrf_token" value="<?= h(Csrf::token()) ?>">
                    <input type="hidden" name="path" value="<?= h($page['path']) ?>">
                    <input type="hidden" name="schedule_only" value="1">
                    <label><span>Or publish automatically on <em>(checked whenever someone opens the dashboard or saves)</em></span><input type="date" name="publish_at" value="<?= h((string) ($meta['publish_at'] ?? '')) ?>"></label>
                    <button class="wysite-button wysite-button--ghost" type="submit">Save schedule</button>
                  </form>
                <?php elseif ($page['path'] !== 'index.html'): ?>
                  <p class="wysite-muted">Unpublishing removes the page from the site (and the blog and feeds) and keeps it as a private draft.</p>
                  <form method="post" action="<?= h($appUrl) ?>/index.php?action=unpublish-page" data-wysite-confirm="Take this page offline and turn it back into a draft?">
                    <input type="hidden" name="csrf_token" value="<?= h(Csrf::token()) ?>">
                    <input type="hidden" name="path" value="<?= h($page['path']) ?>">
                    <button class="wysite-button wysite-button--ghost" type="submit">Unpublish</button>
                  </form>
                <?php endif; ?>
              </article>
              <?php if ($page['path'] !== 'index.html'): ?>
              <article>
                <form method="post" action="<?= h($appUrl) ?>/index.php?action=move-page" class="wysite-form">
                  <input type="hidden" name="csrf_token" value="<?= h(Csrf::token()) ?>">
                  <input type="hidden" name="path" value="<?= h($page['path']) ?>">
                  <label><span>Move to a new address</span><input type="text" name="slug" required data-wysite-slug-preview="<?= h($siteBaseUrl) ?>" placeholder="<?= h(trim(preg_replace('#(/index)?\.html?$#', '', \WYSiteIWYG\SitePath::publicPath($page['path'])) ?? '', '/')) ?>"></label>
                  <button class="wysite-button wysite-button--ghost" type="submit">Move</button>
                </form>
                <form method="post" action="<?= h($appUrl) ?>/index.php?action=delete-page" data-wysite-confirm="Delete this page? Its last version is kept in the page history.">
                  <input type="hidden" name="csrf_token" value="<?= h(Csrf::token()) ?>">
                  <input type="hidden" name="path" value="<?= h($page['path']) ?>">
                  <button class="wysite-button wysite-button--ghost" type="submit">Delete page</button>
                </form>
              </article>
              <?php endif; ?>
            </div>
          </section>
          <?php endif; ?>

          <?php if ($user['is_admin'] && $page['blocks'] !== []): ?>
          <?php $adminBlocks = $repository->adminOnlyBlocks($meta); ?>
          <section class="wysite-panel">
            <div class="wysite-panel__heading">
              <div>
                <p class="wysite-kicker">Raw HTML blocks</p>
                <h3>Admin-only sections</h3>
              </div>
              <p class="wysite-muted">A raw-HTML block keeps exactly what an administrator writes (for example a widget's script). Editors can see it but cannot change it.</p>
            </div>
            <form method="post" action="<?= h($appUrl) ?>/index.php?action=set-block-access" class="wysite-form">
              <input type="hidden" name="csrf_token" value="<?= h(Csrf::token()) ?>">
              <input type="hidden" name="path" value="<?= h($page['path']) ?>">
              <?php foreach ($page['blocks'] as $pageBlock): ?>
                <?php if ($pageBlock['type'] === 'menu') { continue; } ?>
                <label class="wysite-checkbox">
                  <input type="checkbox" name="admin_blocks[]" value="<?= h($pageBlock['name']) ?>"<?= in_array($pageBlock['name'], $adminBlocks, true) ? ' checked' : '' ?>>
                  <span><?= h($pageBlock['label']) ?> <code><?= h($pageBlock['name']) ?></code></span>
                </label>
              <?php endforeach; ?>
              <button class="wysite-button wysite-button--ghost" type="submit">Save block access</button>
            </form>
          </section>
          <?php endif; ?>

          <?php $history = $revisions->list($page['path']); ?>
          <section class="wysite-panel">
            <div class="wysite-panel__heading">
              <div>
                <p class="wysite-kicker">History</p>
                <h3>Earlier versions</h3>
              </div>
              <p class="wysite-muted">A copy is kept each time this page is saved or rebuilt (the newest 20).</p>
            </div>
            <?php if ($history === []): ?>
              <p class="wysite-muted">No earlier versions yet.</p>
            <?php else: ?>
              <div class="wysite-table-wrap">
                <table class="wysite-table">
                  <thead><tr><th>Saved (UTC)</th><th>Size</th><th></th></tr></thead>
                  <tbody>
                    <?php foreach ($history as $revision): ?>
                      <tr>
                        <td><?= h(gmdate('Y-m-d H:i:s', $revision['time'])) ?></td>
                        <td><?= h(number_format($revision['bytes'] / 1024, 1)) ?> KB</td>
                        <td class="wysite-table__actions">
                          <a class="wysite-button wysite-button--ghost" href="<?= h($appUrl) ?>/index.php?action=revision-view&path=<?= rawurlencode($page['path']) ?>&id=<?= rawurlencode($revision['id']) ?>" target="_blank" rel="noreferrer">View</a>
                          <a class="wysite-button wysite-button--ghost" href="<?= h($appUrl) ?>/index.php?action=revision-diff&path=<?= rawurlencode($page['path']) ?>&id=<?= rawurlencode($revision['id']) ?>">Compare</a>
                          <form method="post" action="<?= h($appUrl) ?>/index.php?action=restore-revision" data-wysite-confirm="Restore the version saved <?= h(gmdate('Y-m-d H:i', $revision['time'])) ?> UTC? The current version is kept in the history.">
                            <input type="hidden" name="csrf_token" value="<?= h(Csrf::token()) ?>">
                            <input type="hidden" name="path" value="<?= h($page['path']) ?>">
                            <input type="hidden" name="id" value="<?= h($revision['id']) ?>">
                            <button class="wysite-button wysite-button--ghost" type="submit">Restore</button>
                          </form>
                        </td>
                      </tr>
                    <?php endforeach; ?>
                  </tbody>
                </table>
              </div>
            <?php endif; ?>
          </section>
        </main>
        <?php
        layout('Page Details', (string) ob_get_clean(), $appUrl, $siteTitle, $user);
        return;
    },
];

$routes['save-metadata'] = [
    'methods' => ['POST'],
    'auth' => 'user',
    'rejectMessage' => 'The page-details update request was rejected.',
    'handler' => static function (array $ctx): void {
        ['repository' => $repository, 'generator' => $generator, 'appUrl' => $appUrl] = $ctx;

        $path = (string) ($_POST['path'] ?? '');
        $page = $repository->getPage($path);
        $path = $page['path'];
        $existingMeta = $page['meta'];

        if (!empty($_POST['schedule_only'])) {
            $publishAt = trim((string) ($_POST['publish_at'] ?? ''));
            if ($publishAt !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $publishAt) !== 1) {
                throw new RuntimeException('Choose a valid publish date.');
            }
            if (!\WYSiteIWYG\SitePath::isDraft($path)) {
                throw new RuntimeException('Only drafts can be scheduled.');
            }
            $repository->updateMetadata($path, ['publish_at' => $publishAt]);
            Flash::push('success', $publishAt !== '' ? 'This draft will be published on ' . $publishAt . '.' : 'Removed the publishing schedule.');
            redirect($appUrl . '/index.php?action=metadata&path=' . rawurlencode($path));
        }
        $hashtags = trim((string) ($_POST['hashtags'] ?? ''));
        $date = trim((string) ($_POST['date'] ?? ''));

        if (($existingMeta['generated'] ?? '') === 'tag-index') {
            $kind = 'blog';
            $hashtags = '';
        } else {
            // The type only changes when the user picks a different one; hashtags
            // no longer imply "post", and a homepage is never silently demoted.
            $allowed = $path === 'index.html' ? ['home', 'page', 'blog-post'] : ['page', 'blog-post'];
            $requested = (string) ($_POST['kind'] ?? $page['kind']);
            $kind = in_array($requested, $allowed, true) ? $requested : $page['kind'];
            if ($kind === 'blog-post') {
                $hashtags = $hashtags !== '' ? $hashtags : '#blog';
            } else {
                $hashtags = '';
            }
        }

        // Validate before writing anything, so a tag/page collision can't leave the
        // page half-updated.
        $generator->assertTagsWritable($hashtags);

        $image = trim((string) ($_POST['image'] ?? ''));
        if ($image !== '' && preg_match('#^(https?://[^\s"<>]+|/?assets/[A-Za-z0-9._/%-]+)$#i', $image) !== 1) {
            throw new RuntimeException('The featured image must be an assets/… path or an http(s) URL.');
        }
        $author = trim(preg_replace('/\s+/', ' ', (string) ($_POST['author'] ?? '')) ?? '');

        $repository->updateMetadata(
            $path,
            [
                'title' => trim((string) ($_POST['title'] ?? '')),
                'excerpt' => trim((string) ($_POST['excerpt'] ?? '')),
                'date' => $kind === 'blog-post'
                    ? ($date !== '' ? $date : (string) ($existingMeta['date'] ?? gmdate('Y-m-d')))
                    : '',
                'hashtags' => $hashtags,
                'kind' => $kind,
                'tag' => (string) ($existingMeta['tag'] ?? ''),
                'generated' => (string) ($existingMeta['generated'] ?? ''),
                'exclude_template' => !empty($_POST['exclude_template']) ? '1' : '',
                'visibility' => \WYSiteIWYG\PageVisibility::normalize((string) ($_POST['visibility'] ?? '')),
                'author' => mb_substr_safe($author, 120),
                'image' => preg_match('#^https?://#i', $image) === 1 ? $image : ltrim($image, '/'),
            ]
        );

        if ($kind !== $page['kind']) {
            $generator->rebuildPage($path);
        }

        // Unlisted pages are left out of menus: drop an existing menu link when the page becomes unlisted.
        $removedFromMenu = $generator->removeMenuLinkOnUnlist($path, (string) ($existingMeta['visibility'] ?? ''), (string) ($_POST['visibility'] ?? ''));
        if ($removedFromMenu !== null) {
            Flash::push('success', 'Removed ' . $removedFromMenu . ' from the site menu.');
        }

        $generator->rebuildTagPages();
        Flash::push('success', 'Updated the page details' . ($kind !== $page['kind'] ? ' and changed its type to ' . kind_label($kind) : '') . '.');
        redirect($appUrl . '/index.php?action=preview&path=' . rawurlencode($path));
    },
];

$routes['revision-view'] = [
    'methods' => ['GET'],
    'auth' => 'user',
    'handler' => static function (array $ctx): void {
        ['repository' => $repository, 'siteBaseUrl' => $siteBaseUrl, 'revisions' => $revisions] = $ctx;

        $path = $repository->sitePath()->normalize((string) ($_GET['path'] ?? ''));
        $html = $revisions->read($path, (string) ($_GET['id'] ?? ''));
        // Show the old version as a static page: the preview CSP blocks every
        // script (there is no nonce here), so nothing in it runs in this origin.
        \WYSiteIWYG\send_csp('preview');
        $html = preg_replace('#\s*<base\b[^>]*>#i', '', $html) ?? $html;
        $baseTag = '<base href="' . h($siteBaseUrl) . '">';
        echo preg_match('#<head\b[^>]*>#i', $html) === 1
            ? (preg_replace('#(<head\b[^>]*>)#i', '$1' . $baseTag, $html, 1) ?? $html)
            : $baseTag . $html;
        return;
    },
];

$routes['restore-revision'] = [
    'methods' => ['POST'],
    'auth' => 'user',
    'rejectMessage' => 'The restore request was rejected.',
    'handler' => static function (array $ctx): void {
        [
            'repository' => $repository,
            'generator' => $generator,
            'appUrl' => $appUrl,
            'revisions' => $revisions,
        ] = $ctx;

        $path = $repository->sitePath()->normalize((string) ($_POST['path'] ?? ''));
        $revisions->restore($path, (string) ($_POST['id'] ?? ''));
        $generator->rebuildTagPages();
        Flash::push('success', 'Restored an earlier version of ' . $path . '. The version it replaced is kept in the history.');
        redirect($appUrl . '/index.php?action=metadata&path=' . rawurlencode($path));
    },
];

$routes['revision-diff'] = [
    'methods' => ['GET'],
    'auth' => 'user',
    'handler' => static function (array $ctx): void {
        [
            'repository' => $repository,
            'appUrl' => $appUrl,
            'siteTitle' => $siteTitle,
            'revisions' => $revisions,
            'user' => $user,
        ] = $ctx;

        $diffPath = $repository->sitePath()->normalize((string) ($_GET['path'] ?? ''));
        $rows = \WYSiteIWYG\MediaLibrary::diff($revisions->read($diffPath, (string) ($_GET['id'] ?? '')), $repository->getPage($diffPath)['html']);
        ob_start();
        ?>
        <main class="wysite-dashboard">
          <section class="wysite-panel">
            <div class="wysite-panel__heading">
              <div>
                <p class="wysite-kicker">Compare versions</p>
                <h2><?= h($diffPath) ?></h2>
              </div>
              <a class="wysite-button wysite-button--ghost" href="<?= h($appUrl) ?>/index.php?action=metadata&path=<?= rawurlencode($diffPath) ?>">Back to page details</a>
            </div>
            <p class="wysite-muted"><span class="wysite-diff-del">Removed</span> lines were in the earlier version; <span class="wysite-diff-add">added</span> lines are in the current page.</p>
            <?php if ($rows === []): ?>
              <p>The versions are identical.</p>
            <?php else: ?>
              <pre class="wysite-diff"><?php foreach ($rows as [$kind, $line]): ?><span class="wysite-diff-<?= h($kind) ?>"><?= h(($kind === 'add' ? '+ ' : ($kind === 'del' ? '- ' : ($kind === 'skip' ? '… ' : '  '))) . $line) ?></span>
<?php endforeach; ?></pre>
            <?php endif; ?>
          </section>
        </main>
        <?php
        layout('Compare versions', (string) ob_get_clean(), $appUrl, $siteTitle, $user);
        return;
    },
];

// The default page (no ?action=). Views live in edit/views/.
$routes['dashboard'] = [
    'methods' => ['GET'],
    'auth' => 'user',
    'handler' => static function (array $ctx): void {
        render_dashboard_view('dashboard', $ctx);
    },
];

return $routes;
