<?php
declare(strict_types=1);

namespace WYSite\Plugins;

use WYSite\App;
use WYSite\Import\HttpClient;
use WYSite\Security\Csrf;
use WYSite\Storage\JsonStore;

/**
 * Safe, zero-database execution context handed to every plugin callback.
 * Provides locked atomic JSON flat-file storage, plugin settings, SSRF-pinned HttpClient,
 * CSRF fields, URL builders, plugin-to-plugin services, and read-safe access to WYSite core.
 */
final class PluginContext
{
    private readonly string $dataDir;
    private readonly string $settingsFile;

    public function __construct(
        public readonly string $id,
        public readonly string $pluginDir,
        private readonly App $app,
        private readonly PluginManager $manager,
    ) {
        $this->dataDir = $app->storageDir() . '/plugins/' . $id;
        $this->settingsFile = $this->dataDir . '/settings.local.json';
    }

    public function dataDir(): string
    {
        $this->app->fs()->ensureDirectory($this->dataDir, true);
        return $this->dataDir;
    }

    /** @return array<string, mixed> */
    public function readJson(string $relativeName, array $default = []): array
    {
        $clean = ltrim(str_replace(['..', '\\'], '', $relativeName), '/');
        return $this->app->jsonStore()->read($this->dataDir() . '/' . $clean, $default);
    }

    /** @param array<string, mixed> $data */
    public function writeJson(string $relativeName, array $data): void
    {
        $clean = ltrim(str_replace(['..', '\\'], '', $relativeName), '/');
        $this->app->jsonStore()->write($this->dataDir() . '/' . $clean, $data);
    }

    /**
     * @param callable(array<string, mixed>): array<string, mixed> $mutator
     * @return array<string, mixed>
     */
    public function updateJson(string $relativeName, callable $mutator, array $default = []): array
    {
        $clean = ltrim(str_replace(['..', '\\'], '', $relativeName), '/');
        return $this->app->jsonStore()->update($this->dataDir() . '/' . $clean, $mutator, $default);
    }

    /** @return array<string, mixed> */
    public function settings(): array
    {
        $schema = $this->manager->settingsSchema($this->id);
        $defaults = [];
        foreach ($schema as $field) {
            if (!empty($field['key'])) {
                $defaults[(string) $field['key']] = $field['default'] ?? '';
            }
        }
        return array_merge($defaults, $this->app->jsonStore()->read($this->settingsFile, []));
    }

    /** @param array<string, mixed> $values */
    public function saveSettings(array $values): void
    {
        $this->app->jsonStore()->write($this->settingsFile, $values);
    }

    public function http(): HttpClient
    {
        return $this->app->http();
    }

    public function jsonStore(): JsonStore
    {
        return $this->app->jsonStore();
    }

    public function app(): App
    {
        return $this->app;
    }

    public function csrfField(): string
    {
        return Csrf::field();
    }

    /** @param array<string, string> $params */
    public function pageUrl(string $slug, array $params = []): string
    {
        $q = array_merge(['action' => 'plugin-page', 'plugin' => $this->id, 'page' => $slug], $params);
        return $this->app->appUrl() . '/index.php?' . http_build_query($q);
    }

    /** @param array<string, string> $params */
    public function actionUrl(string $do, array $params = []): string
    {
        $q = array_merge(['action' => 'plugin-do', 'plugin' => $this->id, 'do' => $do], $params);
        return $this->app->appUrl() . '/index.php?' . http_build_query($q);
    }

    public function assetUrl(string $relPath): string
    {
        return $this->app->appUrl() . '/plugins/' . rawurlencode($this->id) . '/assets/' . ltrim($relPath, '/');
    }

    public function service(string $name): ?object
    {
        return $this->manager->service($name);
    }

    public function rerenderEmbeds(string $embedType, ?string $embedId = null): int
    {
        return $this->app->embeds()->rerender($embedType, $embedId);
    }
}
