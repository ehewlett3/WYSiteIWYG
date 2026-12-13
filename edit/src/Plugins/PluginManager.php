<?php
declare(strict_types=1);

namespace WYSite\Plugins;

use InvalidArgumentException;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use WYSite\App;
use WYSite\Http\Router;
use WYSite\Storage\Filesystem;
use WYSite\Storage\JsonStore;
use WYSite\Storage\SitePath;

/**
 * Zero-database modular plugin manager.
 * - Plugins live in `edit/plugins/<id>/` with `plugin.json` + `plugin.php`.
 * - Disabled by default until explicitly enabled by an administrator.
 * - Isolates plugin errors so a failing plugin never brings down WYSite.
 * - Publishes/cleans `public/` assets to `/assets/plugins/<id>/` and public route stubs cleanly.
 */
final class PluginManager
{
    private const API_VERSION = 1;

    private readonly string $pluginsDir;
    private readonly string $stateFile;
    private readonly string $scheduleFile;

    private bool $booted = false;

    /** @var array<string, array<string, mixed>> */
    private array $manifests = [];

    /** @var array<string, Registrar> */
    private array $loaded = [];

    /** @var array<string, string> */
    private array $loadErrors = [];

    /** @var array<string, PluginContext> */
    private array $contexts = [];

    public function __construct(
        private readonly App $app,
        private readonly Filesystem $fs,
        private readonly JsonStore $store,
        private readonly SitePath $paths,
        string $storageDir,
    ) {
        $this->pluginsDir = $paths->editPath() . '/plugins';
        $this->stateFile = rtrim($storageDir, '/') . '/plugins.local.json';
        $this->scheduleFile = rtrim($storageDir, '/') . '/plugin-schedules.local.json';
    }

    /**
     * Discover manifests and boot all enabled plugins (with full exception isolation).
     */
    public function boot(): void
    {
        if ($this->booted) {
            return;
        }
        $this->booted = true;
        $this->discover();
        $enabled = $this->enabledIds();

        foreach ($enabled as $id) {
            if (!isset($this->manifests[$id])) {
                continue;
            }
            $m = $this->manifests[$id];
            if ($m['missing_reqs'] !== []) {
                $this->loadErrors[$id] = 'Missing requirements: ' . implode(', ', $m['missing_reqs']);
                continue;
            }
            $this->loadPlugin($id, $m['dir']);
        }
    }

    /** @return list<array<string, mixed>> */
    public function listAll(): array
    {
        $this->boot();
        $enabled = array_flip($this->enabledIds());
        $out = [];
        foreach ($this->manifests as $id => $m) {
            $isEnabled = isset($enabled[$id]);
            $err = $this->loadErrors[$id] ?? '';
            $reg = $this->loaded[$id] ?? null;
            $out[] = [
                'id' => $id,
                'name' => $m['name'],
                'version' => $m['version'],
                'description' => $m['description'],
                'enabled' => $isEnabled,
                'status' => $err !== '' ? 'failed' : ($isEnabled ? 'enabled' : 'disabled'),
                'error' => $err,
                'missing_reqs' => $m['missing_reqs'],
                'has_settings' => $reg !== null && $reg->settingsSchema !== [],
                'admin_pages' => $reg !== null ? array_values($reg->adminPages) : [],
            ];
        }
        return $out;
    }

    /** @return list<string> */
    public function enabledIds(): array
    {
        $st = $this->store->read($this->stateFile, ['enabled' => []]);
        $ids = is_array($st['enabled'] ?? null) ? $st['enabled'] : [];
        return array_values(array_unique(array_filter(array_map('strval', $ids))));
    }

