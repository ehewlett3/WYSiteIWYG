<?php
declare(strict_types=1);

namespace WYSiteIWYG\PluginMembers;

defined('WYSITE_APP') || exit;

use Closure;
use InvalidArgumentException;
use RuntimeException;
use WYSiteIWYG\LoginThrottle;
use WYSiteIWYG\Plugins\PublicContext;
use WYSiteIWYG\Plugins\Request;
use WYSiteIWYG\Plugins\Response;

/** The public routes under /members/: login, logout, account, register, reset and the folder gate. */
final class Controller
{
    /** @param Closure(string, string): bool $verifyEditor */
    public function __construct(private MembersApi $api, private Closure $verifyEditor)
    {
    }

    public function handle(Request $req, PublicContext $ctx): Response
    {
        $segments = $req->segments();
        $route = $segments[0] ?? '';
        $response = match ($route) {
            '', 'account' => $this->account($req, $ctx),
            'login' => $this->login($req, $ctx),
            'logout' => $this->logout($req, $ctx),
            'register' => $this->register($req, $ctx),
            'reset' => $this->reset($req, $ctx),
            'gate' => $this->gate($req, $ctx),
            default => $ctx->notFound(),
        };
        // The session slid: keep the browser's cookie as long-lived as the server side.
        if ($this->api->refreshed() && ($token = $this->api->currentToken()) !== null) {
            $this->sendCookie($ctx, $token, $this->api->runtime()->now() + Sessions::LIFETIME);
        }

        return $response;
    }

    // ------------------------------------------------------------ login / logout

    private function login(Request $req, PublicContext $ctx): Response
    {
        $baseUrl = $this->api->runtime()->baseUrl();
        $return = MembersApi::safeReturn((string) ($req->post('return') ?? $req->query('return', '')), $baseUrl, '');
        $error = '';
        $username = '';
        if ($req->isPost()) {
            $username = trim((string) $req->post('username', ''));
            try {
                $member = $this->loginService($ctx)->attempt($username, (string) $req->post('password', ''), (string) $req->server('REMOTE_ADDR', 'unknown'));
                $this->signIn($ctx, $req, $member);

                return $ctx->redirect($return !== '' ? $return : $ctx->url('account'));
            } catch (RuntimeException $failure) {
                $error = $failure->getMessage();
            }
        } elseif ($this->api->current() !== null) {
            return $ctx->redirect($return !== '' ? $return : $ctx->url('account'));
        }
        $notice = match ((string) $req->query('notice', '')) {
            'reset' => 'Your password was changed. Sign in with the new one.',
            'registered' => 'Your account was created. An administrator has to approve it before you can sign in.',
            'signedout' => 'You are signed out.',
            default => '',
        };

        return $ctx->page('Sign in', View::render('login', [
            'action' => $ctx->url('login'),
            'csrf' => $ctx->csrfField(),
            'return' => $return,
            'username' => $username,
            'error' => $error,
            'notice' => $notice,
            'canRegister' => $this->registrationMode($ctx) === 'approval',
            'registerUrl' => $ctx->url('register'),
        ]), ['status' => $error !== '' ? 401 : 200]);
    }

    private function logout(Request $req, PublicContext $ctx): Response
    {
        if (!$req->isPost()) {
            return $ctx->redirect($ctx->url('account'));
        }
        $token = $this->api->currentToken() ?? (string) $req->cookie(Sessions::COOKIE);
        if ($token !== '') {
            $this->api->sessions()->destroy($token);
        }
        $this->api->forget();
        $ctx->setCookie(Sessions::COOKIE, '', ['expires' => time() - 86400]);

        return $ctx->redirect($ctx->url('login', ['notice' => 'signedout']));
    }

    /** Start a fresh session for $member; any session the browser already had is dropped (rotation). */
    private function signIn(PublicContext $ctx, Request $req, Member $member): void
    {
        $old = (string) $req->cookie(Sessions::COOKIE);
        if ($old !== '') {
            $this->api->sessions()->destroy($old);
        }
        $session = $this->api->sessions()->create($member->id);
        $this->api->forget();
        $this->sendCookie($ctx, $session['token'], $session['expires']);
    }

    private function sendCookie(PublicContext $ctx, string $token, int $expires): void
    {
        $ctx->setCookie(Sessions::COOKIE, $token, ['expires' => $expires]);
    }

    // ------------------------------------------------------------ account

