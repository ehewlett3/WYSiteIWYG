<?php
declare(strict_types=1);

namespace WYSiteIWYG\Plugins;

use InvalidArgumentException;

/**
 * PLG-1: what a plugin's plugin.php receives. Registration only collects; the
 * PluginManager wires everything in once the whole plugin.php ran without an
 * exception, so a plugin that fails half-way leaves no routes or hooks behind.
 *
 * API v1 (see doc §1.2):
 *   adminPage(slug, label, render, opts)    ?action=plugin&plugin=<id>&page=<slug>
 *   action(name, handler, opts)             ?action=plugin-do&plugin=<id>&do=<name>
 *   embed(type, EmbedRenderer, opts)        <div data-wysite-embed="type" data-embed-id="…">
 *   publicRoute(mount, handler, opts)       <site>/<mount>/…
 *   publicSession(PublicSessionProvider)    member session + CSRF token for public POSTs
 *   settings(schema)                        auto-rendered settings page
 *   schedule(name, task, intervalSeconds)   cron / lazily after dashboard requests
 *   on(event, handler)                      page.saved, pages.rebuilt, theme.applied, site.exported, plugin.enabled, plugin.disabled
 *   mediaReferences(provider)               site-relative media paths the plugin uses
 *   service(name, object)                   API for other plugins (PluginContext::service())
 */
final class Registrar
{
    public const API_VERSION = 1;
    public const EVENTS = ['page.saved', 'pages.rebuilt', 'theme.applied', 'site.exported', 'plugin.enabled', 'plugin.disabled'];
    public const SETTING_TYPES = ['text', 'url', 'textarea', 'checkbox', 'select', 'number'];
    /** Site folders a public route may never take over. */
    public const RESERVED_MOUNTS = ['edit', 'assets', 'doc', 'blog', 'tag', 'tags', 'feed', 'feeds', 'index', 'drafts'];

    /** A slug: lowercase letters, digits and single hyphens. */
    public const NAME_PATTERN = '/^[a-z0-9](?:[a-z0-9]|-(?=[a-z0-9])){0,39}$/';

    private string $id;
    /** @var array<string, array{label:string, render:callable, auth:string, nav:bool, scripts:string[], styles:string[]}> */
    private array $pages = [];
    /** @var array<string, array<string, mixed>> */
    private array $actions = [];
    /** @var array<string, array{renderer:EmbedRenderer, label:string, insertable:bool, editPage:string, items:?callable}> */
    private array $embeds = [];
    /** @var array<string, array{handler:callable, csrf:bool, index:bool}> */
    private array $publicRoutes = [];
    private ?PublicSessionProvider $publicSession = null;
    /** @var array<int, array<string, mixed>> */
    private array $settings = [];
    /** @var array<string, array{task:callable, interval:int}> */
    private array $schedules = [];
    /** @var array<string, callable[]> */
    private array $listeners = [];
    /** @var callable[] */
    private array $mediaProviders = [];
    /** @var array<string, object> */
    private array $services = [];
    /** @var callable[] */
    private array $excludeProviders = [];
    /** @var callable|null */
    private $disableWarning = null;

    public function __construct(string $pluginId)
    {
        $this->id = $pluginId;
    }

    public function id(): string
    {
        return $this->id;
    }

    /**
     * A dashboard page. $render(PluginContext $ctx): string returns the page body
     * (rendered inside the dashboard layout).
     *
     * @param array{auth?:'admin'|'user', nav?:bool, scripts?:string[], styles?:string[]} $opts
     *   scripts/styles: files in the plugin's assets/ folder added to the page head
     */
    public function adminPage(string $slug, string $label, callable $render, array $opts = []): void
    {
        self::assertName($slug, 'admin page');
        if (isset($this->pages[$slug])) {
            throw new InvalidArgumentException('The admin page "' . $slug . '" is registered twice.');
        }
        $auth = (string) ($opts['auth'] ?? 'admin');
        if (!in_array($auth, ['admin', 'user'], true)) {
            throw new InvalidArgumentException('Admin page auth must be "admin" or "user".');
        }
        $this->pages[$slug] = [
            'label' => trim($label) !== '' ? trim($label) : $slug,
            'render' => $render,
            'auth' => $auth,
            'nav' => (bool) ($opts['nav'] ?? false),
            'scripts' => self::assetList($opts['scripts'] ?? []),
            'styles' => self::assetList($opts['styles'] ?? []),
        ];
    }

