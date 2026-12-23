<?php

namespace App\Models;

use App\Support\StorefrontCache;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class Country extends Model
{
    public const DEFAULT_CODE = 'AE';

    public const PAYMENT_REGIONS = ['AE' => 'ARE', 'QA' => 'QAT', 'OM' => 'OMN'];

    protected $primaryKey = 'code';

    protected $keyType = 'string';

    public $incrementing = false;

    protected $fillable = ['is_active', 'shipping_fee', 'free_shipping_threshold', 'free_shipping_cities', 'exchange_rate'];

    protected $hidden = ['checkout_settings'];

    protected static function booted(): void
    {
        static::saved(static function (self $country) {
            if ($country->wasRecentlyCreated || $country->wasChanged(['currency', 'exchange_rate', 'is_active'])) {
                StorefrontCache::previewMarketChanged($country->code);
            }
        });
        static::deleted(static fn (self $country) => StorefrontCache::previewMarketChanged($country->code));
    }

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'shipping_fee' => 'decimal:3',
            'free_shipping_threshold' => 'decimal:3',
            'free_shipping_cities' => 'array',
            'exchange_rate' => 'decimal:8',
            'checkout_settings' => 'encrypted:array',
        ];
    }

    public function shippingScale(): int
    {
        return $this->currency === 'OMR' ? 3 : 2;
    }

    public function maxShippingAmount(): string
    {
        return '999999.'.str_repeat('9', $this->shippingScale());
    }

    public function shippingInput(?string $amount): ?string
    {
        // The database keeps three places; do not round or use binary floats.
        return $amount === null ? null : preg_replace('/(\.\d{'.$this->shippingScale().'})0+$/D', '$1', $amount);
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }
}
