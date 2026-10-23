<?php

namespace App\Models;

use App\Models\Concerns\HasLocalizedFields;
use App\Support\StorefrontCache;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ProductImage extends Model
{
    use HasLocalizedFields;

    protected $guarded = [];

    protected static function booted(): void
    {
        static::saved(fn () => StorefrontCache::flushHome());
        static::deleted(fn () => StorefrontCache::flushHome());
    }

    protected function casts(): array
    {
        return ['is_primary' => 'boolean'];
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }
}