    /**
     * A dashboard action, enforced by the Router like any core route.
     * $handler(PluginContext $ctx): mixed — json routes return an array (sent
     * as JSON); html routes redirect, or return a string rendered in the layout.
     *
     * @param array{methods?:string[], auth?:'none'|'user'|'admin', csrf?:bool, response?:'html'|'json'|'ndjson'} $opts
     *   defaults: POST, admin, CSRF on, html
     */
    public function action(string $name, callable $handler, array $opts = []): void
    {
        self::assertName($name, 'action');
        if (isset($this->actions[$name])) {
            throw new InvalidArgumentException('The action "' . $name . '" is registered twice.');
        }
        $this->actions[$name] = [
            'handler' => $handler,
            'methods' => (array) ($opts['methods'] ?? ['POST']),
            'auth' => (string) ($opts['auth'] ?? 'admin'),
            'response' => (string) ($opts['response'] ?? 'html'),
        ] + (array_key_exists('csrf', $opts) ? ['csrf' => (bool) $opts['csrf']] : []);
    }

    /**
     * An embed type. The server renders its inner HTML on every page write.
     *
     * @param array{label?:string, insertable?:bool, editPage?:string, items?:callable} $opts
     *   editPage: slug of this plugin's admin page that edits an item (gets &id=)
     *   items(PluginContext $ctx): array<int, array{id:string, label:string}> for the editor's insert menu
     */
    public function embed(string $type, EmbedRenderer $renderer, array $opts = []): void
    {
        self::assertName($type, 'embed type');
        if (isset($this->embeds[$type])) {
            throw new InvalidArgumentException('The embed type "' . $type . '" is registered twice.');
        }
        $editPage = (string) ($opts['editPage'] ?? '');
        if ($editPage !== '') {
            self::assertName($editPage, 'embed edit page');
        }
        if (isset($opts['items']) && !is_callable($opts['items'])) {
            throw new InvalidArgumentException('Embed items must be a callable.');
        }
        $this->embeds[$type] = [
            'renderer' => $renderer,
            'label' => (string) ($opts['label'] ?? $type),
            'insertable' => (bool) ($opts['insertable'] ?? false),
            'editPage' => $editPage,
            'items' => $opts['items'] ?? null,
        ];
    }

    /**
     * A public route mounted at <site>/<mount>/ (enabling the plugin writes the
     * stub there). $handler(Request $req, PublicContext $ctx): Response.
     *
     * @param array{csrf?:bool, index?:bool} $opts
     *   csrf: POSTs must carry the public CSRF token (default true)
     *   index: allow search engines (default false: X-Robots-Tag noindex)
     */
    public function publicRoute(string $mount, callable $handler, array $opts = []): void
    {
        self::assertName($mount, 'public route mount');
        if (in_array($mount, self::RESERVED_MOUNTS, true)) {
            throw new InvalidArgumentException('The folder "' . $mount . '" is reserved and cannot be a public route.');
        }
        if (isset($this->publicRoutes[$mount])) {
            throw new InvalidArgumentException('The public route "' . $mount . '" is registered twice.');
        }
        $this->publicRoutes[$mount] = [
            'handler' => $handler,
            'csrf' => (bool) ($opts['csrf'] ?? true),
            'index' => (bool) ($opts['index'] ?? false),
        ];
    }

    /** The member session behind PublicContext::member()/csrfField() (the Members plugin). */
    public function publicSession(PublicSessionProvider $provider): void
    {
        $this->publicSession = $provider;
    }

    /**
     * Settings fields: {key, label, type: text|url|textarea|checkbox|select|number,
     * default, options (select: value => label), help}.
     *
     * @param array<int, array<string, mixed>> $schema
     */
    public function settings(array $schema): void
    {
        $fields = [];
        foreach ($schema as $field) {
            $key = (string) ($field['key'] ?? '');
            if (preg_match('/^[a-z][a-z0-9_]{0,39}$/', $key) !== 1) {
                throw new InvalidArgumentException('Invalid settings key "' . $key . '".');
            }
            $type = (string) ($field['type'] ?? 'text');
            if (!in_array($type, self::SETTING_TYPES, true)) {
                throw new InvalidArgumentException('Unknown settings type "' . $type . '" for "' . $key . '".');
            }
            $options = (array) ($field['options'] ?? []);
            if (array_is_list($options)) {
                $options = array_combine(array_map('strval', $options), $options) ?: [];
            }
            if ($type === 'select' && $options === []) {
                throw new InvalidArgumentException('The select setting "' . $key . '" needs options.');
            }
            $fields[$key] = [
                'key' => $key,
                'label' => (string) ($field['label'] ?? $key),
                'type' => $type,
                'default' => $field['default'] ?? ($type === 'checkbox' ? false : ($type === 'number' ? 0 : '')),
                'options' => array_map('strval', $options),
                'help' => (string) ($field['help'] ?? ''),
            ];
        }
        $this->settings = array_values($fields);
    }

