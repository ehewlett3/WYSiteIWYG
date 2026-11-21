<?php
declare(strict_types=1);

namespace WYSiteIWYG;

use InvalidArgumentException;
use LogicException;
use RuntimeException;
use Throwable;

/**
 * PLG-0: the dashboard's route table. Every `?action=` is a route:
 *
 *   'handler'       callable(array $ctx): void   (required)
 *   'methods'       ['GET'] | ['POST'] | ['GET', 'POST']   default ['GET']; GET also allows HEAD
 *   'auth'          'none' | 'user' | 'admin'               default 'user'
 *   'csrf'          bool, checked on POST                   default true when POST is allowed
 *   'response'      'html' | 'json' | 'ndjson'              default 'html'
 *   'csrfFrom'      'post' ($_POST) | 'data' (request_data()) default 'data' for json, else 'post'
 *   'csrfField'     token field name                        default 'csrfToken' for 'data', else 'csrf_token'
 *   'rejectMessage' error for a failed CSRF/method check on html/ndjson routes
 *                   (json routes answer 419 "Invalid CSRF token.")
 *   'audit'         bool: log successful POSTs (SEC-7c)     default true
 *   'adminDenied'   'error' (throw) | 'redirect' (to the dashboard) default 'error'
 *
 * The router enforces the cross-site check, method, auth and CSRF before the
 * handler runs, so handlers never re-implement them. Plugins (PLG-1) add their
 * routes with add(); an action name can only be registered once.
 */
final class Router
{
    public const AUTH = ['none', 'user', 'admin'];
    public const RESPONSES = ['html', 'json', 'ndjson'];
    public const DEFAULT_REJECT = 'The request was rejected.';

    /** @var array<string, array<string, mixed>> */
    private array $routes = [];

    /** @var array<string, callable> */
    private array $hooks;

    /**
     * @param array<string, callable> $hooks
     *   login(array $ctx): array            returns the signed-in user or redirects to the login page
     *   adminDenied(array $route, array $ctx): never
     *   audit(array $ctx, string $action): void   registers the SEC-7c audit record
     *   notFound(string $action, array $ctx): void
     *   error(Throwable $error, string $action, array $ctx): void   HTML error page / redirect
     */
    public function __construct(array $hooks = [])
    {
        $this->hooks = $hooks + [
            'login' => static fn(array $ctx): array => throw new RuntimeException('Please sign in to edit the site.'),
            'adminDenied' => static fn(array $route, array $ctx): never => throw new RuntimeException('Administrator access is required for that action.'),
            'audit' => static function (array $ctx, string $action): void {
            },
            'notFound' => static function (string $action, array $ctx): void {
                http_response_code(404);
                echo 'Unknown action.';
            },
            'error' => static function (Throwable $error, string $action, array $ctx): void {
                echo $error->getMessage();
            },
        ];
    }

    /** Register one route. Throws when the action is taken or the route is malformed. */
    public function add(string $action, array $route, string $source = 'core'): void
    {
        if (isset($this->routes[$action])) {
            throw new LogicException('The action "' . $action . '" is already registered by ' . $this->routes[$action]['source'] . '.');
        }
        $this->routes[$action] = self::normalize($action, $route) + ['source' => $source];
    }

    /** @param array<string, array<string, mixed>> $routes */
    public function addRoutes(array $routes, string $source = 'core'): void
    {
        foreach ($routes as $action => $route) {
            $this->add((string) $action, $route, $source);
        }
    }

    public function has(string $action): bool
    {
        return isset($this->routes[$action]);
    }

    /** @return array<string, mixed>|null */
    public function route(string $action): ?array
    {
        return $this->routes[$action] ?? null;
    }

    /** @return array<string, array<string, mixed>> */
    public function routes(): array
    {
        return $this->routes;
    }

