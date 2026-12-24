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
 *
 * Each person can add passkeys (which sign in by themselves) and a second step after the password: a passkey,
 * an authenticator code, or either. All optional; an account without them signs in with its password alone.
 */
final class Auth
{
    public const MIN_PASSWORD_LENGTH = 10;
    private const USER_BUCKET_MAX = 8;
    private const IP_BUCKET_MAX = 30;
    private const THROTTLE_WINDOW = 900;
    // Across all addresses. Browsers that have signed in to the account before are exempt, so guessing can't lock its owner out.
    private const ACCOUNT_BUCKET_MAX = 50;
    private const ACCOUNT_WINDOW = 3600;
    private const CODE_BUCKET_MAX = 6;
    private const PENDING_SECONDS = 600;
    private const RECOVERY_CODES = 8;
    private const MAX_PASSKEYS = 10;
    private const MAX_DEVICES = 10;
    private const DEVICE_COOKIE = 'wysite_device';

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
                'two_step' => self::hasCodes($u),
                'passkey_step' => self::hasPasskeyStep($u),
                'passkeys' => count(self::passkeysOf($u)),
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
     * 'needs_code' means the password was right and the second step (code or passkey) comes next: nobody is signed in yet.
     *
     * @return array{ok: bool, error?: string, needs_code?: bool, user?: array{username: string, is_admin: bool, role: string}}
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
        $accountBucket = 'a|' . $norm;
        $known = is_array($record) && $this->knownDevice($norm, $record);
        if (!$known && $this->throttle->isLimited($accountBucket, self::ACCOUNT_BUCKET_MAX, self::ACCOUNT_WINDOW)) {
            $wait = $this->throttle->retryAfterSeconds($accountBucket, self::ACCOUNT_BUCKET_MAX, self::ACCOUNT_WINDOW);
            return ['ok' => false, 'error' => 'Too many sign-in attempts on this account. Use a passkey or a browser you have signed in with before, or wait '
                . ceil($wait / 60) . ' minute(s).'];
        }
        $hash = is_array($record) && is_string($record['password_hash'] ?? null)
            ? $record['password_hash']
            : $this->dummyHash();

        $valid = password_verify($password, $hash) && is_array($record);
        if (!$valid) {
            $this->throttle->recordFailure($ipBucket, self::THROTTLE_WINDOW);
            $this->throttle->recordFailure($userBucket, self::THROTTLE_WINDOW);
            if (!$known) {
                $this->throttle->recordFailure($accountBucket, self::ACCOUNT_WINDOW);
            }
            return ['ok' => false, 'error' => 'Invalid username or password.'];
        }

        $this->throttle->clear($userBucket);

        // Rehash if algorithm/cost upgraded
        if ($this->needsRehash($hash)) {
            $newHash = $this->hashPassword($password);
            $this->changeUser($norm, static fn(array $u): array => ['password_hash' => $newHash] + $u);
        }

