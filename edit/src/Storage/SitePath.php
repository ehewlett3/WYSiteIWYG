<?php
declare(strict_types=1);

namespace WYSite\Storage;

use InvalidArgumentException;

/**
 * Single authoritative safe path resolver for site pages, drafts, and assets.
 * Defeats traversal, dotfiles, edit/ exposure, draft: stacking, and symlink escapes.
 */
final class SitePath
{
    public const DRAFT_PREFIX = 'draft:';

    private readonly string $rootReal;
    private readonly string $editReal;
    private readonly string $draftsDir;
    /** @var (\Closure(): ?\WYSite\Content\MemberAreas)|null */
    private ?\Closure $areas = null;

    public function __construct(
        private readonly string $rootPath,
        private readonly string $editPath,
    ) {
        $rootReal = realpath($rootPath);
        $editReal = realpath($editPath);
        $this->rootReal = $rootReal !== false ? rtrim(str_replace('\\', '/', $rootReal), '/') : rtrim(str_replace('\\', '/', $rootPath), '/');
        $this->editReal = $editReal !== false ? rtrim(str_replace('\\', '/', $editReal), '/') : rtrim(str_replace('\\', '/', $editPath), '/');
        $this->draftsDir = $this->editReal . '/storage/drafts';
    }

    /**
     * Member-area keys (`@area/page.html`, PA-1) resolve through MemberAreas, inside the area's own folder.
     *
     * @param \Closure(): ?\WYSite\Content\MemberAreas $areas
     */
    public function setMemberAreas(\Closure $areas): void
    {
        $this->areas = $areas;
    }

    public function isAreaKey(string $path): bool
    {
        return \WYSite\Content\MemberAreas::isAreaKey($path);
    }

    private function memberAreas(): \WYSite\Content\MemberAreas
    {
        $areas = $this->areas !== null ? ($this->areas)() : null;
        if ($areas === null) {
            throw new InvalidArgumentException('Member areas are not configured.');
        }
        return $areas;
    }

    public function rootPath(): string
    {
        return $this->rootReal;
    }

    public function editPath(): string
    {
        return $this->editReal;
    }

    public function draftsDir(): string
    {
        return $this->draftsDir;
    }

    public function isDraftPath(string $path): bool
    {
        return str_starts_with(trim($path), self::DRAFT_PREFIX);
    }

    public function stripDraftPrefix(string $path): string
    {
        $trimmed = trim($path);
        if (str_starts_with($trimmed, self::DRAFT_PREFIX)) {
            $inner = substr($trimmed, strlen(self::DRAFT_PREFIX));
            if (str_starts_with($inner, self::DRAFT_PREFIX)) {
                throw new InvalidArgumentException('Invalid nested draft path.');
            }
            return $inner;
        }
        return $trimmed;
    }

    public function toDraftPath(string $publicRelative): string
    {
        return self::DRAFT_PREFIX . $this->normalizeRelative($publicRelative);
    }

    /**
     * Normalize a relative HTML page path (without draft: prefix).
     * Rejects NUL bytes, empty segments, '.', '..', dotfiles, first-segment 'edit', and non-HTML extensions.
     */
    public function normalizeRelative(string $rawPath): string
    {
        if (str_contains($rawPath, "\0")) {
            throw new InvalidArgumentException('Path contains NUL byte.');
        }

        $decoded = rawurldecode($rawPath);
        if (str_contains($decoded, "\0")) {
            throw new InvalidArgumentException('Decoded path contains NUL byte.');
        }

        $normalized = ltrim(str_replace('\\', '/', trim($decoded)), '/');
        if ($normalized === '') {
            throw new InvalidArgumentException('Path cannot be empty.');
        }

        if (str_starts_with($normalized, self::DRAFT_PREFIX)) {
            throw new InvalidArgumentException('Unexpected draft prefix in relative path.');
        }

        $segments = explode('/', $normalized);
        $clean = [];
        foreach ($segments as $i => $seg) {
            if ($seg === '' || $seg === '.' || $seg === '..') {
                throw new InvalidArgumentException('Invalid path segment.');
            }
            if (str_starts_with($seg, '.')) {
                throw new InvalidArgumentException('Hidden files and dotfiles are not allowed.');
            }
            if ($i === 0 && strtolower($seg) === 'edit') {
                throw new InvalidArgumentException('Access to /edit/ is forbidden.');
            }
            if (preg_match('/[\x00-\x1F\x7F]/', $seg)) {
                throw new InvalidArgumentException('Control characters are not allowed in paths.');
            }
            $clean[] = $seg;
        }

        $joined = implode('/', $clean);
        $ext = strtolower(pathinfo($joined, PATHINFO_EXTENSION));
        if ($ext !== 'html' && $ext !== 'htm') {
            throw new InvalidArgumentException('Page path must end in .html or .htm.');
        }

        return $joined;
    }

    /**
     * Normalize a page identifier (may be a normal relative path or 'draft:<relative>').
     */
    public function normalizePageKey(string $path): string
    {
        if ($this->isAreaKey($path)) {
            return $this->memberAreas()->normalizeKey($path);
        }
        if ($this->isDraftPath($path)) {
            return self::DRAFT_PREFIX . $this->normalizeRelative($this->stripDraftPrefix($path));
        }
        return $this->normalizeRelative($path);
    }

