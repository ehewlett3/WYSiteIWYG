<?php
declare(strict_types=1);

namespace WYSite\View;

use RuntimeException;
use WYSite\App;
use WYSite\Http\Flash;
use WYSite\Security\Csrf;

/**
 * Clean, zero-global view renderer (never uses extract() or $GLOBALS).
 */
final class View
{
    public function __construct(
        private readonly string $viewsDir,
        private readonly App $app,
    ) {}

    /** @param array<string, mixed> $data */
    public function renderPartial(string $template, array $data = [], string &$headerActions = ''): string
    {
        $file = rtrim($this->viewsDir, '/') . '/' . ltrim($template, '/') . '.php';
        if (!is_file($file)) {
            throw new RuntimeException('View not found: ' . $template);
        }
        $app = $this->app;
        $csrf = Csrf::token();
        $csrfField = Csrf::field();

        ob_start();
        try {
            require $file;
        } catch (\Throwable $e) {
            ob_end_clean();
            throw $e;
        }
        return (string) ob_get_clean();
    }

    /**
     * Render a page inside the unified Studio Workspace shell (consistent sidebar + topbar on EVERY screen!).
     *
     * @param array<string, mixed> $data
     * @param array<string, mixed>|null $user
     */
    public function render(string $template, array $data = [], ?array $user = null, string $activeNav = 'pages', string $pageTitle = 'WYSite'): string
    {
        $headerActions = (string) ($data['header_actions'] ?? '');
        $content = $this->renderPartial($template, array_merge($data, ['user' => $user]), $headerActions);
        return $this->renderPartial('layout', [
            'title' => $pageTitle,
            'active_nav' => $activeNav,
            'user' => $user,
            'flashes' => Flash::consume(),
            'content' => $content,
            'header_actions' => $headerActions,
            'studio_theme' => (string) $this->app->settings()->stateGet('studio_theme', 'light'),
            'site_name' => (string) $this->app->settings()->get('site_name', 'My Site'),
            'plugin_nav' => $user !== null ? $this->app->plugins()->navAdminPages() : [],
        ]);
    }

    /** @param array<string, mixed> $data */
    public function renderAuth(string $template, array $data = [], string $pageTitle = 'Sign in — WYSite'): string
    {
        $content = $this->renderPartial($template, $data);
        return $this->renderPartial('auth/shell', [
            'title' => $pageTitle,
            'flashes' => Flash::consume(),
            'content' => $content,
            'studio_theme' => (string) $this->app->settings()->stateGet('studio_theme', 'light'),
        ]);
    }
}
