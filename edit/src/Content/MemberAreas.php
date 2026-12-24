<?php
declare(strict_types=1);

namespace WYSite\Content;

use InvalidArgumentException;
use WYSite\Storage\SettingsStore;

/**
 * Member areas (PA-1): folders of members-only pages that a membership app serves at a URL prefix from outside the
 * public web root, and that WYSite edits in place.
 *
 * - Settings: `member_areas` (list of {id, label, dir, url_prefix, edit_permission, default_lock}) and
 *   `membership_provider` ({me_url, can_url, cookie_name, timeout_s}).
 * - Page keys: `@<area-id>/<relative path>`. Every key maps to a real path inside the area's folder: no symlinks,
 *   no `..`, no control characters, no hidden names.
 * - Hidden: names starting with "." or "_" are never pages. `_template.html` is the template for new pages;
 *   `media/` holds the area's own files, and `theme/` the area theme's stylesheet and assets (ThemeManager writes it).
 * - Never public: area folders must lie outside the web root and outside edit/, so nothing that scans the site
 *   (index, sitemap, feeds, menus, export, reports, AI) can reach them; PageIndex lists them separately.
 */
final class MemberAreas
{
    public const KEY_PREFIX = '@';
    public const TEMPLATE = '_template.html';
    public const MEDIA_DIR = 'media';
    /** The area theme's published stylesheet and assets (an area with its own theme; see ThemeContext). */
    public const THEME_DIR = 'theme';
    public const LOCK_LEVELS = ['none', 'layout', 'full'];

    /** @var array<string, array<string, mixed>>|null */
    private ?array $cache = null;
    private string $cacheSig = '';

    public function __construct(
        private readonly SettingsStore $settings,
        private readonly string $rootPath,
        private readonly string $editPath,
        /** Set in storage/config.local.php: wins over the saved settings, which then can't change it. */
        private readonly ?array $pinnedProvider = null,
        /** The same for the areas themselves: whoever sets an area's folder and permission decides who can open it. */
        private readonly ?array $pinnedAreas = null,
    ) {}

    public function areasPinned(): bool
    {
        return $this->pinnedAreas !== null;
    }

    /** The area definitions as given, unchecked. @return array<mixed> */
    public function raw(): array
    {
        $raw = $this->pinnedAreas ?? $this->settings->get('member_areas', []);
        return is_array($raw) ? $raw : [];
    }

    public function providerPinned(): bool
    {
        return $this->pinnedProvider !== null;
    }

    public static function isAreaKey(string $key): bool
    {
        return str_starts_with(ltrim($key), self::KEY_PREFIX);
    }

    /**
     * Valid areas by id. Invalid entries are left out (Settings shows why).
     *
     * @return array<string, array{id: string, label: string, dir: string, url_prefix: string, edit_permission: string, default_lock: string}>
     */
    public function areas(): array
    {
        $raw = $this->raw();
        $sig = sha1((string) json_encode($raw));
        if ($this->cache !== null && $this->cacheSig === $sig) {
            return $this->cache;
        }
        $this->cache = self::validate($raw, $this->rootPath, $this->editPath)['areas'];
        $this->cacheSig = $sig;
        return $this->cache;
    }

    /** @return array{id: string, label: string, dir: string, url_prefix: string, edit_permission: string, default_lock: string}|null */
    public function get(string $id): ?array
    {
        return $this->areas()[$id] ?? null;
    }

