<?php
declare(strict_types=1);

namespace WYSite\Import;

use RuntimeException;
use WYSite\Html\UrlLocalizer;
use WYSite\Security\SsrfGuard;

/**
 * Unified, SSRF-protected, DNS-pinned outbound HTTP client.
 * - Manually follows redirects up to MAX_REDIRECTS, re-validating SsrfGuard on every hop
 * - Always returns the REAL `final_url` (fixing legacy WYSite's broken redirect deduplication!)
 * - Supports parallel curl_multi fetching & streaming large downloads directly to disk
 * - Strictly respects time deadlines so web job ticks NEVER stall past proxy timeouts
 * - Supports injectable CLI test transport for deterministic offline testing
 */
final class HttpClient
{
    public const USER_AGENT = 'WYSite/2.0 (+https://github.com/ehewlett3/WYSiteIWYG)';
    private const MAX_REDIRECTS = 6;
    private const MAX_CONCURRENCY = 6;

    /** @var (callable(string, array<string, mixed>): array<string, mixed>)|null */
    private static $testTransport = null;

    /** @param (callable(string, array<string, mixed>): array<string, mixed>)|null $transport */
    public static function setTestTransport(?callable $transport): void
    {
        if (PHP_SAPI !== 'cli' || !defined('WYSITE_TEST_HARNESS')) {
            return;
        }
        self::$testTransport = $transport;
    }

    /**
     * Fetch a single URL into memory (HTML, JSON, XML, CSS).
     *
     * @param array{
     *   method?: string,
     *   headers?: array<string, string>,
     *   body?: string,
     *   timeout?: int,
     *   max_bytes?: int,
     *   follow_redirects?: bool
     * } $opts
     * @return array{ok: bool, status: int, url: string, final_url: string, content_type: string, headers: array<string, string>, body: string, error: string}
     */
    public function request(string $url, array $opts = []): array
    {
        $method = strtoupper((string) ($opts['method'] ?? 'GET'));
        $headers = is_array($opts['headers'] ?? null) ? $opts['headers'] : [];
        $body = (string) ($opts['body'] ?? '');
        $timeout = max(2, min(120, (int) ($opts['timeout'] ?? 15)));
        $maxBytes = max(1024, (int) ($opts['max_bytes'] ?? 8 * 1024 * 1024));
        $followRedirects = ($opts['follow_redirects'] ?? true) !== false;

        $currentUrl = trim($url);
        for ($hop = 0; $hop <= self::MAX_REDIRECTS; $hop++) {
            try {
                $pin = SsrfGuard::pinUrl($currentUrl);
            } catch (\Throwable $e) {
                return $this->errResult($url, $currentUrl, 0, $e->getMessage());
            }

            $res = $this->executeSingleHop($pin, $method, $headers, $body, $timeout, $maxBytes);
            if (!$res['ok'] && $res['status'] === 0) {
                return $this->errResult($url, $currentUrl, 0, $res['error']);
            }

            $status = $res['status'];
            $loc = $res['headers']['location'] ?? '';
            if ($followRedirects && in_array($status, [301, 302, 303, 307, 308], true) && $loc !== '' && $hop < self::MAX_REDIRECTS) {
                $nextUrl = UrlLocalizer::resolveUrl($currentUrl, $loc);
                if ($nextUrl === null) {
                    return $this->errResult($url, $currentUrl, $status, 'Invalid redirect location.');
                }
                if ($status === 303 || ($method === 'POST' && in_array($status, [301, 302], true))) {
                    $method = 'GET';
                    $body = '';
                }
                $currentUrl = $nextUrl;
                continue;
            }

            return [
                'ok' => $status >= 200 && $status < 400,
                'status' => $status,
                'url' => $url,
                'final_url' => $currentUrl,
                'content_type' => $res['headers']['content-type'] ?? '',
                'headers' => $res['headers'],
                'body' => $res['body'],
                'error' => $status >= 400 ? ('HTTP ' . $status) : '',
            ];
        }

        return $this->errResult($url, $currentUrl, 0, 'Too many redirects.');
    }

