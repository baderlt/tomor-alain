<?php

namespace App\Models;

use App\Models\Concerns\HasLocalizedFields;
use App\Support\StorefrontCache;
use Illuminate\Database\Eloquent\Model;

class HomepageSection extends Model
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
        return ['is_active' => 'boolean', 'settings' => 'array'];
    }
}
