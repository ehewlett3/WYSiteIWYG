<?php
declare(strict_types=1);

namespace WYSiteIWYG\Plugins;

/**
 * PLG-3: a public-route request. path() is the part below the mount, always
 * starting with "/" ("/" for the mount root), taken from PATH_INFO, then
 * REQUEST_URI below the mount, then ?r= (so /members/index.php?r=/login works
 * without rewrites).
 */
final class Request
{
    /**
     * @param array<string, mixed> $query
     * @param array<string, mixed> $post
     * @param array<string, string> $cookies
     * @param array<string, mixed> $server
     */
    public function __construct(
        private string $method,
        private string $path,
        private array $query = [],
        private array $post = [],
        private array $cookies = [],
        private array $server = [],
        private array $files = [],
    ) {
        $this->method = strtoupper($method);
        $this->path = self::normalizePath($path);
    }

    public static function fromGlobals(string $mount): self
    {
        return new self(
            (string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'),
            self::pathFrom($mount, $_SERVER, $_GET),
            $_GET,
            $_POST,
            array_map('strval', array_filter($_COOKIE, 'is_string')),
            $_SERVER,
            $_FILES,
        );
    }

    /** The route path from PATH_INFO, REQUEST_URI below /<mount>/, or ?r=. */
    public static function pathFrom(string $mount, array $server, array $query): string
    {
        $pathInfo = (string) ($server['PATH_INFO'] ?? '');
        if ($pathInfo !== '' && $pathInfo !== '/') {
            return $pathInfo;
        }
        $uri = (string) parse_url((string) ($server['REQUEST_URI'] ?? ''), PHP_URL_PATH);
        $uri = rawurldecode($uri);
        $needle = '/' . $mount . '/';
        $at = strpos($uri, $needle);
        if ($at !== false) {
            $rest = substr($uri, $at + strlen($needle));
            $rest = (string) preg_replace('#^index\.php(?=/|$)#', '', $rest);
            if (trim($rest, '/') !== '') {
                return '/' . ltrim($rest, '/');
            }
        }
        $r = $query['r'] ?? '';

        return is_string($r) && $r !== '' ? $r : '/';
    }

    /** "/a//b/" -> "/a/b/"; dot segments and NUL are dropped. */
    public static function normalizePath(string $path): string
    {
        $path = str_replace(["\0", '\\'], ['', '/'], $path);
        $trailing = str_ends_with($path, '/') && $path !== '/';
        $segments = array_values(array_filter(explode('/', $path), static fn(string $s): bool => $s !== '' && $s !== '.' && $s !== '..'));

        return '/' . implode('/', $segments) . ($trailing && $segments !== [] ? '/' : '');
    }

    public function method(): string
    {
        return $this->method;
    }

    public function isPost(): bool
    {
        return $this->method === 'POST';
    }

    public function path(): string
    {
        return $this->path;
    }

    /** Path segments: "/gate/wiki/a.png" -> ["gate", "wiki", "a.png"]. */
    public function segments(): array
    {
        return array_values(array_filter(explode('/', $this->path), static fn(string $s): bool => $s !== ''));
    }

    public function query(string $key, mixed $default = null): mixed
    {
        return $this->query[$key] ?? $default;
    }

    public function post(string $key, mixed $default = null): mixed
    {
        return $this->post[$key] ?? $default;
    }

    /** @return array<string, mixed> */
    public function allPost(): array
    {
        return $this->post;
    }

    /** @return array<string, mixed> */
    public function allQuery(): array
    {
        return $this->query;
    }

    public function cookie(string $name): ?string
    {
        return $this->cookies[$name] ?? null;
    }

    public function header(string $name): ?string
    {
        $key = 'HTTP_' . strtoupper(str_replace('-', '_', $name));
        $value = $this->server[$key] ?? ($name === 'Content-Type' ? ($this->server['CONTENT_TYPE'] ?? null) : null);

        return $value === null ? null : (string) $value;
    }

    public function server(string $key, mixed $default = null): mixed
    {
        return $this->server[$key] ?? $default;
    }

    /** @return array<string, mixed> */
    public function files(): array
    {
        return $this->files;
    }

    public function isHttps(): bool
    {
        return isset($this->server['HTTPS']) && $this->server['HTTPS'] !== 'off';
    }

    public function wantsJson(): bool
    {
        return str_contains((string) $this->header('Accept'), 'application/json');
    }
}
