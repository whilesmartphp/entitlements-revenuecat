<?php

namespace Whilesmart\EntitlementsRevenueCat\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Str;

/**
 * The RevenueCat app user id for one owner. The id is random so it cannot be
 * guessed from the owner's key, and each server's database issues its own, so
 * staging and production owners never share a RevenueCat customer.
 */
class Customer extends Model
{
    protected $guarded = ['id'];

    public function getTable(): string
    {
        return config('entitlements-revenuecat.customers_table', 'revenuecat_customers');
    }

    public function owner(): MorphTo
    {
        return $this->morphTo();
    }

    public static function forOwner(Model $owner): self
    {
        $attributes = ['owner_type' => $owner->getMorphClass(), 'owner_id' => $owner->getKey()];

        try {
            return static::firstOrCreate($attributes, ['app_user_id' => (string) Str::uuid()]);
        } catch (UniqueConstraintViolationException) {
            return static::where($attributes)->firstOrFail();
        }
    }
}
