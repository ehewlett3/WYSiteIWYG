<?php
declare(strict_types=1);

namespace WYSiteIWYG\Plugins;

use InvalidArgumentException;
use RuntimeException;
use Throwable;
use WYSiteIWYG\AssetPolicy;
use WYSiteIWYG\Filesystem;
use WYSiteIWYG\Router;
use WYSiteIWYG\Sanitizer;
use WYSiteIWYG\SiteType;

/**
 * PLG-1: discovers plugins in edit/plugins/<id>/ (the folder is injectable, so
 * tests use fixtures), validates their manifests, loads the enabled ones and
 * isolates failures: an exception while loading records the error, marks the
 * plugin "failed" and the app carries on without it.
 *
 * A plugin found on disk stays disabled until an admin enables it. State lives
 * in <storage>/plugins.local.php (enabled list, load errors, published asset
 * versions); plugin data in <storage>/plugins/<id>/.
 */
final class PluginManager
{
    public const SUPPORTED_API = [1];
    public const ID_PATTERN = '/^[a-z0-9](?:[a-z0-9]|-(?=[a-z0-9])){1,39}$/';

    private static ?self $active = null;

    private string $pluginsDir;
    private string $storageDir;
    private string $rootPath;
    /** @var array<string, mixed> */
    private array $app;
    /** @var array<string, array<string, mixed>>|null */
    private ?array $discovered = null;
    /** @var array<string, Registrar> */
    private array $loaded = [];
    /** @var array<string, string> load errors of this request */
    private array $failed = [];
    /** @var array{enabled:string[], errors:array<string,string>, published:array<string,string>}|null */
    private ?array $state = null;
    private ?Embeds $embeds = null;
    private ?HttpClient $http = null;
    private ?PublicMounts $mounts = null;
    /** @var array<string, PluginSettings> */
    private array $settings = [];

    /** @param array<string, mixed> $app bootstrap objects (rootPath, repository, generator, settings, media, externalImporter, appUrl, …) */
    public function __construct(string $pluginsDir, string $storageDir, array $app)
    {
        $this->pluginsDir = rtrim($pluginsDir, '/');
        $this->storageDir = rtrim($storageDir, '/');
        $this->rootPath = rtrim((string) ($app['rootPath'] ?? dirname($this->storageDir, 2)), '/');
        $this->app = $app;
    }

    public static function active(): ?self
    {
        return self::$active;
    }

    /** Fire an event on the active manager (no-op without plugins). Used by core code. */
    public static function fire(string $event, array $payload = []): void
    {
        self::$active?->emit($event, $payload);
    }

    // ---------------------------------------------------------------- paths

    public function pluginsDir(): string
    {
        return $this->pluginsDir;
    }

    public function storageDir(): string
    {
        return $this->storageDir;
    }

    public function rootPath(): string
    {
        return $this->rootPath;
    }

    public function pluginDir(string $id): string
    {
        return $this->pluginsDir . '/' . $id;
    }

    public function app(string $key, mixed $default = null): mixed
    {
        return $this->app[$key] ?? $default;
    }

    /** Add or replace a bootstrap object (e.g. once the app array is complete). */
    public function setApp(string $key, mixed $value): void
    {
        $this->app[$key] = $value;
    }

    // ---------------------------------------------------------------- discovery

    /**
     * Every folder in the plugins dir with its manifest and problems.
     *
     * @return array<string, array{id:string, dir:string, manifest:array<string,mixed>, errors:string[], missing:string[]}>
     */
    public function discover(bool $refresh = false): array
    {
        if ($this->discovered !== null && !$refresh) {
            return $this->discovered;
        }
        $found = [];
        foreach (glob($this->pluginsDir . '/*', GLOB_ONLYDIR) ?: [] as $dir) {
            $folder = basename($dir);
            if (str_starts_with($folder, '.') || is_link($dir)) {
                continue;
            }
            [$manifest, $errors] = self::readManifest($dir);
            $found[$folder] = [
                'id' => $folder,
                'dir' => $dir,
                'manifest' => $manifest,
                'errors' => $errors,
                'missing' => $errors === [] ? $this->missingRequirements($manifest) : [],
            ];
        }
        ksort($found);

        return $this->discovered = $found;
    }

