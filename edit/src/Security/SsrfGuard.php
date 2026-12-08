<?php
declare(strict_types=1);

namespace WYSite\Security;

use InvalidArgumentException;

/**
 * SSRF protection with strict scheme checks, full IPv4/IPv6/IPv4-mapped IPv6/CGNAT validation,
 * and DNS pinning (CURLOPT_RESOLVE + stream Host/SNI) to defeat DNS rebinding.
 */
final class SsrfGuard
{
    /** @var list<int> Loopback ports allowed ONLY inside the CLI test harness */
    private static array $testLoopbackPorts = [];

    /** @param list<int> $ports */
    public static function allowTestLoopbackPorts(array $ports): void
    {
        if (PHP_SAPI !== 'cli' || !defined('WYSITE_TEST_HARNESS')) {
            return;
        }
        self::$testLoopbackPorts = array_values(array_map('intval', $ports));
    }

    /**
     * Validate a URL and resolve + pin its public IP address.
     *
     * @return array{url: string, scheme: string, host: string, port: int, ip: string, curl_resolve: string, stream_url: string}
     */
    public static function pinUrl(string $url): array
    {
        $url = trim($url);
        $parts = parse_url($url);
        if (!is_array($parts)) {
            throw new InvalidArgumentException('Invalid URL.');
        }

        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        if ($scheme !== 'http' && $scheme !== 'https') {
            throw new InvalidArgumentException('Only http:// and https:// URLs are allowed.');
        }

        if (isset($parts['user']) || isset($parts['pass'])) {
            throw new InvalidArgumentException('URLs with embedded credentials are not allowed.');
        }

        $host = strtolower(trim((string) ($parts['host'] ?? ''), '[]'));
        if ($host === '' || str_contains($host, "\0") || preg_match('/[\s\/\\\\]/', $host)) {
            throw new InvalidArgumentException('Invalid host in URL.');
        }

        $port = isset($parts['port']) ? (int) $parts['port'] : ($scheme === 'https' ? 443 : 80);
        if ($port < 1 || $port > 65535) {
            throw new InvalidArgumentException('Invalid port in URL.');
        }

        // CLI test harness loopback seam (only when explicitly enabled in CLI tests)
        if (PHP_SAPI === 'cli' && defined('WYSITE_TEST_HARNESS') && self::$testLoopbackPorts !== []
            && in_array($port, self::$testLoopbackPorts, true)
            && ($host === '127.0.0.1' || $host === 'localhost' || $host === '::1')
        ) {
            $ip = $host === '::1' ? '::1' : '127.0.0.1';
            return self::buildPinResult($url, $scheme, $host, $port, $ip, $parts);
        }

        if ($host === 'localhost' || str_ends_with($host, '.localhost') || str_ends_with($host, '.local') || str_ends_with($host, '.internal')) {
            throw new InvalidArgumentException('Local hostnames are blocked.');
        }

        $ips = self::resolveHostIps($host);
        if ($ips === []) {
            throw new InvalidArgumentException('Unable to resolve host: ' . $host);
        }

        // EVERY resolved IP must be public (prevents DNS round-robin SSRF bypasses)
        foreach ($ips as $ip) {
            if (!self::isPublicIp($ip)) {
                throw new InvalidArgumentException('Host resolves to a private or reserved IP address.');
            }
        }

        // Prefer IPv4 if present for broader hosting compatibility
        $chosen = $ips[0];
        foreach ($ips as $ip) {
            if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
                $chosen = $ip;
                break;
            }
        }

