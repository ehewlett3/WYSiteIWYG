<?php
declare(strict_types=1);

namespace WYSite\Security;

use WYSite\Storage\JsonStore;

/**
 * First-run install gate:
 * - If WYSITE_INSTALL_TOKEN env var is set: always requires that token (strict mode).
 * - Otherwise, allows tokenless setup during a 30-minute window after edit/index.php was uploaded/unzipped.
 * - After the window closes, generates a 0600 token file in edit/storage/install-token.local.json and requires it.
 * - Always IP-throttled against brute-force attempts.
 */
final class InstallGate
{
    private const MAX_ATTEMPTS = 5;
    private const WINDOW_SECONDS = 900;

    private readonly string $tokenFile;
    private readonly RateLimiter $throttle;

    public function __construct(
        private readonly JsonStore $store,
        string $storageDir,
        private readonly string $indexPhpPath,
        private readonly int $openWindowSeconds = 1800,
    ) {
        $this->tokenFile = rtrim($storageDir, '/') . '/install-token.local.json';
        $this->throttle = new RateLimiter($store, rtrim($storageDir, '/') . '/install-throttle.local.json');
    }

    /**
     * @return array{mode: 'env'|'window'|'file', requires_token: bool, remaining_seconds: int, token_path: string}
     */
    public function status(?int $now = null, ?int $indexCtime = null): array
    {
        $now ??= time();
        $envToken = $this->envToken();
        if ($envToken !== null) {
            return [
                'mode' => 'env',
                'requires_token' => true,
                'remaining_seconds' => 0,
                'token_path' => 'WYSITE_INSTALL_TOKEN',
            ];
        }

        $ctime = $indexCtime ?? (is_file($this->indexPhpPath) ? (@filectime($this->indexPhpPath) ?: 0) : 0);
        $age = $ctime > 0 ? ($now - $ctime) : ($this->openWindowSeconds + 1);
        if ($age >= 0 && $age <= $this->openWindowSeconds) {
            return [
                'mode' => 'window',
                'requires_token' => false,
                'remaining_seconds' => max(0, $this->openWindowSeconds - $age),
                'token_path' => 'edit/storage/install-token.local.json',
            ];
        }

        $this->ensureFileToken();
        return [
            'mode' => 'file',
            'requires_token' => true,
            'remaining_seconds' => 0,
            'token_path' => 'edit/storage/install-token.local.json',
        ];
    }

    /** @return array{ok: bool, error?: string} */
    public function verify(?string $submittedToken, string $ip, ?int $now = null, ?int $indexCtime = null): array
    {
        $now ??= time();
        $bucket = 'install|' . $ip;
        if ($this->throttle->isLimited($bucket, self::MAX_ATTEMPTS, self::WINDOW_SECONDS, $now)) {
            return ['ok' => false, 'error' => 'Too many setup attempts from this IP. Please wait 15 minutes.'];
        }

        $status = $this->status($now, $indexCtime);
        if (!$status['requires_token']) {
            return ['ok' => true];
        }

        $expected = $status['mode'] === 'env' ? ($this->envToken() ?? '') : $this->ensureFileToken();
        $given = trim((string) $submittedToken);
        if ($expected === '' || $given === '' || !hash_equals($expected, $given)) {
            $this->throttle->recordFailure($bucket, self::WINDOW_SECONDS, $now);
            return ['ok' => false, 'error' => 'Invalid setup token.'];
        }

        $this->throttle->clear($bucket);
        return ['ok' => true];
    }

    public function consume(): void
    {
        if (is_file($this->tokenFile)) {
            @unlink($this->tokenFile);
        }
    }

    public function ensureFileToken(): string
    {
        $existing = $this->store->read($this->tokenFile, []);
        if (is_string($existing['token'] ?? null) && strlen($existing['token']) >= 32) {
            return $existing['token'];
        }
        $token = bin2hex(random_bytes(20));
        $this->store->write($this->tokenFile, [
            'token' => $token,
            'created_at' => gmdate('Y-m-d\TH:i:s\Z'),
            'note' => 'Copy this token into the WYSite installer form. This file is removed automatically after setup.',
        ]);
        return $token;
    }

    private function envToken(): ?string
    {
        $v = getenv('WYSITE_INSTALL_TOKEN');
        if (!is_string($v) || trim($v) === '') {
            return null;
        }
        return trim($v);
    }
}