        if (self::hasSecondStep($record)) {
            $this->startSession(true);
            if (session_status() === PHP_SESSION_ACTIVE) {
                @session_regenerate_id(true);
                unset($_SESSION['wysite_user'], $_SESSION['wysite_gen'], $_SESSION['wysite_last_active']);
                $_SESSION['wysite_pending'] = ['user' => $norm, 'gen' => (string) ($record['session_gen'] ?? ''), 'at' => time()];
                Csrf::rotate();
            }
            return ['ok' => false, 'needs_code' => true];
        }
        return $this->signIn($norm, $record);
    }

    /** Every check has passed: start the signed-in session. @param array<string, mixed> $record */
    private function signIn(string $norm, array $record): array
    {
        $device = $this->deviceToken() ?? bin2hex(random_bytes(32));
        $mark = self::deviceMark($norm, $device);
        $this->changeUser($norm, static function (array $u) use ($mark): array {
            $u['last_login_at'] = gmdate('Y-m-d\TH:i:s\Z');
            $devices = array_values(array_diff(is_array($u['devices'] ?? null) ? $u['devices'] : [], [$mark]));
            $u['devices'] = array_slice([...$devices, $mark], -self::MAX_DEVICES);
            return $u;
        });
        $this->setDeviceCookie($device);

        $this->startSession(true);
        if (session_status() === PHP_SESSION_ACTIVE) {
            @session_regenerate_id(true);
            unset($_SESSION['wysite_pending']);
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

    // ---------- The second step after the password ----------

    /** Who has given the right password and still owes the second step, or null. */
    public function pendingUser(): ?string
    {
        $p = session_status() === PHP_SESSION_ACTIVE ? ($_SESSION['wysite_pending'] ?? null) : null;
        if (!is_array($p)) {
            return null;
        }
        $record = $this->loadUsers()[$p['user']] ?? null;
        if ($p['at'] < time() - self::PENDING_SECONDS || !is_array($record) || !self::hasSecondStep($record)
            || !hash_equals((string) ($record['session_gen'] ?? ''), (string) $p['gen'])) {
            unset($_SESSION['wysite_pending']);
            return null;
        }
        return (string) $p['user'];
    }

    /**
     * Finish a sign-in with an authenticator or recovery code.
     *
     * @return array{ok: bool, error?: string, expired?: bool, recovery?: bool, user?: array{username: string, is_admin: bool, role: string}}
     */
    public function submitCode(string $code): array
    {
        $norm = $this->pendingUser();
        if ($norm === null) {
            return ['ok' => false, 'expired' => true, 'error' => 'That took too long, or your account changed. Please sign in again.'];
        }
        $res = $this->checkCode($norm, $code);
        if (!$res['ok']) {
            return $res;
        }
        return $this->signIn($norm, $this->loadUsers()[$norm]) + ['recovery' => $res['recovery']];
    }

    /** Uses up a code: neither kind works twice. @return array{ok: bool, error?: string, recovery: bool} */
    private function checkCode(string $norm, string $code): array
    {
        $record = $this->loadUsers()[$norm] ?? [];
        // Counted per account whatever the address; a browser the account knows has its own count.
        $bucket = 'totp|' . $norm . ($this->knownDevice($norm, $record) ? '|' . substr(self::deviceMark($norm, (string) $this->deviceToken()), 0, 16) : '');
        if (!$this->throttle->attempt($bucket, self::CODE_BUCKET_MAX, self::THROTTLE_WINDOW)) {
            $wait = $this->throttle->retryAfterSeconds($bucket, self::CODE_BUCKET_MAX, self::THROTTLE_WINDOW);
            return ['ok' => false, 'recovery' => false, 'error' => 'Too many wrong codes. Please wait ' . max(1, (int) ceil($wait / 60)) . ' minute(s).'];
        }
        $ok = false;
        $recovery = false;
        $this->changeUser($norm, static function (array $u) use ($code, &$ok, &$recovery): array {
            $step = self::hasCodes($u) ? Totp::verify($u['totp_secret'], $code, isset($u['totp_last_step']) ? (int) $u['totp_last_step'] : null) : null;
            if ($step !== null) {
                $ok = true;
                $u['totp_last_step'] = $step;
                return $u;
            }
            $left = is_array($u['recovery_codes'] ?? null) ? $u['recovery_codes'] : [];
            $at = array_search(self::recoveryHash($code), $left, true);
            if ($at !== false) {
                $ok = $recovery = true;
                unset($left[$at]);
                $u['recovery_codes'] = array_values($left);
            }
            return $u;
        });
        if (!$ok) {
            return ['ok' => false, 'recovery' => false, 'error' => self::hasCodes($record)
                ? 'That code didn’t work. Each code works once, so wait for the next one. If it keeps failing, check that your phone sets its time automatically.'
                : 'That recovery code didn’t work. Each one works once.'];
        }
        $this->throttle->clear($bucket);
        return ['ok' => true, 'recovery' => $recovery];
    }

    /** @return array{two_step: bool, passkey_step: bool, recovery_left: int, required: bool, passkeys: list<array<string, mixed>>} */
    public function signInMethods(string $username): array
    {
        $u = $this->loadUsers()[$this->normalizeUsername($username)] ?? [];
        return [
            'two_step' => self::hasCodes($u),
            'passkey_step' => self::hasPasskeyStep($u),
            'recovery_left' => count(is_array($u['recovery_codes'] ?? null) ? $u['recovery_codes'] : []),
            'required' => $this->secondStepRequired(!empty($u['is_admin'])),
            'passkeys' => self::passkeysOf($u),
        ];
    }

    /** `require_two_step_for_admins` in config.local.php; off unless the owner sets it. */
    private function secondStepRequired(bool $isAdmin): bool
    {
        return $isAdmin && !empty($this->config['require_two_step_for_admins']);
    }

    /** @param array{username: string, is_admin: bool, role: string} $user */
    public function mustSetUpTwoStep(array $user): bool
    {
        return $this->secondStepRequired($user['is_admin']) && !self::hasSecondStep($this->loadUsers()[$user['username']] ?? []);
    }

    /**
     * Turn codes on, once a code shows that the app has the secret.
     *
     * @return list<string>|null the recovery codes, shown this once; null when the code is wrong
     */
    public function enableTwoStep(string $username, string $secret, string $code): ?array
    {
        $step = Totp::verify($secret, $code, null);
        if ($step === null) {
            return null;
        }
        $norm = $this->normalizeUsername($username);
        $codes = self::newRecoveryCodes();
        $gen = self::newGeneration();
        $this->changeUser($norm, static fn(array $u): array => [
            'totp_secret' => $secret,
            'totp_last_step' => $step,
            'recovery_codes' => array_map(self::recoveryHash(...), $codes),
            'session_gen' => $gen,
        ] + $u);
        $this->keepOwnSession($norm, $gen);
        return $codes;
    }

    /** Turn codes off; needs the password and a code. Returns what went wrong, or null. */
    public function disableTwoStep(string $username, string $password, string $code): ?string
    {
        $norm = $this->normalizeUsername($username);
        $record = $this->loadUsers()[$norm] ?? [];
        if ($this->secondStepRequired(!empty($record['is_admin'])) && !self::hasPasskeyStep($record)) {
            return 'This site requires a second step for administrators.';
        }
        $error = $this->confirmWithCode($norm, $password, $code);
        if ($error !== null) {
            return $error;
        }
        $gen = self::newGeneration();
        $this->changeUser($norm, static function (array $u) use ($gen): array {
            unset($u['totp_secret'], $u['totp_last_step']);
            if (!self::hasPasskeyStep($u)) {
                unset($u['recovery_codes']);
            }
            $u['session_gen'] = $gen;
            return $u;
        });
        $this->keepOwnSession($norm, $gen);
        return null;
    }

    /** New recovery codes replace the old ones. @return array{error?: string, codes?: list<string>} */
    public function renewRecoveryCodes(string $username, string $password, string $code): array
    {
        $norm = $this->normalizeUsername($username);
        $error = $this->confirmWithCode($norm, $password, $code);
        if ($error !== null) {
            return ['error' => $error];
        }
        $codes = self::newRecoveryCodes();
        $this->changeUser($norm, static fn(array $u): array => ['recovery_codes' => array_map(self::recoveryHash(...), $codes)] + $u);
        return ['codes' => $codes];
    }

    private function confirmWithCode(string $norm, string $password, string $code): ?string
    {
        if (!$this->verifyPassword($norm, $password)) {
            return 'Your current password is incorrect.';
        }
        $res = $this->checkCode($norm, $code);
        return $res['ok'] ? null : (string) $res['error'];
    }

    /** For someone who lost their phone: back to password only, signed out everywhere, and out of any account-wide limit. */
    public function resetTwoStep(string $username): void
    {
        $norm = $this->normalizeUsername($username);
        $gen = self::newGeneration();
        $this->changeUser($norm, static function (array $u) use ($gen): array {
            unset($u['totp_secret'], $u['totp_last_step'], $u['recovery_codes'], $u['passkeys'], $u['passkey_step']);
            $u['session_gen'] = $gen;
            return $u;
        });
        $this->throttle->clear('a|' . $norm);
        $this->throttle->clear('totp|' . $norm);
        $this->keepOwnSession($norm, $gen);
    }

    /** @param array<string, mixed> $u */
    private static function hasCodes(array $u): bool
    {
        return is_string($u['totp_secret'] ?? null) && $u['totp_secret'] !== '';
    }

    /** They chose to be asked for a passkey after the password. @param array<string, mixed> $u */
    private static function hasPasskeyStep(array $u): bool
    {
        return !empty($u['passkey_step']) && self::passkeysOf($u) !== [];
    }

    /** @param array<string, mixed> $u */
    private static function hasSecondStep(array $u): bool
    {
        return self::hasCodes($u) || self::hasPasskeyStep($u);
    }

    /**
     * Ask for a passkey after the password. Needs a passkey that works at this address.
     *
     * @return array{error?: string, codes?: list<string>} new recovery codes, unless the account already has some
     */
    public function enablePasskeyStep(string $username, string $password, string $rpId): array
    {
        $norm = $this->normalizeUsername($username);
        if (!$this->verifyPassword($norm, $password)) {
            return ['error' => 'Your current password is incorrect.'];
        }
        $u = $this->loadUsers()[$norm];
        if (!in_array($rpId, array_column(self::passkeysOf($u), 'rp_id'), true)) {
            return ['error' => 'Add a passkey at this address first.'];
        }
        $codes = empty($u['recovery_codes']) ? self::newRecoveryCodes() : [];
        $gen = self::newGeneration();
        $this->changeUser($norm, static function (array $u) use ($codes, $gen): array {
            $u['passkey_step'] = true;
            if ($codes !== []) {
                $u['recovery_codes'] = array_map(self::recoveryHash(...), $codes);
            }
            $u['session_gen'] = $gen;
            return $u;
        });
        $this->keepOwnSession($norm, $gen);
        return ['codes' => $codes];
    }

    /** Returns what went wrong, or null. */
    public function disablePasskeyStep(string $username, string $password): ?string
    {
        $norm = $this->normalizeUsername($username);
        if (!$this->verifyPassword($norm, $password)) {
            return 'Your current password is incorrect.';
        }
        $u = $this->loadUsers()[$norm];
        if ($this->secondStepRequired(!empty($u['is_admin'])) && !self::hasCodes($u)) {
            return 'This site requires a second step for administrators.';
        }
        $gen = self::newGeneration();
        $this->changeUser($norm, static function (array $u) use ($gen): array {
            unset($u['passkey_step']);
            if (!self::hasCodes($u)) {
                unset($u['recovery_codes']);
            }
            $u['session_gen'] = $gen;
            return $u;
        });
        $this->keepOwnSession($norm, $gen);
        return null;
    }

    /** @return list<string> */
    private static function newRecoveryCodes(): array
    {
        return array_map(static fn(): string => strtolower(implode('-', str_split(Totp::base32(random_bytes(10)), 4))), range(1, self::RECOVERY_CODES));
    }

    /** The codes are 80 random bits, so a plain hash is enough. */
    private static function recoveryHash(string $code): string
    {
        return hash('sha256', preg_replace('/[^a-z0-9]/', '', strtolower($code)) ?? '');
    }

    // ---------- Passkeys: sign in by themselves (the device checks a fingerprint, face or PIN) ----------

    /** Whether the sign-in page should offer passkeys at this address. */
    public function hasPasskeys(string $rpId): bool
    {
        foreach ($this->loadUsers() as $u) {
            foreach (self::passkeysOf($u) as $p) {
                if ($p['rp_id'] === $rpId) {
                    return true;
                }
            }
        }
        return false;
    }

    /** What the browser needs to make a passkey for this account. @return array<string, mixed> */
    public function passkeyCreateOptions(string $username, WebAuthn $webauthn, string $siteName): array
    {
        $norm = $this->normalizeUsername($username);
        $u = $this->loadUsers()[$norm] ?? [];
        return [
            'challenge' => $webauthn->challenge('create', $norm),
            'rpId' => $webauthn->rpId(),
            'rpName' => $siteName,
            'userId' => self::passkeyHandle($norm, $u),
            'userName' => $norm,
            'exclude' => array_column(self::passkeysOf($u), 'id'),
        ];
    }

    /** Save the passkey a browser just made. Throws \RuntimeException if anything is wrong. */
    public function addPasskey(string $username, WebAuthn $webauthn, string $clientData, string $attestation, string $label): void
    {
        $norm = $this->normalizeUsername($username);
        $new = $webauthn->verifyCreate(WebAuthn::b64uDecode($clientData), WebAuthn::b64uDecode($attestation), $norm);
        $this->store->update($this->usersFile, static function (array $all) use ($norm, $new, $webauthn, $label): array {
            if (!isset($all[$norm]) || !is_array($all[$norm])) {
                throw new InvalidArgumentException('User not found.');
            }
            foreach ($all as $u) {
                if (is_array($u) && in_array($new['credential_id'], array_column(self::passkeysOf($u), 'id'), true)) {
                    throw new RuntimeException('That passkey is already registered.');
                }
            }
            $mine = self::passkeysOf($all[$norm]);
            if (count($mine) >= self::MAX_PASSKEYS) {
                throw new RuntimeException('You can have at most ' . self::MAX_PASSKEYS . ' passkeys. Remove one first.');
            }
            $mine[] = [
                'id' => $new['credential_id'],
                'public_key' => $new['public_key'],
                'sign_count' => $new['sign_count'],
                'rp_id' => $webauthn->rpId(),
                'name' => $label,
                'created_at' => gmdate('Y-m-d\TH:i:s\Z'),
                'last_used_at' => '',
            ];
            $all[$norm]['passkeys'] = $mine;
            return $all;
        }, [], true);
        $this->usersCache = null;
    }

    /**
     * Remove a passkey and sign out every other browser, in case the device was lost.
     * Throws \RuntimeException for the last passkey of someone whose second step it is: that takes the password.
     */
    public function removePasskey(string $username, string $id): bool
    {
        $norm = $this->normalizeUsername($username);
        $gen = self::newGeneration();
        $gone = false;
        $this->changeUser($norm, static function (array $u) use ($id, $gen, &$gone): array {
            $left = array_values(array_filter(self::passkeysOf($u), static fn(array $p): bool => $p['id'] !== $id));
            $gone = count($left) < count(self::passkeysOf($u));
            if ($gone) {
                if ($left === [] && self::hasPasskeyStep($u) && !self::hasCodes($u)) {
                    throw new RuntimeException('This is the only passkey, and signing in asks for it. Add another, or turn off “Ask for my passkey after my password” first.');
                }
                $u['passkeys'] = $left;
                $u['session_gen'] = $gen;
            }
            return $u;
        });
        if ($gone) {
            $this->keepOwnSession($norm, $gen);
        }
        return $gone;
    }

    /**
     * Sign in with a passkey.
     *
     * @param array{credential: string, client_data: string, auth_data: string, signature: string, user_handle: string} $in
     * @return array{ok: bool, error?: string, user?: array{username: string, is_admin: bool, role: string}}
     */
    public function attemptPasskey(WebAuthn $webauthn, array $in, string $ip): array
    {
        $ipBucket = 'ip|' . $ip;
        if ($this->throttle->isLimited($ipBucket, self::IP_BUCKET_MAX, self::THROTTLE_WINDOW)) {
            return ['ok' => false, 'error' => 'Too many sign-in attempts. Please wait a few minutes.'];
        }
        $who = null;
        try {
            $this->store->update($this->usersFile, static function (array $all) use ($webauthn, $in, &$who): array {
                foreach ($all as $name => $u) {
                    foreach (is_array($u) && isset($u['password_hash']) ? self::passkeysOf($u) : [] as $i => $p) {
                        if (!hash_equals($p['id'], $in['credential'])) {
                            continue;
                        }
                        if ($p['rp_id'] !== $webauthn->rpId()
                            || ($in['user_handle'] !== '' && !hash_equals(self::passkeyHandle((string) $name, $u), $in['user_handle']))) {
                            throw new RuntimeException('passkey belongs to another account or address');
                        }
                        $p['sign_count'] = $webauthn->verifyGet($p, WebAuthn::b64uDecode($in['client_data']),
                            WebAuthn::b64uDecode($in['auth_data']), WebAuthn::b64uDecode($in['signature']));
                        $p['last_used_at'] = gmdate('Y-m-d\TH:i:s\Z');
                        $all[$name]['passkeys'][$i] = $p;
                        $who = (string) $name;
                        return $all;
                    }
                }
                throw new RuntimeException('unknown passkey');
            }, [], true);
        } catch (\WYSite\Storage\StateUnreadableException $e) {
            throw $e;
        } catch (RuntimeException $e) {
            $this->throttle->recordFailure($ipBucket, self::THROTTLE_WINDOW);
            error_log('WYSite: passkey refused: ' . $e->getMessage());
            return ['ok' => false, 'error' => 'That passkey didn’t work here. Please try again, or use your password.'];
        }
        $this->usersCache = null;
        return $this->signIn((string) $who, $this->loadUsers()[$who]);
    }

    /** @param array<string, mixed> $u @return list<array<string, mixed>> */
    private static function passkeysOf(array $u): array
    {
        return array_values(array_filter(is_array($u['passkeys'] ?? null) ? $u['passkeys'] : [], is_array(...)));
    }

    /** The account's id inside its passkeys: stable, meaningless, and different if the name is ever re-created. */
    private static function passkeyHandle(string $norm, array $u): string
    {
        return WebAuthn::b64u(hash('sha256', 'wysite-passkey|' . $norm . '|' . (string) ($u['created_at'] ?? ''), true));
    }

    // ---------- Browsers that have signed in before ----------

    private function deviceToken(): ?string
    {
        $token = $_COOKIE[self::DEVICE_COOKIE] ?? null;
        return is_string($token) && preg_match('/^[a-f0-9]{64}$/', $token) ? $token : null;
    }

    private static function deviceMark(string $norm, string $token): string
    {
        return hash('sha256', $norm . '|' . $token);
    }

    /** @param array<string, mixed> $record */
    private function knownDevice(string $norm, array $record): bool
    {
        $token = $this->deviceToken();
        return $token !== null && is_array($record['devices'] ?? null)
            && in_array(self::deviceMark($norm, $token), $record['devices'], true);
    }

    private function setDeviceCookie(string $token): void
    {
        if (headers_sent() || PHP_SAPI === 'cli') {
            return;
        }
        @setcookie(self::DEVICE_COOKIE, $token, [
            'expires' => time() + 180 * 86400,
            'path' => rtrim($this->appBasePath, '/') . '/',
            'secure' => $this->isHttps(),
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
    }

    /** @param callable(array<string, mixed>): array<string, mixed> $fn */
    private function changeUser(string $norm, callable $fn): void
    {
        $this->store->update($this->usersFile, static function (array $all) use ($norm, $fn): array {
            if (!isset($all[$norm]) || !is_array($all[$norm])) {
                throw new InvalidArgumentException('User not found.');
            }
            $all[$norm] = $fn($all[$norm]);
            return $all;
        }, [], true);
        $this->usersCache = null;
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
            unset($all[$norm]['devices']);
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
