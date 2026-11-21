<?php
declare(strict_types=1);

namespace WYSiteIWYG\Plugins;

use InvalidArgumentException;

/**
 * PLG-3: what a public route returns. Build one with html()/json()/text()/
 * redirect()/notFound() (or PublicContext's shortcuts); PublicApp adds the
 * security headers and sends it.
 */
final class Response
{
    /** @var array<string, string> */
    private array $headers = [];
    /** @var string[] raw Set-Cookie values */
    private array $cookies = [];
    /** @var (callable(): void)|null streams the body instead of $body (file downloads) */
    private $stream = null;

    public function __construct(private string $body = '', private int $status = 200, array $headers = [])
    {
        foreach ($headers as $name => $value) {
            $this->withHeader((string) $name, (string) $value);
        }
    }

    public static function html(string $html, int $status = 200): self
    {
        return new self($html, $status, ['Content-Type' => 'text/html; charset=utf-8']);
    }

    public static function text(string $text, int $status = 200): self
    {
        return new self($text, $status, ['Content-Type' => 'text/plain; charset=utf-8']);
    }

    public static function json(mixed $data, int $status = 200): self
    {
        return new self((string) json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), $status, ['Content-Type' => 'application/json; charset=utf-8']);
    }

    public static function redirect(string $url, int $status = 303): self
    {
        if (preg_match('/[\r\n]/', $url) === 1) {
            throw new InvalidArgumentException('Invalid redirect URL.');
        }

        return new self('', $status, ['Location' => $url]);
    }

    public static function notFound(string $message = 'Not found.'): self
    {
        return self::text($message, 404);
    }

    /** Stream a body (e.g. a protected file) instead of holding it in memory. */
    public static function stream(callable $writer, int $status = 200, array $headers = []): self
    {
        $response = new self('', $status, $headers);
        $response->stream = $writer;

        return $response;
    }

    public function withHeader(string $name, string $value): self
    {
        if (preg_match('/^[A-Za-z0-9-]+$/', $name) !== 1 || preg_match('/[\r\n]/', $value) === 1) {
            throw new InvalidArgumentException('Invalid response header.');
        }
        $this->headers[self::canonical($name)] = $value;

        return $this;
    }

    public function withoutHeader(string $name): self
    {
        unset($this->headers[self::canonical($name)]);

        return $this;
    }

    public function withStatus(int $status): self
    {
        $this->status = $status;

        return $this;
    }

    /**
     * @param array{expires?:int, path?:string, secure?:bool, httponly?:bool, samesite?:string} $options
     */
    public function withCookie(string $name, string $value, array $options = []): self
    {
        if (preg_match('/^[A-Za-z0-9_-]+$/', $name) !== 1) {
            throw new InvalidArgumentException('Invalid cookie name.');
        }
        $cookie = $name . '=' . rawurlencode($value) . '; Path=' . ($options['path'] ?? '/');
        if (isset($options['expires'])) {
            $cookie .= '; Expires=' . gmdate('D, d M Y H:i:s \G\M\T', (int) $options['expires']) . '; Max-Age=' . max(0, (int) $options['expires'] - time());
        }
        if (!empty($options['secure'])) {
            $cookie .= '; Secure';
        }
        if ($options['httponly'] ?? true) {
            $cookie .= '; HttpOnly';
        }
        $cookie .= '; SameSite=' . ($options['samesite'] ?? 'Lax');
        $this->cookies[] = $cookie;

        return $this;
    }

    public function status(): int
    {
        return $this->status;
    }

    public function body(): string
    {
        return $this->body;
    }

    public function header(string $name): ?string
    {
        return $this->headers[self::canonical($name)] ?? null;
    }

    /** @return array<string, string> */
    public function headers(): array
    {
        return $this->headers;
    }

    /** @return string[] */
    public function cookies(): array
    {
        return $this->cookies;
    }

    public function send(): void
    {
        if (!headers_sent()) {
            http_response_code($this->status);
            foreach ($this->headers as $name => $value) {
                header($name . ': ' . $value);
            }
            foreach ($this->cookies as $cookie) {
                header('Set-Cookie: ' . $cookie, false);
            }
        }
        if ($this->stream !== null) {
            ($this->stream)();
            return;
        }
        echo $this->body;
    }

    private static function canonical(string $name): string
    {
        return implode('-', array_map('ucfirst', explode('-', strtolower($name))));
    }
}
