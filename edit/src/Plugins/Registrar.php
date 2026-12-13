<?php
declare(strict_types=1);

namespace WYSite\Plugins;

/**
 * Clean v1 plugin registration API passed into each plugin's `plugin.php` factory closure.
 * Supports admin pages, router-enforced actions, ProseMirror embeds, public routes,
 * settings schemas, scheduled tasks, lifecycle events, media references, jobs, and services.
 */
final class Registrar
{
    /** @var array<string, array<string, mixed>> */
    public array $adminPages = [];

    /** @var array<string, array<string, mixed>> */
    public array $actions = [];

    /** @var array<string, array<string, mixed>> */
    public array $embeds = [];

    /** @var array<string, array<string, mixed>> */
    public array $publicRoutes = [];

    /** @var list<array<string, mixed>> */
    public array $settingsSchema = [];

    /** @var list<array{name: string, task: callable, interval: int}> */
    public array $schedules = [];

    /** @var array<string, list<callable>> */
    public array $events = [];

    /** @var list<callable> */
    public array $mediaRefProviders = [];

    /** @var array<string, object> */
    public array $services = [];

    /** @var array<string, callable> */
    public array $jobs = [];

    public function __construct(
        public readonly string $pluginId,
    ) {}

    /**
     * Register an admin/editor dashboard page rendered inside the Studio shell.
     *
     * @param callable(PluginContext, \WYSite\Http\Request, array<string, mixed>): string $renderer
     * @param array{auth?: 'user'|'admin', nav?: bool} $opts
     */
    public function adminPage(string $slug, string $label, callable $renderer, array $opts = []): self
    {
        $this->adminPages[$slug] = [
            'plugin' => $this->pluginId,
            'slug' => $slug,
            'label' => $label,
            'renderer' => $renderer,
            'auth' => (string) ($opts['auth'] ?? 'admin'),
            'nav' => !empty($opts['nav']),
        ];
        return $this;
    }

    /**
     * Register a router-enforced action (?action=plugin-do&plugin=<id>&do=<name>).
     *
     * @param callable(PluginContext, \WYSite\Http\Request, ?array): \WYSite\Http\Response $handler
     * @param array{methods?: list<string>, auth?: 'none'|'user'|'admin', csrf?: bool, response?: 'html'|'json'} $opts
     */
    public function action(string $name, callable $handler, array $opts = []): self
    {
        $this->actions[$name] = [
            'plugin' => $this->pluginId,
            'name' => $name,
            'handler' => $handler,
            'opts' => $opts,
        ];
        return $this;
    }

    /**
     * Register a server-rendered ProseMirror embed island (`<div data-wysite-embed="<type>" data-embed-id="...">`).
     * Renderer receives `(array $attrs, string $pageRelPath, PluginContext $ctx)` and returns
     * `['html' => string, 'css' => list<string>, 'js' => list<string>]`.
     *
     * `alias: true` registers another plugin's embed type (for example a predecessor's), so pages made with it keep
     * rendering; an alias yields whenever a plugin that registers the type as its own is enabled.
     *
     * @param array{label: string, insertable?: bool, editPage?: string, alias?: bool, listItems?: callable(PluginContext): list<array{id: string, label: string}>} $opts
     */
    public function embed(string $type, callable $renderer, array $opts): self
    {
        $this->embeds[$type] = [
            'plugin' => $this->pluginId,
            'type' => $type,
            'renderer' => $renderer,
            'label' => (string) ($opts['label'] ?? ucfirst($type)),
            'insertable' => array_key_exists('insertable', $opts) ? (bool) $opts['insertable'] : true,
            'editPage' => (string) ($opts['editPage'] ?? ''),
            'listItems' => $opts['listItems'] ?? null,
            'alias' => !empty($opts['alias']),
        ];
        return $this;
    }

    /**
     * Register a dynamic public route mounted at `<site>/<mount>/`.
     *
     * @param callable(\WYSite\Http\Request, PluginContext): \WYSite\Http\Response $handler
     */
    public function publicRoute(string $mount, callable $handler): self
    {
        $clean = trim(preg_replace('/[^a-z0-9-]+/', '', strtolower($mount)) ?? '', '-');
        if ($clean !== '') {
            $this->publicRoutes[$clean] = ['plugin' => $this->pluginId, 'mount' => $clean, 'handler' => $handler];
        }
        return $this;
    }

    /** @param list<array{key: string, label: string, type: string, default?: mixed, help?: string, options?: array<string, string>}> $schema */
    public function settings(array $schema): self
    {
        $this->settingsSchema = $schema;
        return $this;
    }

    public function schedule(string $name, callable $task, int $intervalSeconds = 3600): self
    {
        $this->schedules[] = ['name' => $name, 'task' => $task, 'interval' => max(60, $intervalSeconds)];
        return $this;
    }

    public function on(string $event, callable $listener): self
    {
        $this->events[$event][] = $listener;
        return $this;
    }

    /** @param callable(PluginContext): list<string> $provider */
    public function mediaReferences(callable $provider): self
    {
        $this->mediaRefProviders[] = $provider;
        return $this;
    }

    public function service(string $name, object $service): self
    {
        $this->services[$name] = $service;
        return $this;
    }

    /** @param callable(array<string, mixed>, float, PluginContext): array<string, mixed> $handler */
    public function job(string $type, callable $handler): self
    {
        $this->jobs[$type] = $handler;
        return $this;
    }
}
