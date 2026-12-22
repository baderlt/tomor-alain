<?php

namespace App\Models;

use App\Casts\OrderAmount;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class OrderItem extends Model
{
    protected $guarded = [];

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
