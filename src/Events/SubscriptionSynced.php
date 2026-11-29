<?php

namespace Whilesmart\EntitlementsRevenueCat\Events;

use Illuminate\Foundation\Events\Dispatchable;
use Whilesmart\Entitlements\Models\Subscription;
use Whilesmart\EntitlementsRevenueCat\Models\Customer;

class SubscriptionSynced
{
    use Dispatchable;

    public function __construct(
        public readonly Customer $customer,
        public readonly ?Subscription $subscription,
        public readonly bool $access,
    ) {}
}