    /**
     * Stream a single URL directly to a local file (handles multi-hundred-MB audio/video with constant RAM!).
     *
     * @return array{ok: bool, status: int, url: string, final_url: string, content_type: string, bytes: int, error: string}
     */
    public function downloadToFile(string $url, string $destPath, int $timeout = 30, int $maxBytes = 512 * 1024 * 1024): array
    {
        $batch = $this->downloadBatchToFiles([$url => $destPath], $timeout, $maxBytes, microtime(true) + $timeout + 5);
        return $batch[$url] ?? [
            'ok' => false, 'status' => 0, 'url' => $url, 'final_url' => $url,
            'content_type' => '', 'bytes' => 0, 'error' => 'Download aborted.',
        ];
    }

    /**
     * Fetch multiple URLs into memory concurrently via curl_multi (up to 6 connections)
     * while honoring SSRF DNS pinning, manual per-hop redirects, and a strict wall-clock deadline!
     *
     * @param list<string> $urls
     * @return array<string, array{ok: bool, status: int, url: string, final_url: string, content_type: string, headers: array<string, string>, body: string, error: string}>
     */
    public function fetchBatch(array $urls, int $timeout = 12, int $maxBytes = 8 * 1024 * 1024, ?float $deadline = null): array
    {
        $urls = array_values(array_unique(array_filter($urls, static fn($u): bool => is_string($u) && trim($u) !== '')));
        if ($urls === []) {
            return [];
        }

        // Test transport or non-cURL fallback
        if (self::$testTransport !== null || !function_exists('curl_multi_init')) {
            $results = [];
            foreach ($urls as $u) {
                if ($deadline !== null && microtime(true) >= $deadline) {
                    break;
                }
                $rem = $deadline !== null ? max(2, (int) ceil($deadline - microtime(true))) : $timeout;
                $results[$u] = $this->request($u, ['timeout' => min($timeout, $rem), 'max_bytes' => $maxBytes]);
            }
            return $results;
        }

        return $this->runCurlMulti($urls, null, $timeout, $maxBytes, $deadline);
    }

    /**
     * Download multiple assets directly to disk concurrently via curl_multi (streaming to temp files!)
     * while strictly respecting SSRF pinning, per-hop redirects, max file bytes, and wall-clock deadline.
     *
     * @param array<string, string> $urlToDestPath
     * @return array<string, array{ok: bool, status: int, url: string, final_url: string, content_type: string, bytes: int, error: string}>
     */
    public function downloadBatchToFiles(array $urlToDestPath, int $timeout = 20, int $maxBytes = 512 * 1024 * 1024, ?float $deadline = null): array
    {
        if ($urlToDestPath === []) {
            return [];
        }

        if (self::$testTransport !== null || !function_exists('curl_multi_init')) {
            $results = [];
            foreach ($urlToDestPath as $u => $dest) {
                if ($deadline !== null && microtime(true) >= $deadline) {
                    break;
                }
                $res = $this->request($u, ['timeout' => $timeout, 'max_bytes' => min($maxBytes, 32 * 1024 * 1024)]);
                if ($res['ok']) {
                    $dir = dirname($dest);
                    if (!is_dir($dir)) {
                        @mkdir($dir, 0755, true);
                    }
                    @file_put_contents($dest, $res['body']);
                    $results[$u] = [
                        'ok' => true,
                        'status' => $res['status'],
                        'url' => $u,
                        'final_url' => $res['final_url'],
                        'content_type' => $res['content_type'],
                        'bytes' => strlen($res['body']),
                        'error' => '',
                    ];
                } else {
                    $results[$u] = [
                        'ok' => false,
                        'status' => $res['status'],
                        'url' => $u,
                        'final_url' => $res['final_url'],
                        'content_type' => $res['content_type'],
                        'bytes' => 0,
                        'error' => $res['error'],
                    ];
                }
            }
            return $results;
        }

        return $this->runCurlMulti(array_keys($urlToDestPath), $urlToDestPath, $timeout, $maxBytes, $deadline);
    }

