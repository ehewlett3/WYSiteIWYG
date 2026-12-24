<?php
declare(strict_types=1);

namespace WYSite\Security;

use RuntimeException;
use WYSite\Content\MemberAreas;
use WYSite\Import\HttpClient;

/**
 * Who may edit member-area pages (PA-2, PA-3), decided by the membership provider over a small HTTP contract:
 *
 * - `GET <me_url>` with the user's provider cookie: `{signed_in, user: {link_id, given_name, family_name, email}}`.
 * - `GET <can_url>?permission=<p>&resource=<url>` with the same cookie: `{allowed: bool}`.
 *
 * Calls go only to the configured URLs, through the SSRF guard (HttpClient pins public addresses), with a short
 * timeout and no redirects. Only the provider's cookie from the current request is forwarded; its value is never
 * stored or logged. Answers are kept for this request only. Being a WYSite admin does not by itself grant editing.
 */
final class AreaAccess
{
    /** @var array{reachable: bool, signed_in: bool, user: array<string, string>|null}|null */
    private ?array $me = null;
    /** @var array<string, bool|null> */
    private array $can = [];

    /**
     * @param \Closure(): ?string $rawCookieHeader the current request's Cookie header (null outside a request)
     */
    public function __construct(
        private readonly MemberAreas $areas,
        private readonly HttpClient $http,
        private readonly Auth $auth,
        private readonly \Closure $rawCookieHeader,
    ) {}

    public function configured(): bool
    {
        return $this->areas->provider() !== null;
    }

    /** The provider cookie's value from the current request, if well formed. */
    public function providerCookie(): ?string
    {
        $p = $this->areas->provider();
        $header = ($this->rawCookieHeader)();
        if ($p === null || !is_string($header) || $header === '') {
            return null;
        }
        foreach (explode(';', $header) as $pair) {
            [$name, $value] = array_pad(explode('=', trim($pair), 2), 2, '');
            if ($name === $p['cookie_name']) {
                $value = trim($value, " \t\"");
                return preg_match('/^[A-Za-z0-9!#$%&\'()*+\-.\/:<=>?@\[\]^_`{|}~]{1,4096}$/', $value) ? $value : null;
            }
        }
        return null;
    }

    /**
     * Who the provider says is signed in, for this request.
     *
     * @return array{reachable: bool, signed_in: bool, user: array<string, string>|null}
     */
    public function me(): array
    {
        if ($this->me !== null) {
            return $this->me;
        }
        $p = $this->areas->provider();
        $cookie = $this->providerCookie();
        if ($p === null) {
            return $this->me = ['reachable' => false, 'signed_in' => false, 'user' => null];
        }
        if ($cookie === null) {
            return $this->me = ['reachable' => true, 'signed_in' => false, 'user' => null];
        }
        $data = $this->call($p['me_url'], $cookie, $p['timeout_s']);
        if ($data === null) {
            return $this->me = ['reachable' => false, 'signed_in' => false, 'user' => null];
        }
        $u = is_array($data['user'] ?? null) ? $data['user'] : [];
        $linkId = (string) ($u['link_id'] ?? '');
        if (empty($data['signed_in']) || $linkId === '') {
            return $this->me = ['reachable' => true, 'signed_in' => false, 'user' => null];
        }
        return $this->me = ['reachable' => true, 'signed_in' => true, 'user' => [
            'link_id' => $linkId,
            'name' => trim((string) ($u['given_name'] ?? '') . ' ' . (string) ($u['family_name'] ?? '')),
            'email' => (string) ($u['email'] ?? ''),
            'status' => (string) ($u['status'] ?? ''),
        ]];
    }

    /** Whether the provider allows $permission on $resource for the signed-in user; null if it can't be asked. */
    public function can(string $permission, string $resource): ?bool
    {
        $k = $permission . "\n" . $resource;
        if (array_key_exists($k, $this->can)) {
            return $this->can[$k];
        }
        $p = $this->areas->provider();
        $cookie = $this->providerCookie();
        if ($p === null || $cookie === null) {
            return $this->can[$k] = null;
        }
        $sep = str_contains($p['can_url'], '?') ? '&' : '?';
        $data = $this->call($p['can_url'] . $sep . http_build_query(['permission' => $permission, 'resource' => $resource]), $cookie, $p['timeout_s']);
        return $this->can[$k] = $data === null || !array_key_exists('allowed', $data) ? null : ($data['allowed'] === true);
    }

