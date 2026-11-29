<?php

namespace Whilesmart\EntitlementsRevenueCat;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Whilesmart\EntitlementsRevenueCat\Exceptions\RateLimited;

/**
 * Reads a customer's subscriptions from the RevenueCat REST API v2.
 */
class RevenueCatClient
{
    /**
     * Every subscription the customer has in the configured environment, each
     * with its full list of entitlements. An unknown customer has none.
     *
     * @return array<int, array<string, mixed>>
     */
    public function subscriptions(string $appUserId): array
    {
        $path = sprintf(
            '/v2/projects/%s/customers/%s/subscriptions?%s',
            rawurlencode((string) config('entitlements-revenuecat.project_id')),
            rawurlencode($appUserId),
            http_build_query(['environment' => config('entitlements-revenuecat.environment'), 'limit' => 100]),
        );

        $subscriptions = [];

        foreach ($this->pages($path) as $subscription) {
            $entitlements = $subscription['entitlements'] ?? [];
            if (! empty($entitlements['next_page'])) {
                $entitlements['items'] = [
                    ...($entitlements['items'] ?? []),
                    ...$this->pages($entitlements['next_page']),
                ];
                $entitlements['next_page'] = null;
                $subscription['entitlements'] = $entitlements;
            }
            $subscriptions[] = $subscription;
        }

        return $subscriptions;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function pages(string $path): array
    {
        $items = [];

        while ($path !== '') {
            $response = $this->request()->get($this->url($path));

            if ($response->status() === 404) {
                return [];
            }

            $this->guard($response);
            $items = [...$items, ...($response->json('items') ?? [])];
            $path = (string) ($response->json('next_page') ?? '');
        }

        return $items;
    }

    /**
     * Pages are followed only on RevenueCat's own host, so a crafted next_page
     * can never carry the secret key elsewhere.
     */
    private function url(string $path): string
    {
        $base = rtrim((string) config('entitlements-revenuecat.base_url'), '/');

        if (str_starts_with($path, '/')) {
            return $base.$path;
        }

        if (parse_url($path, PHP_URL_SCHEME) === parse_url($base, PHP_URL_SCHEME)
            && parse_url($path, PHP_URL_HOST) === parse_url($base, PHP_URL_HOST)) {
            return $path;
        }

        throw new RuntimeException('RevenueCat returned a page outside its API host.');
    }

    private function guard(Response $response): void
    {
        if ($response->status() === 429) {
            throw new RateLimited(max(1, (int) ($response->header('Retry-After') ?: 60)));
        }

        $response->throw();
    }

    private function request(): PendingRequest
    {
        return Http::withToken((string) config('entitlements-revenuecat.secret_api_key'))
            ->acceptJson()
            ->timeout(15);
    }
}
