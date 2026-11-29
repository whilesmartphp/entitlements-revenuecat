<?php

namespace Whilesmart\EntitlementsRevenueCat\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Whilesmart\EntitlementsRevenueCat\Jobs\SyncCustomer;
use Whilesmart\EntitlementsRevenueCat\Models\Customer;
use Whilesmart\EntitlementsRevenueCat\Models\WebhookEvent;

/**
 * A webhook only says that something changed for a customer. It is recorded
 * once per event id and answered straight away; the sync job asks RevenueCat
 * what the customer is entitled to.
 */
class WebhookController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        $data = $request->validate([
            'event' => ['required', 'array'],
            'event.id' => ['required', 'string', 'max:255'],
            'event.type' => ['required', 'string', 'max:255'],
        ]);

        $event = $request->input('event');
        $record = WebhookEvent::firstOrCreate(['event_id' => $data['event']['id']], [
            'type' => $data['event']['type'],
            'app_user_id' => is_string($event['app_user_id'] ?? null) ? $event['app_user_id'] : null,
            'environment' => is_string($event['environment'] ?? null) ? $event['environment'] : null,
            'payload' => $request->all(),
        ]);

        if ($record->processed_at !== null) {
            return response()->json(['received' => true]);
        }

        if ($record->type === 'TEST') {
            $record->finish('test');

            return response()->json(['received' => true]);
        }

        if ($record->environment !== null
            && strtolower($record->environment) !== strtolower((string) config('entitlements-revenuecat.environment'))) {
            $record->finish('other_environment');

            return response()->json(['received' => true]);
        }

        $customers = Customer::whereIn('app_user_id', $this->appUserIds($event))->get();

        if ($customers->isEmpty()) {
            $record->finish('unknown_customer');

            return response()->json(['received' => true]);
        }

        foreach ($customers as $customer) {
            SyncCustomer::dispatch($customer, $record);
        }

        return response()->json(['received' => true]);
    }

    /**
     * Every id the event names. Ids this server never issued, such as
     * RevenueCat's anonymous ids, match no customer and are ignored.
     *
     * @return array<int, string>
     */
    private function appUserIds(array $event): array
    {
        $ids = [
            $event['app_user_id'] ?? null,
            $event['original_app_user_id'] ?? null,
            ...(array) ($event['aliases'] ?? []),
            ...(array) ($event['transferred_from'] ?? []),
            ...(array) ($event['transferred_to'] ?? []),
        ];

        return array_values(array_unique(array_filter($ids, fn ($id) => is_string($id) && $id !== '')));
    }
}
