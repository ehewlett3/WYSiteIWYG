<?php
declare(strict_types=1);

namespace WYSiteIWYG;

use RuntimeException;

/**
 * INST-1: who may create the first administrator.
 *
 * - WYSITE_INSTALL_TOKEN set: the token is always required (strict mode).
 * - Otherwise, for 30 minutes after edit/index.php last changed (ctime, which
 *   uploads, unzips, git and rsync all reset), setup needs no token.
 * - After that the stored setup token is required, and re-uploading
 *   edit/index.php reopens the window.
 *
 * Install attempts are throttled per IP through LoginThrottle. The clock and
 * the file time are injectable for tests.
 */
final class InstallGate
{
    public const WINDOW_SECONDS = 1800;

    private string $indexFile;
    private LoginThrottle $throttle;
    /** @var callable():int */
    private $clock;
    /** @var callable(string):(int|false) */
    private $fileTime;

    public function __construct(string $indexFile, LoginThrottle $throttle, ?callable $clock = null, ?callable $fileTime = null)
    {
        $this->indexFile = $indexFile;
        $this->throttle = $throttle;
        $this->clock = $clock ?? static fn(): int => time();
        $this->fileTime = $fileTime ?? static function (string $path): int|false {
            clearstatcache(true, $path);
            return @filectime($path);
        };
    }

    public static function throttleFor(string $storePath): LoginThrottle
    {
        // Five failed attempts per address per 15 minutes.
        return new LoginThrottle($storePath, 900, 5, 5);
    }

    /** Seconds left in the open window, or 0 when it is closed. */
    public function windowSecondsLeft(): int
    {
        $changed = ($this->fileTime)($this->indexFile);
        if ($changed === false) {
            return 0;
        }
        $age = ($this->clock)() - (int) $changed;
        // A little future skew is tolerated; a far-future ctime is not trusted.
        if ($age < -300 || $age >= self::WINDOW_SECONDS) {
            return 0;
        }

        return self::WINDOW_SECONDS - max(0, $age);
    }

    public function isWindowOpen(): bool
    {
        return $this->windowSecondsLeft() > 0;
    }

    /** Whether the installer must ask for the setup token. */
    public function tokenRequired(bool $strictEnvironment): bool
    {
        return $strictEnvironment || !$this->isWindowOpen();
    }

    /** @throws RuntimeException when this address has failed too often */
    public function ensureAllowed(string $ip): void
    {
        try {
            $this->throttle->ensureAllowed('install', $ip);
        } catch (RuntimeException) {
            throw new RuntimeException('Too many setup attempts from this address. Please wait about 15 minutes and try again.');
        }
    }

    public function recordFailure(string $ip): void
    {
        $this->throttle->recordFailure('install', $ip);
    }
}
