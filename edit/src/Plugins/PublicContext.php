<?php
declare(strict_types=1);

namespace WYSiteIWYG\Plugins;

use RuntimeException;
use WYSiteIWYG\Filesystem;
use function WYSiteIWYG\h;

/**
 * PLG-3: what a public route handler gets besides the Request: themed pages
 * (page() renders inside the active theme's page template, so plugin pages
 * look like the site), the member session (from the PublicSessionProvider the
 * Members plugin registers), CSRF for public forms, and response shortcuts.
 *
 * CSRF: with a provider, its csrfToken(); without one (or when it returns ''),
 * a signed double-submit cookie (wysite_pcsrf = token.hmac). Forms post the
 * token as "_csrf" (or the X-CSRF-Token header).
 */
final class PublicContext
{
    public const CSRF_FIELD = '_csrf';
    public const CSRF_COOKIE = 'wysite_pcsrf';

    /** @var array<int, array{0:string, 1:string, 2:array}> cookies to set on the response */
    private array $pendingCookies = [];
    private ?string $fallbackToken = null;

    public function __construct(
        private PluginManager $manager,
        private string $pluginId,
        private string $mount,
        private Request $request,
        private bool $indexable = false,
    ) {
    }

    public function plugin(): PluginContext
    {
        return $this->manager->context($this->pluginId);
    }

    public function request(): Request
    {
        return $this->request;
    }

    public function mount(): string
    {
        return $this->mount;
    }

    public function siteBaseUrl(): string
    {
        $base = (string) $this->manager->app('siteBaseUrl', '/');

        return rtrim($base, '/') . '/';
    }

