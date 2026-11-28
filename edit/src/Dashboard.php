<?php
declare(strict_types=1);

/**
 * PLG-0: dashboard plumbing shared by the front controller (edit/index.php), the
 * route handlers (edit/actions/*.php) and the views (edit/views/*.php).
 *
 * The WYSiteIWYG\Dashboard class builds the router and the handler context and
 * owns the nav items; the global helper functions below (layout(),
 * require_admin(), store_uploaded_image(), …) moved here unchanged from the old
 * index.php, so handlers and views keep calling them by their old names.
 */

namespace WYSiteIWYG {

use Throwable;

final class Dashboard
{
    /**
     * The variables the old single-file index.php had in scope. Handlers receive
     * them as one context array (plus 'user' once signed in); views get them as
     * local variables, exactly as before.
     */
    public const CONTEXT_KEYS = [
        'app', 'auth', 'repository', 'generator', 'externalImporter', 'themes', 'ai',
        'appUrl', 'rootPath', 'editPath', 'siteBaseUrl', 'siteTitle', 'installToken', 'revisions',
        'settings', 'systemCheck', 'siteReport', 'backups', 'action', 'hashSummary', 'user',
    ];

    /** Route files in edit/actions/, one per dashboard area. */
    public const AREAS = ['auth', 'pages', 'blocks', 'themes', 'import', 'importmap', 'migrate', 'media', 'tools', 'users', 'settings', 'ai', 'plugins', 'jobs', 'updates'];

    /** @var array<int, array{id:string, label:string, params:array<string,string>, admin:bool}> */
    private static array $extraNavItems = [];

    /** @var array<int, array{0:string, 1:string}> extra ['css'|'js', href] for the layout head (plugin pages) */
    private static array $assets = [];

    /** PLG-1: add a stylesheet or deferred script (a same-origin file, never inline) to this page's head. */
    public static function addAsset(string $kind, string $href): void
    {
        if (in_array($kind, ['css', 'js'], true) && !in_array([$kind, $href], self::$assets, true)) {
            self::$assets[] = [$kind, $href];
        }
    }

    /** @return array<int, array{0:string, 1:string}> */
    public static function assets(): array
    {
        return self::$assets;
    }

    /**
     * PLG-1: plugin admin pages and actions become routes (same enforcement as
     * core ones); their pages render inside layout().
     */
    public static function registerPlugins(Router $router, Plugins\PluginManager $plugins): void
    {
        $plugins->registerRoutes($router, static function (string $title, string $body, array $ctx, ?string $navActive, array $assets): void {
            foreach ($assets as [$kind, $href]) {
                self::addAsset($kind, $href);
            }
            \layout($title, '<main class="wysite-dashboard wysite-plugin-page">' . $body . '</main>', $ctx['appUrl'], $ctx['siteTitle'], $ctx['user'], $navActive);
        });
    }

    /**
     * PLG-1: run due plugin schedules once the response is out (the lazy
     * runner; `php edit/cli.php cron` is the reliable one).
     */
    public static function runPluginSchedules(Plugins\PluginManager $plugins): void
    {
        if (!$plugins->hasSchedules()) {
            return;
        }
        if (function_exists('fastcgi_finish_request')) {
            @fastcgi_finish_request();
        }
        try {
            $plugins->runDueSchedules();
        } catch (Throwable $error) {
            error_log('WYSiteIWYG: plugin schedules failed: ' . $error->getMessage());
        }
    }

    /** @return array<string, mixed> */
    public static function context(array $app, string $action): array
    {
        return [
            'app' => $app,
            'auth' => $app['auth'],
            'repository' => $app['repository'],
            'generator' => $app['generator'],
            'externalImporter' => $app['externalImporter'],
            'themes' => $app['themes'],
            'ai' => $app['ai'],
            'appUrl' => $app['appUrl'],
            'rootPath' => $app['rootPath'],
            'editPath' => $app['editPath'],
            'siteBaseUrl' => $app['siteBaseUrl'],
            'siteTitle' => $app['siteTitle'],
            'installToken' => $app['installToken'],
            'revisions' => $app['revisions'],
            'settings' => $app['settings'],
            'systemCheck' => $app['systemCheck'],
            'siteReport' => $app['report'],
            'backups' => $app['backups'],
            'action' => $action,
            'hashSummary' => $app['auth']->passwordHashSummary(),
            'user' => null,
        ];
    }