    private function account(Request $req, PublicContext $ctx): Response
    {
        $member = $this->api->current();
        if ($member === null) {
            return $ctx->redirect($this->api->loginUrl($ctx->url('account')));
        }
        $notice = '';
        $error = '';
        if ($req->isPost() && $member->source === 'local') {
            try {
                if ($req->post('do') === 'password') {
                    $new = (string) $req->post('password', '');
                    if (!hash_equals($new, (string) $req->post('password2', ''))) {
                        throw new InvalidArgumentException('The two new passwords do not match.');
                    }
                    if (!$this->api->accounts()->passwordMatches($member->id, (string) $req->post('current', ''))) {
                        throw new InvalidArgumentException('The current password is wrong.');
                    }
                    $this->api->accounts()->setPassword($member->id, $new);
                    // Every other device is signed out; this one stays.
                    $this->api->sessions()->destroyForMember($member->id, $this->api->currentToken());
                    $notice = 'Password changed. Other devices were signed out.';
                } else {
                    $this->api->accounts()->update($member->id, ['display_name' => (string) $req->post('display_name', ''), 'email' => (string) $req->post('email', '')]);
                    $notice = 'Saved.';
                }
                $member = $this->api->accounts()->find($member->id) ?? $member;
            } catch (InvalidArgumentException $failure) {
                $error = $failure->getMessage();
            }
        }

        return $ctx->page('Your account', View::render('account', [
            'member' => $member, 'action' => $ctx->url('account'), 'logoutAction' => $ctx->url('logout'), 'csrf' => $ctx->csrfField(),
            'minPassword' => Accounts::MIN_PASSWORD, 'notice' => $notice, 'error' => $error,
        ]));
    }

    // ------------------------------------------------------------ register

    private function register(Request $req, PublicContext $ctx): Response
    {
        $accounts = $this->api->accounts();
        $token = (string) ($req->post('invite') ?? $req->query('invite', ''));
        $invite = $token !== '' ? $accounts->peekInvite($token) : null;
        $approval = $this->registrationMode($ctx) === 'approval';
        if ($invite === null && !$approval) {
            $message = $token !== '' ? 'This invitation link is no longer valid. Ask for a new one.' : 'Registration is closed. Ask the site owner for an invitation.';

            return $ctx->page('Create an account', '<section class="members-form"><h1>Create an account</h1><p>' . htmlspecialchars($message, ENT_QUOTES) . '</p></section>', ['status' => 403]);
        }
        $vars = ['username' => '', 'displayName' => '', 'email' => '', 'error' => ''];
        if ($req->isPost()) {
            $vars = ['username' => trim((string) $req->post('username', '')), 'displayName' => (string) $req->post('display_name', ''), 'email' => (string) $req->post('email', ''), 'error' => ''];
            try {
                $password = (string) $req->post('password', '');
                if (!hash_equals($password, (string) $req->post('password2', ''))) {
                    throw new InvalidArgumentException('The two passwords do not match.');
                }
                Accounts::assertUsername($vars['username']);
                Accounts::assertPassword($password);
                $groups = [];
                if ($invite !== null) {
                    $groups = $accounts->consumeInvite($token) ?? throw new InvalidArgumentException('This invitation link was just used. Ask for a new one.');
                }
                try {
                    $member = $accounts->create($vars['username'], $password, [
                        'email' => $vars['email'], 'display_name' => $vars['displayName'], 'groups' => $groups,
                        'status' => $invite !== null ? 'active' : 'pending',
                    ]);
                } catch (\Throwable $failure) {
                    if ($invite !== null) {
                        $accounts->releaseInvite($token); // a typo must not burn the one-time link
                    }
                    throw $failure;
                }
                if ($member->status !== 'active') {
                    return $ctx->redirect($ctx->url('login', ['notice' => 'registered']));
                }
                $this->signIn($ctx, $req, $member);

                return $ctx->redirect($ctx->url('account'));
            } catch (InvalidArgumentException $failure) {
                $vars['error'] = $failure->getMessage();
            }
        }

        return $ctx->page('Create an account', View::render('register', $vars + [
            'action' => $ctx->url('register'), 'csrf' => $ctx->csrfField(), 'invite' => $invite !== null ? $token : '',
            'pendingNote' => $invite === null, 'minPassword' => Accounts::MIN_PASSWORD, 'loginUrl' => $ctx->url('login'),
        ]), ['status' => $vars['error'] !== '' ? 422 : 200]);
    }

    // ------------------------------------------------------------ reset

    private function reset(Request $req, PublicContext $ctx): Response
    {
        $accounts = $this->api->accounts();
        $token = (string) ($req->post('token') ?? $req->query('token', ''));
        if ($accounts->peekReset($token) === null) {
            return $ctx->page('Reset your password', '<section class="members-form"><h1>Reset your password</h1><p>This reset link is no longer valid. Ask the site owner for a new one.</p></section>', ['status' => 403]);
        }
        $error = '';
        if ($req->isPost()) {
            try {
                $password = (string) $req->post('password', '');
                if (!hash_equals($password, (string) $req->post('password2', ''))) {
                    throw new InvalidArgumentException('The two passwords do not match.');
                }
                Accounts::assertPassword($password);
                $memberId = $accounts->consumeReset($token) ?? throw new InvalidArgumentException('This reset link was just used. Ask for a new one.');
                $accounts->setPassword($memberId, $password);
                $this->api->sessions()->destroyForMember($memberId);

                return $ctx->redirect($ctx->url('login', ['notice' => 'reset']));
            } catch (InvalidArgumentException $failure) {
                $error = $failure->getMessage();
            }
        }

        return $ctx->page('Reset your password', View::render('reset', [
            'action' => $ctx->url('reset'), 'csrf' => $ctx->csrfField(), 'token' => $token, 'minPassword' => Accounts::MIN_PASSWORD, 'error' => $error,
        ]), ['status' => $error !== '' ? 422 : 200]);
    }

