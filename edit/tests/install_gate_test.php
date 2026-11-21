<?php
declare(strict_types=1);

use WYSiteIWYG\InstallGate;
use function WYSiteIWYG\Tests\assert_false;
use function WYSiteIWYG\Tests\assert_same;
use function WYSiteIWYG\Tests\assert_throws;
use function WYSiteIWYG\Tests\assert_true;
use function WYSiteIWYG\Tests\scratch_dir;
use function WYSiteIWYG\Tests\test;

function install_gate(int &$now, int &$changed, ?string $dir = null): InstallGate
{
    $dir ??= scratch_dir();
    return new InstallGate(
        $dir . '/index.php',
        InstallGate::throttleFor($dir . '/install-throttle.local.php'),
        static function () use (&$now): int {
            return $now;
        },
        static function () use (&$changed): int {
            return $changed;
        }
    );
}

test('INST-1: the install window is open for 30 minutes after edit/index.php changed', function (): void {
    $now = 1_800_000_000;
    $changed = $now - 60;
    $gate = install_gate($now, $changed);
    assert_true($gate->isWindowOpen());
    assert_false($gate->tokenRequired(false), 'plain form inside the window');
    assert_same(1740, $gate->windowSecondsLeft());

    $now = $changed + 1799;
    assert_true($gate->isWindowOpen(), 'still open one second before the deadline');
    $now = $changed + 1800;
    assert_false($gate->isWindowOpen(), 'closed at 30 minutes');
    assert_true($gate->tokenRequired(false), 'token form once closed');

    // Re-uploading edit/index.php (a new change time) reopens it.
    $changed = $now - 5;
    assert_true($gate->isWindowOpen());
    assert_false($gate->tokenRequired(false));
});

test('INST-1: WYSITE_INSTALL_TOKEN forces strict mode even inside the window', function (): void {
    $now = 1_800_000_000;
    $changed = $now;
    $gate = install_gate($now, $changed);
    assert_true($gate->isWindowOpen());
    assert_true($gate->tokenRequired(true));
});

test('INST-1: a missing or far-future file time never opens the window; real ctime works', function (): void {
    $now = 1_800_000_000;
    $changed = $now + 7200;
    assert_false(install_gate($now, $changed)->isWindowOpen(), 'a ctime far in the future is not trusted');

    $dir = scratch_dir();
    $missing = new InstallGate($dir . '/missing.php', InstallGate::throttleFor($dir . '/t.local.php'));
    assert_false($missing->isWindowOpen(), 'no file, no window');

    file_put_contents($dir . '/index.php', '<?php');
    $real = new InstallGate($dir . '/index.php', InstallGate::throttleFor($dir . '/t.local.php'));
    assert_true($real->isWindowOpen(), 'a just-written file opens the window by its real ctime');
    $later = new InstallGate($dir . '/index.php', InstallGate::throttleFor($dir . '/t.local.php'), static fn(): int => time() + 3600);
    assert_false($later->isWindowOpen());
});

test('INST-1: install attempts are throttled per IP', function (): void {
    $now = 1_800_000_000;
    $changed = $now;
    $gate = install_gate($now, $changed);
    for ($i = 0; $i < 5; $i++) {
        $gate->ensureAllowed('203.0.113.9');
        $gate->recordFailure('203.0.113.9');
    }
    assert_throws(fn() => $gate->ensureAllowed('203.0.113.9'), 'Too many setup attempts');
    $gate->ensureAllowed('198.51.100.4');
});
