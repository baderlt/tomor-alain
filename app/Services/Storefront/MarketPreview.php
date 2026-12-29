<?php

namespace App\Services\Storefront;

use App\Models\Country;
use App\Models\Setting;
use Illuminate\Http\Request;

final class MarketPreview
{
    public static function enabled(): bool
    {
        return self::publicCatalogEnabled() || self::previewEnabled();
    }

    public static function publicCatalogEnabled(): bool
    {
        return app()->environment('production') && config('app.multi_country') === true
            && config('storefront_country.public_catalog') === true;
    }

    public static function previewEnabled(): bool
    {
        return config('app.multi_country') === true && config('storefront_country.catalog_preview') === true
            && app()->environment(['local', 'testing', 'staging']);
    }

    public static function current(Request $request): array
    {
        if ($request->attributes->has('market_preview_context')) {
            return $request->attributes->get('market_preview_context');
        }
        // Public projection only. Do not load encrypted payment or notification data.
        $query = Country::query()->active()->whereIn('code', array_keys(Country::PAYMENT_REGIONS))
            ->select(['code', 'currency', 'exchange_rate', 'is_active']);
        if (MarketCart::enabled()) {
            $query->addSelect(['shipping_fee', 'free_shipping_threshold', 'free_shipping_cities'])
                ->selectRaw('CASE WHEN checkout_settings IS NULL THEN 0 ELSE 1 END AS has_country_settings');
        }
        $markets = $query->get()->keyBy('code');
        $resolution = app(StoreCountryContext::class)->fromActive($request, $markets->keys()->all());
        $country = $markets->get($resolution['code']);
        $code = $country?->code;
        $currency = $country?->currency;
        $actualAed = Setting::currencyCode() === 'AED';
        $context = ['code' => $code, 'currency' => $currency, 'source' => $resolution['source'], 'country' => $country,
            'base_aed' => $actualAed,
            'can_buy' => $actualAed && $code === 'AE' && $currency === 'AED'
                && $request->session()->get(StoreCountryContext::SESSION_KEY) === 'AE',
            'choices' => $markets->sortBy(fn ($item) => array_search($item->code, array_keys(Country::PAYMENT_REGIONS), true))
                ->map(fn ($item) => ['code' => $item->code, 'currency' => $item->currency])->values()->all(),
        ];
        $request->attributes->set('market_preview_context', $context);
        $request->attributes->set('storefront_country', $code);
        $request->attributes->set('storefront_country_source', $resolution['source']);

        return $context;
    }

    public static function viewData(Request $request): array
    {
        $market = $request->attributes->get('market_preview_context');
        if ($market === null) {
            return [];
        }

        return ['marketPreview' => true, 'marketCheckoutPreview'=>MarketCheckout::enabled(), 'marketCode' => $market['code'], 'marketCurrency' => $market['currency'],
            'marketCanBuy' => $market['can_buy'], 'marketChoices' => $market['choices'],
            'marketOffers' => $request->attributes->get('market_offers', [])]
            + (MarketCart::enabled() ? app(MarketCart::class)->viewData($request) : []);
    }

    public static function offers(iterable $products): array
    {
        $r = request();
        $market = $r->attributes->get('market_preview_context');
        if ($market === null) {
            return [];
        }
        $offers = $market['country'] && $market['base_aed']
            ? app(CatalogOffers::class)->forProducts($products, $market['country']) : [];
        $r->attributes->set('market_offers', $offers);

        return $offers;
    }
}
