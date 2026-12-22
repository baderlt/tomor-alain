<?php

namespace App\Models;

use App\Casts\OrderAmount;
use App\Support\StorefrontCache;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Cache;

class Order extends Model
{
    public const STATUSES = ['pending', 'confirmed', 'processing', 'shipped', 'delivered', 'cancelled'];

    protected $guarded = [];

    protected static function booted(): void
    {
        static::saved(function (self $order) {
            // A cancelled order can restore shared stock via builder increments
            // (without firing Product/Variant events).
            if ($order->wasChanged('status')) {
                StorefrontCache::previewCatalogChanged();
            }
            Cache::forget('admin.header.orders');
            StorefrontCache::flushBestSellers();
        });
        static::deleted(function () {
            Cache::forget('admin.header.orders');
            StorefrontCache::flushBestSellers();
        });
    }

    protected function casts(): array
    {
        return [
            'subtotal' => OrderAmount::class,
            'shipping_total' => OrderAmount::class,
            'payment_fee_percentage' => 'decimal:2',
            'payment_fee_amount' => OrderAmount::class,
            'discount_total' => OrderAmount::class,
            'total' => OrderAmount::class,
            'confirmed_at' => 'datetime',
            'payment_initiated_at' => 'datetime',
            'paid_at' => 'datetime',
            'payment_metadata' => 'encrypted:array',
        ];
    }

    public function deliveryCountry(): BelongsTo
    {
        return $this->belongsTo(Country::class, 'delivery_country_code');
    }

    public function items(): HasMany
    {
        return $this->hasMany(OrderItem::class);
    }
}