    /**
     * Where a freshly installed admin lands. One place, so the Migrate flow can
     * point at the Migrate flow without touching the installer.
     */
    public static function firstRunUrl(string $appUrl, string $siteType = ''): string
    {
        // INST-2 -> UI-1: step 1 of the Migrate flow, with the detected site type preselected there.
        $query = '?action=migrate&step=1';
        if (in_array($siteType, [SiteType::WORDPRESS, SiteType::STATIC_HTML], true)) {
            $query .= '&type=' . rawurlencode($siteType);
        }

        return $appUrl . '/index.php' . $query;
    }

    /** The router with every core route from edit/actions/ registered. */
    public static function router(): Router
    {
        $router = new Router([
            'login' => static fn(array $ctx): array => \require_login($ctx['auth'], $ctx['appUrl']),
            'adminDenied' => static function (array $route, array $ctx): never {
                if ($route['adminDenied'] === 'redirect') {
                    \redirect_to_view($ctx['appUrl'], 'dashboard');
                }
                \require_admin($ctx['user']);
                throw new \RuntimeException('Administrator access is required for that action.');
            },
            'audit' => [self::class, 'registerAudit'],
            'notFound' => [self::class, 'renderNotFound'],
            'error' => [self::class, 'renderError'],
        ]);
        foreach (self::AREAS as $area) {
            $router->addRoutes(self::loadRouteFile($area), 'core:' . $area);
        }

        return $router;
    }

    /** @return array<string, array<string, mixed>> */
    public static function loadRouteFile(string $area): array
    {
        $routes = require dirname(__DIR__) . '/actions/' . $area . '.php';
        if (!is_array($routes)) {
            throw new \LogicException('edit/actions/' . $area . '.php must return an array of routes.');
        }

        return $routes;
    }

    /**
     * Add a dashboard tab (PLG-1: plugin admin pages with nav:true). $params is
     * the query string of the link, e.g. ['action' => 'plugin', 'plugin' => 'gallery'].
     */
    public static function addNavItem(string $id, string $label, array $params, bool $admin = false): void
    {
        self::$extraNavItems[] = ['id' => $id, 'label' => $label, 'params' => array_map('strval', $params), 'admin' => $admin];
    }

    /** @return array<int, array{id:string, label:string, href:string, admin:bool}> */
    public static function navItems(string $appUrl): array
    {
        $items = [
            ['id' => 'dashboard', 'label' => 'Dashboard', 'params' => [], 'admin' => false],
            ['id' => 'migrate', 'label' => 'Migrate', 'params' => ['action' => 'migrate'], 'admin' => true],
            ['id' => 'themes', 'label' => 'Themes', 'params' => ['action' => 'themes'], 'admin' => false],
            ['id' => 'media', 'label' => 'Media', 'params' => ['action' => 'media'], 'admin' => false],
            ['id' => 'tools', 'label' => 'Tools', 'params' => ['action' => 'tools'], 'admin' => true],
            ['id' => 'settings', 'label' => 'Settings', 'params' => ['action' => 'settings'], 'admin' => true],
        ];
        // Plugin tabs go before Docs, which stays last.
        $items = [...$items, ...self::$extraNavItems];
        $items[] = ['id' => 'docs', 'label' => 'Docs', 'params' => ['action' => 'docs'], 'admin' => false];

        return array_map(static fn(array $item): array => [
            'id' => $item['id'],
            'label' => $item['label'],
            'href' => $appUrl . '/index.php' . ($item['params'] === [] ? '' : '?' . http_build_query($item['params'], '', '&', PHP_QUERY_RFC3986)),
            'admin' => $item['admin'],
        ], $items);
    }

