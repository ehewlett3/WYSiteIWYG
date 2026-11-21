<?php
declare(strict_types=1);

namespace WYSiteIWYG\Plugins;

use RuntimeException;
use WYSiteIWYG\Csrf;
use WYSiteIWYG\Flash;
use function WYSiteIWYG\h;

/**
 * PLG-1: what every plugin callback receives — its identity, storage, settings,
 * a safe HTTP client, URL helpers, the signed-in editor (if any), other
 * plugins' services and the core objects (read-mostly; page writes go through
 * the generator so embeds, revisions and hooks apply).
 */
final class PluginContext
{
    private ?PluginStorage $storage = null;
    private ?PluginSettings $settings = null;

    /** @param array<string, mixed>|null $user */
    public function __construct(
        private PluginManager $manager,
        private string $id,
        private ?array $user = null,
    ) {
    }

    public function id(): string
    {
        return $this->id;
    }

    /** Absolute path of the plugin's folder (edit/plugins/<id>). */
    public function dir(): string
    {
        return $this->manager->pluginDir($this->id);
    }

    /** Dashboard URL of the plugin folder (only assets/ is web-readable there). */
    public function url(string $page = '', array $params = []): string
    {
        $query = ['action' => 'plugin', 'plugin' => $this->id] + ($page !== '' ? ['page' => $page] : []) + $params;

        return $this->appUrl() . '/index.php?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
    }

    /** ?action=plugin-do&plugin=<id>&do=<name> */
    public function actionUrl(string $do, array $params = []): string
    {
        $query = ['action' => 'plugin-do', 'plugin' => $this->id, 'do' => $do] + $params;

        return $this->appUrl() . '/index.php?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
    }

    /** URL of a file in the plugin's assets/ folder (dashboard side). */
    public function assetUrl(string $file): string
    {
        return $this->appUrl() . '/' . basename($this->manager->pluginsDir()) . '/' . $this->id . '/assets/' . ltrim($file, '/');
    }

    /** Site-relative URL of a file in the plugin's public/ folder once published. */
    public function publicAssetPath(string $file): string
    {
        return 'assets/plugins/' . $this->id . '/' . ltrim($file, '/');
    }

    public function appUrl(): string
    {
        return rtrim((string) $this->manager->app('appUrl', '/edit'), '/');
    }

    public function siteBaseUrl(): string
    {
        return (string) $this->manager->app('siteBaseUrl', '/');
    }

    public function rootPath(): string
    {
        return $this->manager->rootPath();
    }

    public function storage(): PluginStorage
    {
        return $this->storage ??= new PluginStorage($this->manager->storageDir() . '/plugins/' . $this->id);
    }

    public function settings(): PluginSettings
    {
        return $this->settings ??= $this->manager->settingsFor($this->id);
    }

    public function http(): HttpClient
    {
        return $this->manager->http();
    }

    /** @return array<string, mixed>|null the signed-in editor (username, is_admin), null in cron/public */
    public function user(): ?array
    {
        return $this->user;
    }

    public function isAdmin(): bool
    {
        return !empty($this->user['is_admin']);
    }

    public function csrfToken(): string
    {
        return Csrf::token();
    }

    public function csrfField(): string
    {
        return '<input type="hidden" name="csrf_token" value="' . h(Csrf::token()) . '">';
    }

    /** Another plugin's API (e.g. 'members'), or null when that plugin is not enabled. */
    public function service(string $name): ?object
    {
        return $this->manager->service($name);
    }

    /** @return array<string, object> */
    public function services(): array
    {
        return $this->manager->services();
    }

    public function repository(): \WYSiteIWYG\BlockRepository
    {
        return $this->core('repository');
    }

    public function generator(): \WYSiteIWYG\SiteGenerator
    {
        return $this->core('generator');
    }

    public function siteSettings(): \WYSiteIWYG\SiteSettings
    {
        return $this->core('settings');
    }

    public function media(): \WYSiteIWYG\MediaLibrary
    {
        return $this->core('media');
    }

    public function embeds(): Embeds
    {
        return $this->manager->embeds();
    }

    /** Any other bootstrap object by its key (revisions, auth, themes, …). */
    public function app(string $key): mixed
    {
        return $this->manager->app($key);
    }

    public function flash(string $type, string $message): void
    {
        Flash::push($type, $message);
    }

    public function redirect(string $url): never
    {
        \WYSiteIWYG\redirect($url);
    }

    private function core(string $key): mixed
    {
        $object = $this->manager->app($key);
        if ($object === null) {
            throw new RuntimeException('The core service "' . $key . '" is not available here.');
        }

        return $object;
    }
}
