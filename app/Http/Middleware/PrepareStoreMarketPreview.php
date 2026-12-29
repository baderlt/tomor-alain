<?php

namespace App\Http\Middleware;

use App\Services\Storefront\MarketPreview;
use App\Services\Storefront\MarketCart;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class PrepareStoreMarketPreview
{
    public function handle(Request $request, Closure $next): Response
    {
        $catalogOnly = MarketPreview::publicCatalogEnabled();
        if ($catalogOnly && $request->routeIs('checkout.store')) {
            $response = $request->expectsJson()
                ? response()->json(['message' => __('store-market.ordering_unavailable')], 409)
                : to_route('checkout.create', status: 303);

            return $response->header('Cache-Control', 'private, no-store');
        }
        if ($request->routeIs('checkout.market.order') && ! \App\Services\Storefront\MarketOrderWriter::enabled()) {
            return response('Not Found',404,['Cache-Control'=>'private, no-store','Referrer-Policy'=>'no-referrer','X-Robots-Tag'=>'noindex, nofollow']);
        }
        $delivery = \App\Services\Storefront\MarketCheckout::enabled();
        if ($request->routeIs('checkout.delivery.*') && (! $delivery || $catalogOnly)) {
            return response('Not Found',404,['Cache-Control'=>'private, no-store','Referrer-Policy'=>'no-referrer','X-Robots-Tag'=>'noindex, nofollow']);
        }
        abort_if($request->routeIs('cart.estimate') && ! MarketCart::enabled(), 404);
        if (! MarketPreview::enabled()) {
            return $next($request);
        }
        $market = MarketPreview::current($request);
        if (MarketCart::enabled() && ! ($delivery && $request->routeIs('checkout.*'))) {
            app(MarketCart::class)->rememberEstimate($request);
        }
        $response = $next($request);
        $response->headers->set('Cache-Control', 'private, no-store');
        if ($request->attributes->has('market_cart_quote')) {
            $response->headers->set('X-Storefront-Cart-Revision', $request->attributes->get('market_cart_base_revision', $request->attributes->get('market_cart_quote')['revision']));
        }
        if ($delivery && $request->routeIs('checkout.*')) {
            $response->headers->set('Referrer-Policy','no-referrer');
            $response->headers->set('X-Content-Type-Options','nosniff');
        }
        $response->headers->set('X-Robots-Tag', 'noindex, nofollow');
        $response->headers->set('X-Storefront-Market', $market['code'] ?? 'none');

        return $response;
    }
}
