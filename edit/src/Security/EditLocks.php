<?php
declare(strict_types=1);

namespace WYSite\Security;

use WYSite\Storage\JsonStore;

/**
 * Advisory edit locks (120s TTL) to warn editors when someone else is actively editing a page.
 */
final class EditLocks
{
    private const TTL_SECONDS = 120;
    private readonly string $locksDir;

    public function __construct(
        private readonly JsonStore $store,
        string $storageDir,
    ) {
        $this->locksDir = rtrim($storageDir, '/') . '/locks';
    }

    /** @return array{holder: string, expires_at: int}|null */
    public function activeFor(string $pageKey, ?string $ignoreUser = null): ?array
    {
        $file = $this->lockFile($pageKey);
        $data = $this->store->read($file, []);
        $expires = (int) ($data['expires_at'] ?? 0);
        $holder = (string) ($data['holder'] ?? '');
        if ($holder === '' || $expires < time()) {
            if (is_file($file)) {
                @unlink($file);
            }
            return null;
        }
        if ($ignoreUser !== null && $holder === $ignoreUser) {
            return null;
        }
        return ['holder' => $holder, 'expires_at' => $expires];
    }

    /** @return array{acquired: bool, holder: string} */
    public function acquire(string $pageKey, string $username): array
    {
        $existing = $this->activeFor($pageKey, $username);
        if ($existing !== null) {
            return ['acquired' => false, 'holder' => $existing['holder']];
        }
        $this->store->write($this->lockFile($pageKey), [
            'holder' => $username,
            'page' => $pageKey,
            'expires_at' => time() + self::TTL_SECONDS,
        ]);
        return ['acquired' => true, 'holder' => $username];
    }

    public function release(string $pageKey, string $username): void
    {
        $file = $this->lockFile($pageKey);
        if (!is_file($file)) {
            return;
        }
        $data = $this->store->read($file, []);
        if (($data['holder'] ?? '') === $username) {
            @unlink($file);
        }
    }

    private function lockFile(string $pageKey): string
    {
        return $this->locksDir . '/' . sha1($pageKey) . '.json';
    }
}
