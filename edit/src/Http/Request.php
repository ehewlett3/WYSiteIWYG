<?php
declare(strict_types=1);

namespace WYSite\Http;

/**
 * Normalized HTTP request wrapper. Caches parsed JSON body once per request (never re-reads php://input).
 */
final class Request
{
    /** @var array<string, mixed>|null */
    private ?array $jsonBody = null;
    private bool $jsonParsed = false;

    /**
     * @param array<string, mixed> $query
     * @param array<string, mixed> $post
     * @param array<string, mixed> $server
     * @param array<string, mixed> $files
     * @param array<string, mixed> $cookies
     */
    public function __construct(
        private readonly string $method,
        private readonly array $query,
        private readonly array $post,
        private readonly array $server,
        private readonly array $files = [],
        private readonly array $cookies = [],
        private readonly ?string $rawBodyOverride = null,
    ) {}

    public static function fromGlobals(): self
    {
        return new self(
            strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')),
            $_GET,
            $_POST,
            $_SERVER,
            $_FILES,
            $_COOKIE,
        );
    }

    public function method(): string
    {
        return $this->method;
    }

    public function isPost(): bool
    {
        return $this->method === 'POST';
    }

    public function action(): string
    {
        $a = $this->query['action'] ?? $this->post['action'] ?? 'pages';
        return is_string($a) ? trim($a) : 'pages';
    }

    public function query(string $key, mixed $default = null): mixed
    {
        return array_key_exists($key, $this->query) ? $this->query[$key] : $default;
    }

    public function queryString(string $key, string $default = ''): string
    {
        $v = $this->query($key, $default);
        return is_scalar($v) ? (string) $v : $default;
    }

    public function input(string $key, mixed $default = null): mixed
    {
        if (array_key_exists($key, $this->post)) {
            return $this->post[$key];
        }
        $json = $this->json();
        if ($json !== null && array_key_exists($key, $json)) {
            return $json[$key];
        }
        if (array_key_exists($key, $this->query)) {
            return $this->query[$key];
        }
        return $default;
    }

    public function inputString(string $key, string $default = ''): string
    {
        $v = $this->input($key, $default);
        return is_scalar($v) ? (string) $v : $default;
    }

    public function inputBool(string $key, bool $default = false): bool
    {
        $v = $this->input($key, null);
        if ($v === null) {
            return $default;
        }
        if (is_bool($v)) {
            return $v;
        }
        return in_array(strtolower(trim((string) $v)), ['1', 'true', 'yes', 'on'], true);
    }

    public function inputInt(string $key, int $default = 0): int
    {
        $v = $this->input($key, null);
        return is_numeric($v) ? (int) $v : $default;
    }

    /** @return array<string, mixed>|null */
    public function json(): ?array
    {
        if ($this->jsonParsed) {
            return $this->jsonBody;
        }
        $this->jsonParsed = true;
        $ct = strtolower((string) ($this->header('Content-Type') ?? ''));
        if (!str_contains($ct, 'application/json')) {
            return null;
        }
        $raw = $this->rawBodyOverride ?? @file_get_contents('php://input');
        if (!is_string($raw) || trim($raw) === '') {
            return null;
        }
        $decoded = json_decode($raw, true);
        $this->jsonBody = is_array($decoded) ? $decoded : null;
        return $this->jsonBody;
    }

    public function expectsJson(): bool
    {
        $accept = strtolower((string) ($this->header('Accept') ?? ''));
        $ct = strtolower((string) ($this->header('Content-Type') ?? ''));
        return str_contains($accept, 'application/json') || str_contains($ct, 'application/json');
    }

    public function header(string $name): ?string
    {
        $upper = 'HTTP_' . strtoupper(str_replace('-', '_', $name));
        if (isset($this->server[$upper]) && is_string($this->server[$upper])) {
            return $this->server[$upper];
        }
        if (strcasecmp($name, 'Content-Type') === 0 && isset($this->server['CONTENT_TYPE'])) {
            return (string) $this->server['CONTENT_TYPE'];
        }
        if (strcasecmp($name, 'Content-Length') === 0 && isset($this->server['CONTENT_LENGTH'])) {
            return (string) $this->server['CONTENT_LENGTH'];
        }
        return null;
    }

    /** @return array<string, mixed>|null */
    public function file(string $key): ?array
    {
        $f = $this->files[$key] ?? null;
        return is_array($f) ? $f : null;
    }

    public function cookie(string $key, ?string $default = null): ?string
    {
        $v = $this->cookies[$key] ?? null;
        return is_string($v) ? $v : $default;
    }

    public function clientIp(): string
    {
        return (string) ($this->server['REMOTE_ADDR'] ?? '127.0.0.1');
    }

    public function server(string $key, string $default = ''): string
    {
        return isset($this->server[$key]) && is_scalar($this->server[$key]) ? (string) $this->server[$key] : $default;
    }
}