    /**
     * Validate <dir>/plugin.json.
     *
     * @return array{0:array<string,mixed>, 1:string[]} manifest, errors
     */
    public static function readManifest(string $dir): array
    {
        $folder = basename($dir);
        $errors = [];
        if (preg_match(self::ID_PATTERN, $folder) !== 1) {
            $errors[] = 'The folder name "' . $folder . '" is not a valid plugin id (2–40 lowercase letters, digits and single hyphens).';
        }
        $file = $dir . '/plugin.json';
        if (!is_file($file)) {
            return [[], array_merge($errors, ['plugin.json is missing.'])];
        }
        $manifest = json_decode((string) file_get_contents($file), true);
        if (!is_array($manifest) || array_is_list($manifest)) {
            return [[], array_merge($errors, ['plugin.json is not a JSON object.'])];
        }
        if (($manifest['id'] ?? null) !== $folder) {
            $errors[] = 'The manifest id "' . (is_scalar($manifest['id'] ?? null) ? (string) $manifest['id'] : '') . '" does not match the folder name "' . $folder . '".';
        }
        foreach (['name', 'version'] as $key) {
            if (!is_string($manifest[$key] ?? null) || trim($manifest[$key]) === '') {
                $errors[] = 'The manifest needs a "' . $key . '".';
            }
        }
        if (!is_int($manifest['api'] ?? null) || !in_array($manifest['api'], self::SUPPORTED_API, true)) {
            $errors[] = 'Plugin API version ' . json_encode($manifest['api'] ?? null) . ' is not supported (supported: ' . implode(', ', self::SUPPORTED_API) . ').';
        }
        $requires = $manifest['requires'] ?? [];
        if (!is_array($requires)) {
            $errors[] = '"requires" must be an object.';
            $requires = [];
        }
        foreach (['php', 'plugins'] as $key) {
            $list = $requires[$key] ?? [];
            if (!is_array($list) || !array_is_list($list) || array_filter($list, static fn($v): bool => !is_string($v) || $v === '') !== []) {
                $errors[] = '"requires.' . $key . '" must be a list of names.';
            }
        }
        if (!is_file($dir . '/plugin.php')) {
            $errors[] = 'plugin.php is missing.';
        }
        $manifest['description'] = is_string($manifest['description'] ?? null) ? $manifest['description'] : '';

        return [$manifest, $errors];
    }

    /** @return string[] human-readable unmet requirements */
    private function missingRequirements(array $manifest): array
    {
        $missing = [];
        foreach ((array) ($manifest['requires']['php'] ?? []) as $extension) {
            if (!extension_loaded((string) $extension)) {
                $missing[] = 'PHP extension ' . $extension;
            }
        }
        foreach ((array) ($manifest['requires']['plugins'] ?? []) as $plugin) {
            if (!is_dir($this->pluginsDir . '/' . $plugin)) {
                $missing[] = 'plugin ' . $plugin;
            }
        }

        return $missing;
    }

    /**
     * Installed plugins for Settings → Plugins and the CLI.
     *
     * @return array<int, array{id:string, name:string, version:string, description:string, status:string, error:string, missing:string[], hasSettings:bool, disableWarning:?string}>
     */
    public function plugins(): array
    {
        $out = [];
        $enabled = $this->enabledIds();
        foreach ($this->discover() as $id => $info) {
            $error = '';
            if ($info['errors'] !== []) {
                $status = 'invalid';
                $error = implode(' ', $info['errors']);
            } elseif (isset($this->failed[$id]) || (in_array($id, $enabled, true) && !isset($this->loaded[$id]) && isset($this->state()['errors'][$id]))) {
                $status = 'failed';
                $error = $this->failed[$id] ?? $this->state()['errors'][$id];
            } elseif (in_array($id, $enabled, true)) {
                $status = 'enabled';
            } elseif ($info['missing'] !== []) {
                $status = 'requirements';
                $error = 'Missing: ' . implode(', ', $info['missing']) . '.';
            } else {
                $status = 'disabled';
            }
            $out[] = [
                'id' => $id,
                'name' => (string) ($info['manifest']['name'] ?? $id),
                'version' => (string) ($info['manifest']['version'] ?? ''),
                'description' => (string) ($info['manifest']['description'] ?? ''),
                'status' => $status,
                'error' => $error,
                'missing' => $info['missing'],
                'hasSettings' => isset($this->loaded[$id]) && $this->loaded[$id]->settingsSchema() !== [],
                'disableWarning' => $status === 'enabled' ? $this->disableWarning($id) : null,
            ];
        }

        return $out;
    }

    // ---------------------------------------------------------------- state

    /** @return array{enabled:string[], errors:array<string,string>, published:array<string,string>} */
    private function state(): array
    {
        if ($this->state === null) {
            $file = $this->storageDir . '/plugins.local.php';
            $data = is_file($file) ? require $file : [];
            $data = is_array($data) ? $data : [];
            $this->state = [
                'enabled' => array_values(array_filter((array) ($data['enabled'] ?? []), 'is_string')),
                'errors' => array_map('strval', (array) ($data['errors'] ?? [])),
                'published' => array_map('strval', (array) ($data['published'] ?? [])),
            ];
        }

        return $this->state;
    }

