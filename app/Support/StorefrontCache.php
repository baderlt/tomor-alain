<?php

namespace App\Support;

use Illuminate\Support\Facades\Cache;

final class StorefrontCache
{
    public const HOME_KEY = 'store.home.payload';

    public const BEST_SELLERS_KEY = 'store.catalog.best_sellers';

    public const HOME_KEYS = [
        self::HOME_KEY,
        'store.home.banners',
        'store.home.categories',
        'store.home.featured',
        'store.home.latest',
        'store.home.sections',
    ];

    public static function flushHome(): void
    {
        foreach (self::HOME_KEYS as $key) {
            Cache::forget($key);
        }
    }

    public static function flushBestSellers(): void
    {
        Cache::forget(self::BEST_SELLERS_KEY);
    }
}
