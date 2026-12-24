<?php
declare(strict_types=1);

namespace WYSite\Controllers;

use WYSite\App;
use WYSite\Http\Flash;
use WYSite\Http\Request;
use WYSite\Http\Response;
use WYSite\Http\Router;
use WYSite\Security\Qr;
use WYSite\Security\Totp;
use WYSite\Security\WebAuthn;

/** Authenticator codes and passkeys: signing in with them, and setting them up under My Account. */
final class TwoStepController
{
    private const SETUP_SECONDS = 1800;

    public static function register(Router $router, App $app): void
    {
        $go = static fn(string $action): Response => Response::redirect($app->appUrl() . '/index.php?action=' . $action);
        $account = static fn(): Response => $go('settings&tab=account');
        $signIn = ['methods' => ['POST'], 'auth' => 'none', 'csrf' => true, 'session' => 'required'];
        $mine = ['methods' => ['POST'], 'auth' => 'user', 'csrf' => true, 'two_step_setup' => true];

        // ---- Signing in ----
        $router->add('login-code', static function (Request $req, ?array $user) use ($app, $go): Response {
            if ($user !== null) {
                return $go('pages');
            }
            $pending = $app->auth()->pendingUser();
            if ($pending === null) {
                return $go('login');
            }
            return Response::html($app->view()->renderAuth('auth/code', [
                'username' => $pending,
                'passkey' => self::passkeyOptions($app, $pending),
                'codes' => $app->auth()->signInMethods($pending)['two_step'],
            ], 'One more step — WYSite'));
        }, ['methods' => ['GET'], 'auth' => 'none', 'session' => 'required']);

        $router->add('login-code-submit', static function (Request $req) use ($app, $go): Response {
            $pending = (string) $app->auth()->pendingUser();
            $res = $app->auth()->submitCode($req->inputString('code'));
            if (!$res['ok']) {
                if ($pending !== '') {
                    $app->audit()->record($pending, 'login-code-failed', $pending, [], $req->clientIp());
                }
                Flash::error((string) $res['error']);
                return $go(!empty($res['expired']) ? 'login' : 'login-code');
            }
            $app->audit()->record($pending, 'login', $pending, ['with' => $res['recovery'] ? 'recovery code' : 'authenticator code'], $req->clientIp());
            if ($res['recovery']) {
                $left = $app->auth()->signInMethods($pending)['recovery_left'];
                Flash::info('You used a recovery code; ' . $left . ' left. If you lost a phone or other device, update your sign-in under My Account.');
            }
            return $go('pages');
        }, $signIn);

        $router->add('login-passkey', static function (Request $req) use ($app, $go): Response {
            $webauthn = WebAuthn::forRequest($app->absoluteSiteUrl());
            $res = $webauthn === null
                ? ['ok' => false, 'error' => 'Passkeys need a secure (https) address.']
                : $app->auth()->attemptPasskey($webauthn, [
                    'credential' => $req->inputString('credential'),
                    'client_data' => $req->inputString('client_data'),
                    'auth_data' => $req->inputString('auth_data'),
                    'signature' => $req->inputString('signature'),
                    'user_handle' => $req->inputString('user_handle'),
                ], $req->clientIp());
            if (!$res['ok']) {
                Flash::error((string) $res['error']);
                return $go($app->auth()->pendingUser() !== null ? 'login-code' : 'login');
            }
            $u = $res['user']['username'];
            $app->audit()->record($u, 'login', $u, ['with' => 'passkey'], $req->clientIp());
            return $go('pages');
        }, $signIn);

        // ---- My Account: authenticator codes ----
        $router->add('account-two-step-start', static function (Request $req, ?array $user) use ($app, $account): Response {
            if (!$app->auth()->verifyPassword($user['username'], $req->inputString('current_password'))) {
                Flash::error('Your current password is incorrect.');
            } elseif (!$app->auth()->signInMethods($user['username'])['two_step']) {
                $_SESSION['wysite_totp_setup'] = ['user' => $user['username'], 'secret' => Totp::newSecret(), 'at' => time()];
            }
            return $account();
        }, $mine);

        $router->add('account-two-step-confirm', static function (Request $req, ?array $user) use ($app, $account): Response {
            $setup = self::setup($user);
            if ($setup === null || $app->auth()->signInMethods($user['username'])['two_step']) {
                unset($_SESSION['wysite_totp_setup']);
                Flash::error('That setup expired. Nothing has changed; please start again.');
                return $account();
            }
            $codes = $app->auth()->enableTwoStep($user['username'], $setup['secret'], $req->inputString('code'));
            if ($codes === null) {
                Flash::error('That code didn’t match, so nothing has changed yet. Try the code showing now, and check that your phone sets its time automatically.');
                return $account();
            }
            unset($_SESSION['wysite_totp_setup']);
            $_SESSION['wysite_new_codes'] = $codes;
            $app->audit()->record($user['username'], 'two-step-on', $user['username'], [], $req->clientIp());
            Flash::success('Authenticator codes are on. Save the recovery codes below before you leave this page.');
            return $account();
        }, $mine);

        $router->add('account-two-step-cancel', static function () use ($account): Response {
            unset($_SESSION['wysite_totp_setup']);
            return $account();
        }, $mine);

        $router->add('account-two-step-off', static function (Request $req, ?array $user) use ($app, $account): Response {
            $error = $app->auth()->disableTwoStep($user['username'], $req->inputString('current_password'), $req->inputString('code'));
            if ($error !== null) {
                Flash::error($error);
                return $account();
            }
            $app->audit()->record($user['username'], 'two-step-off', $user['username'], [], $req->clientIp());
            Flash::success('Authenticator codes are off. Your password signs you in by itself again.');
            return $account();
        }, $mine);

        $router->add('account-two-step-codes', static function (Request $req, ?array $user) use ($app, $account): Response {
            $res = $app->auth()->renewRecoveryCodes($user['username'], $req->inputString('current_password'), $req->inputString('code'));
            if (isset($res['error'])) {
                Flash::error($res['error']);
                return $account();
            }
            $_SESSION['wysite_new_codes'] = $res['codes'];
            $app->audit()->record($user['username'], 'two-step-new-codes', $user['username'], [], $req->clientIp());
            Flash::success('These recovery codes replace your old ones.');
            return $account();
        }, $mine);

        // ---- My Account: passkeys ----
        // The password is checked before the browser makes a passkey, so a typo doesn't leave a useless one on the device.
        $router->add('account-passkey-options', static function (Request $req, ?array $user) use ($app): Response {
            $webauthn = WebAuthn::forRequest($app->absoluteSiteUrl());
            if ($webauthn === null) {
                return Response::json(['ok' => false, 'error' => 'Passkeys need a secure (https) address.'], 400);
            }
            if (!$app->auth()->verifyPassword($user['username'], $req->inputString('current_password'))) {
                return Response::json(['ok' => false, 'error' => 'Your current password is incorrect.'], 403);
            }
            return Response::json(['ok' => true, 'options' => $app->auth()->passkeyCreateOptions($user['username'], $webauthn, self::siteLabel($app))]);
        }, ['response' => 'json'] + $mine);

        $router->add('account-passkey-add', static function (Request $req, ?array $user) use ($app, $account): Response {
            try {
                $webauthn = WebAuthn::forRequest($app->absoluteSiteUrl()) ?? throw new \RuntimeException('Passkeys need a secure (https) address.');
                $app->auth()->addPasskey($user['username'], $webauthn, $req->inputString('client_data'), $req->inputString('attestation'), self::deviceLabel((string) $req->header('User-Agent')));
                $app->audit()->record($user['username'], 'passkey-add', $user['username'], [], $req->clientIp());
                Flash::success('Passkey added. You can use it the next time you sign in.');
            } catch (\Throwable $e) {
                Flash::error('The passkey was not saved: ' . $e->getMessage());
            }
            return $account();
        }, $mine);

        $router->add('account-passkey-remove', static function (Request $req, ?array $user) use ($app, $account): Response {
            try {
                if ($app->auth()->removePasskey($user['username'], $req->inputString('id'))) {
                    $app->audit()->record($user['username'], 'passkey-remove', $user['username'], [], $req->clientIp());
                    Flash::success('Passkey removed, and your other browsers are signed out.');
                }
            } catch (\RuntimeException $e) {
                Flash::error($e->getMessage());
            }
            return $account();
        }, $mine);

        $router->add('account-passkey-step', static function (Request $req, ?array $user) use ($app, $account): Response {
            $on = $req->inputBool('on', false);
            $password = $req->inputString('current_password');
            $res = $on
                ? $app->auth()->enablePasskeyStep($user['username'], $password, (string) WebAuthn::forRequest($app->absoluteSiteUrl())?->rpId())
                : ['error' => $app->auth()->disablePasskeyStep($user['username'], $password)];
            if (isset($res['error'])) {
                Flash::error($res['error']);
                return $account();
            }
            $app->audit()->record($user['username'], $on ? 'passkey-step-on' : 'passkey-step-off', $user['username'], [], $req->clientIp());
            if (!$on) {
                Flash::success('Your password no longer asks for your passkey.');
            } elseif ($res['codes'] !== []) {
                $_SESSION['wysite_new_codes'] = $res['codes'];
                Flash::success('Your password now asks for your passkey too. Save the recovery codes below before you leave this page.');
            } else {
                Flash::success('Your password now asks for your passkey too. Your recovery codes are the same as before.');
            }
            return $account();
        }, $mine);

        // ---- Settings → Users: someone lost their phone ----
        $router->add('settings-user-two-step-reset', static function (Request $req, ?array $user) use ($app, $go): Response {
            if (!$app->auth()->verifyPassword($user['username'], $req->inputString('current_password'))) {
                Flash::error('Your current administrator password is incorrect.');
                return $go('settings&tab=users');
            }
            try {
                $target = $req->inputString('username');
                $app->auth()->resetTwoStep($target);
                $app->audit()->record($user['username'], 'two-step-reset', $target, [], $req->clientIp());
                Flash::success('Removed codes and passkeys for "' . $target . '". They can sign in with their password.');
            } catch (\InvalidArgumentException $e) {
                Flash::error($e->getMessage());
            }
            return $go('settings&tab=users');
        }, ['methods' => ['POST'], 'auth' => 'admin', 'csrf' => true]);
    }

