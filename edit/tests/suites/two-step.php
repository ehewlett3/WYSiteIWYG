<?php
declare(strict_types=1);

/**
 * Authenticator codes, recovery codes and passkey storage. Signing in over HTTP is in browser/two-step.check.mjs.
 *
 * @var TestRunner $t
 * @var callable(): array{root: string, app: \WYSite\App} $newBox
 */

use WYSite\Security\Auth;
use WYSite\Security\RateLimiter;
use WYSite\Security\Totp;
use WYSite\Security\WebAuthn;
use WYSite\Storage\JsonStore;

echo "\n[7b] Two-step sign-in and passkeys\n";

$t->test('Totp matches RFC 6238, allows one step of clock drift and refuses used codes', static function (): void {
    $secret = Totp::base32('12345678901234567890');
    foreach ([59 => '287082', 1111111109 => '081804', 1234567890 => '005924', 20000000000 => '353130'] as $time => $code) {
        TestRunner::assertSame($code, Totp::code($secret, intdiv($time, 30)));
    }
    $now = 1234567890;
    $step = intdiv($now, 30);
    TestRunner::assertSame($step, Totp::verify($secret, '005 924', null, $now), 'spaces are fine');
    TestRunner::assertSame($step - 1, Totp::verify($secret, Totp::code($secret, $step - 1), null, $now));
    TestRunner::assertSame(null, Totp::verify($secret, Totp::code($secret, $step - 2), null, $now), 'two steps old');
    TestRunner::assertSame(null, Totp::verify($secret, '005924', $step, $now), 'already used');
    TestRunner::assertSame(null, Totp::verify($secret, '', null, $now));
});

$t->test('Codes: saved only after a correct one, need password and code to turn off, and never touch other accounts', static function () use ($newBox): void {
    $box = $newBox();
    $auth = $box['app']->auth();
    $file = $box['root'] . '/edit/storage/users.local.json';
    $read = static fn(): array => json_decode((string) file_get_contents($file), true);
    $auth->createUser('admin', 'Str0ngPassphrase!', true, firstOnly: true);
    $auth->createUser('ed', 'Ed1torPassphrase!');
    $before = $read();

    $secret = Totp::newSecret();
    $code = static fn(int $shift = 0): string => Totp::code($secret, intdiv(time(), 30) + $shift);
    TestRunner::assertSame(null, $auth->enableTwoStep('admin', $secret, '12345'));
    TestRunner::assertSame($before, $read(), 'a wrong code changes nothing');

    $codes = $auth->enableTwoStep('admin', $secret, $code(-1));
    TestRunner::assertSame(8, count(array_unique($codes ?? [])));
    $after = $read();
    TestRunner::assertSame($before['ed'], $after['ed'], 'another account is untouched');
    TestRunner::assertSame($before['admin']['password_hash'], $after['admin']['password_hash']);
    TestRunner::assertTrue($after['admin']['session_gen'] !== $before['admin']['session_gen'], 'other browsers are signed out');
    TestRunner::assertFalse(str_contains((string) file_get_contents($file), $codes[0]), 'recovery codes are stored hashed');

    $res = $auth->attemptLogin('admin', 'Str0ngPassphrase!', '198.51.100.1');
    TestRunner::assertTrue(!$res['ok'] && !empty($res['needs_code']) && !isset($res['user']), 'the password alone is not enough');
    TestRunner::assertTrue($auth->attemptLogin('ed', 'Ed1torPassphrase!', '198.51.100.1')['ok'], 'an account without codes signs in as before');

    TestRunner::assertTrue($auth->disableTwoStep('admin', 'wrong', $code()) !== null, 'needs the password');
    TestRunner::assertTrue($auth->disableTwoStep('admin', 'Str0ngPassphrase!', '000') !== null, 'needs a code');
    TestRunner::assertSame(null, $auth->disableTwoStep('admin', 'Str0ngPassphrase!', strtoupper($codes[3])), 'a recovery code does');
    TestRunner::assertTrue($auth->attemptLogin('admin', 'Str0ngPassphrase!', '198.51.100.1')['ok']);
    TestRunner::assertFalse(isset($read()['admin']['totp_secret']) || isset($read()['admin']['recovery_codes']));
});

