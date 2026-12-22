<?php

namespace App\Models;

use App\Casts\OrderAmount;
use App\Models\Concerns\ProtectsMarketSnapshot;
use App\Support\StorefrontCache;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class OrderItem extends Model
{
    use ProtectsMarketSnapshot;

    protected $guarded = [];

    protected static function booted(): void
    {
        static::updating(static fn (self $item) => $item->protectMarketFacts('market_price_snapshot', [
            'order_id', 'product_id', 'product_variant_id', 'product_name', 'variant_name', 'sku', 'image',
            'quantity', 'unit_price', 'line_total', 'product_snapshot',
        ]));
        static::saved(static function (self $item) {
            if ($item->wasRecentlyCreated || $item->wasChanged(['order_id', 'product_id', 'quantity'])) {
                StorefrontCache::previewRankingChanged();
            }
        });
        static::deleted(static fn () => StorefrontCache::previewRankingChanged());
    }

    protected function casts(): array
    {
        return ['unit_price' => OrderAmount::class, 'line_total' => OrderAmount::class, 'product_snapshot' => 'array', 'market_price_snapshot' => 'array'];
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
