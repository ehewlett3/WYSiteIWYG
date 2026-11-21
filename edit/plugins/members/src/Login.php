<?php
declare(strict_types=1);

namespace WYSiteIWYG\PluginMembers;

defined('WYSITE_APP') || exit;

use Closure;
use RuntimeException;
use WYSiteIWYG\LoginThrottle;

/**
 * Credential check for the members sign-in form: throttled by the core
 * LoginThrottle (own state file), member passwords first, then editor accounts
 * (AuthManager::verifyPassword). Every failure looks the same to the visitor.
 */
final class Login
{
    public const FAILED = 'Wrong username or password.';

    /** @param Closure(string, string): bool $verifyEditor AuthManager::verifyPassword */
    public function __construct(private Accounts $accounts, private LoginThrottle $throttle, private Closure $verifyEditor)
    {
    }

    public static function throttleFile(string $storageDir): string
    {
        return rtrim($storageDir, '/') . '/login-throttle.local.php';
    }

    /**
     * @throws RuntimeException with a message that is safe to show
     */
    public function attempt(string $username, string $password, string $ip): Member
    {
        $username = trim($username);
        $this->throttle->ensureAllowed($username, $ip); // throws when too many failures

        $member = $this->check($username, $password);
        if ($member === null) {
            $this->throttle->recordFailure($username, $ip);
            throw new RuntimeException(self::FAILED);
        }
        if ($member->status === 'pending') {
            throw new RuntimeException('Your account is waiting for approval. You can sign in once an administrator approves it.');
        }
        if ($member->status !== 'active') {
            $this->throttle->recordFailure($username, $ip);
            throw new RuntimeException(self::FAILED);
        }
        $this->throttle->clear($username, $ip);
        $this->accounts->touchLogin($member->id);

        return $member;
    }

    private function check(string $username, string $password): ?Member
    {
        $existing = $username !== '' ? $this->accounts->findByUsername($username) : null;
        if ($existing !== null && $existing->source === 'local') {
            return $this->accounts->verifyLocal($username, $password);
        }
        $isEditor = $username !== '' && array_key_exists(strtolower($username), $this->accounts->runtime()->editors());
        if ($isEditor) {
            if (!($this->verifyEditor)($username, $password)) {
                return null;
            }
            try {
                return $this->accounts->upsertEditor($username);
            } catch (RuntimeException) {
                return null;
            }
        }
        $this->accounts->verifyLocal($username, $password); // unknown user: same cost as a wrong password

        return null;
    }
}