    /** SEC-7c: log every state-changing request that succeeds. */
    public static function registerAudit(array $ctx, string $action): void
    {
        $app = $ctx['app'];
        $auditUser = (string) $ctx['user']['username'];
        $auditData = request_data();
        register_shutdown_function(static function () use ($app, $auditUser, $action, $auditData): void {
            if (!empty($GLOBALS['WYSITE_ACTION_FAILED']) || http_response_code() >= 400) {
                return;
            }
            $app['audit']->record($auditUser, $action, [
                'path' => $auditData['path'] ?? '',
                'name' => $auditData['name'] ?? ($auditData['theme'] ?? ''),
                'username' => $auditData['username'] ?? '',
                'kind' => $auditData['kind'] ?? '',
                'url' => $auditData['url'] ?? '',
            ]);
        });
    }

    /** Unknown ?action=: a 404 instead of silently showing the dashboard. */
    public static function renderNotFound(string $action, array $ctx): void
    {
        http_response_code(404);
        $accept = (string) ($_SERVER['HTTP_ACCEPT'] ?? '');
        if ($accept !== '' && str_contains($accept, 'application/json')) {
            json_response(['ok' => false, 'message' => 'Unknown action.'], 404);
        }
        $appUrl = $ctx['appUrl'];
        ob_start();
        ?>
        <main class="wysite-dashboard">
          <section class="wysite-panel">
            <div class="wysite-panel__heading">
              <div>
                <p class="wysite-kicker">Not found</p>
                <h2>There is no dashboard page called “<?= h($action) ?>”.</h2>
              </div>
            </div>
            <div class="wysite-hero-actions">
              <a class="wysite-button" href="<?= h($appUrl) ?>/index.php">Return to dashboard</a>
            </div>
          </section>
        </main>
        <?php
        \layout('Not found', (string) ob_get_clean(), $appUrl, $ctx['siteTitle'], $ctx['user']);
    }

    /** The HTML part of the old bottom catch block. */
    public static function renderError(Throwable $error, string $action, array $ctx): void
    {
        $appUrl = $ctx['appUrl'];
        $siteTitle = $ctx['siteTitle'];
        $currentUser = $ctx['auth']->currentUser();
        if ($currentUser !== null && $action !== 'login') {
            ob_start();
        ?>
        <main class="wysite-dashboard">
          <section class="wysite-panel">
            <div class="wysite-panel__heading">
              <div>
                <p class="wysite-kicker">Editor Error</p>
                <h2>WYSiteIWYG hit a problem before it could finish loading.</h2>
              </div>
            </div>
            <p><?= h($error->getMessage()) ?></p>
            <div class="wysite-hero-actions">
              <a class="wysite-button" href="<?= h($appUrl) ?>/index.php">Return to dashboard</a>
              <form method="post" action="<?= h($appUrl) ?>/index.php?action=logout">
                <input type="hidden" name="csrf_token" value="<?= h(Csrf::token()) ?>">
                <button type="submit" class="wysite-button wysite-button--ghost">Log out</button>
              </form>
            </div>
          </section>
        </main>
        <?php
            \layout('Error', (string) ob_get_clean(), $appUrl, $siteTitle, $currentUser);
            return;
        }

        // Signed-out errors (bad login, bad setup token) are shown after the redirect.
        Flash::push('error', $error->getMessage());
        redirect($appUrl . '/index.php?action=login');
    }
}

}

