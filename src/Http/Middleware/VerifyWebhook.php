<?php

namespace Whilesmart\EntitlementsRevenueCat\Http\Middleware;

use Closure;
use Illuminate\Http\Request;

/**
 * Accepts a webhook only when every configured check passes: the shared
 * Authorization header and, when a signing secret is set, RevenueCat's
 * HMAC-SHA256 signature over "<timestamp>.<raw body>".
 */
class VerifyWebhook
{
    public function handle(Request $request, Closure $next): mixed
    {
        $authorization = (string) config('entitlements-revenuecat.webhook_authorization');
        $secret = (string) config('entitlements-revenuecat.webhook_signing_secret');

        abort_if($authorization === '' && $secret === '', 503, 'RevenueCat webhook authentication is not configured.');

        if ($authorization !== '' && ! hash_equals($authorization, (string) $request->header('Authorization'))) {
            abort(401);
        }

        if ($secret !== '' && ! $this->signed($request, $secret)) {
            abort(401);
        }

        return $next($request);
    }

    private function signed(Request $request, string $secret): bool
    {
        $parts = [];
        foreach (explode(',', (string) $request->header('X-RevenueCat-Webhook-Signature')) as $part) {
            [$key, $value] = array_pad(explode('=', trim($part), 2), 2, '');
            $parts[$key] = $value;
        }

        $timestamp = $parts['t'] ?? '';
        if (! ctype_digit($timestamp) || abs(time() - (int) $timestamp) > (int) config('entitlements-revenuecat.signature_tolerance', 300)) {
            return false;
        }

        return hash_equals(hash_hmac('sha256', $timestamp.'.'.$request->getContent(), $secret), $parts['v1'] ?? '');
    }
}
