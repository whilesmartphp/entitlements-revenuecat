<?php

namespace Tests\Feature;

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;
use Whilesmart\Entitlements\Enums\SubscriptionStatus;
use Whilesmart\Entitlements\Models\Subscription;
use Whilesmart\Entitlements\Support\PlanEntitlements;
use Whilesmart\EntitlementsRevenueCat\Models\WebhookEvent;

class WebhookTest extends TestCase
{
    public function test_a_purchase_grants_the_plan_from_revenuecats_answer(): void
    {
        $customer = $this->customer();
        $this->revenueCatReturns($customer, [
            $this->subscription('subscription-expired', $customer),
            $this->subscription('subscription-active', $customer),
        ]);

        $this->webhook($this->purchaseEvent($customer))->assertOk();

        $subscription = Subscription::sole();
        $this->assertTrue($subscription->isEntitling());
        $this->assertSame('monthly', $subscription->plan->key);
        $this->assertSame('sub_fixture_active', $subscription->metadata['revenuecat_subscription_id']);
        $this->assertTrue(app(PlanEntitlements::class)->allows($customer->owner, 'bank_connections'));
        $this->assertSame('synced', WebhookEvent::sole()->outcome);
        Http::assertSent(fn (Request $request) => $request->hasHeader('Authorization', 'Bearer your-api-key-here')
            && str_contains($request->url(), 'environment=sandbox'));
    }

    public function test_a_webhook_needs_configured_authentication(): void
    {
        config(['entitlements-revenuecat.webhook_authorization' => null]);

        $this->webhook(['id' => 'evt', 'type' => 'TEST'])->assertStatus(503);
    }

    public function test_a_wrong_authorization_header_is_refused(): void
    {
        $this->webhook(['id' => 'evt', 'type' => 'TEST'], ['Authorization' => 'Bearer wrong'])->assertUnauthorized();
        $this->assertDatabaseCount('revenuecat_webhook_events', 0);
    }

    public function test_a_signed_webhook_is_accepted_and_a_bad_or_stale_signature_refused(): void
    {
        config(['entitlements-revenuecat.webhook_signing_secret' => 'your-signing-secret-here']);
        $body = json_encode(['api_version' => '1.0', 'event' => ['id' => 'evt_signed', 'type' => 'TEST']]);
        $sign = fn (int $time) => 't='.$time.',v1='.hash_hmac('sha256', $time.'.'.$body, 'your-signing-secret-here');

        $this->send($body, $sign(time()))->assertOk();
        $this->send($body, 't='.time().',v1=0000')->assertUnauthorized();
        $this->send($body, $sign(time() - 3600))->assertUnauthorized();
    }

    public function test_a_test_event_is_recorded_without_asking_revenuecat(): void
    {
        $this->webhook(['id' => 'evt_test', 'type' => 'TEST'])->assertOk();

        $this->assertSame('test', WebhookEvent::sole()->outcome);
        Http::assertNothingSent();
    }

    public function test_an_event_from_the_other_environment_changes_nothing(): void
    {
        $customer = $this->customer();

        $this->webhook($this->purchaseEvent($customer, ['environment' => 'PRODUCTION']))->assertOk();

        $this->assertSame('other_environment', WebhookEvent::sole()->outcome);
        $this->assertDatabaseCount('entitlement_subscriptions', 0);
        Http::assertNothingSent();
    }

    public function test_ids_this_server_never_issued_are_ignored(): void
    {
        $this->customer();

        $this->webhook(['id' => 'evt_guess', 'type' => 'INITIAL_PURCHASE', 'environment' => 'SANDBOX',
            'app_user_id' => '73', 'aliases' => ['$RCAnonymousID:00000000000000000000000000000000', '73']])->assertOk();

        $this->assertSame('unknown_customer', WebhookEvent::sole()->outcome);
        Http::assertNothingSent();
    }

