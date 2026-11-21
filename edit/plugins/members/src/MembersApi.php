<?php
declare(strict_types=1);

namespace WYSiteIWYG\PluginMembers;

defined('WYSITE_APP') || exit;

/**
 * The Members API: the `members` service other plugins get from
 * PluginContext::service('members'), and what the include facade returns to a
 * separate PHP app. It reads the member cookie itself ($_COOKIE).
 */
final class MembersApi
{
    private ?string $memoToken = null;
    private ?array $memo = null;

    public function __construct(private Accounts $accounts, private Sessions $sessions, private Runtime $runtime)
    {
    }

    public function accounts(): Accounts
    {
        return $this->accounts;
    }

    public function sessions(): Sessions
    {
        return $this->sessions;
    }

    public function runtime(): Runtime
    {
        return $this->runtime;
    }

    /** The signed-in member of this request, or null. */
    public function current(): ?Member
    {
        return $this->resolve()['member'] ?? null;
    }

    /** The CSRF token of the current member session ('' when signed out). */
    public function csrfToken(): string
    {
        return (string) ($this->resolve()['csrf'] ?? '');
    }

    /** The raw cookie token of the current session, if it is live. */
    public function currentToken(): ?string
    {
        return $this->resolve() === null ? null : $this->memoToken;
    }

    /** True when the last lookup slid the expiry, so the cookie should be re-sent. */
    public function refreshed(): bool
    {
        return $this->sessions->wasRefreshed() && $this->memo !== null;
    }

    /** Forget the per-request lookup (after login, logout, password change). */
    public function forget(): void
    {
        $this->memoToken = null;
        $this->memo = null;
    }

    /**
     * Stop unless a member is signed in (and in one of $groups when given):
     * signed-out visitors are sent to the sign-in page with a return URL, members
     * outside the groups get a 403.
     */
    public function require(array $groups = []): Member
    {
        $member = $this->current();
        if ($member === null) {
            header('Location: ' . $this->loginUrl((string) ($_SERVER['REQUEST_URI'] ?? '')), true, 303);
            exit;
        }
        if ($groups !== []) {
            foreach ($groups as $group) {
                if ($this->inGroup($member, (string) $group)) {
                    return $member;
                }
            }
            http_response_code(403);
            header('Content-Type: text/plain; charset=utf-8');
            echo 'You do not have access to this page.';
            exit;
        }

        return $member;
    }

    public function inGroup(object $member, string $group): bool
    {
        return $member instanceof Member && $member->inGroup($group);
    }

    /** @return string[] every group name */
    public function groups(): array
    {
        return $this->accounts->groupNames();
    }

    /** URL of the sign-in page; $return (a same-site path) is where to go afterwards. */
    public function loginUrl(string $return = ''): string
    {
        $url = $this->runtime->baseUrl() . 'members/login';
        $safe = self::safeReturn($return, $this->runtime->baseUrl(), '');

        return $safe !== '' ? $url . '?return=' . rawurlencode($safe) : $url;
    }

    /**
     * A return URL is only ever a same-site path: it starts with one "/", has no
     * second slash or backslash after it, no control characters, and lies under
     * the site base. Anything else (absolute URLs, //host, javascript:) is dropped.
     */
    public static function safeReturn(string $return, string $baseUrl = '/', string $default = ''): string
    {
        $return = trim($return);
        if ($return === '' || strlen($return) > 2000
            || preg_match('#^/(?![/\\\\])[^\x00-\x1f\x7f\\\\]*$#', $return) !== 1
            || preg_match('#^/+[a-z][a-z0-9+.-]*:#i', $return) === 1) {
            return $default;
        }
        $base = '/' . trim($baseUrl, '/');
        $base = $base === '/' ? '/' : $base . '/';
        if ($base !== '/' && !str_starts_with($return, $base) && $return !== rtrim($base, '/')) {
            return $default;
        }

        return $return;
    }

    /** @return array{member:Member, csrf:string}|null */
    private function resolve(): ?array
    {
        $token = (string) ($_COOKIE[Sessions::COOKIE] ?? '');
        if ($token === '') {
            return null;
        }
        if ($this->memoToken === $token) {
            return $this->memo;
        }
        $this->memoToken = $token;
        $this->memo = null;
        $session = $this->sessions->find($token);
        if ($session !== null) {
            $member = $this->accounts->find($session['member_id']);
            if ($member !== null && $member->status === 'active') {
                $this->memo = ['member' => $member, 'csrf' => $session['csrf']];
            }
        }

        return $this->memo;
    }
}
