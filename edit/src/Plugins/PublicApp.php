<?php
declare(strict_types=1);

namespace WYSiteIWYG\Plugins;

use Throwable;

/**
 * PLG-3: dispatch one public request (edit/public.php, reached through a mount
 * stub) to the plugin that owns the mount, and dress the response with the
 * security headers, a strict CSP and noindex.
 */
final class PublicApp
{
    public const CSP = "default-src 'self'; script-src 'self'; style-src 'self' 'unsafe-inline' https:; img-src 'self' data: https:; "
        . "font-src 'self' data: https:; connect-src 'self'; media-src 'self' https:; frame-src 'self' https:; "
        . "object-src 'none'; base-uri 'self'; form-action 'self'; frame-ancestors 'self'";

    public static function handle(PluginManager $plugins, string $mount, Request $request): Response
    {
        $route = preg_match(Registrar::NAME_PATTERN, $mount) === 1 ? $plugins->publicRoute($mount) : null;
        if ($route === null) {
            return self::dress(Response::notFound('This page is not available.'), false);
        }
        $ctx = new PublicContext($plugins, $route['plugin'], $mount, $request, $route['index']);

        if ($request->isPost()) {
            if (strtolower((string) $request->header('Sec-Fetch-Site')) === 'cross-site') {
                return self::dress(Response::text('Cross-site requests are not accepted.', 403), $route['index']);
            }
            if ($route['csrf'] && !$ctx->validCsrf()) {
                return self::dress($ctx->applyCookies(Response::text('The form expired or was sent from another site. Go back, reload the page and try again.', 403)), $route['index']);
            }
        } elseif (!in_array($request->method(), ['GET', 'HEAD'], true)) {
            return self::dress(Response::text('Method not allowed.', 405)->withHeader('Allow', 'GET, HEAD, POST'), $route['index']);
        }

        try {
            $response = ($route['handler'])($request, $ctx);
            if (!$response instanceof Response) {
                $response = is_string($response) ? Response::html($response) : Response::text('The plugin returned no response.', 500);
            }
        } catch (PublicHalt $halt) {
            $response = $halt->response;
        } catch (Throwable $error) {
            error_log('WYSiteIWYG: public route /' . $mount . '/ (' . $route['plugin'] . ') failed: ' . $error->getMessage());
            $response = Response::text('Something went wrong. Please try again later.', 500);
        }

        return self::dress($ctx->applyCookies($response), $route['index']);
    }

    private static function dress(Response $response, bool $indexable): Response
    {
        $response->withHeader('X-Content-Type-Options', 'nosniff')
            ->withHeader('X-Frame-Options', 'SAMEORIGIN')
            ->withHeader('Referrer-Policy', 'strict-origin-when-cross-origin')
            ->withHeader('Permissions-Policy', 'camera=(), microphone=(), geolocation=()');
        if ($response->header('Content-Security-Policy') === null) {
            $response->withHeader('Content-Security-Policy', self::CSP);
        }
        if (!$indexable) {
            $response->withHeader('X-Robots-Tag', 'noindex, nofollow');
        }
        if ($response->header('Cache-Control') === null) {
            $response->withHeader('Cache-Control', 'private, no-store');
        }

        return $response;
    }
}
