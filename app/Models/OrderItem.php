<?php

namespace App\Models;

use App\Casts\OrderAmount;
use App\Support\StorefrontCache;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class OrderItem extends Model
{
    protected $guarded = [];

    protected static function booted(): void
    {
        static::saved(static function (self $item) {
            if ($item->wasRecentlyCreated || $item->wasChanged(['order_id', 'product_id', 'quantity'])) {
                StorefrontCache::previewRankingChanged();
            }
        });
        static::deleted(static fn () => StorefrontCache::previewRankingChanged());
    }

    protected function casts(): array
    {
        return ['unit_price' => OrderAmount::class, 'line_total' => OrderAmount::class, 'product_snapshot' => 'array'];
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function variant(): BelongsTo
    {
        return $this->belongsTo(ProductVariant::class, 'product_variant_id');
    }

    public function imagePath(): ?string
    {
        return $this->image
            ?: $this->variant?->image
            ?: $this->product?->primaryImage?->path;
    }
}
