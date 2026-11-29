<?php

namespace Whilesmart\EntitlementsRevenueCat\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Throwable;
use Whilesmart\EntitlementsRevenueCat\Exceptions\RateLimited;
use Whilesmart\EntitlementsRevenueCat\Models\Customer;
use Whilesmart\EntitlementsRevenueCat\Models\WebhookEvent;
use Whilesmart\EntitlementsRevenueCat\SubscriptionSync;

class SyncCustomer implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 6;

    public int $uniqueFor = 300;

    public function __construct(public Customer $customer, public ?WebhookEvent $event = null)
    {
        $this->onQueue(config('entitlements-revenuecat.queue'));
    }

    public function uniqueId(): string
    {
        return $this->customer->app_user_id;
    }

    /** @return array<int, int> */
    public function backoff(): array
    {
        return [30, 120, 600, 1800, 3600];
    }

    public function handle(SubscriptionSync $sync): void
    {
        try {
            $sync->sync($this->customer);
        } catch (RateLimited $e) {
            $this->release($e->retryAfter);

            return;
        }

        $this->event?->finish('synced');
    }

    public function failed(Throwable $e): void
    {
        $this->event?->update(['error' => $e->getMessage()]);
    }
}
