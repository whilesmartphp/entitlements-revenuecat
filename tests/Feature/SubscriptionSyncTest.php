<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Http;
use RuntimeException;
use Tests\TestCase;
use Whilesmart\Entitlements\Enums\SubscriptionStatus;
use Whilesmart\Entitlements\Models\Plan;
use Whilesmart\Entitlements\Models\Subscription;
use Whilesmart\EntitlementsRevenueCat\Exceptions\RateLimited;
use Whilesmart\EntitlementsRevenueCat\Models\Customer;
use Whilesmart\EntitlementsRevenueCat\SubscriptionSync;

class SubscriptionSyncTest extends TestCase
{
    public function test_a_grace_period_keeps_access_past_the_period_end(): void
    {
        $customer = $this->customer();
        $this->revenueCatReturns($customer, [$this->subscription('subscription-active', $customer, [
            'status' => 'in_grace_period', 'current_period_ends_at' => now()->subDay()->getTimestampMs(),
        ])]);

        $subscription = app(SubscriptionSync::class)->sync($customer);

        $this->assertTrue($subscription->isEntitling());
        $this->assertNull($subscription->current_period_end);
        $this->assertSame('in_grace_period', $subscription->metadata['revenuecat_status']);
    }

    public function test_a_trial_is_recorded_as_a_trial(): void
    {
        $customer = $this->customer();
        $this->revenueCatReturns($customer, [$this->subscription('subscription-active', $customer, ['status' => 'trialing'])]);

        $this->assertSame(SubscriptionStatus::Trialing, app(SubscriptionSync::class)->sync($customer)->status);
    }

    public function test_changing_to_yearly_keeps_access_and_moves_the_plan(): void
    {
        $customer = $this->customer();
        $this->revenueCatReturns($customer, [$this->subscription('subscription-active', $customer)]);
        app(SubscriptionSync::class)->sync($customer);

        $this->revenueCatReturns($customer, [$this->subscription('subscription-active', $customer, ['product_id' => 'prod_fixture_yearly'])]);
        $subscription = app(SubscriptionSync::class)->sync($customer);

        $this->assertSame(1, Subscription::count());
        $this->assertTrue($subscription->isEntitling());
        $this->assertSame('yearly', $subscription->plan->key);
    }

    public function test_a_subscription_for_another_entitlement_grants_nothing(): void
    {
        $customer = $this->customer();
        $this->revenueCatReturns($customer, [$this->subscription('subscription-active', $customer, [
            'entitlements' => ['items' => [0 => ['lookup_key' => 'something_else']]],
        ])]);

        $this->assertNull(app(SubscriptionSync::class)->sync($customer));
        $this->assertDatabaseCount('entitlement_subscriptions', 0);
    }

    public function test_an_unknown_customer_has_no_access(): void
    {
        $customer = $this->customer();
        Http::fake(['*' => Http::response(['type' => 'resource_missing', 'object' => 'error'], 404)]);

        $this->assertNull(app(SubscriptionSync::class)->sync($customer));
    }

    public function test_access_is_never_granted_without_a_plan(): void
    {
        config(['entitlements-revenuecat.default_plan' => null]);
        $customer = $this->customer();
        $this->revenueCatReturns($customer, [$this->subscription('subscription-active', $customer)]);

        $this->expectException(RuntimeException::class);

        try {
            app(SubscriptionSync::class)->sync($customer);
        } finally {
            $this->assertDatabaseCount('entitlement_subscriptions', 0);
        }
    }

    public function test_other_providers_subscriptions_are_left_alone(): void
    {
        $customer = $this->customer();
        $stripe = Subscription::create([
            'owner_type' => $customer->owner_type, 'owner_id' => $customer->owner_id,
            'plan_id' => Plan::where('key', 'monthly')->value('id'), 'status' => SubscriptionStatus::Active,
            'current_period_end' => now()->addMonth(), 'metadata' => ['stripe_subscription_id' => 'sub_stripe'],
        ]);
        $this->revenueCatReturns($customer, [$this->subscription('subscription-expired', $customer)]);

        app(SubscriptionSync::class)->sync($customer);

        $this->assertSame(1, Subscription::count());
        $this->assertTrue($stripe->fresh()->isEntitling());
    }