        return self::buildPinResult($url, $scheme, $host, $port, $chosen, $parts);
    }

    public static function assertPublicUrl(string $url): void
    {
        self::pinUrl($url);
    }

    /**
     * Binary-accurate check blocking RFC1918, loopback, link-local, 0.0.0.0/8, CGNAT (100.64.0.0/10),
     * multicast, documentation, unique-local IPv6, and ALL forms of IPv4-mapped IPv6 (including hex ::ffff:7f00:1).
     */
    public static function isPublicIp(string $ip): bool
    {
        $bin = @inet_pton($ip);
        if (!is_string($bin)) {
            return false;
        }

        // IPv4-mapped IPv6 (::ffff:0:0/96) or IPv4-compatible (::/96) -> unwrap and test as IPv4!
        if (strlen($bin) === 16) {
            $prefix12 = substr($bin, 0, 12);
            if ($prefix12 === "\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\xff\xff"
                || ($prefix12 === str_repeat("\x00", 12) && $bin !== str_repeat("\x00", 16) && $bin !== str_repeat("\x00", 15) . "\x01")
            ) {
                $v4 = inet_ntop(substr($bin, 12, 4));
                return is_string($v4) && self::isPublicIpv4($v4);
            }
            // NAT64 well-known prefix 64:ff9b::/96
            if ($prefix12 === "\x00\x64\xff\x9b\x00\x00\x00\x00\x00\x00\x00\x00") {
                $v4 = inet_ntop(substr($bin, 12, 4));
                return is_string($v4) && self::isPublicIpv4($v4);
            }
            // Standard IPv6 checks
            if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6 | FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
                return false;
            }
            $firstByte = ord($bin[0]);
            // Multicast ff00::/8, unique-local fc00::/7, link-local fe80::/10
            if ($firstByte === 0xff || ($firstByte & 0xfe) === 0xfc || ($firstByte === 0xfe && (ord($bin[1]) & 0xc0) === 0x80)) {
                return false;
            }
            return true;
        }

        if (strlen($bin) === 4) {
            return self::isPublicIpv4($ip);
        }

        return false;
    }

    private static function isPublicIpv4(string $ip): bool
    {
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
            return false;
        }
        $long = ip2long($ip);
        if ($long === false) {
            return false;
        }
        $u = (int) sprintf('%u', $long);

        // Additional ranges PHP's NO_PRIV/NO_RES can miss across versions:
        $blocked = [
            [0x00000000, 0x00FFFFFF], // 0.0.0.0/8
            [0x64400000, 0x647FFFFF], // 100.64.0.0/10 (CGNAT / Tailscale)
            [0x7F000000, 0x7FFFFFFF], // 127.0.0.0/8 (loopback)
            [0xA9FE0000, 0xA9FEFFFF], // 169.254.0.0/16 (link-local / cloud metadata)
            [0xC0000000, 0xC00000FF], // 192.0.0.0/24
            [0xC0000200, 0xC00002FF], // 192.0.2.0/24
            [0xC6120000, 0xC613FFFF], // 198.18.0.0/15
            [0xC6336400, 0xC63364FF], // 198.51.100.0/24
            [0xCB007100, 0xCB0071FF], // 203.0.113.0/24
            [0xE0000000, 0xFFFFFFFF], // 224.0.0.0/4 multicast + 240.0.0.0/4 reserved
        ];
        foreach ($blocked as [$start, $end]) {
            if ($u >= $start && $u <= $end) {
                return false;
            }
        }
        return true;
    }

    /** @return list<string> */
    private static function resolveHostIps(string $host): array
    {
        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return [$host];
        }

        $asciiHost = $host;
        if (function_exists('idn_to_ascii')) {
            $conv = @idn_to_ascii($host, IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46);
            if (is_string($conv) && $conv !== '') {
                $asciiHost = $conv;
            }
        }

        $ips = [];
        $v4 = @gethostbynamel($asciiHost);
        if (is_array($v4)) {
            foreach ($v4 as $ip) {
                if (filter_var($ip, FILTER_VALIDATE_IP) !== false) {
                    $ips[] = $ip;
                }
            }
        }
        $aaaa = @dns_get_record($asciiHost, DNS_AAAA);
        if (is_array($aaaa)) {
            foreach ($aaaa as $rec) {
                if (is_string($rec['ipv6'] ?? null) && filter_var($rec['ipv6'], FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false) {
                    $ips[] = $rec['ipv6'];
                }
            }
        }
        return array_values(array_unique($ips));
    }

    /**
     * @param array<string, mixed> $parts
     * @return array{url: string, scheme: string, host: string, port: int, ip: string, curl_resolve: string, stream_url: string}
     */
    private static function buildPinResult(string $url, string $scheme, string $host, int $port, string $ip, array $parts): array
    {
        $ipForUrl = str_contains($ip, ':') ? '[' . $ip . ']' : $ip;
        $path = (string) ($parts['path'] ?? '/');
        if ($path === '') {
            $path = '/';
        }
        $query = isset($parts['query']) ? '?' . $parts['query'] : '';
        $defaultPort = ($scheme === 'https' && $port === 443) || ($scheme === 'http' && $port === 80);
        $portSuffix = $defaultPort ? '' : ':' . $port;

        return [
            'url' => $url,
            'scheme' => $scheme,
            'host' => $host,
            'port' => $port,
            'ip' => $ip,
            'curl_resolve' => $host . ':' . $port . ':' . $ip,
            'stream_url' => $scheme . '://' . $ipForUrl . $portSuffix . $path . $query,
        ];
    }
}