    /**
     * Core parallel curl_multi engine supporting both memory fetches and streamed file downloads,
     * manual per-hop SSRF redirect re-queueing, and strict wall-clock deadline enforcement!
     *
     * @param list<string> $urls
     * @param array<string, string>|null $destMap
     * @return array<string, array<string, mixed>>
     */
    private function runCurlMulti(array $urls, ?array $destMap, int $timeout, int $maxBytes, ?float $deadline): array
    {
        $mh = curl_multi_init();
        $results = [];
        $queue = [];
        foreach ($urls as $u) {
            $queue[] = ['orig' => $u, 'cur' => $u, 'hop' => 0];
        }

        /** @var array<int, array<string, mixed>> $active */
        $active = [];

        $enqueueNext = function () use ($mh, &$queue, &$active, &$results, $destMap, $timeout, $maxBytes, $deadline): void {
            while (count($active) < self::MAX_CONCURRENCY && $queue !== []) {
                if ($deadline !== null && microtime(true) >= $deadline) {
                    return;
                }
                $job = array_shift($queue);
                try {
                    $pin = SsrfGuard::pinUrl($job['cur']);
                } catch (\Throwable $e) {
                    $results[$job['orig']] = $this->makeMultiResult($destMap !== null, $job['orig'], $job['cur'], 0, '', [], '', 0, $e->getMessage());
                    continue;
                }

                $ch = curl_init();
                $remTimeout = $deadline !== null ? max(2, min($timeout, (int) ceil($deadline - microtime(true)))) : $timeout;
                $respHeaders = [];
                $bodyBuf = '';
                $bytesRead = 0;
                $overflow = false;
                $fp = null;
                $tmpPath = null;
                $resumeFrom = 0;
                $reqHeaders = [];
                $respStatus = 0;
                $bodyStarted = false;

                if ($destMap !== null) {
                    // "<dest>.part" survives a deadline cut-off: the next attempt asks only for the rest (Range),
                    // guarded by If-Range so a file that changed meanwhile is downloaded whole again.
                    $dest = $destMap[$job['orig']];
                    $dir = dirname($dest);
                    if (!is_dir($dir)) {
                        @mkdir($dir, 0755, true);
                    }
                    $tmpPath = $dest . '.part';
                    clearstatcache(true, $tmpPath);
                    $partMeta = is_file($tmpPath) ? json_decode((string) @file_get_contents($tmpPath . '.meta'), true) : null;
                    if (is_array($partMeta) && ($partMeta['validator'] ?? '') !== '' && (int) @filesize($tmpPath) > 0) {
                        $resumeFrom = (int) filesize($tmpPath);
                        $reqHeaders = ['Range: bytes=' . $resumeFrom . '-', 'If-Range: ' . $partMeta['validator']];
                    }
                    $fp = @fopen($tmpPath, $resumeFrom > 0 ? 'ab' : 'wb');
                    if ($fp === false) {
                        $results[$job['orig']] = $this->makeMultiResult(true, $job['orig'], $job['cur'], 0, '', [], '', 0, 'Unable to open temp download file.');
                        curl_close($ch);
                        continue;
                    }
                }

                $id = (int) $ch;
                $active[$id] = [
                    'ch' => $ch,
                    'job' => $job,
                    'headers' => &$respHeaders,
                    'body' => &$bodyBuf,
                    'bytes' => &$bytesRead,
                    'overflow' => &$overflow,
                    'fp' => $fp,
                    'tmp' => $tmpPath,
                    'dest' => $destMap[$job['orig']] ?? null,
                ];

                curl_setopt_array($ch, [
                    CURLOPT_URL => $pin['url'],
                    CURLOPT_RESOLVE => [$pin['curl_resolve']],
                    CURLOPT_FOLLOWLOCATION => false,
                    CURLOPT_RETURNTRANSFER => false,
                    CURLOPT_CONNECTTIMEOUT => min(8, $remTimeout),
                    CURLOPT_TIMEOUT => $remTimeout,
                    CURLOPT_LOW_SPEED_LIMIT => 1024,
                    CURLOPT_LOW_SPEED_TIME => min(15, $remTimeout),
                    CURLOPT_USERAGENT => self::USER_AGENT,
                    // Files are fetched unencoded so a cut-off download can be resumed byte for byte.
                    CURLOPT_ENCODING => $fp !== null ? null : '',
                    CURLOPT_HTTPHEADER => $reqHeaders,
                    CURLOPT_SSL_VERIFYPEER => true,
                    CURLOPT_SSL_VERIFYHOST => 2,
                    CURLOPT_HEADERFUNCTION => static function ($ch, string $line) use (&$respHeaders, &$respStatus): int {
                        $trimmed = trim($line);
                        if (preg_match('#^HTTP/\S+\s+(\d{3})#', $trimmed, $sm)) {
                            $respStatus = (int) $sm[1];
                            $respHeaders = [];
                        } elseif (str_contains($trimmed, ':')) {
                            [$k, $v] = explode(':', $trimmed, 2);
                            $respHeaders[strtolower(trim($k))] = trim($v);
                        }
                        return strlen($line);
                    },
                    CURLOPT_WRITEFUNCTION => static function ($ch, string $chunk) use ($fp, $tmpPath, &$bodyBuf, &$bytesRead, &$overflow, &$resumeFrom, &$respStatus, &$respHeaders, &$bodyStarted, $maxBytes): int {
                        $len = strlen($chunk);
                        if ($fp !== null) {
                            if ($respStatus < 200 || $respStatus >= 300) {
                                return $len; // a redirect or error body never goes into the file
                            }
                            if (!$bodyStarted) {
                                $bodyStarted = true;
                                if ($respStatus !== 206 && $resumeFrom > 0) {
                                    // The server sent the whole file (it changed, or ignores Range): start over.
                                    @ftruncate($fp, 0);
                                    @rewind($fp);
                                    $resumeFrom = 0;
                                }
                                if ($resumeFrom === 0 && is_string($tmpPath)) {
                                    $etag = (string) ($respHeaders['etag'] ?? '');
                                    $validator = $etag !== '' && !str_starts_with($etag, 'W/') ? $etag : (string) ($respHeaders['last-modified'] ?? '');
                                    $resumable = $validator !== '' && stripos((string) ($respHeaders['accept-ranges'] ?? ''), 'bytes') !== false
                                        && trim((string) ($respHeaders['content-encoding'] ?? 'identity')) === 'identity';
                                    @file_put_contents($tmpPath . '.meta', json_encode(['validator' => $resumable ? $validator : '']));
                                }
                            }
                        }
                        if ($resumeFrom + $bytesRead + $len > $maxBytes) {
                            $overflow = true;
                            return 0; // Abort transfer cleanly
                        }
                        $bytesRead += $len;
                        if ($fp !== null) {
                            $w = @fwrite($fp, $chunk);
                            return $w === false ? 0 : $w;
                        }
                        $bodyBuf .= $chunk;
                        return $len;
                    },
                ]);

                curl_multi_add_handle($mh, $ch);
                unset($respHeaders, $bodyBuf, $bytesRead, $overflow, $resumeFrom, $respStatus, $bodyStarted);
            }
        };

        $enqueueNext();

        while ($active !== []) {
            do {
                $mrc = curl_multi_exec($mh, $running);
            } while ($mrc === CURLM_CALL_MULTI_PERFORM);

            while ($info = curl_multi_info_read($mh)) {
                $ch = $info['handle'];
                $id = (int) $ch;
                $entry = $active[$id] ?? null;
                unset($active[$id]);
                curl_multi_remove_handle($mh, $ch);

                if ($entry !== null) {
                    $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
                    $curlErr = curl_error($ch);
                    $job = $entry['job'];
                    $headers = $entry['headers'];
                    if (is_resource($entry['fp'])) {
                        @fclose($entry['fp']);
                    }

                    $loc = $headers['location'] ?? '';
                    if (!$entry['overflow'] && in_array($status, [301, 302, 303, 307, 308], true) && $loc !== '' && $job['hop'] < self::MAX_REDIRECTS) {
                        // The partial file (if any) belongs to the original address: the next hop resumes it.
                        $nextUrl = UrlLocalizer::resolveUrl($job['cur'], $loc);
                        if ($nextUrl !== null) {
                            $queue[] = ['orig' => $job['orig'], 'cur' => $nextUrl, 'hop' => $job['hop'] + 1];
                        } else {
                            $results[$job['orig']] = $this->makeMultiResult($destMap !== null, $job['orig'], $job['cur'], $status, '', $headers, '', 0, 'Invalid redirect URL.');
                        }
                    } elseif ($entry['overflow']) {
                        self::discardPart($entry['tmp']);
                        $results[$job['orig']] = $this->makeMultiResult($destMap !== null, $job['orig'], $job['cur'], $status, '', $headers, '', 0, 'Response exceeded maximum allowed size.');
                    } elseif ($status >= 200 && $status < 400 && $curlErr === '') {
                        $total = $entry['bytes'];
                        if ($destMap !== null && is_string($entry['tmp']) && is_string($entry['dest'])) {
                            clearstatcache(true, $entry['tmp']);
                            $total = (int) @filesize($entry['tmp']);
                            @rename($entry['tmp'], $entry['dest']);
                            @unlink($entry['tmp'] . '.meta');
                        }
                        $results[$job['orig']] = $this->makeMultiResult(
                            $destMap !== null,
                            $job['orig'],
                            $job['cur'],
                            $status,
                            $headers['content-type'] ?? '',
                            $headers,
                            $entry['body'],
                            $total,
                            ''
                        );
                    } else {
                        // A transfer error or 5xx keeps a resumable partial file; a missing file drops it.
                        $cutOff = $curlErr !== '' && $status >= 200 && $status < 300;
                        if ($status === 0 || $status >= 500 || $cutOff) {
                            self::keepPartIfResumable($entry['tmp']);
                        } else {
                            self::discardPart($entry['tmp']);
                        }
                        $err = $status > 0 && !$cutOff ? ('HTTP ' . $status) : ($curlErr !== '' ? $curlErr : 'Network error');
                        if ($cutOff) {
                            $status = 0; // an incomplete transfer is a transient failure, not a response
                        }
                        $results[$job['orig']] = $this->makeMultiResult($destMap !== null, $job['orig'], $job['cur'], $status, $headers['content-type'] ?? '', $headers, '', 0, $err);
                    }
                }
                curl_close($ch);
            }

            $enqueueNext();

            if ($deadline !== null && microtime(true) >= $deadline) {
                // Cleanly abort in-flight handles if deadline reached so caller persists progress right away!
                foreach ($active as $entry) {
                    curl_multi_remove_handle($mh, $entry['ch']);
                    curl_close($entry['ch']);
                    if (is_resource($entry['fp'])) {
                        @fflush($entry['fp']);
                        @fclose($entry['fp']);
                    }
                    if ($destMap !== null) {
                        // Report the cut-off (with the bytes kept for next time) instead of leaving it unlisted.
                        $kept = self::keepPartIfResumable($entry['tmp']);
                        $results[$entry['job']['orig']] = $this->makeMultiResult(true, $entry['job']['orig'], $entry['job']['cur'], 0, '', [], '', 0, 'Deadline reached.')
                            + ['partial_bytes' => $kept ? $entry['bytes'] : 0];
                    }
                }
                $active = [];
                break;
            }

            if ($active !== []) {
                curl_multi_select($mh, 0.25);
            }
        }

        curl_multi_close($mh);
        return $results;
    }

