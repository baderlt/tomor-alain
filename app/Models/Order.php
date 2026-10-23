<?php

namespace App\Models;

use App\Support\StorefrontCache;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Cache;

class Order extends Model
{
    public const STATUSES = ['pending', 'confirmed', 'processing', 'shipped', 'delivered', 'cancelled'];

    protected $guarded = [];

    protected static function booted(): void
    {
        static::saved(function () {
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
            'subtotal' => 'decimal:2',
            'shipping_total' => 'decimal:2',
            'payment_fee_percentage' => 'decimal:2',
            'payment_fee_amount' => 'decimal:2',
            'discount_total' => 'decimal:2',
            'total' => 'decimal:2',
            'confirmed_at' => 'datetime',
            'payment_initiated_at' => 'datetime',
            'paid_at' => 'datetime',
            'payment_metadata' => 'encrypted:array',
        ];
    }

    public function items(): HasMany
    {
        return $this->hasMany(OrderItem::class);
    }
}
