<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;

class PaymentMethod extends Model
{
    private const CHECKOUT_CACHE_KEY = 'store.payment_methods.v4';

    protected $guarded = [];

    protected static function booted(): void
    {
        static::saved(fn () => Cache::forget(self::CHECKOUT_CACHE_KEY));
        static::deleted(fn () => Cache::forget(self::CHECKOUT_CACHE_KEY));
    }

    public static function activeCheckoutMethods(): Collection
    {
        return Cache::remember(self::CHECKOUT_CACHE_KEY, now()->addHour(), fn () => static::query()
            ->where('is_active', true)
            ->whereIn('code', ['cod', 'myfatoorah', 'tabby', 'tamara'])
            ->orderByRaw("CASE code WHEN 'cod' THEN 0 WHEN 'myfatoorah' THEN 1 WHEN 'tabby' THEN 2 WHEN 'tamara' THEN 3 ELSE 4 END")
            ->orderBy('id')
            ->get());
    }

    protected function casts(): array
    {
        return ['is_active' => 'boolean', 'is_live' => 'boolean', 'settings' => 'encrypted:array'];
    }
}
