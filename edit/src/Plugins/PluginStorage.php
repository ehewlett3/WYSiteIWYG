<?php
declare(strict_types=1);

namespace WYSiteIWYG\Plugins;

use PDO;
use RuntimeException;
use WYSiteIWYG\Filesystem;

/**
 * PLG-1: a plugin's private data folder, edit/storage/plugins/<id>/ (never
 * web-readable). JSON files are written atomically; db() lazily opens
 * data.sqlite with WAL, a 5 s busy timeout and exceptions on.
 */
final class PluginStorage
{
    private string $dir;
    private ?PDO $db = null;

    public function __construct(string $dir)
    {
        $this->dir = rtrim($dir, '/');
    }

    /** The folder, created on first use. */
    public function dir(): string
    {
        Filesystem::ensureDirectory($this->dir);

        return $this->dir;
    }

    public function readJson(string $name, mixed $default = null): mixed
    {
        $path = $this->path($name);
        if (!is_file($path)) {
            return $default;
        }
        $data = json_decode((string) file_get_contents($path), true);

        return $data ?? $default;
    }

    public function writeJson(string $name, mixed $data): void
    {
        $json = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $path = $this->path($name);
        Filesystem::ensureDirectory(dirname($path));
        Filesystem::atomicWrite($path, $json . "\n");
    }

    public function deleteJson(string $name): bool
    {
        $path = $this->path($name);

        return is_file($path) && @unlink($path);
    }

    /** @return string[] JSON file names (without .json) in $subdir */
    public function listJson(string $subdir = ''): array
    {
        $base = $this->dir . ($subdir !== '' ? '/' . $this->cleanRelative($subdir) : '');
        $names = [];
        foreach (glob($base . '/*.json') ?: [] as $file) {
            $names[] = basename($file, '.json');
        }
        sort($names);

        return $names;
    }

    public function db(): PDO
    {
        if ($this->db !== null) {
            return $this->db;
        }
        if (!extension_loaded('pdo_sqlite')) {
            throw new RuntimeException('This plugin needs the PHP pdo_sqlite extension.');
        }
        $pdo = new PDO('sqlite:' . $this->dir() . '/data.sqlite', null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
        $pdo->exec('PRAGMA busy_timeout = 5000');
        $pdo->exec('PRAGMA journal_mode = WAL');
        $pdo->exec('PRAGMA foreign_keys = ON');
        @chmod($this->dir . '/data.sqlite', 0600);

        return $this->db = $pdo;
    }

    /** "galleries/portfolio" -> <dir>/galleries/portfolio.json */
    private function path(string $name): string
    {
        $name = preg_replace('/\.json$/', '', $name) ?? $name;

        return $this->dir . '/' . $this->cleanRelative($name) . '.json';
    }

    private function cleanRelative(string $name): string
    {
        $name = trim(str_replace('\\', '/', $name), '/');
        foreach (explode('/', $name) as $segment) {
            if (preg_match('/^[A-Za-z0-9_][A-Za-z0-9_.-]{0,99}$/', $segment) !== 1 || str_contains($segment, '..')) {
                throw new RuntimeException('Invalid storage name "' . $name . '".');
            }
        }

        return $name;
    }
}