    /** $task(PluginContext $ctx): void, run at most once per $intervalSeconds. */
    public function schedule(string $name, callable $task, int $intervalSeconds): void
    {
        self::assertName($name, 'schedule');
        if ($intervalSeconds < 60) {
            throw new InvalidArgumentException('Schedules run at most once a minute.');
        }
        $this->schedules[$name] = ['task' => $task, 'interval' => $intervalSeconds];
    }

    /** $handler(array $payload, PluginContext $ctx): void */
    public function on(string $event, callable $handler): void
    {
        if (!in_array($event, self::EVENTS, true)) {
            throw new InvalidArgumentException('Unknown event "' . $event . '". Events: ' . implode(', ', self::EVENTS) . '.');
        }
        $this->listeners[$event][] = $handler;
    }

    /** $provider(PluginContext $ctx): string[] site-relative paths (e.g. assets/uploads/a.jpg). */
    public function mediaReferences(callable $provider): void
    {
        $this->mediaProviders[] = $provider;
    }

    /** $provider(PluginContext $ctx): string[] site folders (root-relative) to leave out of scans, sitemap and imports. */
    public function excludePaths(callable $provider): void
    {
        $this->excludeProviders[] = $provider;
    }

    /**
     * $provider(PluginContext $ctx): ?string. A plain sentence the Plugins screen
     * shows (and repeats in the confirm) before an admin disables this plugin;
     * null or '' when disabling has no side effects worth stating.
     */
    public function disableWarning(callable $provider): void
    {
        $this->disableWarning = $provider;
    }

    public function disableWarningProvider(): ?callable
    {
        return $this->disableWarning;
    }

    public function service(string $name, object $service): void
    {
        self::assertName($name, 'service');
        $this->services[$name] = $service;
    }

    /** @return array<string, array<string, mixed>> */
    public function pages(): array
    {
        return $this->pages;
    }

    /** @return array<string, array<string, mixed>> */
    public function actions(): array
    {
        return $this->actions;
    }

    /** @return array<string, array<string, mixed>> */
    public function embeds(): array
    {
        return $this->embeds;
    }

    /** @return array<string, array<string, mixed>> */
    public function publicRoutes(): array
    {
        return $this->publicRoutes;
    }

    public function publicSessionProvider(): ?PublicSessionProvider
    {
        return $this->publicSession;
    }

    /** @return array<int, array<string, mixed>> */
    public function settingsSchema(): array
    {
        return $this->settings;
    }

    /** @return array<string, array{task:callable, interval:int}> */
    public function schedules(): array
    {
        return $this->schedules;
    }

    /** @return callable[] */
    public function listeners(string $event): array
    {
        return $this->listeners[$event] ?? [];
    }

    /** @return callable[] */
    public function mediaProviders(): array
    {
        return $this->mediaProviders;
    }

    /** @return callable[] */
    public function excludeProviders(): array
    {
        return $this->excludeProviders;
    }

    /** @return array<string, object> */
    public function services(): array
    {
        return $this->services;
    }

    public static function assertName(string $name, string $what): void
    {
        if (preg_match(self::NAME_PATTERN, $name) !== 1) {
            throw new InvalidArgumentException('Invalid ' . $what . ' name "' . $name . '": use lowercase letters, digits and single hyphens (at most 40).');
        }
    }

    /** @return string[] */
    private static function assetList(mixed $files): array
    {
        $out = [];
        foreach ((array) $files as $file) {
            $file = (string) $file;
            if (preg_match('#^[A-Za-z0-9_-][A-Za-z0-9_.-]*(?:/[A-Za-z0-9_-][A-Za-z0-9_.-]*)*\.(?:js|css)$#', $file) !== 1 || str_contains($file, '..')) {
                throw new InvalidArgumentException('Invalid asset path "' . $file . '".');
            }
            $out[] = $file;
        }

        return $out;
    }
}
