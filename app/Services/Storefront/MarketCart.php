<?php

namespace App\Services\Storefront;

use App\Models\Country;
use App\Models\Order;
use App\Services\OrderService;
use Illuminate\Support\Facades\DB;
use App\Services\CartService;
use Brick\Math\BigDecimal;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/** Phase 6 request-local quotes, never a replacement for a historical order snapshot. */
final class MarketCart
{
    public static function enabled(): bool
    {
        return MarketPreview::publicCatalogEnabled()
            || (MarketPreview::previewEnabled() && config('storefront_country.cart_preview') === true);
    }

    public function raw(Request $r): array
    {
        // Legacy CartService::raw() reconciles pending payments. A browse/switch must NEVER do that.
        $raw = $r->session()->get('cart.items', []);
        return is_array($raw) ? $raw : [];
    }

    private function fresh(Request $r, array $raw): array
    {
        $market = MarketPreview::current($r);
        $city = $r->attributes->get('market_city_estimate', $r->session()->get('storefront.cart_city'));
        $name = is_array($city) ? ($city['name'] ?? null) : null;
        $scope = is_string($name) && trim($name) !== '' && mb_strlen($name) <= 120
            && ! preg_match('/[[:cntrl:]]/u', $name) && ($city['code'] ?? null) === $market['code'] ? $market['code'] : null;
        $value = $scope === null ? null : $name;
        // A missing/inactive default yields an unavailable quote, not another country's amount.
        $country = $market['country'] ?? new Country;
        return app(MarketCartQuote::class)->quote($raw, $country, $value, $scope)
            + ['city' => $value, 'city_country' => $scope];
    }

    public function state(Request $r, bool $acknowledge = false): array
    {
        $s = $r->session();
        $key = 'market_cart_quote';
        $q = $r->attributes->get($key);
        if (! is_array($q)) {
            $raw = $this->raw($r);
            $q = $this->fresh($r, $raw);
            $lines = [];
            foreach ($q['items'] as $lineKey => $line) {
                $lines[] = [$lineKey, $line['product_id'], $line['variant_id'], $line['quantity'],
                    $line['available'], $line['reason'] ?? null, $line['price'], $line['total']];
            }
            $fingerprint = hash('sha256', serialize([$q['code'], $q['currency'], $lines,
                $q['available'], $q['subtotal'], $q['total'], $q['shipping'], $q['city']]));
            $q['revision'] = hash('sha256', serialize([$s->getId(), $s->get('storefront.cart_version', 0), $fingerprint]));
            $q['signature'] = $fingerprint;
            $old = $s->get('storefront.cart_seen');
            $changed = $raw !== [] && is_array($old) && ($old['had_items'] ?? false)
                && ($old['signature'] ?? null) !== $fingerprint;
            $q['notice'] = $changed ? __('store-market.cart_repriced') : null;
            $r->attributes->set($key, $q);
        }
        if ($acknowledge && ! $r->attributes->has('market_city_estimate')) {
            $s->put('storefront.cart_seen', ['signature' => $q['signature'], 'had_items' => $q['items']->isNotEmpty()]);
        }

        return $q;
    }

    public function rememberEstimate(Request $r): void
    {
        if (! $r->isMethod('GET') || ! $r->routeIs('cart.index','checkout.create') || ! $r->query->has('city')) {
            return;
        }
        $market = MarketPreview::current($r);
        $args = $r->query->all();
        $city = $args['city'] ?? null;
        if (! is_string($city) || ! $market['code'] || ($args['city_country'] ?? null) !== $market['code']
            || mb_strlen($city) > 120 || preg_match('/[\x00-\x1f\x7f]/u', $city)) {
            return;
        }
        // Links are display-only: forms must confirm the revision of the persisted cart, not this estimate.
        $base = $this->state($r);
        $r->attributes->set('market_cart_base_revision', $base['revision']);
        $r->attributes->set('market_city_estimate', ['code' => $market['code'], 'name' => trim($city)]);
        $r->attributes->remove('market_cart_quote');
    }

    public function saveEstimate(Request $r, string $code, ?string $name): void
    {
        $city = trim($name ?? '');
        if ($city === '') {
            $r->session()->forget('storefront.cart_city');
        } else {
            $r->session()->put('storefront.cart_city', ['code' => $code, 'name' => $city]);
        }
        $r->session()->increment('storefront.cart_version');
        $r->attributes->remove('market_cart_quote');
    }

    /** Price a submitted city without changing stored draft or CAS state until every merchandise line was rechecked. */
    public function acceptReviewedCity(Request $r, string $code, string $name): array
    {
        $prior = $this->state($r);
        $r->attributes->set('market_city_estimate',['code'=>$code,'name'=>$name]);
        $r->attributes->remove('market_cart_quote');
        try {
            $candidate = $this->state($r);
        } finally {
            $r->attributes->remove('market_city_estimate');
            $r->attributes->set('market_cart_quote',$prior);
        }
        $economics = static fn (array $q) => $q['items']->map(static fn (array $line) =>
            [$line['product_id'],$line['variant_id'],$line['quantity'],$line['available'],$line['price'],$line['total']])->all();
        abort_unless($candidate['available'] && $candidate['code'] === $code && $candidate['currency'] === $prior['currency']
            && $candidate['subtotal'] === $prior['subtotal'] && $economics($candidate) === $economics($prior),
            409, __('store-market.cart_changed'));

        $this->saveEstimate($r,$code,$name);
        $s = $r->session();
        $candidate['revision'] = hash('sha256', serialize([$s->getId(),$s->get('storefront.cart_version',0),$candidate['signature']]));
        $r->attributes->set('market_cart_quote',$candidate);
        return $candidate;
    }

