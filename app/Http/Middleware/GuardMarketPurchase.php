<?php

namespace App\Http\Middleware;

use App\Services\Storefront\MarketCart;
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

        $cartPreview = MarketCart::enabled();
        if ($request->routeIs('storefront.country.select') && ! $cartPreview) {
            return $next($request); // Phase 4/5 selection remains unmodified.
        }
        $market = $preview->current($request);
        if ($cartPreview) {
            return $this->marketCart($request, $next, $market);
        }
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

    /** Only active in the explicitly enabled, non-production Phase 6 preview. */
    private function marketCart(Request $request, Closure $next, array $market): Response
    {
        $code = $market['code'] ?? null;
        $currencies = ['AE' => 'AED', 'QA' => 'QAR', 'OM' => 'OMR'];
        $valid = is_string($code) && isset($currencies[$code])
            && $currencies[$code] === ($market['currency'] ?? null)
            && ($market['base_aed'] ?? false) === true;
        $read = in_array($request->getMethod(), ['GET', 'HEAD'], true);
        $select = $request->routeIs('storefront.country.select');

        if ($read) {
            $showDeliveryChooser = $request->routeIs('checkout.create') && \App\Services\Storefront\MarketCheckout::enabled();
            return ($valid || $showDeliveryChooser) ? $this->privateResponse($next($request)) : $this->conflict($request);
        }

        $body = $request->isJson() ? $request->json()->all() : $request->request->all();
        $baseFields = ['_token', '_method', 'storefront_market', 'cart_revision'];
        $actionFields = match (true) {
            $select => \App\Services\Storefront\MarketCheckout::enabled() ? ['country', 'confirm_change'] : ['country'],
            $request->routeIs('cart.store') => ['variant_id', 'quantity', 'buy_now'],
            $request->routeIs('cart.update') => ['quantity'],
            $request->routeIs('cart.estimate') => ['city', 'city_country'],
            $request->routeIs('cart.destroy') => [],
            $request->routeIs('checkout.store') => ['payment_method', 'idempotency_key', 'customer_name',
                'phone', 'email', 'city', 'address', 'postal_code', 'note'],
            default => null,
        };
        // Never accept price/stock/currency/totals or action facts in the query. A
        // navigation-only country hint may remain on the URL but cannot authorize a write.
        if ($actionFields === null || array_diff(array_keys($body), $baseFields, $actionFields)
            || array_diff(array_keys($request->query->all()), ['country'])) {
            return $this->conflict($request);
        }
        foreach ($body as $value) {
            if ($value !== null && ! is_scalar($value)) {
                return $this->conflict($request);
            }
        }

        if (! $select && (! $valid || ! MarketCart::canEdit($request, $market))) {
            return $this->conflict($request);
        }
        if ($request->routeIs('cart.estimate') && ($body['city_country'] ?? null) !== $code) {
            return $this->conflict($request);
        }
        $raw = $request->session()->get('cart.items', []);
        $mayInitialize = $select && $raw === [] && ! array_key_exists('cart_revision', $body)
            && ! array_key_exists('storefront_market', $body)
            && (int) $request->session()->get('storefront.cart_version', 0) === 0;
        if (! $mayInitialize) {
            if (($body['storefront_market'] ?? null) !== ($code ?? 'none')
                || ! is_string($body['cart_revision'] ?? null) || $body['cart_revision'] === '') {
                return $this->conflict($request);
            }
            $state = app(MarketCart::class)->state($request, false);
            if (! is_string($state['revision'] ?? null) || $state['revision'] !== $body['cart_revision']) {
                return $this->conflict($request);
            }
            if ($request->routeIs('checkout.store') && ($code !== 'AE'
                || ($market['can_buy'] ?? false) !== true || ($body['payment_method'] ?? null) !== 'cod'
                || ($state['available'] ?? false) !== true || ($state['count'] ?? 0) <= 0
                || ($state['total'] ?? null) === null)) {
                return $this->conflict($request);
            }
        }

        return $this->privateResponse($next($request));
    }

    private function conflict(Request $request): Response
    {
        $message = __('store-market.cart_changed');
        $response = $request->expectsJson()
            ? response()->json(['code' => 'market_cart_changed', 'message' => $message], 409)
            : response($message, 409, ['Content-Type' => 'text/plain; charset=UTF-8']);

        return $this->privateResponse($response);
    }

    private function privateResponse(Response $response): Response
    {
        $response->headers->set('Cache-Control', 'private, no-store');

        return $response;
    }
}
