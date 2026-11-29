<?php

namespace Whilesmart\EntitlementsRevenueCat;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Whilesmart\Entitlements\Enums\SubscriptionStatus;
use Whilesmart\Entitlements\Models\Plan;
use Whilesmart\Entitlements\Models\Subscription;
use Whilesmart\EntitlementsRevenueCat\Events\SubscriptionSynced;
use Whilesmart\EntitlementsRevenueCat\Models\Customer;

/**
 * Mirrors a customer's RevenueCat access onto one entitlement subscription,
 * marked as RevenueCat's own so other providers' subscriptions are untouched.
 * Access comes only from RevenueCat's gives_access flag, never from an event
 * type or a status.
 */
class SubscriptionSync
{
    public const PROVIDER = 'revenuecat';

    public function __construct(private RevenueCatClient $client) {}

    public function sync(Customer $customer): ?Subscription
    {
        $owner = $customer->owner;
        if ($owner === null) {
            return null;
        }

        $subscriptions = $this->client->subscriptions($customer->app_user_id);
        $granting = $this->granting($subscriptions);

        $subscription = DB::transaction(function () use ($owner, $granting) {
            $existing = static::subscriptionFor($owner, lock: true);

            if ($granting === null) {
                if ($existing !== null && $existing->status !== SubscriptionStatus::Canceled) {
                    $existing->update([
                        'status' => SubscriptionStatus::Canceled,
                        'metadata' => array_merge($existing->metadata ?? [], ['last_synced_at' => now()->toIso8601String()]),
                    ]);
                }

                return $existing;
            }

            $attributes = [
                'plan_id' => $this->planFor($granting['product_id'] ?? null)->getKey(),
                'status' => ($granting['status'] ?? null) === 'trialing' ? SubscriptionStatus::Trialing : SubscriptionStatus::Active,
                'current_period_start' => $this->time($granting['current_period_starts_at'] ?? null),
                'current_period_end' => $this->accessEnd($granting['current_period_ends_at'] ?? null),
                'metadata' => array_merge($existing?->metadata ?? [], [
                    'provider' => self::PROVIDER,
                    'revenuecat_subscription_id' => $granting['id'] ?? null,
                    'product_id' => $granting['product_id'] ?? null,
                    'store' => $granting['store'] ?? null,
                    'environment' => $granting['environment'] ?? null,
                    'revenuecat_status' => $granting['status'] ?? null,
                    'auto_renewal_status' => $granting['auto_renewal_status'] ?? null,
                    'pending_payment' => $granting['pending_payment'] ?? null,
                    'pending_changes' => $granting['pending_changes'] ?? null,
                    'management_url' => $granting['management_url'] ?? null,
                    'last_synced_at' => now()->toIso8601String(),
                ]),
            ];

            if ($existing !== null) {
                $existing->update($attributes);

                return $existing;
            }

            return static::subscriptionModel()::create(array_merge($attributes, [
                'owner_type' => $owner->getMorphClass(),
                'owner_id' => $owner->getKey(),
            ]));
        });

        SubscriptionSynced::dispatch($customer, $subscription, $granting !== null);

        return $subscription;
    }

    public static function subscriptionFor($owner, bool $lock = false): ?Subscription
    {
        $query = static::subscriptionModel()::query()
            ->where('owner_type', $owner->getMorphClass())
            ->where('owner_id', $owner->getKey())
            ->where('metadata->provider', self::PROVIDER)
            ->latest('id');

        return ($lock ? $query->lockForUpdate() : $query)->first();
    }

    /**
     * The subscription that grants the configured entitlement and runs the
     * longest. One with no period end (an indefinite pause or grant) runs
     * longest of all.
     *
     * @param  array<int, array<string, mixed>>  $subscriptions
     */
    private function granting(array $subscriptions): ?array
    {
        $entitlement = config('entitlements-revenuecat.entitlement');

        $granting = array_filter($subscriptions, fn (array $subscription) => ($subscription['gives_access'] ?? false) === true
            && in_array($entitlement, array_column($subscription['entitlements']['items'] ?? [], 'lookup_key'), true));

        usort($granting, fn (array $a, array $b) => ($b['current_period_ends_at'] ?? PHP_INT_MAX) <=> ($a['current_period_ends_at'] ?? PHP_INT_MAX));

        return $granting[0] ?? null;
    }

    private function planFor(?string $productId): Plan
    {
        $key = config('entitlements-revenuecat.plans')[$productId] ?? config('entitlements-revenuecat.default_plan');
        $model = config('entitlements.models.plan', Plan::class);
        $plan = filled($key) ? $model::where('key', $key)->first() : null;

        if ($plan === null) {
            throw new RuntimeException("No plan is configured for RevenueCat product [{$productId}].");
        }

        return $plan;
    }

    /**
     * While RevenueCat still gives access after the period end (a grace
     * period), the subscription stays open until a later sync closes it.
     */
    private function accessEnd(?int $milliseconds): ?Carbon
    {
        $end = $this->time($milliseconds);

        return $end?->isFuture() ? $end : null;
    }

    private function time(?int $milliseconds): ?Carbon
    {
        return $milliseconds === null ? null : Carbon::createFromTimestampMs($milliseconds);
    }

    /** @return class-string<Subscription> */
    private static function subscriptionModel(): string
    {
        return config('entitlements.models.subscription', Subscription::class);
    }
}
