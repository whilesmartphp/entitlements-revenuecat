<?php

return [
    'project_id' => env('REVENUECAT_PROJECT_ID'),

    // A REST API v2 secret key (sk_...). Version 1 keys are refused by v2.
    'secret_api_key' => env('REVENUECAT_SECRET_API_KEY'),

    // The store environment this server serves: sandbox or production. Events
    // and subscriptions from the other environment never grant access here.
    'environment' => env('REVENUECAT_ENVIRONMENT', 'production'),

    // At least one of these must be set, or the webhook answers 503. The
    // authorization value is compared with the whole Authorization header.
    'webhook_authorization' => env('REVENUECAT_WEBHOOK_AUTH'),
    'webhook_signing_secret' => env('REVENUECAT_WEBHOOK_SIGNING_SECRET'),
    'signature_tolerance' => 300,

    'entitlement' => env('REVENUECAT_ENTITLEMENT', 'premium'),

    // RevenueCat product id (prod...) => plan key. A product not listed here
    // grants default_plan; with neither, the sync refuses to grant access.
    'plans' => [],
    'default_plan' => env('REVENUECAT_DEFAULT_PLAN'),

    'base_url' => 'https://api.revenuecat.com',
    'queue' => env('REVENUECAT_QUEUE'),

    'register_routes' => true,
    'route_path' => env('REVENUECAT_WEBHOOK_PATH', 'revenuecat/webhook'),
    'route_middleware' => ['api', 'throttle:120,1'],

    'register_migrations' => true,
    'customers_table' => 'revenuecat_customers',
    'webhook_events_table' => 'revenuecat_webhook_events',
];
