<?php
defined('WYSITE_APP') || exit;

use WYSiteIWYG\Plugins\PluginManager;
use WYSiteIWYG\Plugins\PublicContext;
use WYSiteIWYG\Plugins\Registrar;
use WYSiteIWYG\Plugins\Request;
use WYSiteIWYG\Plugins\Response;

/*
 * Test fixture: a second plugin that only talks to the Members service
 * (the `members` service another plugin registered) and guards a page by group.
 */
return static function (Registrar $r): void {
    $r->publicRoute('lounge', static function (Request $req, PublicContext $ctx): Response {
        $members = PluginManager::active()?->service('members');
        if ($members === null) {
            return Response::text('no members service', 500);
        }
        if ($req->path() === '/info') {
            return Response::json([
                'groups' => $members->groups(),
                'login' => $members->loginUrl('/lounge/info'),
                'current' => $members->current()?->username,
            ]);
        }
        $member = $ctx->requireMember(['staff']);

        return Response::text('lounge for ' . $member->username . ' / ' . ($members->inGroup($member, 'staff') ? 'staff' : 'other'));
    });
};
