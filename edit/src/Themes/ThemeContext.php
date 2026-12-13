<?php
declare(strict_types=1);

namespace WYSite\Themes;

use WYSite\Content\MemberAreas;
use WYSite\Storage\SettingsStore;
use WYSite\Storage\SitePath;

/**
 * Area themes (THM-A): a site folder can use a different theme from the rest of the site.
 *
 * Every page belongs to exactly one theme context:
 * - the site context: the active theme, templates in edit/templates/, stylesheet /assets/site.css;
 * - an area context: setting `area_themes` maps a folder to a theme; that theme's active templates live in
 *   edit/templates/<theme-id>/ and its stylesheet in /assets/site-<theme-id>.css. Areas using the same theme
 *   share one set of templates, and so one menu and footer ("every page in the theme").
 *
 * The blog index, tag pages and feeds always use the site theme. Member-area pages keep their own look.
 * Areas don't nest. A site without area themes has only the site context, exactly as before.
 */
final class ThemeContext
{
    public const SETTING = 'area_themes';
    public const SITE_CSS = '/assets/site.css';
    /** Top folders that can't be theme areas: WYSite's own, the shared assets, and the blog. */
    private const RESERVED = ['edit', 'assets', 'templates', 'members', 'blog', 'category', 'tag'];

    /** @var array{sig: string, areas: list<array{path: string, theme: string}>}|null */
    private ?array $cache = null;

    public function __construct(
        private readonly SitePath $paths,
        private readonly SettingsStore $settings,
    ) {}

    /**
     * Check and normalize area-theme rules: folder paths like "news/2019/", existing themes other than the
     * site's own, no reserved folders, no area inside another.
     *
     * @param mixed $raw
     * @param list<string> $themeIds
     * @return array{areas: list<array{path: string, theme: string}>, errors: list<string>}
     */
    public static function validate(mixed $raw, array $themeIds, string $siteTheme): array
    {
        $areas = [];
        $errors = [];
        foreach (is_array($raw) ? $raw : [] as $row) {
            if (!is_array($row)) {
                continue;
            }
            $path = self::normalizeFolder((string) ($row['path'] ?? ''));
            $theme = trim((string) ($row['theme'] ?? ''));
            if ($path === null) {
                $errors[] = 'Folder "' . (string) ($row['path'] ?? '') . '" is not a folder path such as news/ or archive/2019/.';
                continue;
            }
            if (in_array(strtolower(explode('/', $path)[0]), self::RESERVED, true)) {
                $errors[] = 'The folder ' . $path . ' can\'t have its own theme (WYSite, the shared assets and the blog always use the site theme).';
                continue;
            }
            if (!in_array($theme, $themeIds, true)) {
                $errors[] = 'There is no theme "' . $theme . '" for ' . $path . '.';
                continue;
            }
            if ($theme === $siteTheme) {
                $errors[] = $path . ' would use the site\'s own theme; remove the rule instead.';
                continue;
            }
            foreach ($areas as $other) {
                if (str_starts_with($path, $other['path']) || str_starts_with($other['path'], $path)) {
                    $errors[] = 'Theme areas can\'t overlap: ' . $path . ' and ' . $other['path'] . '.';
                    continue 2;
                }
            }
            $areas[] = ['path' => $path, 'theme' => $theme];
        }
        return ['areas' => $areas, 'errors' => $errors];
    }

    /** "News/2019" → "News/2019/"; null for anything that isn't a plain relative folder. */
    public static function normalizeFolder(string $path): ?string
    {
        $path = trim(str_replace('\\', '/', $path), " \t/");
        if ($path === '') {
            return null;
        }
        foreach (explode('/', $path) as $seg) {
            if ($seg === '' || $seg === '.' || $seg === '..' || $seg[0] === '.' || preg_match('/[\x00-\x1f\x7f]/', $seg)) {
                return null;
            }
        }
        return $path . '/';
    }

    /** @return list<array{path: string, theme: string}> the saved area-theme rules (already validated on save) */
    public function areas(): array
    {
        $raw = $this->settings->get(self::SETTING, []);
        $sig = sha1((string) json_encode($raw));
        if ($this->cache === null || $this->cache['sig'] !== $sig) {
            $areas = [];
            foreach (is_array($raw) ? $raw : [] as $row) {
                $path = is_array($row) ? self::normalizeFolder((string) ($row['path'] ?? '')) : null;
                $theme = is_array($row) ? (string) ($row['theme'] ?? '') : '';
                if ($path !== null && preg_match('/^[a-z0-9][a-z0-9-]{0,48}$/', $theme)) {
                    $areas[] = ['path' => $path, 'theme' => $theme];
                }
            }
            $this->cache = ['sig' => $sig, 'areas' => $areas];
        }
        return $this->cache['areas'];
    }

    /** The area-theme rule covering a page key, or null (site theme, or a member area's own look). */
    public function areaFor(string $pageKey): ?array
    {
        if (MemberAreas::isAreaKey($pageKey)) {
            return null;
        }
        $rel = $this->paths->isDraftPath($pageKey) ? substr($pageKey, strlen('draft:')) : $pageKey;
        $rel = ltrim(str_replace('\\', '/', $rel), '/');
        foreach ($this->areas() as $area) {
            if (str_starts_with($rel, $area['path'])) {
                return $area;
            }
        }
        return null;
    }

    public function siteTheme(): string
    {
        return $this->settings->activeTheme();
    }

    public function siteTemplatesDir(): string
    {
        return $this->paths->editPath() . '/templates';
    }

    public function templatesDirForTheme(string $themeId): string
    {
        return $this->siteTemplatesDir() . '/' . $themeId;
    }

    public static function cssHrefForTheme(string $themeId): string
    {
        return '/assets/site-' . $themeId . '.css';
    }

    /**
     * The theme context of a page.
     *
     * @return array{theme: string, area: string, templates_dir: string, css_href: string}
     */
    public function forPage(?string $pageKey, string $kind = 'page'): array
    {
        $area = $pageKey === null || $kind === 'blog' ? null : $this->areaFor($pageKey);
        if ($area === null) {
            return ['theme' => $this->siteTheme(), 'area' => '', 'templates_dir' => $this->siteTemplatesDir(), 'css_href' => self::SITE_CSS];
        }
        return [
            'theme' => $area['theme'],
            'area' => $area['path'],
            'templates_dir' => $this->templatesDirForTheme($area['theme']),
            'css_href' => self::cssHrefForTheme($area['theme']),
        ];
    }

    /** The templates folder a page renders from. */
    public function templatesDirFor(?string $pageKey, string $kind = 'page'): string
    {
        return $this->forPage($pageKey, $kind)['templates_dir'];
    }

    /** @return list<string> the themes used by areas (each has its own templates folder) */
    public function areaThemes(): array
    {
        return array_values(array_unique(array_column($this->areas(), 'theme')));
    }
}