    public function enable(string $id): void
    {
        $this->boot();
        if (!isset($this->manifests[$id])) {
            throw new InvalidArgumentException('Plugin not found: ' . $id);
        }
        $m = $this->manifests[$id];
        if ($m['missing_reqs'] !== []) {
            throw new RuntimeException('Cannot enable ' . $id . ': missing ' . implode(', ', $m['missing_reqs']));
        }
        $this->loadPlugin($id, $m['dir']);
        if (isset($this->loadErrors[$id])) {
            throw new RuntimeException('Plugin failed to load: ' . $this->loadErrors[$id]);
        }

        $this->publishPublicAssets($id, $m['dir']);
        $this->mountPublicRoutes($id);

        $this->store->update($this->stateFile, static function (array $st) use ($id): array {
            $list = is_array($st['enabled'] ?? null) ? $st['enabled'] : [];
            if (!in_array($id, $list, true)) {
                $list[] = $id;
            }
            $st['enabled'] = array_values($list);
            return $st;
        });

        $this->emit('plugin.enabled', ['plugin' => $id]);
    }

    public function disable(string $id): void
    {
        $this->boot();
        $this->emit('plugin.disabled', ['plugin' => $id]);
        $this->unmountPublicRoutes($id);
        $this->removePublicAssets($id);

        $this->store->update($this->stateFile, static function (array $st) use ($id): array {
            $list = is_array($st['enabled'] ?? null) ? $st['enabled'] : [];
            $st['enabled'] = array_values(array_filter($list, static fn($x): bool => $x !== $id));
            return $st;
        });
        unset($this->loaded[$id]);
    }

    public function contextFor(string $pluginId): PluginContext
    {
        if (!isset($this->contexts[$pluginId])) {
            $dir = $this->manifests[$pluginId]['dir'] ?? ($this->pluginsDir . '/' . $pluginId);
            $this->contexts[$pluginId] = new PluginContext($pluginId, $dir, $this->app, $this);
        }
        return $this->contexts[$pluginId];
    }

    /** @return list<array<string, mixed>> */
    public function navAdminPages(): array
    {
        $this->boot();
        $out = [];
        foreach ($this->loaded as $reg) {
            foreach ($reg->adminPages as $p) {
                if (!empty($p['nav'])) {
                    $out[] = $p;
                }
            }
        }
        return $out;
    }

    /** @return array<string, mixed>|null */
    public function adminPage(string $pluginId, string $slug): ?array
    {
        $this->boot();
        return $this->loaded[$pluginId]->adminPages[$slug] ?? null;
    }

    /** @return array<string, mixed>|null */
    public function action(string $pluginId, string $name): ?array
    {
        $this->boot();
        return $this->loaded[$pluginId]->actions[$name] ?? null;
    }

    /** @return array<string, array<string, mixed>> */
    public function allEmbeds(): array
    {
        $this->boot();
        $out = [];
        foreach ($this->loaded as $reg) {
            foreach ($reg->embeds as $type => $def) {
                // An alias never replaces a plugin's own registration of the type, whatever the load order.
                if (!empty($def['alias']) && isset($out[$type]) && empty($out[$type]['alias'])) {
                    continue;
                }
                $out[$type] = $def;
            }
        }
        return $out;
    }

    /** @return array<string, mixed>|null */
    public function embed(string $type): ?array
    {
        $all = $this->allEmbeds();
        return $all[$type] ?? null;
    }

    /** @return array<string, mixed>|null */
    public function publicRoute(string $mount): ?array
    {
        $this->boot();
        foreach ($this->loaded as $reg) {
            if (isset($reg->publicRoutes[$mount])) {
                return $reg->publicRoutes[$mount];
            }
        }
        return null;
    }

    /** @return list<array<string, mixed>> */
    public function settingsSchema(string $pluginId): array
    {
        $this->boot();
        return $this->loaded[$pluginId]->settingsSchema ?? [];
    }

    public function service(string $name): ?object
    {
        $this->boot();
        foreach ($this->loaded as $reg) {
            if (isset($reg->services[$name])) {
                return $reg->services[$name];
            }
        }
        return null;
    }

    /** @return list<string> */
    public function collectMediaReferences(): array
    {
        $this->boot();
        $refs = [];
        foreach ($this->loaded as $id => $reg) {
            $ctx = $this->contextFor($id);
            foreach ($reg->mediaRefProviders as $provider) {
                try {
                    foreach ((array) $provider($ctx) as $r) {
                        $refs[] = (string) $r;
                    }
                } catch (\Throwable) {
                    continue;
                }
            }
        }
        return array_values(array_unique($refs));
    }