$t->test('Codes: wrong ones are limited per account, and a reset always lets the person back in', static function () use ($newBox): void {
    $box = $newBox();
    $auth = $box['app']->auth();
    $auth->createUser('admin', 'Str0ngPassphrase!', true, firstOnly: true);
    $secret = Totp::newSecret();
    $auth->enableTwoStep('admin', $secret, Totp::code($secret, intdiv(time(), 30) - 1));
    for ($i = 0; $i < 6; $i++) {
        $auth->disableTwoStep('admin', 'Str0ngPassphrase!', 'nope');
    }
    $good = Totp::code($secret, intdiv(time(), 30));
    TestRunner::assertContains('Too many', (string) $auth->disableTwoStep('admin', 'Str0ngPassphrase!', $good));
    for ($i = 0; $i < 60; $i++) {
        $auth->attemptLogin('admin', 'guess', '203.0.113.' . $i);
    }
    TestRunner::assertContains('on this account', (string) $auth->attemptLogin('admin', 'Str0ngPassphrase!', '198.51.100.7')['error'], 'guesses from many addresses are limited');

    $auth->resetTwoStep('admin');
    TestRunner::assertTrue($auth->attemptLogin('admin', 'Str0ngPassphrase!', '198.51.100.7')['ok'], 'the reset lifts every limit on the account');
    TestRunner::assertThrows(static fn() => $auth->resetTwoStep('nobody'));
});

$t->test('Guessing at an account never locks out a browser its owner has used', static function () use ($newBox): void {
    $box = $newBox();
    $auth = $box['app']->auth();
    $auth->createUser('admin', 'Str0ngPassphrase!', true, firstOnly: true);
    $_COOKIE['wysite_device'] = str_repeat('ab', 32);
    try {
        TestRunner::assertTrue($auth->attemptLogin('admin', 'Str0ngPassphrase!', '198.51.100.1')['ok']);
        $mine = $_COOKIE['wysite_device'];
        unset($_COOKIE['wysite_device']);
        for ($i = 0; $i < 55; $i++) {
            $auth->attemptLogin('admin', 'guess', '203.0.113.' . $i);
        }
        TestRunner::assertFalse($auth->attemptLogin('admin', 'Str0ngPassphrase!', '198.51.100.1')['ok']);
        $_COOKIE['wysite_device'] = str_repeat('cd', 32);
        TestRunner::assertFalse($auth->attemptLogin('admin', 'Str0ngPassphrase!', '198.51.100.1')['ok'], 'a made-up cookie is no help');
        $_COOKIE['wysite_device'] = $mine;
        TestRunner::assertTrue($auth->attemptLogin('admin', 'Str0ngPassphrase!', '198.51.100.1')['ok']);
    } finally {
        unset($_COOKIE['wysite_device']);
    }
});

$t->test('require_two_step_for_admins: off by default, admins only, and codes cannot then be turned off', static function () use ($newBox): void {
    $box = $newBox();
    $box['app']->auth()->createUser('admin', 'Str0ngPassphrase!', true, firstOnly: true);
    $admin = ['username' => 'admin', 'is_admin' => true, 'role' => 'admin'];
    TestRunner::assertFalse($box['app']->auth()->mustSetUpTwoStep($admin));
    $strict = new Auth(new JsonStore($box['app']->fs()), $box['root'] . '/edit/storage', ['require_two_step_for_admins' => true], '/edit', '/');
    TestRunner::assertTrue($strict->mustSetUpTwoStep($admin));
    TestRunner::assertFalse($strict->mustSetUpTwoStep(['username' => 'ed', 'is_admin' => false, 'role' => 'editor']));
    $secret = Totp::newSecret();
    $codes = $strict->enableTwoStep('admin', $secret, Totp::code($secret, intdiv(time(), 30)));
    TestRunner::assertFalse($strict->mustSetUpTwoStep($admin));
    TestRunner::assertContains('requires', (string) $strict->disableTwoStep('admin', 'Str0ngPassphrase!', $codes[0]));
});