    /**
     * Check a list of area definitions. Folders must exist, be real directories (not symlinks), and lie outside the
     * web root and edit/.
     *
     * @param list<mixed> $raw
     * @return array{areas: array<string, array<string, string>>, errors: list<string>}
     */
    public static function validate(array $raw, string $rootPath, string $editPath): array
    {
        $areas = [];
        $errors = [];
        $rootReal = self::real($rootPath);
        $editReal = self::real($editPath);
        foreach ($raw as $i => $a) {
            if (!is_array($a)) {
                continue;
            }
            $n = 'Area ' . ((int) $i + 1);
            $id = strtolower(trim((string) ($a['id'] ?? '')));
            if (!preg_match('/^[a-z0-9][a-z0-9-]{0,39}$/', $id)) {
                $errors[] = $n . ': the id must be 1–40 lowercase letters, digits or hyphens.';
                continue;
            }
            if (isset($areas[$id])) {
                $errors[] = $n . ': the id "' . $id . '" is used twice.';
                continue;
            }
            $dir = rtrim(str_replace('\\', '/', trim((string) ($a['dir'] ?? ''))), '/');
            if ($dir === '' || $dir[0] !== '/' || preg_match('/[\x00-\x1F\x7F]/', $dir) || preg_match('#(^|/)\.\.?(/|$)#', $dir)) {
                $errors[] = $n . ' (' . $id . '): the folder must be an absolute path.';
                continue;
            }
            if (is_link($dir) || !is_dir($dir)) {
                $errors[] = $n . ' (' . $id . '): the folder ' . $dir . ' does not exist (or is a symlink).';
                continue;
            }
            $dirReal = self::real($dir);
            foreach (array_filter([$rootReal, $editReal]) as $forbidden) {
                if ($dirReal === $forbidden || str_starts_with($dirReal . '/', $forbidden . '/') || str_starts_with($forbidden . '/', $dirReal . '/')) {
                    $errors[] = $n . ' (' . $id . '): the folder must be outside the public web root and outside WYSite (members-only pages must not be reachable directly).';
                    continue 2;
                }
            }
            $prefix = '/' . trim(str_replace('\\', '/', trim((string) ($a['url_prefix'] ?? ''))), '/') . '/';
            if ($prefix === '//' || !preg_match('#^/[A-Za-z0-9._~/-]+/$#', $prefix) || str_contains($prefix, '//') || preg_match('#/\.\.?/#', $prefix)) {
                $errors[] = $n . ' (' . $id . '): the URL prefix must be a path such as /members/library/.';
                continue;
            }
            $perm = trim((string) ($a['edit_permission'] ?? ''));
            if (!preg_match('/^[a-z0-9_-]+(\.[a-z0-9_*-]+)*$/', $perm)) {
                $errors[] = $n . ' (' . $id . '): the edit permission must be a name such as library.edit.';
                continue;
            }
            $lock = (string) ($a['default_lock'] ?? 'layout');
            $areas[$id] = [
                'id' => $id,
                'label' => trim((string) ($a['label'] ?? '')) !== '' ? trim((string) $a['label']) : $id,
                'dir' => $dirReal,
                'url_prefix' => $prefix,
                'edit_permission' => $perm,
                'default_lock' => in_array($lock, self::LOCK_LEVELS, true) ? $lock : 'layout',
            ];
        }
        return ['areas' => $areas, 'errors' => $errors];
    }

    /**
     * The membership provider, or null when not configured.
     *
     * @return array{me_url: string, can_url: string, cookie_name: string, timeout_s: int}|null
     */
    public function provider(): ?array
    {
        $p = $this->pinnedProvider ?? $this->settings->get('membership_provider', []);
        if (!is_array($p)) {
            return null;
        }
        $me = trim((string) ($p['me_url'] ?? ''));
        $can = trim((string) ($p['can_url'] ?? ''));
        $cookie = trim((string) ($p['cookie_name'] ?? ''));
        if (!preg_match('#^https?://#i', $me) || !preg_match('#^https?://#i', $can) || !preg_match('/^[A-Za-z0-9!#$%&\'*+.^_`|~-]{1,128}$/', $cookie)) {
            return null;
        }
        return ['me_url' => $me, 'can_url' => $can, 'cookie_name' => $cookie, 'timeout_s' => max(1, min(10, (int) ($p['timeout_s'] ?? 3)))];
    }

    /**
     * Split and check a key: returns the area and the clean relative path.
     *
     * @return array{0: array<string, string>, 1: string}
     */
    public function parseKey(string $key): array
    {
        $key = trim($key);
        if (!self::isAreaKey($key)) {
            throw new InvalidArgumentException('Not a member-area page.');
        }
        $parts = explode('/', substr($key, 1), 2);
        $area = $this->get(strtolower($parts[0]));
        if ($area === null) {
            throw new InvalidArgumentException('Unknown member area: ' . $parts[0]);
        }
        return [$area, self::normalizeRelative($parts[1] ?? '')];
    }

    public function normalizeKey(string $key): string
    {
        [$area, $rel] = $this->parseKey($key);
        return self::KEY_PREFIX . $area['id'] . '/' . $rel;
    }

