<?php

namespace Whilesmart\EntitlementsRevenueCat\Models;

use Illuminate\Database\Eloquent\Model;

class WebhookEvent extends Model
{
    protected $guarded = ['id'];

    protected $casts = [
        'payload' => 'array',
        'processed_at' => 'datetime',
    ];

    public function getTable(): string
    {
        return config('entitlements-revenuecat.webhook_events_table', 'revenuecat_webhook_events');
    }

    public function finish(string $outcome, ?string $error = null): void
    {
        $this->update(['processed_at' => now(), 'outcome' => $outcome, 'error' => $error]);
    }
}