    /** @param array<string, mixed> $payload */
    public function emit(string $event, array $payload = []): void
    {
        $this->boot();
        foreach ($this->loaded as $id => $reg) {
            foreach ($reg->events[$event] ?? [] as $listener) {
                try {
                    $listener($payload, $this->contextFor($id));
                } catch (\Throwable $e) {
                    error_log("[WYSite Plugin {$id}] Event {$event} error: " . $e->getMessage());
                }
            }
        }
    }

    /**
     * Run due scheduled tasks (called by `php edit/cli.php cron` or lazily on dashboard requests).
     *
     * @return list<string>
     */
    public function runDueSchedules(): array
    {
        $this->boot();
        $now = time();
        $ran = [];
        $lastRun = $this->store->read($this->scheduleFile, []);
        $changed = false;

        foreach ($this->loaded as $id => $reg) {
            $ctx = $this->contextFor($id);
            foreach ($reg->schedules as $s) {
                $key = $id . ':' . $s['name'];
                $prev = (int) ($lastRun[$key] ?? 0);
                if (($now - $prev) < $s['interval']) {
                    continue;
                }
                try {
                    ($s['task'])($ctx);
                    $lastRun[$key] = $now;
                    $changed = true;
                    $ran[] = $key;
                } catch (\Throwable $e) {
                    error_log("[WYSite Plugin {$id}] Schedule {$s['name']} failed: " . $e->getMessage());
                }
            }
        }
        if ($changed) {
            $this->store->write($this->scheduleFile, $lastRun);
        }
        return $ran;
    }

    /** When the next plugin schedule falls due (Unix time), or null when no enabled plugin has one. */
    public function nextScheduleDue(): ?int
    {
        $this->boot();
        $lastRun = $this->store->read($this->scheduleFile, []);
        $next = null;
        foreach ($this->loaded as $id => $reg) {
            foreach ($reg->schedules as $s) {
                $due = (int) ($lastRun[$id . ':' . $s['name']] ?? 0) + (int) $s['interval'];
                $next = $next === null ? $due : min($next, $due);
            }
        }
        return $next;
    }

    /** Register all enabled plugins' custom jobs into the unified JobRunner. */
    public function registerJobsInto(\WYSite\Jobs\JobRunner $runner): void
    {
        $this->boot();
        foreach ($this->loaded as $id => $reg) {
            $ctx = $this->contextFor($id);
            foreach ($reg->jobs as $type => $handler) {
                $runner->registerHandler('plugin:' . $id . ':' . $type, static fn(array $job, float $deadline): array => $handler($job, $deadline, $ctx));
            }
        }
    }

    private function discover(): void
    {
        $this->manifests = [];
        if (!is_dir($this->pluginsDir)) {
            return;
        }
        foreach (@scandir($this->pluginsDir) ?: [] as $dirName) {
            if ($dirName === '.' || $dirName === '..' || !preg_match('/^[a-z0-9][a-z0-9-]{1,39}$/', $dirName)) {
                continue;
            }
            $dir = $this->pluginsDir . '/' . $dirName;
            $manifestFile = $dir . '/plugin.json';
            $entryFile = $dir . '/plugin.php';
            if (!is_dir($dir) || !is_file($manifestFile) || !is_file($entryFile)) {
                continue;
            }
            $m = json_decode((string) @file_get_contents($manifestFile), true);
            if (!is_array($m) || ($m['id'] ?? '') !== $dirName || (int) ($m['api'] ?? 0) !== self::API_VERSION) {
                continue;
            }
            $missing = [];
            foreach ((array) ($m['requires']['php'] ?? []) as $ext) {
                if (is_string($ext) && !extension_loaded($ext)) {
                    $missing[] = 'ext-' . $ext;
                }
            }
            $this->manifests[$dirName] = [
                'id' => $dirName,
                'name' => trim((string) ($m['name'] ?? ucfirst($dirName))),
                'version' => trim((string) ($m['version'] ?? '1.0.0')),
                'description' => trim((string) ($m['description'] ?? '')),
                'dir' => $dir,
                'missing_reqs' => $missing,
            ];
        }
    }