    /** @return array<string, mixed> */
    public static function normalize(string $action, array $route): array
    {
        if (preg_match('/^[a-z0-9][a-z0-9-]{0,63}$/', $action) !== 1) {
            throw new InvalidArgumentException('Invalid action name "' . $action . '".');
        }
        if (!isset($route['handler']) || !is_callable($route['handler'])) {
            throw new InvalidArgumentException('The route "' . $action . '" needs a callable handler.');
        }

        $methods = array_values(array_unique(array_map(static fn($m): string => strtoupper((string) $m), (array) ($route['methods'] ?? ['GET']))));
        if ($methods === [] || array_diff($methods, ['GET', 'POST']) !== []) {
            throw new InvalidArgumentException('The route "' . $action . '" may only allow GET and POST.');
        }
        $auth = (string) ($route['auth'] ?? 'user');
        if (!in_array($auth, self::AUTH, true)) {
            throw new InvalidArgumentException('The route "' . $action . '" has an unknown auth level "' . $auth . '".');
        }
        $response = (string) ($route['response'] ?? 'html');
        if (!in_array($response, self::RESPONSES, true)) {
            throw new InvalidArgumentException('The route "' . $action . '" has an unknown response type "' . $response . '".');
        }
        $csrfFrom = (string) ($route['csrfFrom'] ?? ($response === 'json' ? 'data' : 'post'));
        if (!in_array($csrfFrom, ['post', 'data'], true)) {
            throw new InvalidArgumentException('The route "' . $action . '" has an unknown csrfFrom "' . $csrfFrom . '".');
        }
        $adminDenied = (string) ($route['adminDenied'] ?? 'error');
        if (!in_array($adminDenied, ['error', 'redirect'], true)) {
            throw new InvalidArgumentException('The route "' . $action . '" has an unknown adminDenied "' . $adminDenied . '".');
        }

        return [
            'handler' => $route['handler'],
            'methods' => $methods,
            'auth' => $auth,
            'csrf' => (bool) ($route['csrf'] ?? in_array('POST', $methods, true)),
            'response' => $response,
            'csrfFrom' => $csrfFrom,
            'csrfField' => (string) ($route['csrfField'] ?? ($csrfFrom === 'data' ? 'csrfToken' : 'csrf_token')),
            'rejectMessage' => (string) ($route['rejectMessage'] ?? self::DEFAULT_REJECT),
            'audit' => (bool) ($route['audit'] ?? true),
            'adminDenied' => $adminDenied,
        ];
    }

    /**
     * Defense in depth on top of CSRF tokens and SameSite cookies: browsers label
     * requests from other sites, and no legitimate editor request comes from one.
     */
    public function rejectCrossSite(): void
    {
        if (is_post() && strtolower((string) ($_SERVER['HTTP_SEC_FETCH_SITE'] ?? '')) === 'cross-site') {
            http_response_code(403);
            header('Content-Type: text/plain; charset=utf-8');
            echo 'Cross-site requests are not accepted.';
            exit;
        }
    }

    /**
     * Dispatch with the dashboard's error handling: NDJSON and JSON clients get
     * the message in their format, everyone else the HTML error hook.
     */
    public function run(string $action, array $ctx): void
    {
        try {
            $this->dispatch($action, $ctx);
        } catch (Throwable $error) {
            $GLOBALS['WYSITE_ACTION_FAILED'] = true;
            $accept = (string) ($_SERVER['HTTP_ACCEPT'] ?? '');
            if ($accept !== '' && str_contains($accept, 'application/x-ndjson')) {
                header('Content-Type: application/x-ndjson; charset=utf-8');
                echo json_encode(['type' => 'fatal', 'message' => $error->getMessage()], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";
                return;
            }

            if ($accept !== '' && str_contains($accept, 'application/json')) {
                json_response(['ok' => false, 'message' => $error->getMessage()], 400);
            }

            ($this->hooks['error'])($error, $action, $ctx);
        }
    }

    /** Enforce the route's rules, then call its handler. Unknown actions go to the notFound hook. */
    public function dispatch(string $action, array $ctx): void
    {
        $this->rejectCrossSite();
        $ctx['action'] = $action;
        $route = $this->routes[$action] ?? null;

        // Unknown actions also need a signed-in user, so they reveal nothing to visitors.
        if ($route === null || $route['auth'] !== 'none') {
            $ctx['user'] = ($this->hooks['login'])($ctx);
            if (is_post() && ($route === null || $route['audit'])) {
                ($this->hooks['audit'])($ctx, $action);
            }
        }

        if ($route === null) {
            ($this->hooks['notFound'])($action, $ctx);
            return;
        }

        if ($route['auth'] === 'admin' && empty($ctx['user']['is_admin'])) {
            ($this->hooks['adminDenied'])($route, $ctx);
            throw new RuntimeException('Administrator access is required for that action.');
        }

        $method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
        $allowed = in_array('GET', $route['methods'], true) ? [...$route['methods'], 'HEAD'] : $route['methods'];
        if (!in_array($method, $allowed, true)) {
            if ($route['csrf']) {
                $this->reject($route);
            }
            throw new RuntimeException('This page does not accept ' . $method . ' requests.');
        }

        if ($route['csrf'] && $method === 'POST' && !Csrf::validate(self::submittedToken($route))) {
            $this->reject($route);
        }

        ($route['handler'])($ctx);
    }

    private static function submittedToken(array $route): mixed
    {
        $source = $route['csrfFrom'] === 'data' ? request_data() : $_POST;

        return $source[$route['csrfField']] ?? null;
    }

    private function reject(array $route): never
    {
        if ($route['response'] === 'json') {
            json_response(['ok' => false, 'message' => 'Invalid CSRF token.'], 419);
        }

        throw new RuntimeException($route['rejectMessage']);
    }
}