    /** A page path inside an area: no traversal, hidden names, control characters, media/ or theme/; .html or .htm. */
    public static function normalizeRelative(string $raw): string
    {
        if (str_contains($raw, "\0") || preg_match('/[\x00-\x1F\x7F]/', rawurldecode($raw))) {
            throw new InvalidArgumentException('Control characters are not allowed in paths.');
        }
        $norm = ltrim(str_replace('\\', '/', trim(rawurldecode($raw))), '/');
        if ($norm === '') {
            throw new InvalidArgumentException('Path cannot be empty.');
        }
        $segments = explode('/', $norm);
        foreach ($segments as $i => $seg) {
            if ($seg === '' || $seg === '.' || $seg === '..') {
                throw new InvalidArgumentException('Invalid path segment.');
            }
            if ($seg[0] === '.' || $seg[0] === '_') {
                throw new InvalidArgumentException('Names starting with "." or "_" are hidden and not pages.');
            }
            if ($i === 0 && count($segments) > 1 && in_array(strtolower($seg), [self::MEDIA_DIR, self::THEME_DIR], true)) {
                throw new InvalidArgumentException('The ' . strtolower($seg) . ' folder holds files, not pages.');
            }
        }
        $ext = strtolower(pathinfo($norm, PATHINFO_EXTENSION));
        if ($ext !== 'html' && $ext !== 'htm') {
            throw new InvalidArgumentException('Page path must end in .html or .htm.');
        }
        return $norm;
    }

    /** The checked absolute path for a key. With $mustExist false the file may be new (its folders must be safe). */
    public function resolve(string $key, bool $mustExist = true): string
    {
        [$area, $rel] = $this->parseKey($key);
        return $this->resolveInArea($area, $rel, $mustExist);
    }

    /** @param array<string, string> $area */
    public function resolveInArea(array $area, string $rel, bool $mustExist = true): string
    {
        $dir = $area['dir'];
        $candidate = $dir . '/' . $rel;
        // No symlinks anywhere below the area folder: each existing ancestor must be a real directory.
        $walk = $dir;
        $segments = explode('/', $rel);
        array_pop($segments); // the file name itself was checked by normalizeRelative()
        foreach ($segments as $seg) {
            $walk .= '/' . $seg;
            if (is_link($walk)) {
                throw new InvalidArgumentException('Symlinks are not allowed in member areas.');
            }
            if (file_exists($walk) && !is_dir($walk)) {
                throw new InvalidArgumentException('Invalid path in member area.');
            }
        }
        if (is_link($candidate)) {
            throw new InvalidArgumentException('Symlinks are not allowed in member areas.');
        }
        if ($mustExist) {
            if (!is_file($candidate)) {
                throw new InvalidArgumentException('Page does not exist: ' . self::KEY_PREFIX . $area['id'] . '/' . $rel);
            }
            $real = self::real($candidate);
            if (!str_starts_with($real, $dir . '/')) {
                throw new InvalidArgumentException('Path escapes the member area.');
            }
            return $real;
        }
        $parent = dirname($candidate);
        while (!file_exists($parent) && str_starts_with($parent, $dir . '/')) {
            $parent = dirname($parent);
        }
        $parentReal = self::real($parent);
        if ($parentReal !== $dir && !str_starts_with($parentReal, $dir . '/')) {
            throw new InvalidArgumentException('Path escapes the member area.');
        }
        return $candidate;
    }

    /** The key for an absolute path inside an area, or null. */
    public function keyForAbs(string $absPath): ?string
    {
        $norm = str_replace('\\', '/', $absPath);
        $dirReal = self::real(dirname($norm));
        $full = ($dirReal !== '' ? $dirReal : dirname($norm)) . '/' . basename($norm);
        foreach ($this->areas() as $area) {
            if (str_starts_with($full, $area['dir'] . '/')) {
                $rel = substr($full, strlen($area['dir']) + 1);
                try {
                    return self::KEY_PREFIX . $area['id'] . '/' . self::normalizeRelative($rel);
                } catch (InvalidArgumentException) {
                    return null;
                }
            }
        }
        return null;
    }

    /**
     * The area an absolute path lies in (pages, the template, media), or null.
     *
     * @return array{id: string, label: string, dir: string, url_prefix: string, edit_permission: string, default_lock: string}|null
     */
    public function areaForAbs(string $absPath): ?array
    {
        $norm = str_replace('\\', '/', $absPath);
        $dirReal = self::real(dirname($norm));
        $full = ($dirReal !== '' ? $dirReal : dirname($norm)) . '/' . basename($norm);
        foreach ($this->areas() as $area) {
            if (str_starts_with($full, $area['dir'] . '/')) {
                return $area;
            }
        }
        return null;
    }

