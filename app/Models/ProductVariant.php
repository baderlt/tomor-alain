<?php

namespace App\Models;

use App\Models\Concerns\HasLocalizedFields;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

class ProductVariant extends Model
{
    use HasLocalizedFields;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'price' => 'decimal:2',
            'promo_price' => 'decimal:2',
            'option_values' => 'array',
            'is_active' => 'boolean',
        ];
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function countryPrices(): BelongsToMany
    {
        return $this->belongsToMany(Country::class, 'product_variant_country_prices', 'product_variant_id', 'country_code')
            ->withPivot('price', 'promo_price');
    }

    public function getCurrentPriceAttribute(): string
    {
        return (string) ($this->promo_price && $this->promo_price < $this->price ? $this->promo_price : $this->price);
    }
}
