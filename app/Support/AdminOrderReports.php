<?php

namespace App\Support;

use App\Models\Country;
use App\Models\Order;
use App\Services\Storefront\MarketPreview;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;

final class AdminOrderReports
{
    public static function has(string $column): bool
    {
        $request = request();
        $key = 'admin.report.order-columns';
        if (! $request->attributes->has($key)) {
            $request->attributes->set($key, array_flip(Schema::getColumnListing('orders')));
        }
        return array_key_exists($column, $request->attributes->get($key));
    }

    public static function countries(): Collection
    {
        if (! self::has('delivery_country_code') || ! Schema::hasTable('countries')) {
            return collect();
        }
        return Country::whereKey(array_keys(Country::PAYMENT_REGIONS))->orderBy('code')->pluck('currency', 'code');
    }

    public static function previewAllowed(): bool
    {
        return config('storefront_country.admin_preview_orders') === true
            && MarketPreview::enabled() && self::has('market_order_snapshot');
    }

    public static function defaultSource(): string
    {
        return app()->environment('staging') && self::previewAllowed() ? 'preview' : 'live';
    }

    public static function orders(string $source = 'live'): Builder
    {
        $query = Order::query();
        if ($source === 'preview') {
            return self::previewAllowed() ? $query->whereNotNull('market_order_snapshot') : $query->whereRaw('1 = 0');
        }
        return self::has('market_order_snapshot') ? $query->whereNull('market_order_snapshot') : $query;
    }

    /* Never re-label historical orders with today's default country or currency. */
    public static function currencies(Builder $orders, Collection $countries): Collection
    {
        return $countries->values()->merge((clone $orders)->select('currency')->distinct()->pluck('currency'))
            ->filter(fn ($code) => is_string($code) && preg_match('/^[A-Z]{3}$/D', $code))
            ->unique()->sort()->values();
    }
}
