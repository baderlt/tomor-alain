<?php

namespace App\Models;

use App\Models\Concerns\HasLocalizedFields;
use App\Support\StorefrontCache;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Product extends Model
{
    use HasLocalizedFields;

    public const MARKET_AVAILABILITY = [
        'AE' => 'available_in_ae',
        'QA' => 'available_in_qa',
        'OM' => 'available_in_om',
    ];

    protected $guarded = [];

    protected static function booted(): void
    {
        // Eloquent's instance increment/decrement fires 'updated', but not 'saved'.
        static::updated(static function (self $product) {
            if ($product->wasChanged('stock')) {
                StorefrontCache::previewCatalogChanged();
            }
        });
        static::saved(function () {
            StorefrontCache::flushHome();
            StorefrontCache::flushBestSellers();
        });
        static::deleted(function () {
            StorefrontCache::flushHome();
            StorefrontCache::flushBestSellers();
        });
    }

    protected function casts(): array
    {
        return [
            'price' => 'decimal:2',
            'promo_price' => 'decimal:2',
            'has_variants' => 'boolean',
            'variant_groups' => 'array',
            'is_featured' => 'boolean',
            'is_active' => 'boolean',
            'available_in_ae' => 'boolean',
            'available_in_qa' => 'boolean',
            'available_in_om' => 'boolean',
        ];
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }

    public function countryPrices(): BelongsToMany
    {
        return $this->belongsToMany(Country::class, 'product_country_prices', 'product_id', 'country_code')
            ->withPivot('price', 'promo_price');
    }

    public function images(): HasMany
    {
        return $this->hasMany(ProductImage::class)->orderBy('sort_order');
    }

    public function primaryImage(): HasOne
    {
        return $this->hasOne(ProductImage::class)->ofMany(['is_primary' => 'max', 'sort_order' => 'min']);
    }

    public function variants(): HasMany
    {
        return $this->hasMany(ProductVariant::class)->orderBy('sort_order');
    }

    public function activeVariants(): HasMany
    {
        return $this->variants()->where('is_active', true);
    }

    public function quickAddVariant(): HasOne
    {
        return $this->hasOne(ProductVariant::class)->ofMany(
            ['sort_order' => 'min', 'id' => 'min'],
            fn (Builder $query) => $query->where('is_active', true)->where('stock', '>', 0)
        );
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }

    public function scopeAvailableIn(Builder $query, ?string $country): Builder
    {
        $column = self::MARKET_AVAILABILITY[$country] ?? null;

        return $column === null ? $query : $query->where($this->qualifyColumn($column), true);
    }

    public function isAvailableIn(?string $country): bool
    {
        $column = self::MARKET_AVAILABILITY[$country] ?? null;

        return $column === null || ! $this->exists || $this->getAttribute($column) === true;
    }

    public function scopeFeatured(Builder $query): Builder
    {
        return $query->where('is_featured', true);
    }

    public function scopeForCards(Builder $query): Builder
    {
        return $query
            ->select(['id', 'category_id', 'name_ar', 'name_fr', 'name_en', 'slug', 'sku', 'price', 'promo_price', 'stock', 'has_variants', 'is_featured', 'is_active', 'created_at'])
            ->with([
                'category:id,name_ar,name_fr,name_en,slug',
                'primaryImage' => fn ($query) => $query->select([
                    'product_images.id',
                    'product_images.product_id',
                    'product_images.path',
                    'product_images.alt_ar',
                    'product_images.alt_fr',
                    'product_images.alt_en',
                    'product_images.is_primary',
                    'product_images.sort_order',
                ]),
            ])
            ->withExists(['activeVariants as has_stock' => fn (Builder $query) => $query->where('stock', '>', 0)]);
    }

    public function getRouteKeyName(): string
    {
        return 'slug';
    }

    public function getCurrentPriceAttribute(): string
    {
        return (string) ($this->promo_price && $this->promo_price < $this->price ? $this->promo_price : $this->price);
    }

    public function getInStockAttribute(): bool
    {
        if (! $this->has_variants) {
            return $this->stock > 0;
        }
        if (array_key_exists('has_stock', $this->attributes)) {
            return (bool) $this->attributes['has_stock'];
        }
        if ($this->relationLoaded('activeVariants')) {
            return $this->activeVariants->contains(fn (ProductVariant $variant) => $variant->stock > 0);
        }

        return $this->activeVariants()->where('stock', '>', 0)->exists();
    }
}