    /**
     * @param array{url: string, scheme: string, host: string, port: int, ip: string, curl_resolve: string, stream_url: string} $pin
     * @param array<string, string> $headers
     * @return array{ok: bool, status: int, headers: array<string, string>, body: string, error: string}
     */
    private function executeSingleHop(array $pin, string $method, array $headers, string $body, int $timeout, int $maxBytes): array
    {
        if (self::$testTransport !== null) {
            $r = (self::$testTransport)($pin['url'], ['method' => $method, 'headers' => $headers, 'body' => $body]);
            $normHeaders = [];
            foreach ((array) ($r['headers'] ?? []) as $k => $v) {
                $normHeaders[strtolower((string) $k)] = (string) $v;
            }
            $status = (int) ($r['status'] ?? 200);
            return [
                'ok' => $status >= 200 && $status < 400,
                'status' => $status,
                'headers' => $normHeaders,
                'body' => (string) ($r['body'] ?? ''),
                'error' => (string) ($r['error'] ?? ''),
            ];
        }

        if (function_exists('curl_init')) {
            $ch = curl_init();
            $respHeaders = [];
            $buf = '';
            $overflow = false;
            $reqHeaders = [];
            foreach ($headers as $k => $v) {
                $reqHeaders[] = $k . ': ' . $v;
            }

            curl_setopt_array($ch, [
                CURLOPT_URL => $pin['url'],
                CURLOPT_RESOLVE => [$pin['curl_resolve']],
                CURLOPT_CUSTOMREQUEST => $method,
                CURLOPT_HTTPHEADER => $reqHeaders,
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_RETURNTRANSFER => false,
                CURLOPT_CONNECTTIMEOUT => min(8, $timeout),
                CURLOPT_TIMEOUT => $timeout,
                CURLOPT_USERAGENT => self::USER_AGENT,
                CURLOPT_ENCODING => '',
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_SSL_VERIFYHOST => 2,
                CURLOPT_HEADERFUNCTION => static function ($ch, string $line) use (&$respHeaders): int {
                    $trimmed = trim($line);
                    if (str_contains($trimmed, ':')) {
                        [$k, $v] = explode(':', $trimmed, 2);
                        $respHeaders[strtolower(trim($k))] = trim($v);
                    }
                    return strlen($line);
                },
                CURLOPT_WRITEFUNCTION => static function ($ch, string $chunk) use (&$buf, &$overflow, $maxBytes): int {
                    if (strlen($buf) + strlen($chunk) > $maxBytes) {
                        $overflow = true;
                        return 0;
                    }
                    $buf .= $chunk;
                    return strlen($chunk);
                },
            ]);
            if ($body !== '' && in_array($method, ['POST', 'PUT', 'PATCH'], true)) {
                curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
            }

            $ok = curl_exec($ch);
            $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            $err = curl_error($ch);
            curl_close($ch);

            if ($overflow) {
                return ['ok' => false, 'status' => $status, 'headers' => $respHeaders, 'body' => '', 'error' => 'Response exceeded maximum size.'];
            }
            if ($ok === false && $status === 0) {
                return ['ok' => false, 'status' => 0, 'headers' => $respHeaders, 'body' => '', 'error' => $err ?: 'cURL request failed.'];
            }
            return ['ok' => $status >= 200 && $status < 400, 'status' => $status, 'headers' => $respHeaders, 'body' => $buf, 'error' => ''];
        }

        // Stream wrapper fallback with pinned IP + explicit Host header + TLS SNI peer_name
        $defaultPort = ($pin['scheme'] === 'https' && $pin['port'] === 443) || ($pin['scheme'] === 'http' && $pin['port'] === 80);
        $hostHeader = $defaultPort ? $pin['host'] : ($pin['host'] . ':' . $pin['port']);
        $headerLines = ['Host: ' . $hostHeader, 'User-Agent: ' . self::USER_AGENT];
        foreach ($headers as $k => $v) {
            if (strcasecmp($k, 'Host') !== 0) {
                $headerLines[] = $k . ': ' . $v;
            }
        }

        $ctx = stream_context_create([
            'http' => [
                'method' => $method,
                'header' => implode("\r\n", $headerLines) . "\r\n",
                'content' => $body,
                'timeout' => $timeout,
                'follow_location' => 0,
                'ignore_errors' => true,
            ],
            'ssl' => [
                'verify_peer' => true,
                'verify_peer_name' => true,
                'peer_name' => $pin['host'],
                'SNI_enabled' => true,
            ],
        ]);

        $raw = @file_get_contents($pin['stream_url'], false, $ctx, 0, $maxBytes + 1);
        $rawHeaders = $http_response_header ?? [];
        $status = 0;
        $respHeaders = [];
        foreach ($rawHeaders as $line) {
            if (preg_match('/^HTTP\/\S+\s+(\d{3})/', $line, $m)) {
                $status = (int) $m[1];
            } elseif (str_contains($line, ':')) {
                [$k, $v] = explode(':', $line, 2);
                $respHeaders[strtolower(trim($k))] = trim($v);
            }
        }
        if ($raw === false) {
            return ['ok' => false, 'status' => $status, 'headers' => $respHeaders, 'body' => '', 'error' => 'HTTP stream fetch failed.'];
        }
        if (strlen($raw) > $maxBytes) {
            return ['ok' => false, 'status' => $status, 'headers' => $respHeaders, 'body' => '', 'error' => 'Response exceeded maximum size.'];
        }
        return ['ok' => $status >= 200 && $status < 400, 'status' => $status, 'headers' => $respHeaders, 'body' => $raw, 'error' => ''];
    }