    /**
     * May this WYSite user edit this area page now? Re-checked on every save.
     *
     * @param array<string, mixed>|null $user
     * @return array{ok: bool, code: string, reason: string, signed_in: bool}
     */
    public function editCheck(?array $user, string $key): array
    {
        $deny = static fn(string $code, string $reason, bool $signedIn = false): array => ['ok' => false, 'code' => $code, 'reason' => $reason, 'signed_in' => $signedIn];
        if ($user === null || ($user['username'] ?? '') === '') {
            return $deny('signed-out', 'Sign in to WYSite to edit this page.');
        }
        if (!$this->configured()) {
            return $deny('no-provider', 'No membership provider is configured, so member-area pages are read-only.');
        }
        try {
            [$area] = $this->areas->parseKey($key);
        } catch (\InvalidArgumentException $e) {
            return $deny('no-area', $e->getMessage());
        }
        $link = $this->auth->providerLink((string) $user['username']);
        if ($link === null) {
            return $deny('not-linked', 'Link your portal account (Settings → Account) to edit member-area pages.');
        }
        $me = $this->me();
        if (!$me['reachable']) {
            return $deny('unreachable', "The portal isn't answering; try again shortly.");
        }
        if (!$me['signed_in']) {
            return $deny('provider-signed-out', 'Sign in to the portal (in this browser) to edit member-area pages.');
        }
        if ($me['user']['link_id'] !== $link['link_id']) {
            return $deny('other-account', "You're signed in to the portal as someone else.", true);
        }
        $allowed = $this->can($area['edit_permission'], $this->areas->urlFor($key));
        if ($allowed === null) {
            return $deny('unreachable', "The portal isn't answering; try again shortly.", true);
        }
        if (!$allowed) {
            return $deny('not-allowed', "Your portal account can't edit this area.", true);
        }
        return ['ok' => true, 'code' => 'ok', 'reason' => '', 'signed_in' => true];
    }

    /** @param array<string, mixed>|null $user */
    public function assertCanEdit(?array $user, string $key): void
    {
        $check = $this->editCheck($user, $key);
        if (!$check['ok']) {
            throw new RuntimeException('READ-ONLY: ' . $check['reason']);
        }
    }

    /**
     * Opening a page in WYSite needs the same yes as saving it: people who may only read an area read it at its own
     * address, where the provider checks them.
     *
     * @param array<string, mixed>|null $user
     */
    public function assertCanOpen(?array $user, string $key): void
    {
        $check = $this->editCheck($user, $key);
        if (!$check['ok']) {
            throw new RuntimeException($check['reason']);
        }
    }

    /**
     * Link the provider account signed in on this request to a WYSite user.
     *
     * @return array{link_id: string, name: string, email: string}
     */
    public function link(string $username): array
    {
        if (!$this->configured()) {
            throw new RuntimeException('No membership provider is configured.');
        }
        $me = $this->me();
        if (!$me['reachable']) {
            throw new RuntimeException("The portal isn't answering; try again shortly.");
        }
        if (!$me['signed_in'] || $me['user'] === null) {
            throw new RuntimeException('Sign in to the portal in this browser first, then link your account.');
        }
        $link = ['link_id' => $me['user']['link_id'], 'name' => $me['user']['name'], 'email' => $me['user']['email']];
        $this->auth->setProviderLink($username, $link);
        return $link;
    }

    public function unlink(string $username): void
    {
        $this->auth->setProviderLink($username, null);
    }

    /** @return array<string, mixed>|null the decoded JSON object, or null when unreachable or malformed */
    private function call(string $url, string $cookie, int $timeout): ?array
    {
        $p = $this->areas->provider();
        $res = $this->http->request($url, [
            'timeout' => $timeout,
            'max_bytes' => 65536,
            'follow_redirects' => false,
            'headers' => ['Accept' => 'application/json', 'Cookie' => ($p['cookie_name'] ?? '') . '=' . $cookie],
        ]);
        if (!$res['ok'] || (int) $res['status'] !== 200) {
            return null;
        }
        $data = json_decode((string) $res['body'], true);
        return is_array($data) ? $data : null;
    }
}