    private function saveState(array $state): void
    {
        $state['enabled'] = array_values(array_unique($state['enabled']));
        $this->state = $state;
        Filesystem::ensureDirectory($this->storageDir);
        Filesystem::atomicWrite($this->storageDir . '/plugins.local.php', "<?php\n// Written by WYSiteIWYG: enabled plugins and their load errors.\nreturn " . var_export($state, true) . ";\n");
    }

    /** @return string[] */
    public function enabledIds(): array
    {
        return $this->state()['enabled'];
    }

    public function isEnabled(string $id): bool
    {
        return in_array($id, $this->enabledIds(), true);
    }

    public function isLoaded(string $id): bool
    {
        return isset($this->loaded[$id]);
    }

    public function registrar(string $id): ?Registrar
    {
        return $this->loaded[$id] ?? null;
    }

    /** The error that stopped a plugin loading, if any. */
    public function error(string $id): ?string
    {
        return $this->failed[$id] ?? ($this->state()['errors'][$id] ?? null);
    }

    // ---------------------------------------------------------------- boot

    /**
     * Load every enabled plugin and install the core hooks (page filter, media
     * references, sanitizer asset allowlist, events). Never throws for a plugin.
     */
    public function boot(): void
    {
        foreach ($this->enabledIds() as $id) {
            $this->load($id);
        }
        $state = $this->state();
        $errors = $this->failed + array_intersect_key($state['errors'], array_flip(array_diff($this->enabledIds(), array_keys($this->loaded))));
        foreach (array_keys($this->loaded) as $id) {
            unset($errors[$id]);
        }
        if ($errors !== $state['errors']) {
            $state['errors'] = $errors;
            $this->safeSaveState($state);
        }
        $this->activate();

        // A plugin updated on disk republishes its public/ files on the next request.
        foreach (array_keys($this->loaded) as $id) {
            $version = (string) ($this->discover()[$id]['manifest']['version'] ?? '');
            if (($this->state()['published'][$id] ?? null) !== $version) {
                try {
                    $this->publishAssets($id);
                } catch (Throwable $error) {
                    error_log('WYSiteIWYG: publishing assets of plugin ' . $id . ' failed: ' . $error->getMessage());
                }
            }
        }
    }

    /** Make this the manager the page filter, media library, sanitizer and events use. */
    public function activate(): void
    {
        self::$active = $this;
        $embeds = $this->embeds();
        Embeds::setActive($embeds);
        Filesystem::setPageHooks(
            [$embeds, 'filter'],
            function (string $path, bool $interactive) use ($embeds): void {
                $page = $embeds->pagePathFor($path);
                if ($interactive && $page !== null) {
                    $this->emit('page.saved', ['path' => $page]);
                }
            }
        );
        MediaReferences::setProvider(fn(): array => $this->mediaReferences());
        SiteType::setExtraSkipped(fn(): array => $this->excludedPaths());
        Sanitizer::setPluginAssetIds(array_keys($this->loaded));
    }

    /** What disabling a loaded plugin does, in words, or null when it has nothing to warn about. */
    public function disableWarning(string $id): ?string
    {
        $provider = isset($this->loaded[$id]) ? $this->loaded[$id]->disableWarningProvider() : null;
        if ($provider === null) {
            return null;
        }
        try {
            $text = trim((string) $provider($this->context($id)));
        } catch (Throwable $error) {
            error_log('WYSiteIWYG: disable warning of plugin ' . $id . ' failed: ' . $error->getMessage());
            return null;
        }

        return $text === '' ? null : $text;
    }

    /** @return string[] site folders loaded plugins keep out of scans, sitemap and imports */
    public function excludedPaths(): array
    {
        $paths = [];
        foreach ($this->loaded as $id => $registrar) {
            foreach ($registrar->excludeProviders() as $provider) {
                try {
                    foreach ((array) $provider($this->context($id)) as $path) {
                        $paths[] = (string) $path;
                    }
                } catch (Throwable $error) {
                    error_log('WYSiteIWYG: excluded paths of plugin ' . $id . ' failed: ' . $error->getMessage());
                }
            }
        }

        return $paths;
    }

    /** Undo activate() (tests, and when switching sites in one process). */
    public function deactivate(): void
    {
        if (self::$active === $this) {
            self::$active = null;
            Embeds::setActive(null);
            Filesystem::setPageHooks(null, null);
            MediaReferences::setProvider(null);
            SiteType::setExtraSkipped(null);
            Sanitizer::setPluginAssetIds([]);
        }
    }

