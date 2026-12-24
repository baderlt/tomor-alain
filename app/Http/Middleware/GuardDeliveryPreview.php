<?php

namespace App\Http\Middleware;

use App\Services\Storefront\DeliveryDetails;
use App\Services\Storefront\MarketCart;
use App\Services\Storefront\MarketCheckout;
use App\Services\Storefront\MarketPreview;
use App\Services\Storefront\StoreCountryContext;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class GuardDeliveryPreview
{
    private const CURRENCIES = ['AE' => 'AED', 'QA' => 'QAR', 'OM' => 'OMR'];

    private const CONTACT = ['contact_country', 'phone', 'city', 'area', 'address', 'postal_code'];

    public function __construct(private readonly DeliveryDetails $delivery) {}

    public function handle(Request $request, Closure $next): Response
    {
        if (! MarketCheckout::enabled()) {
            return $this->reject($request, 404);
        }

        $switch = $request->routeIs('checkout.delivery.country');
        if (! $request->isMethod('POST') || (! $switch && ! $request->routeIs('checkout.delivery.review'))
            || ! $request->hasSession()) {
            return $this->reject($request, 409);
        }

        // CSRF is enforced by the web group; the session lock wraps the read/check/write/save cycle.
        // Unlike Request::input/all, body-only data cannot take values from the query string.
        $body = $request->isJson() ? $request->json()->all() : $request->request->all();
        $query = $request->query->all();
        $fields = $switch ? ['country', 'confirm_change', 'note', 'latitude', 'longitude'] : ['delivery_country', 'note', 'latitude', 'longitude', 'location_country', 'location_confirmed'];
        if (array_diff(array_keys($body), ['_token', 'storefront_market', 'cart_revision'], $fields, self::CONTACT)
            || $request->allFiles() !== [] || array_diff(array_keys($query), ['country'])
            || (array_key_exists('country', $query) && (! is_string($query['country']) || ! isset(self::CURRENCIES[strtoupper($query['country'])])))) {
            return $this->reject($request, 409);
        }
        foreach ($body as $value) {
            if ($value !== null && ! is_scalar($value)) {
                return $this->reject($request, 409);
            }
        }

        $market = MarketPreview::current($request);
        $code = $market['code'] ?? null;
        $revision = $body['cart_revision'] ?? null;
        // 'none' may only identify a quote with no current market, to select the first valid destination.
        if (($body['storefront_market'] ?? null) !== ($code ?? 'none')
            || ! is_string($revision) || $revision === '' || strlen($revision) > 128
            || (! $switch && $code === null)
            || ($code !== null && (! is_string($code) || ! isset(self::CURRENCIES[$code])
                || ($market['currency'] ?? null) !== self::CURRENCIES[$code]))
            || ($market['base_aed'] ?? false) !== true) {
            return $this->reject($request, 409);
        }

        $session = $request->session();
        $destination = $body[$switch ? 'country' : 'delivery_country'] ?? null;
        if (! is_string($destination) || ! isset(self::CURRENCIES[$destination])) {
            return $this->reject($request, 409);
        }

        $hasPin = array_key_exists('latitude', $body) || array_key_exists('longitude', $body);
        if ($switch) {
            if ($hasPin && (! isset($body['latitude'], $body['longitude'])
                || ! in_array($body['confirm_change'] ?? null, [true, 1, '1'], true))) {
                return $this->reject($request, 409, true);
            }
            $available = false;
            foreach ($market['choices'] ?? [] as $choice) {
                if (($choice['code'] ?? null) === $destination && ($choice['currency'] ?? null) === self::CURRENCIES[$destination]) {
                    $available = true;
                    break;
                }
            }
            if (! $available) {
                return $this->reject($request, 409);
            }

            $confirmed = $session->get('storefront.delivery_confirmed');
            $estimate = $session->get('storefront.cart_city');
            $differentCity = is_array($estimate) && is_string($estimate['name'] ?? null)
                && trim($estimate['name']) !== '' && ($estimate['code'] ?? null) !== $destination;
            $differentReview = $session->get('storefront.delivery_has_draft') === true
                && ($confirmed ?? $code) !== $destination;
            $filledAddress = false;
            foreach (['city', 'area', 'address', 'postal_code'] as $field) {
                if (is_string($body[$field] ?? null) && trim($body[$field]) !== '') {
                    $filledAddress = true;
                }
            }
            if (($differentCity || $differentReview || ($filledAddress && ($confirmed ?? $code) !== $destination))
                && ! in_array($body['confirm_change'] ?? null, [true, 1, '1'], true)) {
                return $this->reject($request, 409, true);
            }
        } elseif ($destination !== $code || ($market['source'] ?? null) !== 'saved'
            || $session->get(StoreCountryContext::SESSION_KEY) !== $code || $session->get('storefront.delivery_confirmed') !== $code) {
            return $this->reject($request, 409);
        }

        $cart = app(MarketCart::class)->state($request, false);
        if (($cart['revision'] ?? null) !== $revision || ($cart['code'] ?? null) !== $code
            || ($cart['currency'] ?? null) !== ($code === null ? null : self::CURRENCIES[$code])
            || (! $switch && (($cart['count'] ?? 0) <= 0 || ($cart['lines_available'] ?? false) !== true))) {
            return $this->reject($request, 409);
        }

        if ($switch && $hasPin) {
            $pin = $this->delivery->suggestedLocation($body['latitude'], $body['longitude']);
            if ($destination === $code || ($pin['country'] ?? null) !== $destination) {
                return $this->reject($request, 409);
            }
            $request->attributes->set('verified_country_switch_pin', $pin);
        }

        return $this->protect($next($request));
    }

    private function reject(Request $request, int $status, bool $needsConsent = false): Response
    {
        if ($status === 409 && ! $request->expectsJson() && ! $request->isJson()
            && $request->routeIs('checkout.delivery.country')) {
            return $this->protect(to_route('checkout.create', status: 303)->with('delivery_country_conflict', true));
        }

        $message = $status === 404 ? 'Not Found' : __($needsConsent ? 'store-delivery.confirm_edited' : 'store-market.cart_changed');
        $response = $request->expectsJson()
            ? response()->json($status === 404 ? ['message' => $message] : ['code' => $needsConsent ? 'delivery_country_confirmation_required' : 'market_cart_changed', 'message' => $message], $status)
            : response($message, $status, ['Content-Type' => 'text/plain; charset=UTF-8']);

        return $this->protect($response);
    }

    private function protect(Response $response): Response
    {
        $response->headers->set('Cache-Control', 'private, no-store');
        $response->headers->set('Referrer-Policy', 'no-referrer');
        $response->headers->set('X-Robots-Tag', 'noindex, nofollow');

        return $response;
    }
}
