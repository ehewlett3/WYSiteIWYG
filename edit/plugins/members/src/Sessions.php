<?php
declare(strict_types=1);

namespace WYSiteIWYG\PluginMembers;

defined('WYSITE_APP') || exit;

use PDO;

/**
 * Database sessions (the httpgames model): a random 32-byte token in the
 * cookie, only its SHA-256 stored, a 30-day sliding expiry and a per-session
 * CSRF token. No PHP session is ever started.
 */
final class Sessions
{
    public const COOKIE = 'wysite_member';
    public const LIFETIME = 30 * 86400;
    /** The expiry slides at most this often, to keep reads from writing every time. */
    public const TOUCH_AFTER = 300;

    /** Set when the last current() call extended the session (the cookie should be re-sent). */
    private bool $refreshed = false;

    public function __construct(private Runtime $runtime)
    {
    }

    /** @return array{token:string, csrf:string, expires:int} */
    public function create(int $memberId): array
    {
        $token = bin2hex(random_bytes(32));
        $csrf = bin2hex(random_bytes(32));
        $now = $this->runtime->now();
        $this->db()->prepare('DELETE FROM sessions WHERE expires_at <= ?')->execute([$now]);
        $this->db()->prepare('INSERT INTO sessions (token_hash, member_id, csrf_token, expires_at, last_used_at) VALUES (?, ?, ?, ?, ?)')
            ->execute([Accounts::hashToken($token), $memberId, $csrf, $now + self::LIFETIME, $now]);

        return ['token' => $token, 'csrf' => $csrf, 'expires' => $now + self::LIFETIME];
    }

    /**
     * The live session for a cookie token.
     *
     * @return array{member_id:int, csrf:string, expires:int}|null
     */
    public function find(string $token): ?array
    {
        $this->refreshed = false;
        if (preg_match('/^[0-9a-f]{64}$/', $token) !== 1) {
            return null;
        }
        $hash = Accounts::hashToken($token);
        $now = $this->runtime->now();
        $stmt = $this->db()->prepare('SELECT member_id, csrf_token, expires_at, last_used_at FROM sessions WHERE token_hash = ? AND expires_at > ?');
        $stmt->execute([$hash, $now]);
        $row = $stmt->fetch();
        if ($row === false) {
            return null;
        }
        $expires = (int) $row['expires_at'];
        if ($now - (int) $row['last_used_at'] >= self::TOUCH_AFTER) {
            $expires = $now + self::LIFETIME;
            $this->db()->prepare('UPDATE sessions SET last_used_at = ?, expires_at = ? WHERE token_hash = ?')->execute([$now, $expires, $hash]);
            $this->refreshed = true;
        }

        return ['member_id' => (int) $row['member_id'], 'csrf' => (string) $row['csrf_token'], 'expires' => $expires];
    }

    public function wasRefreshed(): bool
    {
        return $this->refreshed;
    }

    public function destroy(string $token): void
    {
        $this->db()->prepare('DELETE FROM sessions WHERE token_hash = ?')->execute([Accounts::hashToken($token)]);
    }

    /** Delete every session of a member, except the one with $keepToken. */
    public function destroyForMember(int $memberId, ?string $keepToken = null): void
    {
        if ($keepToken === null) {
            $this->db()->prepare('DELETE FROM sessions WHERE member_id = ?')->execute([$memberId]);

            return;
        }
        $this->db()->prepare('DELETE FROM sessions WHERE member_id = ? AND token_hash <> ?')->execute([$memberId, Accounts::hashToken($keepToken)]);
    }

    public function count(int $memberId): int
    {
        $stmt = $this->db()->prepare('SELECT COUNT(*) FROM sessions WHERE member_id = ? AND expires_at > ?');
        $stmt->execute([$memberId, $this->runtime->now()]);

        return (int) $stmt->fetchColumn();
    }

    private function db(): PDO
    {
        return $this->runtime->pdo();
    }
}