    /** The URL a page is served at by the membership app: url_prefix + relative path (index.html as its folder). */
    public function urlFor(string $key): string
    {
        [$area, $rel] = $this->parseKey($key);
        if (basename($rel) === 'index.html') {
            $rel = dirname($rel) === '.' ? '' : dirname($rel) . '/';
        }
        return $area['url_prefix'] . $rel;
    }

    /**
     * Pages in an area (relative paths), skipping hidden names, media/, theme/ and symlinks.
     *
     * @return list<string>
     */
    public function pages(string $id, int $limit = 5000): array
    {
        $area = $this->get($id);
        if ($area === null) {
            return [];
        }
        $out = [];
        $walk = function (string $dir, string $prefix) use (&$walk, &$out, $limit): void {
            foreach (@scandir($dir) ?: [] as $name) {
                if (count($out) >= $limit || $name === '.' || $name === '..' || $name[0] === '.' || $name[0] === '_') {
                    continue;
                }
                $abs = $dir . '/' . $name;
                if (is_link($abs)) {
                    continue;
                }
                if (is_dir($abs)) {
                    if ($prefix === '' && in_array(strtolower($name), [self::MEDIA_DIR, self::THEME_DIR], true)) {
                        continue;
                    }
                    $walk($abs, $prefix . $name . '/');
                } elseif (preg_match('/\.html?$/i', $name)) {
                    $out[] = $prefix . $name;
                }
            }
        };
        $walk($area['dir'], '');
        sort($out);
        return $out;
    }

    /**
     * An area's pages for the editor's link picker: title, served URL and kind "area". $allowed is asked once per
     * folder (the edit permission and the folder's URL); pages in folders it refuses are left out.
     *
     * @param callable(string, string): bool $allowed
     * @return list<array{title: string, url: string, kind: string}>
     */
    public function linkablePages(string $id, callable $allowed): array
    {
        $area = $this->get($id);
        if ($area === null) {
            return [];
        }
        $folders = [];
        $out = [];
        foreach ($this->pages($id) as $rel) {
            $folder = str_contains($rel, '/') ? substr($rel, 0, (int) strrpos($rel, '/') + 1) : '';
            $folders[$folder] ??= $allowed($area['edit_permission'], $area['url_prefix'] . $folder);
            if (!$folders[$folder]) {
                continue;
            }
            $head = (string) @file_get_contents($area['dir'] . '/' . $rel, false, null, 0, 16384);
            $title = preg_match('/<title[^>]*>(.*?)<\/title>/is', $head, $m)
                ? trim(html_entity_decode(strip_tags($m[1]), ENT_QUOTES | ENT_HTML5, 'UTF-8'))
                : '';
            $out[] = ['title' => $title !== '' ? $title : $rel, 'url' => $this->urlFor(self::KEY_PREFIX . $id . '/' . $rel), 'kind' => 'area'];
        }
        return $out;
    }

    public function templatePath(string $id): ?string
    {
        $area = $this->get($id);
        if ($area === null) {
            return null;
        }
        $path = $area['dir'] . '/' . self::TEMPLATE;
        return is_file($path) && !is_link($path) ? $path : null;
    }

    /** The folder an area theme is published to: <area>/theme (ThemeManager::publishMemberAreaTheme()). */
    public function themeDir(string $id): string
    {
        $area = $this->get($id);
        if ($area === null) {
            throw new InvalidArgumentException('Unknown member area: ' . $id);
        }
        return $area['dir'] . '/' . self::THEME_DIR;
    }

    public function mediaDir(string $id): string
    {
        $area = $this->get($id);
        if ($area === null) {
            throw new InvalidArgumentException('Unknown member area: ' . $id);
        }
        return $area['dir'] . '/' . self::MEDIA_DIR;
    }

    /** The relative URL from a page in an area to a file in the area's media folder. */
    public static function relativeFromPage(string $pageRel, string $mediaName): string
    {
        $depth = substr_count($pageRel, '/');
        return str_repeat('../', $depth) . self::MEDIA_DIR . '/' . $mediaName;
    }

    private static function real(string $path): string
    {
        $r = realpath($path);
        return $r !== false ? rtrim(str_replace('\\', '/', $r), '/') : '';
    }
}