    private function load(string $id, array $visiting = []): bool
    {
        if (isset($this->loaded[$id])) {
            return true;
        }
        if (isset($this->failed[$id])) {
            return false;
        }
        $info = $this->discover()[$id] ?? null;
        try {
            if ($info === null) {
                throw new RuntimeException('The plugin folder is missing.');
            }
            if ($info['errors'] !== []) {
                throw new RuntimeException(implode(' ', $info['errors']));
            }
            if ($info['missing'] !== []) {
                throw new RuntimeException('Missing: ' . implode(', ', $info['missing']) . '.');
            }
            foreach ((array) ($info['manifest']['requires']['plugins'] ?? []) as $dependency) {
                if (in_array($dependency, $visiting, true)) {
                    throw new RuntimeException('Circular plugin requirement on ' . $dependency . '.');
                }
                if (!$this->isEnabled($dependency) || !$this->load($dependency, [...$visiting, $id])) {
                    throw new RuntimeException('It needs the plugin ' . $dependency . ' enabled.');
                }
            }

            $setup = self::includePlugin($info['dir'] . '/plugin.php');
            if (!is_callable($setup)) {
                throw new RuntimeException('plugin.php must return a function that takes the Registrar.');
            }
            $registrar = new Registrar($id);
            $setup($registrar);
            $this->assertCompatible($registrar);
            $this->loaded[$id] = $registrar;
            Sanitizer::setPluginAssetIds(array_keys($this->loaded));

            return true;
        } catch (Throwable $error) {
            $message = $error->getMessage() !== '' ? $error->getMessage() : get_class($error);
            $this->failed[$id] = $message;
            error_log('WYSiteIWYG: plugin ' . $id . ' failed to load: ' . $message);

            return false;
        }
    }

    private static function includePlugin(string $file): mixed
    {
        static $cache = [];
        $real = (string) realpath($file);
        if (!array_key_exists($real, $cache)) {
            defined('WYSITE_APP') || define('WYSITE_APP', true);
            $cache[$real] = (static fn(string $__file): mixed => require $__file)($real);
        }

        return $cache[$real];
    }

    /** Conflicts with plugins already loaded (embed types, mounts, services) and route name length. */
    private function assertCompatible(Registrar $registrar): void
    {
        $id = $registrar->id();
        foreach ($this->loaded as $other) {
            foreach (['embed type' => [$registrar->embeds(), $other->embeds()], 'public route' => [$registrar->publicRoutes(), $other->publicRoutes()], 'service' => [$registrar->services(), $other->services()]] as $what => [$mine, $theirs]) {
                $clash = array_intersect_key($mine, $theirs);
                if ($clash !== []) {
                    throw new RuntimeException('The ' . $what . ' "' . array_key_first($clash) . '" is already provided by the plugin ' . $other->id() . '.');
                }
            }
        }
        foreach ([...array_keys($registrar->pages()), 'settings'] as $slug) {
            if (strlen(self::pageAction($id, $slug)) > 64) {
                throw new RuntimeException('The admin page name "' . $slug . '" is too long for this plugin id.');
            }
        }
        foreach (array_keys($registrar->actions()) as $name) {
            if (strlen(self::doAction($id, $name)) > 64) {
                throw new RuntimeException('The action name "' . $name . '" is too long for this plugin id.');
            }
        }
    }

    // ---------------------------------------------------------------- enable / disable

