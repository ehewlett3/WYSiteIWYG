<?php
declare(strict_types=1);

namespace WYSite\Security;

use InvalidArgumentException;
use RuntimeException;
use WYSite\Storage\JsonStore;

/**
 * Zero-database flat-file authentication (users.local.json, 0600).
 * Argon2id hashing, timing-equalized login, dual-bucket throttling, lazy sessions,
 * CSRF rotation on login, and non-secret hint cookie for anonymous-safe live banner.
 */
final class Auth
{
    public const MIN_PASSWORD_LENGTH = 10;
    private const USER_BUCKET_MAX = 8;
    private const IP_BUCKET_MAX = 30;
    private const THROTTLE_WINDOW = 900;

    // Precomputed dummy Argon2id / bcrypt hash for timing equalization when username doesn't exist.
    private static ?string $dummyHash = null;

    /** @var array<string, array<string, mixed>>|null */
    private ?array $usersCache = null;

    private readonly string $usersFile;
    private readonly RateLimiter $throttle;

    /** @param array<string, mixed> $config */
    public function __construct(
        private readonly JsonStore $store,
        string $storageDir,
        private readonly array $config,
        private readonly string $appBasePath,
        private readonly string $siteBasePath,
    ) {
        $this->usersFile = rtrim($storageDir, '/') . '/users.local.json';
        $this->throttle = new RateLimiter($store, rtrim($storageDir, '/') . '/throttle.local.json');
    }

    public function hasUsers(): bool
    {
        return $this->loadUsers() !== [];
    }

    /** @return list<array{username: string, role: string, is_admin: bool, created_at: string, last_login_at: string}> */
    public function listUsers(): array
    {
        $out = [];
        foreach ($this->loadUsers() as $username => $u) {
            $isAdmin = !empty($u['is_admin']);
            $out[] = [
                'username' => (string) $username,
                'role' => $isAdmin ? 'admin' : 'editor',
                'is_admin' => $isAdmin,
                'created_at' => (string) ($u['created_at'] ?? ''),
                'last_login_at' => (string) ($u['last_login_at'] ?? ''),
                'provider_link' => is_array($u['provider_link'] ?? null) ? $u['provider_link'] : null,
            ];
        }
        usort($out, static fn(array $a, array $b): int => strcmp($a['username'], $b['username']));
        return $out;
    }

    /** @return array{username: string, is_admin: bool, role: string}|null */
    public function currentUser(): ?array
    {
        if (session_status() !== PHP_SESSION_ACTIVE) {
            return null;
        }
        $username = $_SESSION['wysite_user'] ?? null;
        if (!is_string($username) || $username === '') {
            return null;
        }
        $idleLimit = (int) ($this->config['session_idle_seconds'] ?? 28800);
        $lastActive = (int) ($_SESSION['wysite_last_active'] ?? 0);
        if ($lastActive > 0 && (time() - $lastActive) > $idleLimit) {
            $this->logout();
            return null;
        }

        $users = $this->loadUsers();
        // A password reset, role change or deleted-and-recreated account ends every older session.
        if (!isset($users[$username])
            || !hash_equals((string) ($users[$username]['session_gen'] ?? ''), (string) ($_SESSION['wysite_gen'] ?? ''))) {
            $this->logout();
            return null;
        }

        $_SESSION['wysite_last_active'] = time();
        $isAdmin = !empty($users[$username]['is_admin']);
        return [
            'username' => $username,
            'is_admin' => $isAdmin,
            'role' => $isAdmin ? 'admin' : 'editor',
        ];
    }

    public function hasSessionCookie(): bool
    {
        $name = (string) ($this->config['session_name'] ?? 'wysite_sid');
        return !empty($_COOKIE[$name]);
    }

