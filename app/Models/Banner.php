<?php

namespace App\Models;

use App\Models\Concerns\HasLocalizedFields;
use App\Support\StorefrontCache;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class Banner extends Model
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
        return ['is_active' => 'boolean', 'starts_at' => 'datetime', 'ends_at' => 'datetime'];
    }

    public function scopeVisible(Builder $query): Builder
    {
        return $query->where('is_active', true)
            ->where(fn ($q) => $q->whereNull('starts_at')->orWhere('starts_at', '<=', now()))
            ->where(fn ($q) => $q->whereNull('ends_at')->orWhere('ends_at', '>=', now()));
    }
}