    private function loadPlugin(string $id, string $dir): void
    {
        if (isset($this->loaded[$id])) {
            return;
        }
        try {
            $factory = require $dir . '/plugin.php';
            if (!is_callable($factory)) {
                throw new RuntimeException('plugin.php must return a callable accepting Registrar.');
            }
            $reg = new Registrar($id);
            $factory($reg);
            $this->loaded[$id] = $reg;
            unset($this->loadErrors[$id]);
        } catch (\Throwable $e) {
            $this->loadErrors[$id] = $e->getMessage();
            error_log("[WYSite Plugin {$id}] Load failed: " . $e->getMessage());
        }
    }

    private function publishPublicAssets(string $id, string $pluginDir): void
    {
        $pub = $pluginDir . '/public';
        if (!is_dir($pub)) {
            return;
        }
        $destBase = $this->paths->rootPath() . '/assets/plugins/' . $id;
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($pub, RecursiveDirectoryIterator::SKIP_DOTS));
        foreach ($it as $file) {
            if (!$file->isFile() || str_starts_with($file->getFilename(), '.')) {
                continue;
            }
            $abs = str_replace('\\', '/', $file->getPathname());
            $rel = ltrim(substr($abs, strlen(str_replace('\\', '/', $pub))), '/');
            $raw = @file_get_contents($abs);
            if (is_string($raw)) {
                $this->fs->atomicWrite($destBase . '/' . $rel, $raw);
            }
        }
    }

    private function removePublicAssets(string $id): void
    {
        $dir = $this->paths->rootPath() . '/assets/plugins/' . $id;
        if (!is_dir($dir)) {
            return;
        }
        $it = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($dir, RecursiveDirectoryIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($it as $item) {
            if ($item->isDir()) {
                @rmdir($item->getPathname());
            } else {
                @unlink($item->getPathname());
            }
        }
        @rmdir($dir);
    }

    private function mountPublicRoutes(string $id): void
    {
        $reg = $this->loaded[$id] ?? null;
        if ($reg === null) {
            return;
        }
        foreach (array_keys($reg->publicRoutes) as $mount) {
            $dir = $this->paths->rootPath() . '/' . $mount;
            $stubFile = $dir . '/index.php';
            if (is_dir($dir) && !is_file($stubFile)) {
                throw new RuntimeException('Cannot mount plugin route /' . $mount . '/: directory already exists.');
            }
            $stub = "<?php\n// WYSITE:PLUGIN-MOUNT plugin=\"{$id}\" mount=\"{$mount}\"\n"
                . "\$_GET['__wysite_mount'] = '{$mount}';\n"
                . "require __DIR__ . '/../edit/public.php';\n";
            $this->fs->atomicWrite($stubFile, $stub);
            $htaccess = "# WYSITE:PLUGIN-MOUNT plugin=\"{$id}\"\nRewriteEngine On\nRewriteCond %{REQUEST_FILENAME} !-f\nRewriteRule ^(.*)$ index.php?r=$1 [QSA,L]\n";
            $this->fs->atomicWrite($dir . '/.htaccess', $htaccess);
        }
    }

    private function unmountPublicRoutes(string $id): void
    {
        $reg = $this->loaded[$id] ?? null;
        if ($reg === null) {
            return;
        }
        $marker = 'WYSITE:PLUGIN-MOUNT plugin="' . $id . '"';
        foreach (array_keys($reg->publicRoutes) as $mount) {
            $dir = $this->paths->rootPath() . '/' . $mount;
            foreach (['index.php', '.htaccess'] as $f) {
                $p = $dir . '/' . $f;
                if (is_file($p) && str_contains((string) @file_get_contents($p), $marker)) {
                    @unlink($p);
                }
            }
            @rmdir($dir);
        }
    }
}
