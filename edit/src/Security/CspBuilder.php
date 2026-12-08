<?php
declare(strict_types=1);

namespace WYSite\Security;

/**
 * Generates strict Content-Security-Policy headers (dashboard & preview)
 * and exact hash-based <meta http-equiv="Content-Security-Policy"> tags for public static pages.
 */
final class CspBuilder
{
    public static function sendSecurityHeaders(): void
    {
        if (headers_sent() || PHP_SAPI === 'cli') {
            return;
        }
        header('X-Content-Type-Options: nosniff');
        header('X-Frame-Options: SAMEORIGIN');
        header('Referrer-Policy: strict-origin-when-cross-origin');
        header('Permissions-Policy: camera=(), microphone=(), geolocation=()');
    }

    public static function sendDashboardCsp(): void
    {
        if (headers_sent() || PHP_SAPI === 'cli') {
            return;
        }
        // Zero inline scripts, zero external font requests!
        $policy = implode('; ', [
            "default-src 'self'",
            "script-src 'self'",
            "style-src 'self' 'unsafe-inline'",
            "img-src 'self' data: blob:",
            "font-src 'self' data:",
            "connect-src 'self'",
            "frame-src 'self'",
            "object-src 'none'",
            "base-uri 'self'",
            "form-action 'self'",
            "frame-ancestors 'self'",
        ]);
        header('Content-Security-Policy: ' . $policy);
    }

    public static function sendPreviewCsp(string $nonce): void
    {
        if (headers_sent() || PHP_SAPI === 'cli') {
            return;
        }
        $policy = implode('; ', [
            "default-src 'self' data: blob:",
            "script-src 'nonce-" . $nonce . "' 'strict-dynamic'",
            "style-src 'self' 'unsafe-inline' https: http:",
            "img-src 'self' data: blob: https: http:",
            "font-src 'self' data: https: http:",
            "media-src 'self' data: blob: https: http:",
            "connect-src 'self'",
            "frame-src 'self' https:",
            "object-src 'self'",
            "form-action 'self'",
            "frame-ancestors 'self'",
        ]);
        header('Content-Security-Policy: ' . $policy);
    }

    /**
     * Inject or refresh an accurate hash-based CSP meta tag on a public static HTML page.
     * Uses fast regex scanning on <script> tags (avoids full HTML5 re-parse per render!).
     * Preserves exact http:// vs https:// origin schemes for external scripts.
     */
    public static function applyPublicMetaCsp(string $html): string
    {
        // Strip any prior WYSite CSP meta tag
        $html = preg_replace(
            '/\s*<meta\s+http-equiv=["\']Content-Security-Policy["\'][^>]*data-wysite=["\']csp["\'][^>]*>\s*/i',
            "\n",
            $html
        ) ?? $html;

        $hashes = [];
        $externalOrigins = [];

        if (preg_match_all('/<script\b([^>]*)>(.*?)<\/script>/si', $html, $matches, PREG_SET_ORDER)) {
            foreach ($matches as $m) {
                $attrs = $m[1];
                $body = $m[2];
                if (preg_match('/\bsrc\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s>]+))/i', $attrs, $srcM)) {
                    $src = html_entity_decode($srcM[1] !== '' ? $srcM[1] : ($srcM[2] !== '' ? $srcM[2] : $srcM[3]), ENT_QUOTES | ENT_HTML5, 'UTF-8');
                    $origin = self::extractScriptOrigin($src);
                    if ($origin !== null) {
                        $externalOrigins[$origin] = true;
                    }
                } elseif (trim($body) !== '') {
                    // Only hash executable script types (empty type, text/javascript, application/javascript, module)
                    $isNonJs = false;
                    if (preg_match('/\btype\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s>]+))/i', $attrs, $typeM)) {
                        $type = strtolower(trim($typeM[1] !== '' ? $typeM[1] : ($typeM[2] !== '' ? $typeM[2] : $typeM[3])));
                        if ($type !== '' && !in_array($type, ['text/javascript', 'application/javascript', 'module', 'application/ecmascript', 'text/ecmascript'], true)) {
                            $isNonJs = true;
                        }
                    }
                    if (!$isNonJs) {
                        $hashes["'sha256-" . base64_encode(hash('sha256', $body, true)) . "'"] = true;
                    }
                }
            }
        }

        $scriptParts = ["'self'"];
        foreach (array_keys($hashes) as $h) {
            $scriptParts[] = $h;
        }
        foreach (array_keys($externalOrigins) as $o) {
            $scriptParts[] = $o;
        }

        $policy = implode('; ', [
            "script-src " . implode(' ', $scriptParts),
            "object-src 'none'",
            "base-uri 'self'",
        ]);

        $meta = '<meta http-equiv="Content-Security-Policy" content="' . htmlspecialchars($policy, ENT_QUOTES, 'UTF-8') . '" data-wysite="csp">';

        if (preg_match('/<head\b[^>]*>/i', $html, $headM, PREG_OFFSET_CAPTURE)) {
            $pos = $headM[0][1] + strlen($headM[0][0]);
            // Place right after charset if present, else right after <head>
            $afterHead = substr($html, $pos, 300);
            if (preg_match('/^\s*<meta\s+charset=[^>]+>/i', $afterHead, $csM)) {
                $pos += strlen($csM[0]);
            }
            return substr($html, 0, $pos) . "\n  " . $meta . substr($html, $pos);
        }

        return $meta . "\n" . $html;
    }

    private static function extractScriptOrigin(string $src): ?string
    {
        $src = trim($src);
        if (str_starts_with($src, '//')) {
            $src = 'https:' . $src;
        }
        $parts = parse_url($src);
        if (!is_array($parts) || empty($parts['scheme']) || empty($parts['host'])) {
            return null;
        }
        $scheme = strtolower($parts['scheme']);
        if ($scheme !== 'http' && $scheme !== 'https') {
            return null;
        }
        $host = strtolower($parts['host']);
        $port = isset($parts['port']) ? ':' . (int) $parts['port'] : '';
        return $scheme . '://' . $host . $port;
    }
}