$t->test('Passkeys are offered only where browsers support them, and RateLimiter::attempt stops at the limit', static function () use ($newBox): void {
    foreach (['https://www.example.org/x' => 'www.example.org', 'http://localhost:8080' => 'localhost', 'http://example.org' => null, 'https://192.0.2.1' => null, 'https://[::1]' => null, '' => null] as $url => $rp) {
        TestRunner::assertSame($rp, WebAuthn::forRequest($url)?->rpId(), $url);
    }
    $box = $newBox();
    $limiter = new RateLimiter(new JsonStore($box['app']->fs()), $box['root'] . '/edit/storage/t.local.json');
    TestRunner::assertSame([true, true, false, false], array_map(static fn(): bool => $limiter->attempt('b', 2, 60), range(1, 4)));
});

$t->test('A half-finished sign-in ends after ten minutes, or when the account changes', static function () use ($newBox): void {
    $box = $newBox();
    $auth = $box['app']->auth();
    $auth->createUser('admin', 'Str0ngPassphrase!', true, firstOnly: true);
    $secret = Totp::newSecret();
    $auth->enableTwoStep('admin', $secret, Totp::code($secret, intdiv(time(), 30)));
    // Its own process: a session can't start here, after output.
    $script = 'ob_start(); require $argv[1] . "/bootstrap.php"; $a = new WYSite\App(dirname($argv[2]), $argv[2], "/edit", ""); $auth = $a->auth();
        session_save_path($argv[3]); $auth->attemptLogin("admin", "Str0ngPassphrase!", "198.51.100.1");
        $out = [$auth->currentUser(), $auth->pendingUser()];
        $was = $_SESSION["wysite_pending"]; $_SESSION["wysite_pending"]["at"] -= 601; $out[] = $auth->pendingUser();
        $_SESSION["wysite_pending"] = $was; $auth->updatePassword("admin", "An0therPassphrase!"); $out[] = $auth->pendingUser();
        ob_end_clean(); echo json_encode($out);';
    $cmd = [PHP_BINARY, '-r', $script, '--', dirname(__DIR__, 2), $box['root'] . '/edit', $box['root']];
    TestRunner::assertSame('[null,"admin",null,null]', (string) shell_exec(implode(' ', array_map(escapeshellarg(...), $cmd))));
});

$t->test('The CLI run as root gives replaced files back to their owner, so the web server can still read the accounts', static function () use ($newBox): void {
    $box = $newBox();
    $box['app']->auth()->createUser('admin', 'Str0ngPassphrase!', true, firstOnly: true);
    @unlink($box['root'] . '/edit/storage/users.local.json.lock');
    // Stand-ins for root's own functions, which the Filesystem class finds first in its namespace.
    $script = 'namespace WYSite\Storage; function posix_geteuid(): int { return 0; } function fileowner($p) { return 33; } function filegroup($p) { return 34; }
        $GLOBALS["calls"] = []; function lchown($p, $o) { $GLOBALS["calls"][] = [strtok(basename($p), "-"), $o]; return true; } function lchgrp($p, $g) { $GLOBALS["calls"][] = [strtok(basename($p), "-"), $g]; return true; }
        require $argv[1] . "/bootstrap.php"; $a = new \WYSite\App(dirname($argv[2]), $argv[2], "/edit", ""); $a->auth()->resetTwoStep("admin"); echo json_encode($GLOBALS["calls"]);';
    $cmd = [PHP_BINARY, '-r', $script, '--', dirname(__DIR__, 2), $box['root'] . '/edit'];
    TestRunner::assertSame('[["users.local.json.lock",34],["users.local.json.lock",33],[".wysite",34],[".wysite",33]]', (string) shell_exec(implode(' ', array_map(escapeshellarg(...), $cmd))));
});
