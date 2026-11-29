<?php

namespace Tests;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Orchestra\Testbench\TestCase as BaseTestCase;
use Tests\Fixtures\Owner;
use Whilesmart\Entitlements\EntitlementsServiceProvider;
use Whilesmart\Entitlements\Models\Plan;
use Whilesmart\EntitlementsRevenueCat\EntitlementsRevenueCatServiceProvider;
use Whilesmart\EntitlementsRevenueCat\Models\Customer;
use Whilesmart\OwnerAccess\OwnerAccessServiceProvider;

abstract class TestCase extends BaseTestCase
{
    use RefreshDatabase;

    protected const AUTH = 'Bearer your-webhook-auth-here';

    /** @var array<string, array<int, array<string, mixed>>> */
    private array $answers = [];

    protected function defineDatabaseMigrations(): void
    {
        Schema::create('owners', function (Blueprint $table) {
            $table->id();
            $table->string('name')->nullable();
            $table->timestamps();
        });
    }

    protected function getPackageProviders($app): array
    {
        return [
            OwnerAccessServiceProvider::class,
            EntitlementsServiceProvider::class,
            EntitlementsRevenueCatServiceProvider::class,
        ];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('cache.default', 'array');
        $app['config']->set('queue.default', 'sync');
        $app['config']->set('entitlements-revenuecat.project_id', 'proj_fixture');
        $app['config']->set('entitlements-revenuecat.secret_api_key', 'your-api-key-here');
        $app['config']->set('entitlements-revenuecat.environment', 'sandbox');
        $app['config']->set('entitlements-revenuecat.webhook_authorization', self::AUTH);
        $app['config']->set('entitlements-revenuecat.plans', ['prod_fixture_yearly' => 'yearly']);
        $app['config']->set('entitlements-revenuecat.default_plan', 'monthly');
    }

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        Plan::create(['key' => 'monthly', 'name' => 'Monthly', 'features' => ['bank_connections' => true]]);
        Plan::create(['key' => 'yearly', 'name' => 'Yearly', 'features' => ['bank_connections' => true]]);
    }

    protected function customer(): Customer
    {
        return Customer::forOwner(Owner::create(['name' => 'Test Customer']));
    }

    protected function subscription(string $fixture, Customer $customer, array $overrides = []): array
    {
        $json = str_replace('CUSTOMER_ID', $customer->app_user_id, file_get_contents(__DIR__.'/Fixtures/'.$fixture.'.json'));

        return array_replace_recursive(json_decode($json, true), $overrides);
    }

    /**
     * Answers RevenueCat's subscription list for $customer with $items.
     */
    protected function revenueCatReturns(Customer $customer, array $items): void
    {
        $first = $this->answers === [];
        $this->answers[$customer->app_user_id] = $items;

        if ($first) {
            Http::fake(function (Request $request) {
                preg_match('#/customers/([^/]+)/subscriptions#', $request->url(), $match);

                return Http::response([
                    'object' => 'list', 'items' => $this->answers[rawurldecode($match[1] ?? '')] ?? [], 'next_page' => null,
                ]);
            });
        }
    }

    protected function webhook(array $event, array $headers = [])
    {
        return $this->postJson('/revenuecat/webhook', ['api_version' => '1.0', 'event' => $event], $headers + ['Authorization' => self::AUTH]);
    }

    protected function purchaseEvent(Customer $customer, array $overrides = []): array
    {
        $payload = json_decode(str_replace('CUSTOMER_ID', $customer->app_user_id, file_get_contents(__DIR__.'/Fixtures/webhook-initial-purchase.json')), true);

        return array_replace($payload['event'], $overrides);
    }
}
