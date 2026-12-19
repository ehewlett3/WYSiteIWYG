<?php
declare(strict_types=1);

namespace WYSite\Storage;

/**
 * Site settings (site.local.json) and runtime state (state.local.json).
 * Tracks which identity fields were explicitly customized by the owner so imports never clobber them.
 */
final class SettingsStore
{
    public const PERMALINK_PATTERNS = [
        '{slug}' => '/post-title/',
        'blog/{slug}' => '/blog/post-title/',
        '{yyyy}/{mm}/{slug}' => '/2026/12/post-title/',
        '{yyyy}/{mm}/{dd}/{slug}' => '/2026/12/08/post-title/',
    ];

    /** @var array<string, mixed>|null */
    private ?array $siteCache = null;

    /** @var array<string, mixed>|null */
    private ?array $stateCache = null;

    private readonly string $siteFile;
    private readonly string $stateFile;

    /** @param array<string, mixed> $config */
    public function __construct(
        private readonly JsonStore $store,
        private readonly string $storageDir,
        private readonly array $config,
    ) {
        $this->siteFile = rtrim($storageDir, '/') . '/site.local.json';
        $this->stateFile = rtrim($storageDir, '/') . '/state.local.json';
    }

    /** @return array<string, mixed> */
    public function defaults(): array
    {
        return [
            'site_name' => 'My Site',
            'tagline' => '',
            'language' => 'en',
            'public_url' => '',
            'logo' => '',
            'favicon' => '',
            'footer_html' => '',
            'url_style' => 'folder',
            'permalink_pattern' => '{slug}',
            'posts_per_page' => 10,
            'tag_prefix' => '',
            'home_shows_posts' => false,
            // 'generated': WYSite writes /blog/, tag pages and feeds; 'mirror': an imported site's own listing
            // pages (WordPress home, page/2/, categories, months) stay as they are.
            'blog_listings' => 'generated',
            'live_banner' => true,
            'page_view_ticks' => true,
            'public_csp' => true,
            // Record who last edited each block in the page itself: 'member-areas', 'all' (public pages too) or 'off'.
            'edit_attribution' => 'member-areas',
            'import_image_variants' => 'largest',
            'import_byte_budget_mb' => (int) ($this->config['default_import_budget_mb'] ?? 2048),
            'keep_imported_scripts' => false,
            'exclude_paths' => [],
            'embed_hosts' => \WYSite\Security\Sanitizer::DEFAULT_EMBED_HOSTS,
            'theme_variables' => [],
            'customized' => [],
        ];
    }

    /** @return array<string, mixed> */
    public function all(): array
    {
        if ($this->siteCache === null) {
            $saved = $this->store->read($this->siteFile, []);
            // save() persists merged defaults; let an embed host list nobody customized follow new releases.
            if (empty($saved['customized']['embed_hosts'])) {
                unset($saved['embed_hosts']);
            }
            $this->siteCache = array_merge($this->defaults(), $saved);
        }
        return $this->siteCache;
    }

    public function get(string $key, mixed $default = null): mixed
    {
        $all = $this->all();
        return array_key_exists($key, $all) ? $all[$key] : $default;
    }

    public function isCustomized(string $key): bool
    {
        $customized = $this->get('customized', []);
        return is_array($customized) && !empty($customized[$key]);
    }

    /**
     * Save settings, optionally marking changed keys as owner-customized.
     *
     * @param array<string, mixed> $patch
     * @return array<string, mixed>
     */
    public function save(array $patch, bool $markCustomized = true): array
    {
        $updated = $this->store->update($this->siteFile, function (array $current) use ($patch, $markCustomized): array {
            $merged = array_merge($this->defaults(), $current);
            $customized = is_array($merged['customized'] ?? null) ? $merged['customized'] : [];

            foreach ($patch as $key => $val) {
                if ($key === 'customized') {
                    continue;
                }
                $merged[$key] = $val;
                if ($markCustomized) {
                    $customized[$key] = true;
                }
            }
            $merged['customized'] = $customized;
            return $merged;
        });

        $this->siteCache = array_merge($this->defaults(), $updated);
        return $this->siteCache;
    }

    /**
     * Apply discovered site identity only to fields the owner has not explicitly customized.
     *
     * @param array<string, string> $identity
     */
    public function applyDiscoveredIdentity(array $identity): void
    {
        $allowed = ['site_name', 'tagline', 'language', 'logo', 'favicon', 'footer_html'];
        $patch = [];
        foreach ($allowed as $key) {
            if (!isset($identity[$key]) || trim((string) $identity[$key]) === '') {
                continue;
            }
            if (!$this->isCustomized($key)) {
                $patch[$key] = $identity[$key];
            }
        }
        if ($patch !== []) {
            $this->save($patch, false);
        }
    }

    /** @return array<string, string> */
    public function themeVariables(string $themeId): array
    {
        $allVars = $this->get('theme_variables', []);
        if (!is_array($allVars) || !isset($allVars[$themeId]) || !is_array($allVars[$themeId])) {
            return [];
        }
        $out = [];
        foreach ($allVars[$themeId] as $k => $v) {
            if (is_string($k) && is_string($v)) {
                $out[$k] = $v;
            }
        }
        return $out;
    }

    /** @param array<string, string> $vars */
    public function saveThemeVariables(string $themeId, array $vars): void
    {
        $allVars = $this->get('theme_variables', []);
        if (!is_array($allVars)) {
            $allVars = [];
        }
        $allVars[$themeId] = $vars;
        $this->save(['theme_variables' => $allVars], false);
    }

    /** @return array<string, mixed> */
    public function state(): array
    {
        if ($this->stateCache === null) {
            $defaults = [
                'theme' => (string) ($this->config['default_theme'] ?? 'editorial'),
                'studio_theme' => 'light',
                'site_type' => 'empty',
                'has_migrated_wp' => false,
                'dismissed_welcome' => false,
                'extra_excluded_dirs' => [],
            ];
            $this->stateCache = array_merge($defaults, $this->store->read($this->stateFile, []));
        }
        return $this->stateCache;
    }

    /** A session preference never changes the appearance for other users. */
    public function workspaceTheme(): string
    {
        return ($_SESSION['wysite_theme'] ?? $this->stateGet('studio_theme', 'light')) === 'dark' ? 'dark' : 'light';
    }

    public function stateGet(string $key, mixed $default = null): mixed
    {
        $st = $this->state();
        return array_key_exists($key, $st) ? $st[$key] : $default;
    }

    /** @param array<string, mixed> $patch */
    public function stateSave(array $patch): array
    {
        $updated = $this->store->update($this->stateFile, function (array $current) use ($patch): array {
            return array_merge($current, $patch);
        });
        $this->stateCache = null;
        return $this->state();
    }

    public function activeTheme(): string
    {
        return (string) $this->stateGet('theme', (string) ($this->config['default_theme'] ?? 'editorial'));
    }

    public function canonicalBaseUrl(string $fallbackBase = ''): string
    {
        $configured = trim((string) $this->get('public_url', ''));
        if ($configured !== '') {
            return rtrim($configured, '/');
        }
        return rtrim($fallbackBase, '/');
    }
}