    /** @return array{ok: bool, status: int, url: string, final_url: string, content_type: string, headers: array<string, string>, body: string, error: string} */
    private function errResult(string $origUrl, string $finalUrl, int $status, string $error): array
    {
        return [
            'ok' => false,
            'status' => $status,
            'url' => $origUrl,
            'final_url' => $finalUrl,
            'content_type' => '',
            'headers' => [],
            'body' => '',
            'error' => $error,
        ];
    }

    /**
     * @param array<string, string> $headers
     * @return array<string, mixed>
     */
    /** Delete a partial download and its resume data. */
    private static function discardPart(?string $tmp): void
    {
        if (is_string($tmp)) {
            @unlink($tmp);
            @unlink($tmp . '.meta');
        }
    }

    /** Keep a partial download for the next attempt when it can be resumed; delete it otherwise. */
    private static function keepPartIfResumable(?string $tmp): bool
    {
        if (!is_string($tmp)) {
            return false;
        }
        $meta = json_decode((string) @file_get_contents($tmp . '.meta'), true);
        clearstatcache(true, $tmp);
        if (is_array($meta) && ($meta['validator'] ?? '') !== '' && (int) @filesize($tmp) > 0) {
            return true;
        }
        self::discardPart($tmp);
        return false;
    }

    private function makeMultiResult(bool $isFile, string $orig, string $final, int $status, string $ct, array $headers, string $body, int $bytes, string $error): array
    {
        $ok = $error === '' && $status >= 200 && $status < 400;
        if ($isFile) {
            return [
                'ok' => $ok,
                'status' => $status,
                'url' => $orig,
                'final_url' => $final,
                'content_type' => $ct,
                'bytes' => $bytes,
                'error' => $error,
            ];
        }
        return [
            'ok' => $ok,
            'status' => $status,
            'url' => $orig,
            'final_url' => $final,
            'content_type' => $ct,
            'headers' => $headers,
            'body' => $body,
            'error' => $error,
        ];
    }
}