    public static function canEdit(Request $request, array $market): bool
    {
        if (! $market['base_aed'] || $market['code'] === null) {
            return false;
        }

        // Detected markets can edit a revision-bound cart, never authorize an order.
        return ($market['source'] === 'saved' && $market['code'] === $request->session()->get(StoreCountryContext::SESSION_KEY))
            || (MarketCheckout::enabled() && in_array($market['source'], ['default', 'ip', 'geoip', 'cookie'], true));
    }

    public function viewData(Request $r, bool $ack = false): array
    {
        if (! self::enabled() || ! $r->attributes->has('market_preview_context')) {
            return [];
        }
        $m = MarketPreview::current($r);
        $q = $this->state($r, $ack);
        return ['marketCartPreview' => true, 'marketCartCanEdit' => self::canEdit($r, $m),
            'marketCartQuote' => $q, 'marketCartRevision' => $r->attributes->get('market_cart_base_revision', $q['revision']), 'marketCartNotice' => $q['notice']];
    }

    public function switchMarket(Request $r): void
    {
        $r->session()->increment('storefront.cart_version');
        $r->session()->forget(['storefront.cart_city','storefront.delivery_confirmed','storefront.delivery_has_draft','storefront.delivery_review','storefront.stage_order_pending']);
        $r->attributes->remove('market_preview_context');
        $r->attributes->remove('market_cart_quote');
    }

    public function change(Request $r, string $action, string $key, ?array $line = null): array
    {
        $raw = $this->raw($r);
        if ($action === 'remove') {
            unset($raw[$key]);
        } else {
            if (! $line) {
                throw ValidationException::withMessages(['product' => __('store-market.unavailable')]);
            }
            $raw[$key] = $line;
            $candidate = $this->fresh($r, $raw);
            $priced = $candidate['items']->get($key);
            if (! ($priced['available'] ?? false)) {
                throw ValidationException::withMessages(['product' => ($priced['reason'] ?? '') === 'insufficient_stock'
                    ? __('store.insufficient_stock') : __('store-market.unavailable')]);
            }
        }
        $r->session()->put('cart.items', $raw);
        $r->session()->increment('storefront.cart_version');
        $r->attributes->remove('market_cart_quote');
        $q = $this->state($r, true);
        // The shopper just explicitly changed a quantity/line; that is not a market price change.
        $q['notice'] = null;
        $r->attributes->set('market_cart_quote', $q);
        return $q;
    }

    /** Isolated AE/COD only. Don't persist an order if authoritative locked amounts differ from the reviewed cart. */
    public function createMatchingTestOrder(Request $r, array $q, OrderService $orders, array $customer, string $key): Order
    {
        $raw = $this->raw($r);
        try {
            return DB::transaction(function () use ($q, $orders, $customer, $key) {
                $order = $orders->create($customer, $key);
                abort_unless($order->wasRecentlyCreated, 409, __('store-market.cart_changed'));
                $order->refresh()->load('items');
                abort_unless($order->currency === 'AED' && $order->payment_method === 'cod'
                    && $order->subtotal === $q['subtotal'] && $order->shipping_total === $q['shipping']['fee']
                    && $order->total === $q['total'] && $order->items->count() === $q['items']->count(),
                    409, __('store-market.cart_changed'));
                foreach ($order->items as $line) {
                    $expected = $q['items']->get($line->product_id.':'.($line->product_variant_id ?? 'base'));
                    abort_unless($expected && $expected['quantity'] === (int) $line->quantity
                        && $expected['price'] === $line->unit_price && $expected['total'] === $line->line_total,
                        409, __('store-market.cart_changed'));
                }
                return $order;
            });
        } catch (\Throwable $e) {
            // Legacy COD clears the session in its own transaction; restore only our locked session on rollback.
            $r->session()->put('cart.items', $raw);
            app(CartService::class)->invalidate();
            throw $e;
        }
    }

    /** Existing AED order creation still uses legacy shipping. Refuse, never show one fee and charge another. */
    public function legacyCodMatches(Request $r, array $q): bool
    {
        if ($q['code'] !== 'AE' || $q['currency'] !== 'AED' || ! $q['available'] || $q['total'] === null) {
            return false;
        }
        if ($r->session()->has('checkout.tabby_pending_order')) {
            return false; // Don't reconcile or replace a previous payment while in a market preview.
        }
        $city = $r->isMethod('POST') ? $r->input('city') : $q['city'];
        if ($city !== null && ! is_string($city)) {
            return false;
        }
        $country = MarketPreview::current($r)['country'];
        $cityQuote = app(MarketCartQuote::class)->quote($this->raw($r), $country, $city, 'AE');
        if (! $cityQuote['available'] || $cityQuote['total'] !== $q['total']) {
            return false;
        }
        if (BigDecimal::of($q['total'])->isGreaterThan('9999999999.99')) {
            return false;
        }
        $legacy = app(CartService::class)->snapshot($city);
        return $q['items']->count() === $legacy['items']->count()
            && $q['subtotal'] === number_format($legacy['subtotal'], 2, '.', '')
            && $q['shipping']['fee'] === number_format($legacy['shipping']['fee'], 2, '.', '');
    }
}
