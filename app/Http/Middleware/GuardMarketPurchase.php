<?php

namespace App\Http\Middleware;

use App\Services\Storefront\MarketPreview;
use App\Services\Storefront\StoreCountryContext;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class GuardMarketPurchase
{
    public function handle(Request $request, Closure $next): Response
    {
        $preview = app(MarketPreview::class);
        if (! $preview->enabled()) {
            return $next($request);
        }

        $market = $preview->current($request);
        // An IP hint, URL, fallback, submitted code, or disabled preference is not an AED purchase choice.
        $eligible = ($market['can_buy'] ?? false) === true
            && ($market['code'] ?? null) === 'AE'
            && ($market['currency'] ?? null) === 'AED'
            && ($market['source'] ?? null) === 'saved'
            && $request->hasSession()
            && $request->session()->get(StoreCountryContext::SESSION_KEY) === 'AE';
        $read = in_array($request->getMethod(), ['GET', 'HEAD'], true);

        if ($eligible && ! $read) {
            // Only the body of the actual form counts; never borrow a query value or refresh an old form.
            $body = $request->isJson() ? $request->json()->all() : $request->request->all();
            $eligible = ($body['storefront_market'] ?? null) === 'AE'
                && (! $request->routeIs('checkout.store') || ($body['payment_method'] ?? null) === 'cod');
        }

        if ($eligible) {
            $response = $next($request);
        } elseif ($request->expectsJson()) {
            $response = response()->json([
                'message' => __('store-market.preview_note'),
                'code' => 'market_purchase_unavailable',
            ], 409);
        } else {
            // No cart snapshot, order creation, provider calls, or session mutation on the blocked path.
            $response = response()->view('store.market-unavailable', [], $read ? 200 : 409);
        }

        $response->headers->set('Cache-Control', 'private, no-store');

        return $response;
    }
}