    /** What the My Account tab shows. @return array<string, mixed> */
    public static function accountData(App $app, array $user): array
    {
        $methods = $app->auth()->signInMethods($user['username']);
        $setup = $methods['two_step'] ? null : self::setup($user);
        if ($setup !== null) {
            $uri = Totp::uri($setup['secret'], $user['username'], self::siteLabel($app));
            $setup = ['uri' => $uri, 'secret' => Totp::grouped($setup['secret']), 'qr' => Qr::encode($uri)->svg(4, 'QR code for your authenticator app')];
        }
        $codes = $_SESSION['wysite_new_codes'] ?? null;
        unset($_SESSION['wysite_new_codes']); // shown once
        return [
            'methods' => $methods,
            'setup' => $setup,
            'new_codes' => is_array($codes) ? $codes : [],
            'passkey_host' => WebAuthn::forRequest($app->absoluteSiteUrl())?->rpId(),
        ];
    }

    /** What assets/passkeys.js needs to ask for a passkey, or null when there is nothing to offer. */
    public static function passkeyOptions(App $app, ?string $username = null): ?array
    {
        $webauthn = WebAuthn::forRequest($app->absoluteSiteUrl());
        if ($webauthn === null || !$app->auth()->hasPasskeys($webauthn->rpId())) {
            return null;
        }
        $allow = [];
        if ($username !== null) {
            foreach ($app->auth()->signInMethods($username)['passkeys'] as $p) {
                if ($p['rp_id'] === $webauthn->rpId()) {
                    $allow[] = $p['id'];
                }
            }
            if ($allow === []) {
                return null;
            }
        }
        return ['challenge' => $webauthn->challenge('get'), 'rpId' => $webauthn->rpId(), 'allow' => $allow];
    }

