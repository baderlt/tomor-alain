<?php

namespace App\Http\Controllers;

use App\Services\Storefront\StoreCountryContext;
use App\Services\Storefront\MarketCart;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class StoreCountrySelectionController
{
    public function __invoke(Request $request): Response
    {
        abort_unless(config('app.multi_country'), 404);
        $body = $request->isJson() ? $request->json()->all() : $request->request->all();
        $code = app(StoreCountryContext::class)->selectable($body['country'] ?? null);

        if ($code === null) {
            $message = __('store.country_choice_unavailable');
            $response = $request->expectsJson()
                ? response()->json(['message' => $message, 'errors' => ['country' => [$message]]], 422)
                : redirect()->route('home')->withErrors(['country' => $message]);
        } else {
            // Do not store source IP, inferred country, request headers, or precise location.
            if (\App\Services\Storefront\MarketCheckout::enabled() && $request->session()->get(StoreCountryContext::SESSION_KEY) !== $code
                && ($body['confirm_change'] ?? null) !== '1'
                && $request->session()->has('storefront.delivery_confirmed')
                && ($request->session()->get('storefront.delivery_has_draft') || $request->session()->has('storefront.cart_city'))) {
                return response()->json(['code'=>'delivery_country_confirmation_required','message'=>__('store-delivery.confirm_edited')],409,
                    ['Cache-Control'=>'private, no-store']);
            }
            if (MarketCart::enabled() && $request->session()->get(StoreCountryContext::SESSION_KEY) !== $code) {
                app(MarketCart::class)->switchMarket($request);
            }
            $request->session()->put(StoreCountryContext::SESSION_KEY, $code);
            // Without JS, allow a return to our named cart only; never redirect to the supplied Referer.
            $referer = $request->headers->get('referer');
            $from = is_string($referer) ? explode('?', $referer, 2)[0] : null;
            $to = MarketCart::enabled() && in_array($from, [route('cart.index'), route('checkout.create')], true) ? 'cart.index' : 'home';
            $response = $request->expectsJson() ? response()->noContent() : redirect()->route($to);
        }

        if ($code !== null && \App\Services\Storefront\MarketCheckout::enabled()) {
            $response->headers->setCookie(cookie('store_market', $code, 60 * 24 * 365, '/', null, $request->isSecure(), true, false, 'lax'));
        }
        $response->headers->set('Cache-Control', 'private, no-store');

        return $response;
    }
}
