<?php
declare(strict_types=1);

namespace WYSiteIWYG\PluginMembers;

defined('WYSITE_APP') || exit;

use WYSiteIWYG\Plugins\PublicSessionProvider;

/** Feeds PublicContext::member()/csrfToken() from the member session. */
final class SessionProvider implements PublicSessionProvider
{
    public function __construct(private MembersApi $api)
    {
    }

    public function current(): ?object
    {
        return $this->api->current();
    }

    public function csrfToken(): string
    {
        return $this->api->csrfToken();
    }
}
