<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;

class Setting extends Model
{
    private const CACHE_KEY = 'store.settings';

    protected $guarded = [];

    protected static function booted(): void
    {
        static::saved(fn () => static::clearCache());
        static::deleted(fn () => static::clearCache());
    }

    public static function allCached(): array
    {
        return Cache::remember(
            static::CACHE_KEY,
            now()->addHour(),
            fn () => static::pluck('value', 'key')->all()
        );
    }

    public static function clearCache(): void
    {
        Cache::forget(static::CACHE_KEY);
    }

    public static function valueOf(string $key, mixed $default = null): mixed
    {
        return static::allCached()[$key] ?? $default;
    }

    public static function currencyCode(): string
    {
        return static::currencyCodeFrom(static::allCached());
    }

    public static function currencyCodeFrom(array $values): string
    {
        $configured = strtoupper(trim((string) ($values['currency_code'] ?? '')));
        if (preg_match('/^[A-Z]{3}$/', $configured)) {
            return $configured;
        }

        return match (trim((string) ($values['currency'] ?? 'MAD'))) {
            'AED', 'د.إ' => 'AED',
            'MAD', 'DH', 'د.م', 'د.م.' => 'MAD',
            'EUR', '€' => 'EUR',
            'USD', '$' => 'USD',
            'GBP', '£' => 'GBP',
            default => 'MAD',
        };
    }
}