    /** Absolute-path URL below this mount: url('login') -> /members/login */
    public function url(string $path = '', array $query = []): string
    {
        $url = $this->siteBaseUrl() . $this->mount . '/' . ltrim($path, '/');

        return $url . ($query !== [] ? '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986) : '');
    }

    /**
     * $html inside the active theme's page template (site header, menu, footer,
     * site CSS). opts: status (int), description (string).
     */
    public function page(string $title, string $html, array $opts = []): Response
    {
        $generator = $this->manager->app('generator');
        if ($generator === null) {
            throw new RuntimeException('The site generator is not available.');
        }
        $path = $this->mount . '/' . trim($this->request->path(), '/');
        $path = trim($path, '/') . '/index.html';
        $document = $generator->renderVirtualPage($path, $title, $html, ['excerpt' => (string) ($opts['description'] ?? '')]);
        // Served from a dynamic URL: resolve relative URLs against the site base, and
        // let the response's CSP header (no inline script) govern instead of the meta.
        $document = (string) preg_replace('#<meta\s+http-equiv=["\']Content-Security-Policy["\'][^>]*>\s*#i', '', $document);
        $document = (string) preg_replace('#<base\b[^>]*>#i', '<base href="' . h($this->siteBaseUrl()) . '">', $document, 1);
        if (!$this->indexable && stripos($document, 'name="robots"') === false) {
            $document = (string) preg_replace('#</head\s*>#i', '<meta name="robots" content="noindex, nofollow">' . "\n" . '$0', $document, 1);
        }

        return Response::html($document, (int) ($opts['status'] ?? 200));
    }

    public function member(): ?object
    {
        return $this->manager->publicSessionProvider()?->current();
    }

    /**
     * The signed-in member, or stop: HTML requests go to the members login with a
     * return URL, others get 401/403. With $groups, the member must be in one.
     */
    public function requireMember(array $groups = []): object
    {
        $member = $this->member();
        $members = $this->manager->service('members');
        if ($member === null) {
            $return = (string) ($this->request->server('REQUEST_URI') ?? $this->url(ltrim($this->request->path(), '/')));
            if (!$this->request->wantsJson() && $members !== null && method_exists($members, 'loginUrl')) {
                throw new PublicHalt(Response::redirect((string) $members->loginUrl($return)));
            }
            throw new PublicHalt(Response::text('Please sign in.', 401));
        }
        if ($groups !== []) {
            $allowed = false;
            foreach ($groups as $group) {
                if ($members !== null && method_exists($members, 'inGroup') && $members->inGroup($member, (string) $group)) {
                    $allowed = true;
                    break;
                }
            }
            if (!$allowed) {
                throw new PublicHalt(Response::text('You do not have access to this page.', 403));
            }
        }

        return $member;
    }

    public function csrfToken(): string
    {
        $token = $this->manager->publicSessionProvider()?->csrfToken() ?? '';

        return $token !== '' ? $token : $this->fallbackToken();
    }

    public function csrfField(): string
    {
        return '<input type="hidden" name="' . self::CSRF_FIELD . '" value="' . h($this->csrfToken()) . '">';
    }

    /** True when the request carries the CSRF token for this visitor. */
    public function validCsrf(): bool
    {
        $submitted = $this->request->post(self::CSRF_FIELD) ?? $this->request->header('X-CSRF-Token');
        if (!is_string($submitted) || $submitted === '') {
            return false;
        }
        $providerToken = $this->manager->publicSessionProvider()?->csrfToken() ?? '';
        if ($providerToken !== '' && hash_equals($providerToken, $submitted)) {
            return true;
        }
        $cookieToken = $this->cookieToken();

        return $cookieToken !== null && hash_equals($cookieToken, $submitted);
    }

    public function redirect(string $url, int $status = 303): Response
    {
        return Response::redirect($url, $status);
    }

    public function json(mixed $data, int $status = 200): Response
    {
        return Response::json($data, $status);
    }

    public function notFound(string $message = 'Not found.'): Response
    {
        return Response::notFound($message);
    }

    /** Set a cookie on whatever response this request ends with. */
    public function setCookie(string $name, string $value, array $options = []): void
    {
        $this->pendingCookies[] = [$name, $value, $options + $this->cookieDefaults()];
    }

    /** @return array{path:string, secure:bool, httponly:bool, samesite:string} */
    public function cookieDefaults(): array
    {
        return ['path' => $this->siteBaseUrl(), 'secure' => $this->request->isHttps(), 'httponly' => true, 'samesite' => 'Lax'];
    }

    /** @internal PublicApp adds pending cookies to the response. */
    public function applyCookies(Response $response): Response
    {
        foreach ($this->pendingCookies as [$name, $value, $options]) {
            $response->withCookie($name, $value, $options);
        }
        $this->pendingCookies = [];

        return $response;
    }

    private function fallbackToken(): string
    {
        if ($this->fallbackToken !== null) {
            return $this->fallbackToken;
        }
        $token = $this->cookieToken();
        if ($token === null) {
            $token = bin2hex(random_bytes(32));
            $this->setCookie(self::CSRF_COOKIE, $token . '.' . $this->sign($token));
        }

        return $this->fallbackToken = $token;
    }

    /** The token in a correctly signed double-submit cookie, if any. */
    private function cookieToken(): ?string
    {
        $cookie = (string) ($this->request->cookie(self::CSRF_COOKIE) ?? '');
        $cookie = rawurldecode($cookie);
        if (preg_match('/^([0-9a-f]{64})\.([0-9a-f]{64})$/', $cookie, $m) !== 1) {
            return null;
        }

        return hash_equals($this->sign($m[1]), $m[2]) ? $m[1] : null;
    }

    private function sign(string $token): string
    {
        return hash_hmac('sha256', 'public-csrf|' . $token, $this->secret());
    }

    private function secret(): string
    {
        static $secrets = [];
        $file = $this->manager->storageDir() . '/public-secret.local.php';
        if (isset($secrets[$file])) {
            return $secrets[$file];
        }
        $secret = is_file($file) ? require $file : '';
        if (!is_string($secret) || strlen($secret) < 32) {
            $secret = bin2hex(random_bytes(32));
            Filesystem::ensureDirectory(dirname($file));
            Filesystem::atomicWrite($file, "<?php\nreturn " . var_export($secret, true) . ";\n");
        }

        return $secrets[$file] = $secret;
    }
}