    /** Enable a plugin: load it, mount its public routes, publish public/, fire plugin.enabled. */
    public function enable(string $id): void
    {
        $info = $this->discover(true)[$id] ?? null;
        if ($info === null) {
            throw new RuntimeException('There is no plugin "' . $id . '".');
        }
        if ($info['errors'] !== []) {
            throw new RuntimeException('The plugin ' . $id . ' is invalid: ' . implode(' ', $info['errors']));
        }
        if ($info['missing'] !== []) {
            throw new RuntimeException('The plugin ' . $id . ' cannot be enabled. Missing: ' . implode(', ', $info['missing']) . '.');
        }
        foreach ((array) ($info['manifest']['requires']['plugins'] ?? []) as $dependency) {
            if (!$this->isEnabled($dependency)) {
                throw new RuntimeException('Enable the plugin ' . $dependency . ' first; ' . $id . ' needs it.');
            }
        }
        if ($this->isEnabled($id) && isset($this->loaded[$id])) {
            return;
        }

        unset($this->failed[$id]);
        $state = $this->state();
        if (!$this->isEnabled($id)) {
            $state['enabled'][] = $id; // load() checks dependencies against the enabled list
        }
        $this->state = $state;
        if (!$this->load($id)) {
            $error = $this->failed[$id];
            unset($this->failed[$id]);
            $state['enabled'] = array_values(array_diff($state['enabled'], [$id]));
            $this->state = $state;
            throw new RuntimeException('The plugin ' . $id . ' failed to load: ' . $error);
        }

        $mounted = [];
        try {
            foreach (array_keys($this->loaded[$id]->publicRoutes()) as $mount) {
                $this->mounts()->mount($id, $mount);
                $mounted[] = $mount;
            }
            $this->publishAssets($id, false);
        } catch (Throwable $error) {
            foreach ($mounted as $mount) {
                $this->mounts()->unmount($id, $mount);
            }
            unset($this->loaded[$id]);
            $state['enabled'] = array_values(array_diff($state['enabled'], [$id]));
            $this->state = $state;
            Sanitizer::setPluginAssetIds(array_keys($this->loaded));
            throw $error;
        }

        unset($state['errors'][$id]);
        $state['published'][$id] = (string) ($info['manifest']['version'] ?? '');
        $this->saveState($state);
        if (self::$active === $this) {
            $this->activate();
        }
        $this->emit('plugin.enabled', ['id' => $id]);

        // Pages kept their last HTML while the plugin was off; render them fresh.
        foreach (array_keys($this->loaded[$id]->embeds()) as $type) {
            $this->embeds()->rerender($type);
        }
    }

    /** Disable a plugin: fire plugin.disabled, unmount, remove published assets. Its data stays. */
    public function disable(string $id): void
    {
        foreach ($this->enabledIds() as $other) {
            if ($other !== $id && in_array($id, (array) ($this->discover()[$other]['manifest']['requires']['plugins'] ?? []), true)) {
                throw new RuntimeException('Disable ' . $other . ' first; it needs ' . $id . '.');
            }
        }
        if (isset($this->loaded[$id])) {
            $this->emit('plugin.disabled', ['id' => $id]);
        }
        $mounts = isset($this->loaded[$id]) ? array_keys($this->loaded[$id]->publicRoutes()) : [];
        foreach ($mounts as $mount) {
            $this->mounts()->unmount($id, $mount);
        }
        $this->mounts()->unmountAll($id);
        $this->removeAssets($id);
        unset($this->loaded[$id], $this->failed[$id]);

        $state = $this->state();
        $state['enabled'] = array_values(array_diff($state['enabled'], [$id]));
        unset($state['errors'][$id], $state['published'][$id]);
        $this->saveState($state);
        if (self::$active === $this) {
            $this->activate();
        } else {
            Sanitizer::setPluginAssetIds(array_keys($this->loaded));
        }
    }

    private function safeSaveState(array $state): void
    {
        try {
            $this->saveState($state);
        } catch (Throwable $error) {
            $this->state = $state;
            error_log('WYSiteIWYG: could not record plugin state: ' . $error->getMessage());
        }
    }

    // ---------------------------------------------------------------- public assets

    /** Copy <plugin>/public/ to <site>/assets/plugins/<id>/ (static files only). */
    public function publishAssets(string $id, bool $recordVersion = true): void
    {
        $source = $this->pluginDir($id) . '/public';
        $target = $this->publicAssetDir($id);
        $this->removeAssets($id);
        if (is_dir($source)) {
            AssetPolicy::ensureAssetsHtaccess($this->rootPath);
            $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($source, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::SELF_FIRST);
            foreach ($iterator as $file) {
                $relative = substr(str_replace('\\', '/', $file->getPathname()), strlen($source) + 1);
                if ($file->isLink() || preg_match('#(^|/)\.#', $relative) === 1 || !$file->isFile()) {
                    continue;
                }
                if (!AssetPolicy::isAllowedExtension((string) pathinfo($relative, PATHINFO_EXTENSION))) {
                    continue;
                }
                Filesystem::ensureDirectory(dirname($target . '/' . $relative));
                Filesystem::atomicWrite($target . '/' . $relative, (string) file_get_contents($file->getPathname()));
            }
        }
        if ($recordVersion) {
            $state = $this->state();
            $state['published'][$id] = (string) ($this->discover()[$id]['manifest']['version'] ?? '');
            $this->safeSaveState($state);
        }
    }

    public function removeAssets(string $id): void
    {
        if (preg_match(self::ID_PATTERN, $id) === 1) {
            self::removeTree($this->publicAssetDir($id));
        }
    }

    public function publicAssetDir(string $id): string
    {
        return $this->rootPath . '/assets/plugins/' . $id;
    }

