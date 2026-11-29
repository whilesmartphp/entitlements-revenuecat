<?php

use Illuminate\Support\Facades\Route;
use Whilesmart\EntitlementsRevenueCat\Http\Controllers\WebhookController;
use Whilesmart\EntitlementsRevenueCat\Http\Middleware\VerifyWebhook;

Route::post(config('entitlements-revenuecat.route_path'), WebhookController::class)
    ->middleware([...(array) config('entitlements-revenuecat.route_middleware', []), VerifyWebhook::class])
    ->name('entitlements-revenuecat.webhook');
