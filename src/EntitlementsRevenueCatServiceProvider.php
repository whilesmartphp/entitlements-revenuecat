<?php

namespace Whilesmart\EntitlementsRevenueCat;

use Illuminate\Support\ServiceProvider;
use Whilesmart\EntitlementsRevenueCat\Console\SyncCommand;

class EntitlementsRevenueCatServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/entitlements-revenuecat.php', 'entitlements-revenuecat');
    }

    public function boot(): void
    {
        if (config('entitlements-revenuecat.register_routes', true) && ! $this->app->routesAreCached()) {
            $this->loadRoutesFrom(__DIR__.'/../routes/webhook.php');
        }

        if (config('entitlements-revenuecat.register_migrations', true)) {
            $this->loadMigrationsFrom(__DIR__.'/../database/migrations');
        }

        if ($this->app->runningInConsole()) {
            $this->commands([SyncCommand::class]);
        }

        $this->publishes([
            __DIR__.'/../config/entitlements-revenuecat.php' => config_path('entitlements-revenuecat.php'),
        ], 'entitlements-revenuecat-config');

        $this->publishes([
            __DIR__.'/../database/migrations' => database_path('migrations'),
        ], 'entitlements-revenuecat-migrations');
    }
}