    /**
     * Resolve a page path (public or draft:) to a verified absolute filesystem path.
     */
    public function resolvePage(string $path, bool $mustExist = true): string
    {
        if ($this->isAreaKey($path)) {
            return $this->memberAreas()->resolve($path, $mustExist);
        }
        if ($this->isDraftPath($path)) {
            return $this->resolveDraft($this->stripDraftPrefix($path), $mustExist);
        }

        $rel = $this->normalizeRelative($path);
        $candidate = $this->rootReal . '/' . $rel;

        if ($mustExist) {
            if (is_link($candidate) || !is_file($candidate)) {
                throw new InvalidArgumentException('Page does not exist: ' . $rel);
            }
            $real = realpath($candidate);
            if ($real === false) {
                throw new InvalidArgumentException('Unable to resolve page path.');
            }
            $realNorm = str_replace('\\', '/', $real);
            $this->assertInside($realNorm, $this->rootReal, 'Path escapes site root.');
            $this->assertOutside($realNorm, $this->editReal, 'Path enters /edit/ directory.');
            return $realNorm;
        }

        $this->assertAncestorsSafe($candidate, $this->rootReal, $this->editReal);
        return $candidate;
    }

    /**
     * Resolve a draft path under edit/storage/drafts/ with full symlink and containment checks.
     */
    public function resolveDraft(string $publicRelative, bool $mustExist = true): string
    {
        $rel = $this->normalizeRelative($publicRelative);
        $candidate = $this->draftsDir . '/' . $rel;

        if ($mustExist) {
            if (is_link($candidate) || !is_file($candidate)) {
                throw new InvalidArgumentException('Draft does not exist: ' . $rel);
            }
            $real = realpath($candidate);
            $draftsReal = realpath($this->draftsDir);
            if ($real === false || $draftsReal === false) {
                throw new InvalidArgumentException('Unable to resolve draft path.');
            }
            $this->assertInside(
                str_replace('\\', '/', $real),
                rtrim(str_replace('\\', '/', $draftsReal), '/'),
                'Draft path escapes drafts directory.'
            );
            return str_replace('\\', '/', $real);
        }

        // Even when creating a draft, verify no existing ancestor is a symlink escaping draftsDir (or edit/storage)
        $storageDir = $this->editReal . '/storage';
        $this->assertAncestorsSafe($candidate, $storageDir, null);
        if (is_link($candidate)) {
            throw new InvalidArgumentException('Symlinks are not allowed as drafts.');
        }
        return $candidate;
    }

    /**
     * Resolve a site-relative non-HTML asset path (inside root, outside edit/, no dotfiles).
     */
    public function resolveAsset(string $rawPath, bool $mustExist = true): string
    {
        if (str_contains($rawPath, "\0")) {
            throw new InvalidArgumentException('Asset path contains NUL byte.');
        }
        $normalized = ltrim(str_replace('\\', '/', trim(rawurldecode($rawPath))), '/');
        if ($normalized === '') {
            throw new InvalidArgumentException('Asset path cannot be empty.');
        }
        $segments = explode('/', $normalized);
        foreach ($segments as $i => $seg) {
            if ($seg === '' || $seg === '.' || $seg === '..' || str_starts_with($seg, '.')) {
                throw new InvalidArgumentException('Invalid asset path segment.');
            }
            if ($i === 0 && strtolower($seg) === 'edit') {
                throw new InvalidArgumentException('Access to /edit/ is forbidden.');
            }
        }
        $candidate = $this->rootReal . '/' . implode('/', $segments);
        if ($mustExist) {
            if (is_link($candidate) || !is_file($candidate)) {
                throw new InvalidArgumentException('Asset does not exist.');
            }
            $real = realpath($candidate);
            if ($real === false) {
                throw new InvalidArgumentException('Unable to resolve asset path.');
            }
            $realNorm = str_replace('\\', '/', $real);
            $this->assertInside($realNorm, $this->rootReal, 'Asset escapes site root.');
            $this->assertOutside($realNorm, $this->editReal, 'Asset enters /edit/.');
            return $realNorm;
        }
        $this->assertAncestorsSafe($candidate, $this->rootReal, $this->editReal);
        return $candidate;
    }

    /**
     * Convert a normalized site-relative HTML path to its clean base-relative public URL.
     * - index.html -> "" (or "./")
     * - about/index.html -> "about/"
     * - 2024/05/post/index.html -> "2024/05/post/"
     * - legacy.html -> "legacy.html" (preserves exact flat URL!)
     */
    public function publicUrlForRelative(string $relativePath, string $urlStyle = 'folder'): string
    {
        $rel = ltrim(str_replace('\\', '/', $this->stripDraftPrefix($relativePath)), '/');
        if ($rel === 'index.html' || $rel === 'index.htm') {
            return '';
        }
        if (preg_match('#^(.+)/index\.html?$#i', $rel, $m)) {
            return $m[1] . '/';
        }
        if ($urlStyle === 'flat' && preg_match('#^(.+)\.html?$#i', $rel, $m)) {
            return $m[1] . '/';
        }
        return $rel;
    }

