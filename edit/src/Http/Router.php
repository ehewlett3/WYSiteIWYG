<?php
declare(strict_types=1);

namespace WYSite\Http;

use WYSite\Security\Auth;
use WYSite\Security\Csrf;
use WYSite\Security\CspBuilder;

/**
 * Declarative route table enforcing HTTP method, Sec-Fetch-Site cross-site rejection,
 * authentication (none | user | admin), and CSRF before any handler ever executes.
 */
final class Router
{
    /**
     * @var array<string, array{
     *   handler: callable(Request, ?array): Response,
     *   methods: list<string>,
     *   auth: 'none'|'user'|'admin',
     *   csrf: bool,
     *   response: 'html'|'json'|'raw',
     *   csp: 'dashboard'|'preview'|'none',
     *   session: 'none'|'lazy'|'required',
     *   two_step_setup: bool,
     *   csrf_exempt_reason?: string
     * }>
     */
    private array $routes = [];

    /** @param array<string, mixed> $opts */
    public function add(string $action, callable $handler, array $opts = []): void
    {
        $methods = array_values(array_map('strtoupper', (array) ($opts['methods'] ?? ['GET'])));
        $hasPost = in_array('POST', $methods, true);
        $auth = (string) ($opts['auth'] ?? 'user');
        $response = (string) ($opts['response'] ?? 'html');

        $this->routes[$action] = [
            'handler' => $handler,
            'methods' => $methods,
            'auth' => in_array($auth, ['none', 'user', 'admin'], true) ? $auth : 'user',
            'csrf' => array_key_exists('csrf', $opts) ? (bool) $opts['csrf'] : $hasPost,
            'response' => in_array($response, ['html', 'json', 'raw'], true) ? $response : 'html',
            'csp' => (string) ($opts['csp'] ?? ($response === 'html' ? 'dashboard' : 'none')),
            'session' => (string) ($opts['session'] ?? ($auth === 'none' ? 'lazy' : 'required')),
            // Open to an administrator who must still set up a second step (require_two_step_for_admins).
            'two_step_setup' => (bool) ($opts['two_step_setup'] ?? false),
            'csrf_exempt_reason' => (string) ($opts['csrf_exempt_reason'] ?? ''),
        ];
    }

    /** @return array<string, array<string, mixed>> */
    public function routes(): array
    {
        return $this->routes;
    }

    public function dispatch(Request $request, Auth $auth, string $appUrl): Response
    {
        CspBuilder::sendSecurityHeaders();

        $action = $request->action();
        $installed = $auth->hasUsers();

        // First-run redirect if no users exist yet
        if (!$installed && !in_array($action, ['install', 'install-submit', 'session-status'], true)) {
            if ($request->expectsJson()) {
                return Response::json(['ok' => false, 'error' => 'WYSite setup is not complete.'], 503);
            }
            return Response::redirect($appUrl . '/index.php?action=install');
        }

        $route = $this->routes[$action] ?? null;

        // Unknown route: require login first (avoid leaking route existence)
        if ($route === null) {
            $auth->startSession(false);
            $user = $auth->currentUser();
            if ($user === null) {
                if ($request->expectsJson()) {
                    return Response::json(['ok' => false, 'error' => 'Authentication required.'], 401);
                }
                return Response::redirect($appUrl . '/index.php?action=login');
            }
            if ($request->expectsJson()) {
                return Response::json(['ok' => false, 'error' => 'Unknown action: ' . $action], 404);
            }
            CspBuilder::sendDashboardCsp();
            return Response::html('<!doctype html><meta charset="utf-8"><title>Not found</title><p>Unknown action.</p>', 404);
        }

        // Session lifecycle (lazy for session-status so anonymous visitors never get a session cookie!)
        if ($route['session'] === 'required') {
            $auth->startSession(true);
        } elseif ($route['session'] === 'lazy') {
            $auth->startSession(false);
        }

        $user = $auth->currentUser();
        if ($user === null && $route['auth'] === 'none' && $route['session'] === 'required') {
            $auth->startSession(true); // an ended session was just destroyed: the sign-in form needs a new one for its token
        }
        $wantsJson = $route['response'] === 'json' || $request->expectsJson();

        // Method check
        if (!in_array($request->method(), $route['methods'], true)) {
            $allow = implode(', ', $route['methods']);
            if ($wantsJson) {
                return Response::json(['ok' => false, 'error' => 'Method not allowed.'], 405, ['Allow' => $allow]);
            }
            return Response::html('Method Not Allowed', 405, ['Allow' => $allow]);
        }

        // Reject cross-site POSTs via Fetch Metadata header
        if ($request->isPost()) {
            $fetchSite = strtolower(trim((string) ($request->header('Sec-Fetch-Site') ?? '')));
            if ($fetchSite === 'cross-site') {
                if ($wantsJson) {
                    return Response::json(['ok' => false, 'error' => 'Cross-site request rejected.'], 403);
                }
                return Response::html('Forbidden: cross-site request rejected.', 403);
            }
        }

        // Auth enforcement
        if ($route['auth'] === 'user' || $route['auth'] === 'admin') {
            if ($user === null) {
                if ($wantsJson) {
                    return Response::json(['ok' => false, 'error' => 'Authentication required.'], 401);
                }
                return Response::redirect($appUrl . '/index.php?action=login');
            }
            if ($route['auth'] === 'admin' && !$user['is_admin']) {
                if ($wantsJson) {
                    return Response::json(['ok' => false, 'error' => 'Administrator privileges required.'], 403);
                }
                Flash::error('Administrator privileges are required for that action.');
                return Response::redirect($appUrl . '/index.php?action=pages');
            }
            $setup = $route['two_step_setup'] || ($action === 'settings' && $request->queryString('tab') === 'account');
            if (!$setup && $auth->mustSetUpTwoStep($user)) {
                if ($wantsJson) {
                    return Response::json(['ok' => false, 'error' => 'Set up a second sign-in step under My Account first.'], 403);
                }
                Flash::info('This site asks administrators for a second step after the password: a passkey or an authenticator app. Set one up here to continue.');
                return Response::redirect($appUrl . '/index.php?action=settings&tab=account');
            }
        }

        // CSRF enforcement on POST
        if ($request->isPost() && $route['csrf']) {
            $submitted = Csrf::extractFromRequest($request);
            if (!Csrf::validate($submitted)) {
                if ($wantsJson) {
                    return Response::json(['ok' => false, 'error' => 'Invalid or expired security token. Please reload and try again.'], 403);
                }
                Flash::error('Your session token expired. Please try again.');
                return Response::redirect($appUrl . '/index.php?action=' . ($user ? 'pages' : 'login'));
            }
        }

        if ($route['csp'] === 'dashboard') {
            CspBuilder::sendDashboardCsp();
        }

        return ($route['handler'])($request, $user);
    }
}
