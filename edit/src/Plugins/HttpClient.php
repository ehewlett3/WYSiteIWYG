<?php
declare(strict_types=1);

namespace WYSiteIWYG\Plugins;

use RuntimeException;
use function WYSiteIWYG\assert_public_url;
use function WYSiteIWYG\is_public_ip;
use function WYSiteIWYG\pin_url;

/**
 * PLG-1: the only way a plugin reaches the network (PluginContext::http()).
 * Same guards as the site importer: http(s) only, every hop's host validated
 * by assert_public_url() and the connection pinned to the validated IP
 * (pin_url()), redirects followed by hand, a size cap. When the importer has a
 * test transport set, requests go to it instead (one hop per call, same
 * signature: fn(string $url, array $headers): array{status, headers, body}).
 */
final class HttpClient
{
    private const MAX_REDIRECTS = 5;

    /** @var callable(): ?callable */
    private $transportProvider;
    private string $userAgent;

    /** @param (callable(): ?callable)|null $transportProvider returns the test transport, if any */
    public function __construct(?callable $transportProvider = null, string $userAgent = 'WYSiteIWYG Plugin')
    {
        $this->transportProvider = $transportProvider ?? static fn(): ?callable => null;
        $this->userAgent = $userAgent;
    }

    /**
     * @param array{headers?:array<string,string>, timeout?:int, maxBytes?:int} $opts
     * @return array{status:int, headers:array<string,string>, body:string}
     */
    public function get(string $url, array $opts = []): array
    {
        return $this->request('GET', $url, null, $opts);
    }

    /**
     * @param string|array<string, mixed> $body an array is form-encoded
     * @return array{status:int, headers:array<string,string>, body:string}
     */
    public function post(string $url, string|array $body = '', array $opts = []): array
    {
        if (is_array($body)) {
            $body = http_build_query($body);
            $opts['headers'] = ($opts['headers'] ?? []) + ['Content-Type' => 'application/x-www-form-urlencoded'];
        }

        return $this->request('POST', $url, $body, $opts);
    }

    /** @return array{status:int, headers:array<string,string>, body:string} */
    public function request(string $method, string $url, ?string $body = null, array $opts = []): array
    {
        $method = strtoupper($method);
        if (!in_array($method, ['GET', 'POST', 'HEAD', 'PUT', 'DELETE', 'PATCH'], true)) {
            throw new RuntimeException('Unsupported HTTP method.');
        }
        $headers = [];
        foreach ((array) ($opts['headers'] ?? []) as $name => $value) {
            if (preg_match('/^[A-Za-z0-9-]+$/', (string) $name) !== 1 || preg_match('/[\r\n]/', (string) $value) === 1) {
                throw new RuntimeException('Invalid request header.');
            }
            $headers[strtolower((string) $name)] = (string) $value;
        }
        $timeout = max(1, min(60, (int) ($opts['timeout'] ?? 15)));
        $maxBytes = max(1, (int) ($opts['maxBytes'] ?? 5_242_880));
        $transport = ($this->transportProvider)();

        $current = $url;
        for ($hop = 0; $hop <= self::MAX_REDIRECTS; $hop++) {
            $this->assertAllowed($current, $transport !== null);
            $response = $transport !== null
                ? self::viaTransport($transport, $current, $headers + ['method' => $method], $body)
                : $this->viaCurl($method, $current, $headers, $body, $timeout, $maxBytes);
            if (strlen($response['body']) > $maxBytes) {
                throw new RuntimeException('The response is larger than ' . $maxBytes . ' bytes.');
            }

            $location = $response['headers']['location'] ?? '';
            if ($response['status'] >= 300 && $response['status'] < 400 && $location !== '') {
                $current = self::resolve($location, $current);
                if (in_array($response['status'], [301, 302, 303], true)) {
                    $method = $method === 'HEAD' ? 'HEAD' : 'GET';
                    $body = null;
                    unset($headers['content-type']);
                }
                continue;
            }

            return $response;
        }

        throw new RuntimeException('Too many redirects while fetching ' . $url . '.');
    }