namespace {

use WYSiteIWYG\Csrf;
use WYSiteIWYG\Dashboard;
use WYSiteIWYG\Filesystem;
use WYSiteIWYG\Flash;
use function WYSiteIWYG\h;
use function WYSiteIWYG\json_response;
use function WYSiteIWYG\redirect;

function render_dashboard_nav(string $appUrl, ?string $active, array $user): string
{
    $items = Dashboard::navItems($appUrl);

    // Tabs only render on the dashboard views (when $active is set); sub-pages still
    // show the username dropdown so Log out stays reachable.
    $links = '';
    if ($active !== null) {
        foreach ($items as $item) {
            if ($item['admin'] && empty($user['is_admin'])) {
                continue;
            }
            $class = 'wysite-nav__link' . ($item['id'] === $active ? ' is-active' : '');
            $links .= '<a class="' . $class . '" href="' . h($item['href']) . '">' . h($item['label']) . '</a>';
        }
    }

    // Rightmost item: username with a native <details> dropdown holding Log out
    // (no inline JS, so it works under the strict dashboard CSP).
    $userMenu = '<details class="wysite-nav__user">'
        . '<summary class="wysite-nav__user-name">' . h($user['username']) . '</summary>'
        . '<div class="wysite-nav__user-menu">'
        . '<a class="wysite-nav__logout" href="' . h($appUrl) . '/index.php?action=account">Change my password</a>'
        . '<form method="post" action="' . h($appUrl) . '/index.php?action=logout">'
        . '<input type="hidden" name="csrf_token" value="' . h(Csrf::token()) . '">'
        . '<button type="submit" class="wysite-nav__logout">Log out</button>'
        . '</form>'
        . '</div>'
        . '</details>';

    return '<nav class="wysite-nav">' . $links . $userMenu . '</nav>';
}

function layout(string $title, string $body, string $appUrl, string $siteTitle, ?array $user = null, ?string $navActive = null): void
{
    // The dashboard renders only the editor's own (escaped) markup, so it can run
    // under a strict CSP: no inline JS at all — confirmations and the import UI live
    // in dashboard.js. Inline styles remain allowed for the dashboard-theme block.
    \WYSiteIWYG\send_csp('dashboard');
    $flashes = Flash::consume();
    ?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title><?= h($title) ?> | <?= h($siteTitle) ?></title>
  <link rel="stylesheet" href="<?= h($appUrl) ?>/assets/editor.css">
  <?php if (!empty($GLOBALS['WYSITE_DASHBOARD_CSS'])): ?><style><?= $GLOBALS['WYSITE_DASHBOARD_CSS'] ?></style><?php endif; ?>
  <script src="<?= h($appUrl) ?>/assets/dashboard.js" defer></script>
  <?php foreach (Dashboard::assets() as [$assetKind, $assetHref]): ?>
    <?php if ($assetKind === 'css'): ?><link rel="stylesheet" href="<?= h($assetHref) ?>"><?php else: ?><script src="<?= h($assetHref) ?>" defer></script><?php endif; ?>
  <?php endforeach; ?>
</head>
<body class="wysite-app-shell">
  <div class="wysite-shell">
    <header class="wysite-shell__header">
      <div class="wysite-brand">
        <p class="wysite-kicker">Filesystem-first static site editing</p>
        <h1><?= h($siteTitle) ?></h1>
      </div>
      <?php if ($user): ?>
        <?= render_dashboard_nav($appUrl, $navActive, $user) ?>
      <?php endif; ?>
    </header>

    <?php if (\WYSiteIWYG\SiteType::load(dirname(__DIR__))['storage_exposed']): ?>
      <div class="wysite-flash wysite-flash--error" role="alert">
        <strong>Private files are publicly readable.</strong>
        This server ignores <code>.htaccess</code>, so <code>edit/storage/</code> (accounts, settings, backups) can be downloaded. Deny it in the server configuration, for example nginx: <code>location ~ ^/edit/(storage|tests)/ { deny all; }</code>, then run the check again under Manager &rarr; System status (HTTP checks).
      </div>
    <?php endif; ?>

    <?php foreach ($flashes as $flash): ?>
      <div class="wysite-flash wysite-flash--<?= h($flash['type']) ?>"><?= render_flash_message((string) $flash['message']) ?></div>
    <?php endforeach; ?>

    <?= $body ?>
  </div>
</body>
</html>
    <?php
}

function render_flash_message(string $message): string
{
    $lines = array_values(
        array_filter(
            array_map(
                static fn(string $line): string => trim($line),
                preg_split('/\R/', $message) ?: []
            ),
            static fn(string $line): bool => $line !== ''
        )
    );

    if (count($lines) <= 1) {
        return h($message);
    }

    $title = array_shift($lines);
    $items = array_map(
        static fn(string $line): string => preg_replace('/^\-\s*/', '', $line) ?? $line,
        $lines
    );

    $html = '<p class="wysite-flash__title">' . h($title) . '</p>';
    $html .= '<ul class="wysite-flash__list">';
    foreach ($items as $item) {
        $html .= '<li>' . h($item) . '</li>';
    }
    $html .= '</ul>';

    return $html;
}

/** Why an import that stripped scripts may look or behave differently from the original. */
function scripts_removed_notice(int $count): string
{
    return '- Scripts removed: ' . $count . '. Menus, tabs, toggles, sliders and animations that the original theme built with JavaScript will not work. '
        . 'If you trust the source site, turn on "Keep the original site\'s scripts" in Settings and re-import with overwrite.';
}

function require_login($auth, string $appUrl): array
{
    $user = $auth->currentUser();
    if ($user === null) {
        Flash::push('error', 'Please sign in to edit the site.');
        redirect($appUrl . '/index.php?action=login');
    }

    return $user;
}

function require_admin(array $user): void
{
    if (empty($user['is_admin'])) {
        throw new RuntimeException('Administrator access is required for that action.');
    }
}

/**
 * Sensitive account changes re-check the signed-in user's own password, so a
 * hijacked session (e.g. script running in an admin's browser) can't mint admins
 * or lock people out on its own.
 */
function require_reauth($auth, array $user, array $data): void
{
    if (!$auth->verifyPassword((string) $user['username'], (string) ($data['current_password'] ?? ''))) {
        throw new RuntimeException('Please re-enter your own password to confirm that change.');
    }
}

/** Return to a dashboard view after an action (instead of always the Dashboard). */
/**
 * Optimistic concurrency for in-page saves: the preview carries the file's sha1
 * and saves send it back. If someone else saved in between, refuse rather than
 * silently overwrite their work.
 */
function assert_page_unchanged($repository, string $path, array $data): void
{
    $baseHash = (string) ($data['baseHash'] ?? '');
    if ($baseHash === '') {
        return;
    }

    if (!hash_equals(sha1($repository->getPage($path)['html']), $baseHash)) {
        json_response(['ok' => false, 'conflict' => true, 'message' => 'This page changed since you opened it (another tab or editor saved it). Reload to get the latest version, then reapply your edit.'], 409);
    }
}

function redirect_to_view(string $appUrl, string $view = 'dashboard'): never
{
    redirect($appUrl . '/index.php' . ($view === 'dashboard' ? '' : '?action=' . rawurlencode($view)));
}

/**
 * Validate an uploaded image and store it under assets/uploads/<subdir>/ with a
 * random name. Works without ext-fileinfo (falls back to getimagesize()).
 * Returns the root-relative path.
 */
function store_uploaded_image(array $upload, string $rootPath, string $subdir, bool $allowIcon = false): string
{
    if (($upload['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
        throw new RuntimeException('No image was uploaded successfully.');
    }

    $tmpPath = (string) ($upload['tmp_name'] ?? '');
    if ($tmpPath === '' || !is_uploaded_file($tmpPath) && !is_file($tmpPath)) {
        throw new RuntimeException('The uploaded image could not be processed.');
    }

    $size = (int) ($upload['size'] ?? 0);
    if ($size <= 0 || $size > 10 * 1024 * 1024) {
        throw new RuntimeException('Images must be smaller than 10 MB.');
    }

    $mime = '';
    if (class_exists(finfo::class)) {
        $mime = (string) (new finfo(FILEINFO_MIME_TYPE))->file($tmpPath);
    } elseif (function_exists('getimagesize')) {
        $info = @getimagesize($tmpPath);
        $mime = is_array($info) ? (string) ($info['mime'] ?? '') : '';
    }

    $extensions = [
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/gif' => 'gif',
        'image/webp' => 'webp',
        'image/avif' => 'avif',
    ];
    if ($allowIcon) {
        $extensions += ['image/vnd.microsoft.icon' => 'ico', 'image/x-icon' => 'ico'];
    }

    $extension = $extensions[$mime] ?? null;
    if ($extension === null) {
        throw new RuntimeException('Only ' . ($allowIcon ? 'ICO, ' : '') . 'JPG, PNG, GIF, WebP, and AVIF images are supported.');
    }

    $relativePath = 'assets/uploads/' . trim($subdir, '/') . '/' . bin2hex(random_bytes(16)) . '.' . $extension;
    $targetPath = $rootPath . '/' . $relativePath;
    Filesystem::ensureDirectory(dirname($targetPath));
    \WYSiteIWYG\AssetPolicy::ensureAssetsHtaccess($rootPath);

    $contents = file_get_contents($tmpPath);
    if ($contents === false) {
        throw new RuntimeException('The uploaded image could not be read.');
    }
    Filesystem::atomicWrite($targetPath, $contents);

    return $relativePath;
}

/** Render SystemCheck rows as a table. */
function render_system_rows(array $rows): string
{
    $labels = ['pass' => 'OK', 'warn' => 'Warning', 'fail' => 'Problem'];
    $html = '<div class="wysite-table-wrap"><table class="wysite-table wysite-system"><tbody>';
    foreach ($rows as $row) {
        $html .= '<tr class="is-' . h($row['status']) . '"><td><span class="wysite-status wysite-status--' . h($row['status']) . '">'
            . h($labels[$row['status']] ?? $row['status']) . '</span></td><td><strong>' . h($row['label']) . '</strong></td><td>' . h($row['detail']) . '</td></tr>';
    }
    return $html . '</tbody></table></div>';
}

/** Truncate to $length characters, multibyte-aware when mbstring is available. */
function mb_substr_safe(string $value, int $length): string
{
    return function_exists('mb_substr') ? mb_substr($value, 0, $length) : substr($value, 0, $length);
}

/** Human label for a page kind (UX-12). */
function kind_label(string $kind): string
{
    return [
        'home' => 'Home',
        'page' => 'Page',
        'blog-post' => 'Blog post',
        'blog' => 'Blog index',
    ][$kind] ?? ucfirst(str_replace('-', ' ', $kind));
}

/** Public URL of a page path under the site base (for display and links). */
function public_page_url(string $siteBaseUrl, string $relativePath): string
{
    $clean = ltrim($relativePath, '/');
    if ($clean === 'index.html') {
        return $siteBaseUrl;
    }
    if (str_ends_with($clean, '/index.html')) {
        return $siteBaseUrl . substr($clean, 0, -strlen('index.html'));
    }

    return $siteBaseUrl . (preg_replace('/\.html?$/i', '', $clean) ?? $clean) . '/';
}

/** Summarize a deployDemoSite() result for a flash message. */
function demo_deploy_message(array $result): string
{
    $message = 'Deployed the demo site: ' . $result['created'] . ' page(s) created, ' . $result['refreshed'] . ' refreshed.';
    if ($result['skipped'] !== []) {
        $message .= "\n- Skipped (already exists, left untouched): " . implode(', ', $result['skipped']);
    }
    foreach ($result['warnings'] as $warning) {
        $message .= "\n- " . $warning;
    }

    return $message;
}

/**
 * A cheap, no-AI default template kind for an unmanaged HTML file, from its path.
 * Used as the baseline for the "Use as template" dropdown; AI classification (when
 * configured) refines it.
 */
function guess_template_kind(string $path): string
{
    $lower = strtolower(ltrim(str_replace('\\', '/', $path), '/'));
    if ($lower === 'index.html' || $lower === 'index.htm') {
        return 'home';
    }
    if (preg_match('#(^|/)blog/index\.html?$#', $lower) === 1) {
        return 'blog';
    }
    if (preg_match('#(^|/)blog/#', $lower) === 1) {
        return 'blog-post';
    }
    return 'page';
}

/**
 * Screenshots uploaded to guide AI theme design, as base64 images the model can
 * read. At most three; each must be a real PNG, JPEG, GIF, or WebP image of up to
 * 3.5 MB (the providers' per-image limits are about 5 MB after encoding).
 *
 * @return array<int,array{media_type:string,data:string}>
 */
function ai_theme_screenshots(mixed $files): array
{
    if (!is_array($files) || !is_array($files['tmp_name'] ?? null)) {
        return [];
    }

    $images = [];
    foreach ($files['tmp_name'] as $index => $tmp) {
        $error = (int) ($files['error'][$index] ?? UPLOAD_ERR_NO_FILE);
        if ($error === UPLOAD_ERR_NO_FILE) {
            continue;
        }
        $label = (string) ($files['name'][$index] ?? 'screenshot');
        if ($error !== UPLOAD_ERR_OK || !is_uploaded_file((string) $tmp)) {
            throw new RuntimeException('The screenshot "' . $label . '" did not upload.');
        }
        if ((int) filesize((string) $tmp) > 3_500_000) {
            throw new RuntimeException('The screenshot "' . $label . '" is larger than 3.5 MB. Use a smaller or more compressed image.');
        }
        $info = @getimagesize((string) $tmp);
        $mime = is_array($info) ? (string) ($info['mime'] ?? '') : '';
        if (!in_array($mime, ['image/png', 'image/jpeg', 'image/gif', 'image/webp'], true)) {
            throw new RuntimeException('The screenshot "' . $label . '" is not a PNG, JPEG, GIF, or WebP image.');
        }
        if (count($images) >= 3) {
            throw new RuntimeException('Upload at most three screenshots.');
        }
        $images[] = ['media_type' => $mime, 'data' => base64_encode((string) file_get_contents((string) $tmp))];
    }

    return $images;
}

/**
 * If AI assistance is configured, ask the model to pre-select template regions for a
 * cached source and attach them for the designer to show. Best-effort: any failure
 * (misconfig, network, bad key) is surfaced as a flash but never blocks the manual
 * designer, which remains the fallback and the source of truth.
 */
function maybe_attach_ai_suggestions($ai, $externalImporter, string $sourceId, string $kind): void
{
    if (!$ai->isConfigured('regions')) {
        return;
    }

    try {
        $source = $externalImporter->getCachedTemplateSource($sourceId);
        $suggestions = $ai->suggestRoles((string) $source['html'], $kind, $externalImporter->templateRoles($kind));
        if ($suggestions !== []) {
            $externalImporter->attachTemplateSuggestions($sourceId, $suggestions);
            Flash::push('success', 'AI pre-selected ' . count($suggestions) . ' region(s). Review and adjust them before saving the template.');
        } else {
            Flash::push('error', 'The AI assistant could not confidently match any regions; select them manually.');
        }
    } catch (Throwable $error) {
        Flash::push('error', 'AI suggestion skipped: ' . $error->getMessage() . ' You can still select regions manually.');
    }
}

/**
 * The old bottom "multi-page dashboard router": render edit/views/<view>.php in
 * the layout, with the same local variables the views had in index.php.
 */
function render_dashboard_view(string $view, array $ctx, array $vars = []): void
{
    extract(array_intersect_key($ctx, array_flip(Dashboard::CONTEXT_KEYS)), EXTR_SKIP);
    extract($vars, EXTR_SKIP);

    $availableThemes = $generator->availableThemes();
    $currentTheme = $generator->currentTheme();

    ob_start();
    include dirname(__DIR__) . '/views/' . $view . '.php';
    $viewTitles = ['dashboard' => 'Dashboard', 'themes' => 'Themes', 'tools' => 'Tools', 'migrate' => 'Migrate', 'account' => 'Account', 'settings' => 'Settings'];
    layout($viewTitles[$view], (string) ob_get_clean(), $appUrl, $siteTitle, $user, $view);
}

}
