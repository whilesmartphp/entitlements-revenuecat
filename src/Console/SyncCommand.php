<?php

namespace Whilesmart\EntitlementsRevenueCat\Console;

use Illuminate\Console\Command;
use Whilesmart\Entitlements\Enums\SubscriptionStatus;
use Whilesmart\Entitlements\Models\Subscription;
use Whilesmart\EntitlementsRevenueCat\Jobs\SyncCustomer;
use Whilesmart\EntitlementsRevenueCat\Models\Customer;
use Whilesmart\EntitlementsRevenueCat\SubscriptionSync;

class SyncCommand extends Command
{
    protected $signature = 'revenuecat:sync
        {app_user_id? : Sync one customer now}
        {--all : Queue a sync for every customer whose RevenueCat access is open}';

    protected $description = 'Refresh access from RevenueCat';

    public function handle(SubscriptionSync $sync): int
    {
        if ($id = $this->argument('app_user_id')) {
            $customer = Customer::where('app_user_id', $id)->first();
            if ($customer === null) {
                $this->error('No customer has that app user id.');

                return self::FAILURE;
            }

            $subscription = $sync->sync($customer);
            $this->info($subscription === null ? 'No RevenueCat access.' : "Status: {$subscription->status->value}");

            return self::SUCCESS;
        }

        if (! $this->option('all')) {
            $this->error('Pass an app user id or --all.');

            return self::FAILURE;
        }

        $model = config('entitlements.models.subscription', Subscription::class);
        $queued = 0;

        $model::query()
            ->where('metadata->provider', SubscriptionSync::PROVIDER)
            ->whereIn('status', SubscriptionStatus::entitled())
            ->each(function (Subscription $subscription) use (&$queued) {
                $customer = Customer::where('owner_type', $subscription->owner_type)
                    ->where('owner_id', $subscription->owner_id)->first();
                if ($customer !== null) {
                    SyncCustomer::dispatch($customer);
                    $queued++;
                }
            });

        $this->info("Queued {$queued} syncs.");

        return self::SUCCESS;
    }
}
