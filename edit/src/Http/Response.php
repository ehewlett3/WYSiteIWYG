<?php
declare(strict_types=1);

namespace WYSite\Http;

/**
 * Immutable HTTP response object (HTML, JSON, Redirect, File download, or Raw).
 */
final class Response
{
    /** @param array<string, string> $headers */
    public function __construct(
        public readonly int $status,
        public readonly string $body,
        public readonly array $headers = [],
        public readonly ?string $filePath = null,
    ) {}

    public static function html(string $html, int $status = 200, array $headers = []): self
    {
        return new self($status, $html, array_merge(['Content-Type' => 'text/html; charset=UTF-8'], $headers));
    }

    /** @param array<string, mixed> $payload */
    public static function json(array $payload, int $status = 200, array $headers = []): self
    {
        $encoded = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        return new self(
            $status,
            is_string($encoded) ? $encoded : '{"ok":false,"error":"JSON encode failure"}',
            array_merge(['Content-Type' => 'application/json; charset=UTF-8', 'Cache-Control' => 'no-store'], $headers)
        );
    }

    public static function redirect(string $location, int $status = 303): self
    {
        return new self($status, '', ['Location' => $location]);
    }

    public static function download(string $absPath, string $filename, string $contentType = 'application/octet-stream'): self
    {
        $safeName = preg_replace('/[^A-Za-z0-9._-]+/', '_', $filename) ?? 'download.bin';
        return new self(200, '', [
            'Content-Type' => $contentType,
            'Content-Disposition' => 'attachment; filename="' . $safeName . '"',
            'Cache-Control' => 'no-store',
        ], $absPath);
    }

    public function send(): void
    {
        if (!headers_sent()) {
            http_response_code($this->status);
            foreach ($this->headers as $k => $v) {
                header($k . ': ' . $v);
            }
        }
        if ($this->filePath !== null && is_file($this->filePath)) {
            if (!headers_sent()) {
                header('Content-Length: ' . (string) (@filesize($this->filePath) ?: 0));
            }
            readfile($this->filePath);
            return;
        }
        echo $this->body;
    }
}