    private static function removeTree(string $dir): void
    {
        if (is_link($dir) || is_file($dir)) {
            @unlink($dir);
            return;
        }
        if (!is_dir($dir)) {
            return;
        }
        $items = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($items as $item) {
            $item->isDir() && !$item->isLink() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
        }
        @rmdir($dir);
    }

    // ---------------------------------------------------------------- services used by the core

    public function context(string $id, ?array $user = null): PluginContext
    {
        return new PluginContext($this, $id, $user);
    }

    public function settingsFor(string $id): PluginSettings
    {
        return $this->settings[$id] ??= new PluginSettings(
            $this->storageDir . '/plugins/' . $id . '/settings.local.php',
            isset($this->loaded[$id]) ? $this->loaded[$id]->settingsSchema() : []
        );
    }

    public function embeds(): Embeds
    {
        return $this->embeds ??= new Embeds($this);
    }

    public function mounts(): PublicMounts
    {
        return $this->mounts ??= new PublicMounts($this->rootPath, dirname($this->storageDir));
    }

    public function http(): HttpClient
    {
        return $this->http ??= new HttpClient(function (): ?callable {
            $importer = $this->app['externalImporter'] ?? null;
            return is_object($importer) && method_exists($importer, 'transport') ? $importer->transport() : null;
        });
    }

    public function service(string $name): ?object
    {
        return $this->services()[$name] ?? null;
    }

    /** @return array<string, object> */
    public function services(): array
    {
        $services = [];
        foreach ($this->loaded as $registrar) {
            $services += $registrar->services();
        }

        return $services;
    }

    public function publicSessionProvider(): ?PublicSessionProvider
    {
        foreach ($this->loaded as $registrar) {
            if ($registrar->publicSessionProvider() !== null) {
                return $registrar->publicSessionProvider();
            }
        }

        return null;
    }

    /** @return array{plugin:string, handler:callable, csrf:bool, index:bool}|null */
    public function publicRoute(string $mount): ?array
    {
        foreach ($this->loaded as $id => $registrar) {
            $route = $registrar->publicRoutes()[$mount] ?? null;
            if ($route !== null) {
                return ['plugin' => $id] + $route;
            }
        }

        return null;
    }

    /** @return array{plugin:string, renderer:EmbedRenderer, label:string, insertable:bool, editPage:string, items:?callable}|null */
    public function embedDefinition(string $type): ?array
    {
        return $this->embedDefinitions()[$type] ?? null;
    }

    /** @return array<string, array<string, mixed>> */
    public function embedDefinitions(): array
    {
        $out = [];
        foreach ($this->loaded as $id => $registrar) {
            foreach ($registrar->embeds() as $type => $definition) {
                $out[$type] = ['plugin' => $id] + $definition;
            }
        }

        return $out;
    }

    /** @return string[] loaded plugins that register embeds (their head asset tags are managed) */
    public function embedPluginIds(): array
    {
        return array_keys(array_filter($this->loaded, static fn(Registrar $r): bool => $r->embeds() !== []));
    }

    /** @return string[] site-relative media paths every loaded plugin reports */
    public function mediaReferences(): array
    {
        $paths = [];
        foreach ($this->loaded as $id => $registrar) {
            foreach ($registrar->mediaProviders() as $provider) {
                try {
                    foreach ((array) $provider($this->context($id)) as $path) {
                        $path = ltrim(rawurldecode((string) parse_url((string) $path, PHP_URL_PATH)), '/');
                        if ($path !== '') {
                            $paths[$path] = true;
                        }
                    }
                } catch (Throwable $error) {
                    error_log('WYSiteIWYG: media references of plugin ' . $id . ' failed: ' . $error->getMessage());
                }
            }
        }

        return array_keys($paths);
    }

    /** Call every listener of $event; a failing listener is logged and skipped. */
    public function emit(string $event, array $payload = []): void
    {
        if (!in_array($event, Registrar::EVENTS, true)) {
            throw new InvalidArgumentException('Unknown event "' . $event . '".');
        }
        foreach ($this->loaded as $id => $registrar) {
            foreach ($registrar->listeners($event) as $listener) {
                try {
                    $listener($payload, $this->context($id));
                } catch (Throwable $error) {
                    error_log('WYSiteIWYG: plugin ' . $id . ' failed on ' . $event . ': ' . $error->getMessage());
                }
            }
        }
        // Rebuilds skip exclude_template pages; their embeds still need a fresh render.
        if (in_array($event, ['pages.rebuilt', 'theme.applied'], true) && $this->embedPluginIds() !== []) {
            try {
                Filesystem::withoutRevisions(fn(): int => $this->embeds()->refreshAll());
            } catch (Throwable $error) {
                error_log('WYSiteIWYG: refreshing embeds failed: ' . $error->getMessage());
            }
        }
    }

