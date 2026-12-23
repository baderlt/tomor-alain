<?php

namespace App\Support;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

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

    private const PREFIX = 'store.preview.v1:';

    /**
     * For short-lived, non-personalized candidate IDs/structure, never authoritative
     * money, stock, sessions, or HTML. Capture once BEFORE querying, use that same
     * key to read and publish. A producer started before a commit can only fill
     * its old namespace; payloads must have a bounded TTL.
     */
    public static function previewKey(string $kind, string $country, string $locale, string $input = ''): string
    {
        if (! in_array($country, ['AE', 'QA', 'OM'], true) ||
            ! in_array($locale, ['ar', 'en', 'fr'], true) ||
            ! preg_match('/\A[a-z][a-z0-9_-]{0,47}\z/D', $kind)) {
            throw new \InvalidArgumentException('Invalid storefront cache scope.');
        }

        $scope = [self::PREFIX.'rev:catalog', self::PREFIX.'rev:'.$country];
        if ($kind === 'best-sellers') {
            $scope[] = self::PREFIX.'rev:ranking';
        }
        $versions = Cache::many($scope);
        $initialized = false;
        foreach ($scope as $key) {
            if (! is_string($versions[$key] ?? null)) {
                // Atomic add on Redis. Fresh random generations are never reused
                // even if Redis evicts a pointer before its old payloads expire.
                Cache::add($key, bin2hex(random_bytes(16)), 30 * 86400);
                $initialized = true;
            }
        }
        if ($initialized) {
            $versions = Cache::many($scope);
        }
        $tokens = [];
        foreach ($scope as $key) {
            // If a concurrent invalidation removed this pointer, produce an
            // unreachable one-off key rather than reviving an old namespace.
            $tokens[] = is_string($versions[$key] ?? null) ? $versions[$key] : bin2hex(random_bytes(16));
        }

        return self::PREFIX.$kind.':'.$country.':'.$locale.':'.implode(':', $tokens).':'.hash('sha256', $input);
    }

    public static function previewCatalogChanged(): void
    {
        self::forgetAfterCommit('catalog');
    }

    public static function previewMarketChanged(string $code): void
    {
        if (in_array($code, ['AE', 'QA', 'OM'], true)) {
            self::forgetAfterCommit($code);
        }
    }

    public static function previewRankingChanged(): void
    {
        self::forgetAfterCommit('ranking');
    }

    private static function forgetAfterCommit(string $scope): void
    {
        DB::afterCommit(static fn () => Cache::forget(self::PREFIX.'rev:'.$scope));
    }

    public static function flushHome(): void
    {
        foreach (self::HOME_KEYS as $key) {
            Cache::forget($key);
        }
        self::previewCatalogChanged();
    }

    public static function flushBestSellers(): void
    {
        Cache::forget(self::BEST_SELLERS_KEY);
        self::previewRankingChanged();
    }
}