    public function test_a_redelivered_event_syncs_once(): void
    {
        $customer = $this->customer();
        $this->revenueCatReturns($customer, [$this->subscription('subscription-active', $customer)]);

        $this->webhook($this->purchaseEvent($customer))->assertOk();
        $this->webhook($this->purchaseEvent($customer))->assertOk();

        Http::assertSentCount(1);
        $this->assertDatabaseCount('revenuecat_webhook_events', 1);
    }

    public function test_a_redelivered_event_that_never_finished_syncs_again(): void
    {
        $customer = $this->customer();
        $event = $this->purchaseEvent($customer);
        WebhookEvent::create(['event_id' => $event['id'], 'type' => $event['type'], 'environment' => 'SANDBOX', 'payload' => ['event' => $event]]);
        $this->revenueCatReturns($customer, [$this->subscription('subscription-active', $customer)]);

        $this->webhook($event)->assertOk();

        Http::assertSentCount(1);
        $this->assertTrue(Subscription::sole()->isEntitling());
    }

    public function test_cancellation_does_not_revoke_while_revenuecat_still_gives_access(): void
    {
        $customer = $this->customer();
        $this->revenueCatReturns($customer, [$this->subscription('subscription-active', $customer, ['auto_renewal_status' => 'will_not_renew'])]);

        $this->webhook($this->purchaseEvent($customer, ['id' => 'evt_cancel', 'type' => 'CANCELLATION']))->assertOk();

        $this->assertTrue(Subscription::sole()->isEntitling());
        $this->assertSame('will_not_renew', Subscription::sole()->metadata['auto_renewal_status']);
    }

    public function test_an_unknown_event_type_syncs_and_never_revokes_on_its_own(): void
    {
        $customer = $this->customer();
        $this->revenueCatReturns($customer, [$this->subscription('subscription-active', $customer)]);

        $this->webhook($this->purchaseEvent($customer, ['id' => 'evt_new', 'type' => 'SOMETHING_NEW']))->assertOk();

        $this->assertTrue(Subscription::sole()->isEntitling());
    }

    public function test_expiration_revokes_when_revenuecat_no_longer_gives_access(): void
    {
        $customer = $this->customer();
        $this->revenueCatReturns($customer, [$this->subscription('subscription-active', $customer)]);
        $this->webhook($this->purchaseEvent($customer))->assertOk();

        $this->revenueCatReturns($customer, [$this->subscription('subscription-expired', $customer)]);
        $this->webhook($this->purchaseEvent($customer, ['id' => 'evt_expired', 'type' => 'EXPIRATION']))->assertOk();

        $this->assertSame(SubscriptionStatus::Canceled, Subscription::sole()->status);
        $this->assertFalse(Subscription::sole()->isEntitling());
    }

    public function test_a_transfer_syncs_both_customers(): void
    {
        $from = $this->customer();
        $to = $this->customer();
        Http::fake([
            '*/customers/'.$from->app_user_id.'/subscriptions*' => Http::response(['object' => 'list', 'items' => [$this->subscription('subscription-expired', $from)], 'next_page' => null]),
            '*/customers/'.$to->app_user_id.'/subscriptions*' => Http::response(['object' => 'list', 'items' => [$this->subscription('subscription-active', $to)], 'next_page' => null]),
        ]);

        $this->webhook(['id' => 'evt_transfer', 'type' => 'TRANSFER', 'environment' => 'SANDBOX', 'store' => 'PLAY_STORE',
            'transferred_from' => [$from->app_user_id], 'transferred_to' => [$to->app_user_id]])->assertOk();

        Http::assertSentCount(2);
        $this->assertTrue(Subscription::where('owner_id', $to->owner_id)->sole()->isEntitling());
        $this->assertDatabaseMissing('entitlement_subscriptions', ['owner_id' => $from->owner_id]);
    }

    private function send(string $body, string $signature)
    {
        return $this->call('POST', '/revenuecat/webhook', server: [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_AUTHORIZATION' => self::AUTH,
            'HTTP_X_REVENUECAT_WEBHOOK_SIGNATURE' => $signature,
        ], content: $body);
    }
}