    // ---------------------------------------------------------------- schedules

    /**
     * Run every schedule whose interval has passed (php edit/cli.php cron, and
     * lazily after dashboard requests). A lock keeps runs from overlapping; a
     * failing task is logged and waits for its next interval.
     *
     * @return string[] "<plugin>:<name>" of the tasks that ran
     */
    public function hasSchedules(): bool
    {
        foreach ($this->loaded as $registrar) {
            if ($registrar->schedules() !== []) {
                return true;
            }
        }

        return false;
    }

    public function runDueSchedules(?int $now = null): array
    {
        $now ??= time();
        $due = [];
        foreach ($this->loaded as $id => $registrar) {
            foreach ($registrar->schedules() as $name => $schedule) {
                $due[$id . ':' . $name] = [$id, $schedule];
            }
        }
        if ($due === []) {
            return [];
        }
        Filesystem::ensureDirectory($this->storageDir);
        $lock = @fopen($this->storageDir . '/plugin-schedule.lock', 'c');
        if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
            return [];
        }
        $ran = [];
        try {
            $file = $this->storageDir . '/plugin-schedule.local.json';
            $last = is_file($file) ? (array) json_decode((string) file_get_contents($file), true) : [];
            foreach ($due as $key => [$id, $schedule]) {
                if ($now - (int) ($last[$key] ?? 0) < $schedule['interval']) {
                    continue;
                }
                $last[$key] = $now;
                Filesystem::atomicWrite($file, (string) json_encode($last, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
                try {
                    ($schedule['task'])($this->context($id));
                } catch (Throwable $error) {
                    error_log('WYSiteIWYG: scheduled task ' . $key . ' failed: ' . $error->getMessage());
                }
                $ran[] = $key;
            }
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }

        return $ran;
    }

    // ---------------------------------------------------------------- dashboard routes

    public static function pageAction(string $id, string $slug): string
    {
        return 'p--' . $id . '--' . $slug;
    }

    public static function doAction(string $id, string $name): string
    {
        return 'pd--' . $id . '--' . $name;
    }

    /**
     * ?action=plugin&plugin=<id>&page=<slug> and ?action=plugin-do&plugin=<id>&do=<name>
     * map to the router names the plugin's routes are registered under.
     */
    public function resolveAction(string $action, array $query): string
    {
        $id = (string) ($query['plugin'] ?? '');
        if (!in_array($action, ['plugin', 'plugin-do'], true) || !isset($this->loaded[$id])) {
            return $action;
        }
        if ($action === 'plugin-do') {
            $name = (string) ($query['do'] ?? '');
            return preg_match(Registrar::NAME_PATTERN, $name) === 1 ? self::doAction($id, $name) : $action;
        }
        $slug = (string) ($query['page'] ?? '');
        if ($slug === '') {
            $slug = (string) (array_key_first($this->loaded[$id]->pages()) ?? 'settings');
        }

        return preg_match(Registrar::NAME_PATTERN, $slug) === 1 ? self::pageAction($id, $slug) : $action;
    }

    /**
     * Register every loaded plugin's admin pages and actions in the router (so
     * method, auth and CSRF are enforced exactly as for core routes) and add
     * nav:true pages to the dashboard nav. A plugin whose routes clash is marked
     * failed and skipped.
     *
     * @param callable(string $title, string $body, array $ctx, ?string $navActive, array $assets): void $layout
     */
    public function registerRoutes(Router $router, callable $layout, ?callable $addNav = null): void
    {
        $addNav ??= [\WYSiteIWYG\Dashboard::class, 'addNavItem'];
        foreach ($this->loaded as $id => $registrar) {
            $routes = [];
            $nav = [];
            $pages = $registrar->pages();
            if ($registrar->settingsSchema() !== [] && !isset($pages['settings'])) {
                $pages['settings'] = [
                    'label' => ($this->discover()[$id]['manifest']['name'] ?? $id) . ' settings',
                    'render' => fn(PluginContext $ctx): string => $this->renderSettingsForm($ctx),
                    'auth' => 'admin', 'nav' => false, 'scripts' => [], 'styles' => [],
                ];
            }
            foreach ($pages as $slug => $page) {
                $navId = 'plugin-' . $id . '-' . $slug;
                $routes[self::pageAction($id, $slug)] = [
                    'methods' => ['GET'],
                    'auth' => $page['auth'],
                    'adminDenied' => 'redirect',
                    'handler' => function (array $ctx) use ($id, $page, $navId, $layout): void {
                        $pluginCtx = $this->context($id, $ctx['user']);
                        $body = (string) ($page['render'])($pluginCtx);
                        $assets = [];
                        foreach ($page['styles'] as $file) {
                            $assets[] = ['css', $pluginCtx->assetUrl($file)];
                        }
                        foreach ($page['scripts'] as $file) {
                            $assets[] = ['js', $pluginCtx->assetUrl($file)];
                        }
                        $layout($page['label'], $body, $ctx, $page['nav'] ? $navId : 'settings', $assets);
                    },
                ];
                if ($page['nav']) {
                    $nav[] = [$navId, $page['label'], ['action' => 'plugin', 'plugin' => $id, 'page' => $slug], $page['auth'] === 'admin'];
                }
            }
            foreach ($registrar->actions() as $name => $definition) {
                $handler = $definition['handler'];
                $response = $definition['response'];
                $routes[self::doAction($id, $name)] = array_diff_key($definition, ['handler' => true]) + [
                    'handler' => function (array $ctx) use ($id, $handler, $response, $layout, $name): void {
                        $result = $handler($this->context($id, $ctx['user']));
                        if ($response === 'json' && is_array($result)) {
                            \WYSiteIWYG\json_response($result);
                        }
                        if ($response === 'html' && is_string($result)) {
                            $layout($name, $result, $ctx, 'settings', []);
                        }
                    },
                ];
            }

            try {
                foreach ($routes as $action => $route) {
                    Router::normalize($action, $route);
                    if ($router->has($action)) {
                        throw new RuntimeException('The route ' . $action . ' is already taken.');
                    }
                }
                $router->addRoutes($routes, 'plugin:' . $id);
                foreach ($nav as [$navId, $label, $params, $admin]) {
                    $addNav($navId, $label, $params, $admin);
                }
            } catch (Throwable $error) {
                $this->failed[$id] = $error->getMessage();
                error_log('WYSiteIWYG: plugin ' . $id . ' routes skipped: ' . $error->getMessage());
            }
        }
    }

    /** The auto-rendered settings form (posts to the core plugin-settings-save route). */
    public function renderSettingsForm(PluginContext $ctx): string
    {
        $h = static fn(mixed $v): string => htmlspecialchars((string) $v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $settings = $ctx->settings();
        $values = $settings->all();
        $name = (string) ($this->discover()[$ctx->id()]['manifest']['name'] ?? $ctx->id());
        $html = '<section class="wysite-panel"><div class="wysite-panel__heading"><div><p class="wysite-kicker">Plugin settings</p><h2>' . $h($name) . '</h2></div>'
            . '<a class="wysite-button wysite-button--ghost" href="' . $h($ctx->appUrl() . '/index.php?action=plugins') . '">All plugins</a></div>'
            . '<form method="post" class="wysite-form" action="' . $h($ctx->appUrl() . '/index.php?action=plugin-settings-save&plugin=' . rawurlencode($ctx->id())) . '">'
            . $ctx->csrfField();
        foreach ($settings->schema() as $field) {
            $key = $field['key'];
            $inputName = 'settings[' . $key . ']';
            $value = $values[$key];
            $control = match ($field['type']) {
                'checkbox' => '<input type="checkbox" name="' . $h($inputName) . '" value="1"' . ($value ? ' checked' : '') . '>',
                'textarea' => '<textarea name="' . $h($inputName) . '" rows="5">' . $h($value) . '</textarea>',
                'select' => '<select name="' . $h($inputName) . '">' . implode('', array_map(
                    static fn($optionValue, $optionLabel): string => '<option value="' . $h($optionValue) . '"' . ((string) $optionValue === (string) $value ? ' selected' : '') . '>' . $h($optionLabel) . '</option>',
                    array_keys($field['options']),
                    $field['options']
                )) . '</select>',
                default => '<input type="' . ($field['type'] === 'number' ? 'number' : ($field['type'] === 'url' ? 'url' : 'text')) . '" name="' . $h($inputName) . '" value="' . $h($value) . '"' . ($field['type'] === 'number' ? ' step="any"' : '') . '>',
            };
            $html .= '<label class="wysite-field"><span>' . $h($field['label']) . '</span>' . $control
                . ($field['help'] !== '' ? '<small class="wysite-muted">' . $h($field['help']) . '</small>' : '') . '</label>';
        }

        return $html . '<div class="wysite-hero-actions"><button class="wysite-button" type="submit">Save settings</button></div></form></section>';
    }
}