    public function startSession(bool $createIfMissing = true): bool
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            return true;
        }
        if (!$createIfMissing && !$this->hasSessionCookie()) {
            return false;
        }
        if (PHP_SAPI === 'cli' && headers_sent()) {
            return false;
        }

        $name = (string) ($this->config['session_name'] ?? 'wysite_sid');
        $idle = (int) ($this->config['session_idle_seconds'] ?? 28800);
        $secure = $this->isHttps();
        $cookiePath = rtrim($this->appBasePath, '/') . '/';
        if ($cookiePath === '//') {
            $cookiePath = '/';
        }

        @ini_set('session.use_strict_mode', '1');
        @ini_set('session.use_only_cookies', '1');
        @ini_set('session.cookie_httponly', '1');
        @ini_set('session.gc_maxlifetime', (string) $idle);

        session_name($name);
        session_set_cookie_params([
            'lifetime' => 0,
            'path' => $cookiePath,
            'domain' => '',
            'secure' => $secure,
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
        return @session_start();
    }

    /**
     * Authenticate credentials with dual-bucket throttling and timing equalization.
     *
     * @return array{ok: bool, error?: string, user?: array{username: string, is_admin: bool, role: string}}
     */
    public function attemptLogin(string $username, string $password, string $ip): array
    {
        $norm = $this->normalizeUsername($username);
        $ipBucket = 'ip|' . $ip;
        $userBucket = 'u|' . $norm . '|' . $ip;

        if ($this->throttle->isLimited($ipBucket, self::IP_BUCKET_MAX, self::THROTTLE_WINDOW)
            || $this->throttle->isLimited($userBucket, self::USER_BUCKET_MAX, self::THROTTLE_WINDOW)) {
            $wait = max(
                $this->throttle->retryAfterSeconds($ipBucket, self::IP_BUCKET_MAX, self::THROTTLE_WINDOW),
                $this->throttle->retryAfterSeconds($userBucket, self::USER_BUCKET_MAX, self::THROTTLE_WINDOW)
            );
            return ['ok' => false, 'error' => 'Too many sign-in attempts. Please wait ' . ceil($wait / 60) . ' minute(s).'];
        }

        $users = $this->loadUsers();
        $record = $users[$norm] ?? null;
        $hash = is_array($record) && is_string($record['password_hash'] ?? null)
            ? $record['password_hash']
            : $this->dummyHash();

        $valid = password_verify($password, $hash) && is_array($record);
        if (!$valid) {
            $this->throttle->recordFailure($ipBucket, self::THROTTLE_WINDOW);
            $this->throttle->recordFailure($userBucket, self::THROTTLE_WINDOW);
            return ['ok' => false, 'error' => 'Invalid username or password.'];
        }

        $this->throttle->clear($userBucket);

        // Rehash if algorithm/cost upgraded, and update last_login_at
        $newHash = $this->needsRehash($hash) ? $this->hashPassword($password) : null;
        $this->store->update($this->usersFile, static function (array $all) use ($norm, $newHash): array {
            if (isset($all[$norm]) && is_array($all[$norm])) {
                if ($newHash !== null) {
                    $all[$norm]['password_hash'] = $newHash;
                }
                $all[$norm]['last_login_at'] = gmdate('Y-m-d\TH:i:s\Z');
            }
            return $all;
        }, [], true);
        $this->usersCache = null;

        $this->startSession(true);
        if (session_status() === PHP_SESSION_ACTIVE) {
            @session_regenerate_id(true);
            $_SESSION['wysite_user'] = $norm;
            $_SESSION['wysite_gen'] = (string) ($record['session_gen'] ?? '');
            $_SESSION['wysite_last_active'] = time();
            Csrf::rotate();
        }
        $this->setHintCookie(true);

        $isAdmin = !empty($record['is_admin']);
        return [
            'ok' => true,
            'user' => [
                'username' => $norm,
                'is_admin' => $isAdmin,
                'role' => $isAdmin ? 'admin' : 'editor',
            ],
        ];
    }

    public function verifyPassword(string $username, string $password): bool
    {
        $norm = $this->normalizeUsername($username);
        $users = $this->loadUsers();
        $record = $users[$norm] ?? null;
        $hash = is_array($record) && is_string($record['password_hash'] ?? null)
            ? $record['password_hash']
            : $this->dummyHash();
        return password_verify($password, $hash) && is_array($record);
    }

    public function logout(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            $_SESSION = [];
            $params = session_get_cookie_params();
            if (!headers_sent()) {
                @setcookie(session_name(), '', [
                    'expires' => time() - 3600,
                    'path' => $params['path'],
                    'domain' => $params['domain'],
                    'secure' => (bool) $params['secure'],
                    'httponly' => (bool) $params['httponly'],
                    'samesite' => $params['samesite'] ?: 'Lax',
                ]);
            }
            @session_destroy();
        }
        $this->setHintCookie(false);
    }

    public function createUser(string $username, string $password, bool $isAdmin = false, bool $firstOnly = false): void
    {
        $norm = $this->assertValidUsername($username);
        $this->assertValidPassword($password);
        $hash = $this->hashPassword($password);
        $gen = self::newGeneration();

        $this->store->update($this->usersFile, static function (array $all) use ($norm, $hash, $isAdmin, $firstOnly, $gen): array {
            if ($firstOnly && $all !== []) {
                throw new RuntimeException('Setup is already complete. Please sign in.');
            }
            if (isset($all[$norm])) {
                throw new InvalidArgumentException('User "' . $norm . '" already exists.');
            }
            $all[$norm] = [
                'password_hash' => $hash,
                'is_admin' => $isAdmin,
                'session_gen' => $gen,
                'created_at' => gmdate('Y-m-d\TH:i:s\Z'),
                'last_login_at' => '',
            ];
            return $all;
        }, [], true);
        $this->usersCache = null;
    }

    public function updatePassword(string $username, string $newPassword): void
    {
        $norm = $this->normalizeUsername($username);
        $this->assertValidPassword($newPassword);
        $hash = $this->hashPassword($newPassword);
        $gen = self::newGeneration();

        $this->store->update($this->usersFile, static function (array $all) use ($norm, $hash, $gen): array {
            if (!isset($all[$norm]) || !is_array($all[$norm])) {
                throw new InvalidArgumentException('User not found.');
            }
            $all[$norm]['password_hash'] = $hash;
            $all[$norm]['session_gen'] = $gen;
            return $all;
        }, [], true);
        $this->usersCache = null;
        $this->keepOwnSession($norm, $gen);
    }

    public function setRole(string $username, bool $isAdmin): void
    {
        $norm = $this->normalizeUsername($username);
        $gen = self::newGeneration();
        $changed = false;
        $this->store->update($this->usersFile, function (array $all) use ($norm, $isAdmin, $gen, &$changed): array {
            if (!isset($all[$norm]) || !is_array($all[$norm])) {
                throw new InvalidArgumentException('User not found.');
            }
            if (!$isAdmin && !empty($all[$norm]['is_admin']) && $this->countAdmins($all) <= 1) {
                throw new RuntimeException('Cannot demote the last remaining administrator.');
            }
            if (!empty($all[$norm]['is_admin']) !== $isAdmin) {
                // The user signs in again under the new role.
                $all[$norm]['session_gen'] = $gen;
                $changed = true;
            }
            $all[$norm]['is_admin'] = $isAdmin;
            return $all;
        }, [], true);
        $this->usersCache = null;
        if ($changed) {
            $this->keepOwnSession($norm, $gen);
        }
    }

    public function deleteUser(string $username): void
    {
        $norm = $this->normalizeUsername($username);
        $this->store->update($this->usersFile, function (array $all) use ($norm): array {
            if (!isset($all[$norm]) || !is_array($all[$norm])) {
                throw new InvalidArgumentException('User not found.');
            }
            if (!empty($all[$norm]['is_admin']) && $this->countAdmins($all) <= 1) {
                throw new RuntimeException('Cannot delete the last remaining administrator.');
            }
            unset($all[$norm]);
            return $all;
        }, [], true);
        $this->usersCache = null;
    }

    /**
     * The membership-provider account linked to a user (PA-2), or null.
     *
     * @return array{link_id: string, name: string, email: string, linked_at: string}|null
     */
    public function providerLink(string $username): ?array
    {
        $u = $this->loadUsers()[$this->normalizeUsername($username)] ?? null;
        $link = is_array($u) ? ($u['provider_link'] ?? null) : null;
        if (!is_array($link) || (string) ($link['link_id'] ?? '') === '') {
            return null;
        }
        return [
            'link_id' => (string) $link['link_id'],
            'name' => (string) ($link['name'] ?? ''),
            'email' => (string) ($link['email'] ?? ''),
            'linked_at' => (string) ($link['linked_at'] ?? ''),
        ];
    }

    /** @param array{link_id: string, name: string, email: string}|null $link null unlinks */
    public function setProviderLink(string $username, ?array $link): void
    {
        $norm = $this->normalizeUsername($username);
        $this->store->update($this->usersFile, static function (array $all) use ($norm, $link): array {
            if (!isset($all[$norm]) || !is_array($all[$norm])) {
                throw new InvalidArgumentException('User not found.');
            }
            if ($link === null) {
                unset($all[$norm]['provider_link']);
            } else {
                $all[$norm]['provider_link'] = [
                    'link_id' => (string) $link['link_id'],
                    'name' => (string) $link['name'],
                    'email' => (string) $link['email'],
                    'linked_at' => gmdate('c'),
                ];
            }
            return $all;
        }, [], true);
        $this->usersCache = null;
    }

    public function setHintCookie(bool $signedIn): void
    {
        if (headers_sent() || PHP_SAPI === 'cli') {
            return;
        }
        $cookieName = (string) ($this->config['hint_cookie_name'] ?? 'wysite_editor');
        $idle = (int) ($this->config['session_idle_seconds'] ?? 28800);
        $sitePath = rtrim($this->siteBasePath, '/') . '/';
        if ($sitePath === '//') {
            $sitePath = '/';
        }
        $domain = getenv('WYSITE_COOKIE_DOMAIN') ?: '';

        @setcookie($cookieName, $signedIn ? '1' : '', [
            'expires' => $signedIn ? (time() + $idle) : (time() - 3600),
            'path' => $sitePath,
            'domain' => $domain,
            'secure' => $this->isHttps(),
            'httponly' => false, // Intentionally JS-readable non-secret hint
            'samesite' => 'Lax',
        ]);
    }

    private static function newGeneration(): string
    {
        return bin2hex(random_bytes(16));
    }

    /** After changing your own password or role, this session stays signed in and every other one ends. */
    private function keepOwnSession(string $norm, string $gen): void
    {
        if (session_status() === PHP_SESSION_ACTIVE && ($_SESSION['wysite_user'] ?? null) === $norm) {
            @session_regenerate_id(true);
            $_SESSION['wysite_gen'] = $gen;
            Csrf::rotate();
        }
    }

    /** @return array<string, array<string, mixed>> */
    private function loadUsers(): array
    {
        if ($this->usersCache === null) {
            $raw = $this->store->read($this->usersFile, [], true);
            $clean = [];
            foreach ($raw as $k => $v) {
                if (is_array($v) && isset($v['password_hash'])) {
                    $clean[$k] = $v;
                }
            }
            $this->usersCache = $clean;
        }
        return $this->usersCache;
    }

    private function normalizeUsername(string $username): string
    {
        return strtolower(trim($username));
    }

    private function assertValidUsername(string $username): string
    {
        $norm = $this->normalizeUsername($username);
        if (!preg_match('/^[a-z0-9][a-z0-9._-]{1,31}$/', $norm)) {
            throw new InvalidArgumentException('Username must be 2–32 characters (letters, digits, dot, dash, underscore).');
        }
        return $norm;
    }

    private function assertValidPassword(string $password): void
    {
        if (mb_strlen($password, 'UTF-8') < self::MIN_PASSWORD_LENGTH) {
            throw new InvalidArgumentException('Password must be at least ' . self::MIN_PASSWORD_LENGTH . ' characters.');
        }
    }

    private function hashPassword(string $password): string
    {
        if (defined('PASSWORD_ARGON2ID')) {
            return password_hash($password, PASSWORD_ARGON2ID, [
                'memory_cost' => 65536,
                'time_cost' => 4,
                'threads' => 1,
            ]);
        }
        return password_hash($password, PASSWORD_BCRYPT, ['cost' => 12]);
    }

    private function needsRehash(string $hash): bool
    {
        if (defined('PASSWORD_ARGON2ID')) {
            return password_needs_rehash($hash, PASSWORD_ARGON2ID, [
                'memory_cost' => 65536,
                'time_cost' => 4,
                'threads' => 1,
            ]);
        }
        return password_needs_rehash($hash, PASSWORD_BCRYPT, ['cost' => 12]);
    }

    private function dummyHash(): string
    {
        if (self::$dummyHash === null) {
            self::$dummyHash = $this->hashPassword('wysite-dummy-timing-equalizer');
        }
        return self::$dummyHash;
    }

    /** @param array<string, mixed> $all */
    private function countAdmins(array $all): int
    {
        $count = 0;
        foreach ($all as $u) {
            if (is_array($u) && !empty($u['is_admin'])) {
                $count++;
            }
        }
        return $count;
    }

    private function isHttps(): bool
    {
        if (!empty($_SERVER['HTTPS']) && strtolower((string) $_SERVER['HTTPS']) !== 'off') {
            return true;
        }
        if (isset($_SERVER['HTTP_X_FORWARDED_PROTO']) && strtolower((string) $_SERVER['HTTP_X_FORWARDED_PROTO']) === 'https') {
            return true;
        }
        return ((int) ($_SERVER['SERVER_PORT'] ?? 0)) === 443;
    }
}
