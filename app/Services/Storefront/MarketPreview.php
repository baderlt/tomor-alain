<?php

namespace App\Services\Storefront;

use App\Models\Country;
use App\Models\Setting;
use Illuminate\Http\Request;

final class MarketPreview
{
    public static function enabled(): bool
    {
        // Phase 5 is an isolated preview, never a production commerce rollout.
        return config('app.multi_country') === true && config('storefront_country.catalog_preview') === true
            && app()->environment(['local', 'testing', 'staging']);
    }

    public static function current(Request $request): array
    {
        if ($request->attributes->has('market_preview_context')) {
            return $request->attributes->get('market_preview_context');
        }
        // Public projection only. Do not load encrypted payment or notification data.
        $markets = Country::query()->active()->whereIn('code', array_keys(Country::PAYMENT_REGIONS))
            ->get(['code', 'currency', 'exchange_rate', 'is_active'])->keyBy('code');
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

        return ['marketPreview' => true, 'marketCode' => $market['code'], 'marketCurrency' => $market['currency'],
            'marketCanBuy' => $market['can_buy'], 'marketChoices' => $market['choices'],
            'marketOffers' => $request->attributes->get('market_offers', [])];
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
