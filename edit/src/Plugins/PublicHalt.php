<?php
declare(strict_types=1);

namespace WYSiteIWYG\Plugins;

use RuntimeException;

/** PLG-3: thrown by PublicContext::requireMember() and friends to answer early. */
final class PublicHalt extends RuntimeException
{
    public function __construct(public readonly Response $response)
    {
        parent::__construct('Public route stopped with HTTP ' . $response->status() . '.');
    }
}
