<?php
defined('WYSITE_APP') || exit;

use WYSiteIWYG\Plugins\PublicContext;
use WYSiteIWYG\Plugins\PublicSessionProvider;
use WYSiteIWYG\Plugins\Registrar;
use WYSiteIWYG\Plugins\Request;
use WYSiteIWYG\Plugins\Response;

/*
 * Test fixture: a member session provider. The visitor counts as signed in
 * when the request has the cookie stub_member=ann; the CSRF token is fixed.
 */
return static function (Registrar $r): void {
    $r->publicSession(new class implements PublicSessionProvider {
        public function current(): ?object
        {
            return ($_COOKIE['stub_member'] ?? '') === 'ann' ? (object) ['username' => 'ann', 'groups' => ['friends']] : null;
        }

        public function csrfToken(): string
        {
            return $this->current() !== null ? 'stub-member-token' : '';
        }
    });

    $r->service('members', new class {
        public function loginUrl(string $return): string
        {
            return '/club/login?return=' . rawurlencode($return);
        }

        public function inGroup(object $member, string $group): bool
        {
            return in_array($group, $member->groups, true);
        }
    });

    $r->publicRoute('club', static function (Request $req, PublicContext $ctx): Response {
        if ($req->path() === '/friends') {
            $member = $ctx->requireMember(['friends']);
            return Response::text('welcome ' . $member->username);
        }
        if ($req->path() === '/vip') {
            $ctx->requireMember(['vip']);
            return Response::text('vip');
        }
        if ($req->path() === '/post' && $req->isPost()) {
            return Response::text('posted');
        }

        return $ctx->notFound();
    }, ['index' => true]);
};