    /** A setup this person started and hasn't finished. @return array{secret: string}|null */
    private static function setup(array $user): ?array
    {
        $s = $_SESSION['wysite_totp_setup'] ?? null;
        return is_array($s) && $s['user'] === $user['username'] && $s['at'] > time() - self::SETUP_SECONDS ? $s : null;
    }

    /** The name authenticator apps and passkey prompts show. */
    private static function siteLabel(App $app): string
    {
        return trim(str_replace(':', ' ', (string) $app->settings()->get('site_name', 'My Site'))) . ' (WYSite)';
    }

    private static function deviceLabel(string $ua): string
    {
        $pick = static function (array $names, string $else) use ($ua): string {
            foreach ($names as $needle => $name) {
                if (str_contains($ua, $needle)) {
                    return $name;
                }
            }
            return $else;
        };
        return $pick(['Edg/' => 'Edge', 'Firefox/' => 'Firefox', 'FxiOS/' => 'Firefox', 'OPR/' => 'Opera', 'CriOS/' => 'Chrome', 'Chrome/' => 'Chrome', 'Safari/' => 'Safari'], 'Browser')
            . ' on ' . $pick(['iPhone' => 'iPhone', 'iPad' => 'iPad', 'Android' => 'Android', 'Windows' => 'Windows', 'Macintosh' => 'Mac', 'CrOS' => 'Chromebook', 'Linux' => 'Linux'], 'unknown device');
    }
}