    private function assertAllowed(string $url, bool $testTransport): void
    {
        $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));
        if (!in_array($scheme, ['http', 'https'], true)) {
            throw new RuntimeException('Only http and https URLs can be fetched.');
        }
        $host = strtolower(trim((string) parse_url($url, PHP_URL_HOST), '[]'));
        if ($host === '') {
            throw new RuntimeException('The URL has no host to fetch.');
        }
        if (!$testTransport) {
            assert_public_url($url);
            return;
        }
        // Test transport: no DNS, but literal private addresses are still refused.
        if ($host === 'localhost' || str_ends_with($host, '.localhost') || (filter_var($host, FILTER_VALIDATE_IP) && !is_public_ip($host))) {
            throw new RuntimeException('Refusing to fetch a private or reserved address (' . $host . ').');
        }
    }

    /** @return array{status:int, headers:array<string,string>, body:string} */
    private static function viaTransport(callable $transport, string $url, array $headers, ?string $body): array
    {
        if ($body !== null) {
            $headers['body'] = $body;
        }
        $response = $transport($url, $headers);
        $lower = [];
        foreach ((array) ($response['headers'] ?? []) as $name => $value) {
            $lower[strtolower((string) $name)] = (string) $value;
        }

        return ['status' => (int) ($response['status'] ?? 0), 'headers' => $lower, 'body' => (string) ($response['body'] ?? '')];
    }

    /** @return array{status:int, headers:array<string,string>, body:string} */
    private function viaCurl(string $method, string $url, array $headers, ?string $body, int $timeout, int $maxBytes): array
    {
        $pin = pin_url($url);
        if (!function_exists('curl_init')) {
            return $this->viaStream($pin, $method, $headers, $body, $timeout, $maxBytes);
        }

        $responseHeaders = [];
        $responseBody = '';
        $tooLarge = false;
        $curl = curl_init($url);
        $lines = [];
        foreach ($headers as $name => $value) {
            $lines[] = $name . ': ' . $value;
        }
        curl_setopt_array($curl, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_NOBODY => $method === 'HEAD',
            CURLOPT_RESOLVE => [$pin['resolve']],
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_CONNECTTIMEOUT => min(10, $timeout),
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_USERAGENT => $this->userAgent,
            CURLOPT_HTTPHEADER => $lines,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_HEADERFUNCTION => static function ($handle, string $line) use (&$responseHeaders): int {
                if (preg_match('#^HTTP/\S+\s+\d{3}#', $line) === 1) {
                    $responseHeaders = [];
                } elseif (str_contains($line, ':')) {
                    [$name, $value] = explode(':', $line, 2);
                    $responseHeaders[strtolower(trim($name))] = trim($value);
                }
                return strlen($line);
            },
            CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use (&$responseBody, &$tooLarge, $maxBytes): int {
                $responseBody .= $chunk;
                if (strlen($responseBody) > $maxBytes) {
                    $tooLarge = true;
                    return 0;
                }
                return strlen($chunk);
            },
        ]);
        if ($body !== null) {
            curl_setopt($curl, CURLOPT_POSTFIELDS, $body);
        }
        $ok = curl_exec($curl);
        $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        $error = curl_error($curl);
        curl_close($curl);
        if ($tooLarge) {
            throw new RuntimeException('The response is larger than ' . $maxBytes . ' bytes.');
        }
        if ($ok === false) {
            throw new RuntimeException('The request failed: ' . $error);
        }

        return ['status' => $status, 'headers' => $responseHeaders, 'body' => $responseBody];
    }

    /** @return array{status:int, headers:array<string,string>, body:string} */
    private function viaStream(array $pin, string $method, array $headers, ?string $body, int $timeout, int $maxBytes): array
    {
        $lines = [$pin['host_header']];
        foreach ($headers as $name => $value) {
            $lines[] = $name . ': ' . $value;
        }
        $context = stream_context_create([
            'http' => [
                'method' => $method,
                'timeout' => $timeout,
                'follow_location' => 0,
                'max_redirects' => 1,
                'ignore_errors' => true,
                'user_agent' => $this->userAgent,
                'header' => implode("\r\n", $lines),
                'content' => $body ?? '',
            ],
            'ssl' => $pin['ssl'],
        ]);
        $handle = @fopen($pin['url'], 'rb', false, $context);
        if (!is_resource($handle)) {
            throw new RuntimeException('The request failed.');
        }
        $raw = (array) (stream_get_meta_data($handle)['wrapper_data'] ?? []);
        $responseBody = (string) stream_get_contents($handle, $maxBytes + 1);
        fclose($handle);
        $status = 0;
        $responseHeaders = [];
        foreach ($raw as $line) {
            if (preg_match('#^HTTP/\S+\s+(\d{3})#', (string) $line, $m) === 1) {
                $status = (int) $m[1];
                $responseHeaders = [];
            } elseif (str_contains((string) $line, ':')) {
                [$name, $value] = explode(':', (string) $line, 2);
                $responseHeaders[strtolower(trim($name))] = trim($value);
            }
        }

        return ['status' => $status, 'headers' => $responseHeaders, 'body' => $responseBody];
    }

    private static function resolve(string $location, string $base): string
    {
        if (preg_match('#^[a-z][a-z0-9+.-]*://#i', $location) === 1) {
            return $location;
        }
        $parts = parse_url($base);
        $origin = strtolower((string) ($parts['scheme'] ?? 'http')) . '://' . ($parts['host'] ?? '') . (isset($parts['port']) ? ':' . $parts['port'] : '');
        if (str_starts_with($location, '//')) {
            return strtolower((string) ($parts['scheme'] ?? 'http')) . ':' . $location;
        }
        if (str_starts_with($location, '/')) {
            return $origin . $location;
        }
        $dir = preg_replace('#/[^/]*$#', '/', (string) ($parts['path'] ?? '/')) ?: '/';

        return $origin . $dir . $location;
    }
}
