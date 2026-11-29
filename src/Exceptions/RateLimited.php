<?php

namespace Whilesmart\EntitlementsRevenueCat\Exceptions;

use RuntimeException;

class RateLimited extends RuntimeException
{
    public function __construct(public readonly int $retryAfter)
    {
        parent::__construct("RevenueCat rate limited the request; retry in {$retryAfter}s.");
    }
}
