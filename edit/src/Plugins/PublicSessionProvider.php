<?php
declare(strict_types=1);

namespace WYSiteIWYG\Plugins;

/**
 * PLG-3: the visitor session behind public routes, supplied by the Members
 * plugin via Registrar::publicSession(). Without a provider, public POSTs are
 * protected by a signed double-submit cookie instead.
 */
interface PublicSessionProvider
{
    /** The signed-in member (the Members plugin's Member object), or null. */
    public function current(): ?object;

    /**
     * The CSRF token public forms must carry for this visitor. May return ''
     * when there is no member session; PublicContext then falls back to the
     * double-submit cookie token.
     */
    public function csrfToken(): string;
}