    /**
     * Convert a clean slug (single or nested like "2024/05/my-post" or "about") into a relative file path.
     * Defaults to folder-style `<slug>/index.html` to preserve clean URLs on every web server without .htaccess.
     */
    public function relativeForSlug(string $slug, string $urlStyle = 'folder'): string
    {
        $cleaned = trim(str_replace('\\', '/', $slug), '/');
        if ($cleaned === '' || $cleaned === 'index' || $cleaned === 'index.html') {
            return 'index.html';
        }
        if (preg_match('/\.html?$/i', $cleaned)) {
            return $this->normalizeRelative($cleaned);
        }
        $parts = array_values(array_filter(array_map([self::class, 'slugifySegment'], explode('/', $cleaned)), static fn(string $s): bool => $s !== ''));
        if ($parts === []) {
            throw new InvalidArgumentException('Slug produced no valid URL segments.');
        }
        $first = strtolower($parts[0]);
        if ($first === 'edit' || $first === 'assets') {
            throw new InvalidArgumentException('The top-level path "' . $first . '" is reserved.');
        }
        $joined = implode('/', $parts);
        $rel = $urlStyle === 'flat' ? $joined . '.html' : $joined . '/index.html';
        return $this->normalizeRelative($rel);
    }

    public static function slugifySegment(string $raw): string
    {
        $s = mb_strtolower(trim($raw), 'UTF-8');
        if (function_exists('iconv')) {
            $ascii = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $s);
            if (is_string($ascii) && $ascii !== '') {
                $s = strtolower($ascii);
            }
        }
        $s = preg_replace('/[^a-z0-9]+/', '-', $s) ?? '';
        return trim($s, '-');
    }

    /**
     * Map an incoming browser pathname (e.g. "/wysite/about/") back to an existing site-relative HTML file.
     */
    public function relativeFromRequestPath(string $requestPath, string $siteBaseUrl): ?string
    {
        $path = parse_url($requestPath, PHP_URL_PATH);
        if (!is_string($path)) {
            return null;
        }
        $path = rawurldecode($path);
        $base = rtrim($siteBaseUrl, '/');
        if ($base !== '' && str_starts_with($path, $base . '/')) {
            $path = substr($path, strlen($base) + 1);
        } elseif ($base !== '' && $path === $base) {
            $path = '';
        } else {
            $path = ltrim($path, '/');
        }

        $candidates = [];
        if ($path === '' || $path === '/') {
            $candidates[] = 'index.html';
            $candidates[] = 'index.htm';
        } elseif (str_ends_with($path, '/')) {
            $trimmed = trim($path, '/');
            $candidates[] = $trimmed . '/index.html';
            $candidates[] = $trimmed . '/index.htm';
            $candidates[] = $trimmed . '.html';
        } elseif (preg_match('/\.html?$/i', $path)) {
            $candidates[] = $path;
        } else {
            $candidates[] = $path . '/index.html';
            $candidates[] = $path . '.html';
            $candidates[] = $path . '/index.htm';
        }

        foreach ($candidates as $cand) {
            try {
                $norm = $this->normalizeRelative($cand);
                $this->resolvePage($norm, true);
                return $norm;
            } catch (InvalidArgumentException) {
                continue;
            }
        }
        return null;
    }

    private function assertInside(string $path, string $dir, string $message): void
    {
        if ($path !== $dir && !str_starts_with($path, $dir . '/')) {
            throw new InvalidArgumentException($message);
        }
    }

    private function assertOutside(string $path, string $forbiddenDir, string $message): void
    {
        if ($path === $forbiddenDir || str_starts_with($path, $forbiddenDir . '/')) {
            throw new InvalidArgumentException($message);
        }
    }

    private function assertAncestorsSafe(string $candidate, string $allowedRoot, ?string $forbiddenDir): void
    {
        if (is_link($candidate)) {
            throw new InvalidArgumentException('Target path cannot be a symlink.');
        }

        // Walk up to the nearest existing ancestor and verify it does not escape allowedRoot or enter forbiddenDir.
        $cur = dirname($candidate);
        while ($cur !== '' && $cur !== '/' && $cur !== '.') {
            if (is_link($cur)) {
                throw new InvalidArgumentException('Path traverses a symlink.');
            }
            if (file_exists($cur)) {
                $real = realpath($cur);
                if ($real === false) {
                    throw new InvalidArgumentException('Unable to verify parent directory.');
                }
                $realNorm = rtrim(str_replace('\\', '/', $real), '/');
                $this->assertInside($realNorm, $allowedRoot, 'Parent directory escapes allowed root.');
                if ($forbiddenDir !== null) {
                    $this->assertOutside($realNorm, $forbiddenDir, 'Parent directory enters /edit/.');
                }
                return;
            }
            $parent = dirname($cur);
            if ($parent === $cur) {
                break;
            }
            $cur = $parent;
        }
    }
}