    // ------------------------------------------------------------ gate (MEM-3)

    private function gate(Request $req, PublicContext $ctx): Response
    {
        if (!in_array($req->method(), ['GET', 'HEAD'], true)) {
            return Response::text('Method not allowed.', 405)->withHeader('Allow', 'GET, HEAD');
        }
        $raw = $this->rawGatePath($req);
        $segments = StaticFiles::segments($raw);
        if ($segments === null) {
            return $ctx->notFound(); // traversal, encoded tricks, dotfiles, PHP source
        }
        $folders = $this->folders($ctx);
        $match = $folders->match(implode('/', $segments));
        if ($match === null) {
            return $ctx->notFound(); // only folders marked protected are ever served
        }
        [$folder, $rest] = $match;
        $groups = (array) $folders->groupsOf($folder);
        $public = rtrim($ctx->siteBaseUrl(), '/') . '/' . $folder . ($rest !== '' ? '/' . implode('/', array_map('rawurlencode', explode('/', $rest))) : '/');

        $member = $this->api->current();
        if ($member === null) {
            return $this->wantsHtml($req)
                ? $ctx->redirect($this->api->loginUrl($public . ($req->server('QUERY_STRING', '') !== '' ? '?' . $req->server('QUERY_STRING') : '')))
                : Response::text('Please sign in.', 403);
        }
        if ($groups !== []) {
            $allowed = false;
            foreach ($groups as $group) {
                $allowed = $allowed || $member->inGroup($group);
            }
            if (!$allowed) {
                return Response::text('You do not have access to this folder.', 403);
            }
        }

        $path = StaticFiles::locate($folders->dir($folder), $rest === '' ? [] : explode('/', $rest));
        if ($path === null) {
            return $ctx->notFound();
        }
        if (is_dir($path)) {
            if ($rest !== '' && !str_ends_with($this->rawUriPath($req), '/')) {
                return $ctx->redirect($public . '/', 302);
            }
            foreach (['index.html', 'index.htm'] as $index) {
                if (is_file($path . '/' . $index)) {
                    return StaticFiles::respond($req, $path . '/' . $index);
                }
            }
            if (is_file($path . '/index.php')) {
                return $ctx->redirect(rtrim($public, '/') . '/index.php', 302);
            }

            return $ctx->notFound();
        }

        return StaticFiles::respond($req, $path);
    }

    /** The path below /gate/ as the server saw it (before dot segments were dropped). */
    private function rawGatePath(Request $req): string
    {
        $pathInfo = (string) $req->server('PATH_INFO', '');
        if ($pathInfo !== '' && $pathInfo !== '/') {
            $path = $pathInfo;
        } elseif (($uri = $this->rawUriPath($req)) !== '' && ($at = strpos($uri, '/gate/')) !== false) {
            $path = rawurldecode(substr($uri, $at + 5));
        } else {
            $path = $req->path();
        }
        $path = '/' . ltrim($path, '/');

        return str_starts_with($path, '/gate/') ? substr($path, 5) : '';
    }

    private function rawUriPath(Request $req): string
    {
        return (string) parse_url((string) $req->server('REQUEST_URI', ''), PHP_URL_PATH);
    }

    private function wantsHtml(Request $req): bool
    {
        if ($req->wantsJson()) {
            return false;
        }
        $dest = strtolower((string) $req->header('Sec-Fetch-Dest'));
        if ($dest !== '') {
            return in_array($dest, ['document', 'iframe', 'frame'], true);
        }

        return str_contains((string) $req->header('Accept'), 'text/html');
    }

    // ------------------------------------------------------------ helpers

    private function registrationMode(PublicContext $ctx): string
    {
        $mode = (string) $ctx->plugin()->settings()->get('registration', 'closed');

        return in_array($mode, ['closed', 'invite', 'approval'], true) ? $mode : 'closed';
    }

    private function folders(PublicContext $ctx): Folders
    {
        return new Folders($ctx->plugin()->storage(), $ctx->plugin()->rootPath(), $this->api->runtime()->baseUrl());
    }

    private function loginService(PublicContext $ctx): Login
    {
        return new Login($this->api->accounts(), new LoginThrottle(Login::throttleFile($ctx->plugin()->storage()->dir())), $this->verifyEditor);
    }
}