    public function test_every_page_of_subscriptions_and_entitlements_is_read(): void
    {
        $customer = $this->customer();
        $base = '/v2/projects/proj_fixture/customers/'.$customer->app_user_id.'/subscriptions';
        $active = $this->subscription('subscription-active', $customer);
        $active['entitlements'] = ['object' => 'list', 'items' => [], 'next_page' => '/v2/projects/proj_fixture/subscriptions/sub_fixture_active/entitlements?starting_after=entl_0'];
        Http::fake([
            'api.revenuecat.com'.$base.'?environment=sandbox&limit=100' => Http::response(['object' => 'list', 'items' => [$this->subscription('subscription-expired', $customer)], 'next_page' => $base.'?starting_after=sub_fixture_expired']),
            'api.revenuecat.com'.$base.'?starting_after=sub_fixture_expired' => Http::response(['object' => 'list', 'items' => [$active], 'next_page' => null]),
            'api.revenuecat.com/v2/projects/proj_fixture/subscriptions/sub_fixture_active/entitlements*' => Http::response(['object' => 'list', 'items' => [['lookup_key' => 'premium']], 'next_page' => null]),
        ]);

        $this->assertTrue(app(SubscriptionSync::class)->sync($customer)->isEntitling());
        Http::assertSentCount(3);
    }

    public function test_a_page_outside_revenuecat_is_never_requested(): void
    {
        $customer = $this->customer();
        Http::fake(['api.revenuecat.com/*' => Http::response(['object' => 'list', 'items' => [], 'next_page' => 'https://elsewhere.example/v2/steal'])]);

        $this->expectException(RuntimeException::class);

        try {
            app(SubscriptionSync::class)->sync($customer);
        } finally {
            Http::assertSentCount(1);
        }
    }

    public function test_rate_limiting_reports_when_to_retry(): void
    {
        $customer = $this->customer();
        Http::fake(['*' => Http::response(['type' => 'rate_limit_error'], 429, ['Retry-After' => '7'])]);

        try {
            app(SubscriptionSync::class)->sync($customer);
            $this->fail('Expected a rate limit.');
        } catch (RateLimited $e) {
            $this->assertSame(7, $e->retryAfter);
        }
    }

    public function test_an_owner_keeps_one_random_app_user_id(): void
    {
        $customer = $this->customer();

        $this->assertSame($customer->app_user_id, Customer::forOwner($customer->owner)->app_user_id);
        $this->assertMatchesRegularExpression('/^[0-9a-f-]{36}$/', $customer->app_user_id);
        $this->assertNotSame((string) $customer->owner_id, $customer->app_user_id);
    }

    public function test_the_sync_command_refreshes_one_customer(): void
    {
        $customer = $this->customer();
        $this->revenueCatReturns($customer, [$this->subscription('subscription-active', $customer)]);

        $this->artisan('revenuecat:sync', ['app_user_id' => $customer->app_user_id])
            ->expectsOutput('Status: active')->assertSuccessful();
    }

    public function test_the_sync_command_requeues_open_access(): void
    {
        $customer = $this->customer();
        $this->revenueCatReturns($customer, [$this->subscription('subscription-active', $customer)]);
        app(SubscriptionSync::class)->sync($customer);
        $this->revenueCatReturns($customer, [$this->subscription('subscription-expired', $customer)]);

        $this->artisan('revenuecat:sync', ['--all' => true])->expectsOutput('Queued 1 syncs.')->assertSuccessful();

        $this->assertFalse(Subscription::sole()->isEntitling());
    }
}
