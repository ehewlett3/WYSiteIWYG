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
 * The blog index, tag pages and feeds always use the site theme. Areas don't nest. A site without area themes has only
 * the site context, exactly as before.
 *
 * Member areas (PA-1) keep their own look unless setting `member_area_themes` gives one a theme ({area id: theme id}).
 * Its templates then live in edit/templates/@<area-id>/ (one set per member area, never shared with a site folder),
 * and its stylesheet and assets are published inside the area, in <area>/theme/, served by the membership app at
 * <url_prefix>theme/. Only pages adopted into the area theme (WYSITE:META area_theme="1") use it.
 */
final class ThemeContext
{
    public const SETTING = 'area_themes';
    public const MEMBER_SETTING = 'member_area_themes';
    public const SITE_CSS = '/assets/site.css';
    /** Top folders that can't be theme areas: WYSite's own, the shared assets, and the blog. */
    private const RESERVED = ['edit', 'assets', 'templates', 'members', 'blog', 'category', 'tag'];

    /** @var array{sig: string, areas: list<array{path: string, theme: string}>}|null */
    private ?array $cache = null;

    private ?MemberAreas $memberAreas = null;

    public function __construct(
        private readonly SitePath $paths,
        private readonly SettingsStore $settings,
    ) {}

    public function setMemberAreas(MemberAreas $areas): void
    {
        $this->memberAreas = $areas;
    }

    /**
     * Check member-area theme choices: known areas and installed themes. An empty theme means "its own look".
     *
     * @param mixed $raw {area id: theme id}
     * @param list<string> $areaIds
     * @param list<string> $themeIds
     * @return array{themes: array<string, string>, errors: list<string>}
     */
    public static function validateMemberThemes(mixed $raw, array $areaIds, array $themeIds): array
    {
        $out = [];
        $errors = [];
        foreach (is_array($raw) ? $raw : [] as $areaId => $themeId) {
            $areaId = (string) $areaId;
            $themeId = trim((string) $themeId);
            if ($themeId === '') {
                continue;
            }
            if (!in_array($areaId, $areaIds, true)) {
                $errors[] = 'There is no member area "' . $areaId . '".';
            } elseif (!in_array($themeId, $themeIds, true)) {
                $errors[] = 'There is no theme "' . $themeId . '" for the member area ' . $areaId . '.';
            } else {
                $out[$areaId] = $themeId;
            }
        }
        ksort($out);
        return ['themes' => $out, 'errors' => $errors];
    }

    /** @return array<string, string> area id => theme id, for the member areas that exist and have a theme */
    public function memberAreaThemes(): array
    {
        $raw = $this->settings->get(self::MEMBER_SETTING, []);
        $out = [];
        foreach (is_array($raw) ? $raw : [] as $areaId => $themeId) {
            $areaId = (string) $areaId;
            $themeId = (string) $themeId;
            if (preg_match('/^[a-z0-9][a-z0-9-]{0,48}$/', $themeId) && ($this->memberAreas === null || $this->memberAreas->get($areaId) !== null)) {
                $out[$areaId] = $themeId;
            }
        }
        return $out;
    }

    /** The theme a member area uses, or null when it keeps its own look. */
    public function memberAreaTheme(string $areaId): ?string
    {
        return $this->memberAreaThemes()[$areaId] ?? null;
    }

    /** edit/templates/@<area-id>: a member area's own copy of its theme's templates (an @ can't start a theme id). */
    public function templatesDirForMemberArea(string $areaId): string
    {
        return $this->siteTemplatesDir() . '/@' . $areaId;
    }

    /**
     * Where a member area's theme is served from: <url_prefix>theme/ (its stylesheet is site.css there).
     *
     * @return array{href: string, dir: string}|null
     */
    public function memberThemeLocation(string $areaId): ?array
    {
        $area = $this->memberAreas?->get($areaId);
        if ($area === null) {
            return null;
        }
        return ['href' => $area['url_prefix'] . MemberAreas::THEME_DIR . '/', 'dir' => $area['dir'] . '/' . MemberAreas::THEME_DIR];
    }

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
     * The theme context of a page. `member_area` is the id of the member area whose theme it is (else '').
     *
     * @return array{theme: string, area: string, templates_dir: string, css_href: string, asset_base: string, member_area: string}
     */
    public function forPage(?string $pageKey, string $kind = 'page'): array
    {
        if ($pageKey !== null && MemberAreas::isAreaKey($pageKey)) {
            $areaId = strtolower((string) substr(explode('/', ltrim($pageKey), 2)[0], 1));
            $themeId = $this->memberAreaTheme($areaId);
            $where = $themeId !== null ? $this->memberThemeLocation($areaId) : null;
            if ($themeId !== null && $where !== null) {
                return [
                    'theme' => $themeId,
                    'area' => MemberAreas::KEY_PREFIX . $areaId . '/',
                    'templates_dir' => $this->templatesDirForMemberArea($areaId),
                    'css_href' => $where['href'] . 'site.css',
                    'asset_base' => $where['href'] . 'assets/',
                    'member_area' => $areaId,
                ];
            }
        }
        $area = $pageKey === null || $kind === 'blog' ? null : $this->areaFor($pageKey);
        if ($area === null) {
            return [
                'theme' => $this->siteTheme(), 'area' => '', 'templates_dir' => $this->siteTemplatesDir(), 'css_href' => self::SITE_CSS,
                'asset_base' => '/assets/theme/' . $this->siteTheme() . '/', 'member_area' => '',
            ];
        }
        return [
            'theme' => $area['theme'],
            'area' => $area['path'],
            'templates_dir' => $this->templatesDirForTheme($area['theme']),
            'css_href' => self::cssHrefForTheme($area['theme']),
            'asset_base' => '/assets/theme/' . $area['theme'] . '/',
            'member_area' => '',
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
