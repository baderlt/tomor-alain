<?php

namespace App\Http\Controllers;

use App\Http\Requests\CartItemRequest;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Setting;
use App\Services\CartService;
use App\Services\Storefront\MarketPreview;
use App\Services\Storefront\MarketCart;
use Illuminate\Validation\ValidationException;
use App\Services\MetaEventData;
use App\Services\MetaTracking;
use App\Services\ShippingService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class CartController extends Controller
{
    public function __construct(private readonly CartService $cart) {}

    public function index(ShippingService $shipping): View
    {
        if (MarketCart::enabled()) {
            $s = app(MarketCart::class)->state(request(), true);
            return view('store.cart', ['items' => $s['items'], 'subtotal' => $s['subtotal'], 'shipping' => $s['shipping']]
                + MarketPreview::viewData(request()));
        }
        $snapshot = $this->cart->snapshot();

        return view('store.cart', [
            'items' => $snapshot['items'],
            'subtotal' => $snapshot['subtotal'],
            'shipping' => $snapshot['shipping'],
        ]);
    }

    public function estimate(Request $request): RedirectResponse|JsonResponse
    {
        abort_unless(MarketCart::enabled(), 404);
        $v = $request->validate(['city' => ['nullable','string','max:120','not_regex:/[[:cntrl:]]/u'], 'city_country' => ['required','in:AE,QA,OM']]);
        abort_unless($v['city_country'] === MarketPreview::current($request)['code'], 409, __('store-market.cart_changed'));
        app(MarketCart::class)->saveEstimate($request, $v['city_country'], $v['city'] ?? null);
        return $request->expectsJson() ? $this->drawerResponse(__('store.cart_updated')) : redirect()->route('cart.index');
    }

    public function store(CartItemRequest $request, Product $product): RedirectResponse|JsonResponse
    {
        if (MarketCart::enabled()) {
            $marketCart = app(MarketCart::class);
            $variantId = $request->filled('variant_id') ? $request->integer('variant_id') : null;
            $key = $product->id.':'.($variantId ?? 'base');
            // CartItemRequest is a clone: invalidate the same request-local quote used by the middleware/drawer.
            $canonical = request();
            $existing = $marketCart->raw($canonical)[$key] ?? [];
            $prior = is_array($existing) ? ($existing['quantity'] ?? 0) : null;
            abort_unless(is_int($prior) && $prior >= 0 && $prior <= PHP_INT_MAX - $request->integer('quantity'), 409, __('store-market.cart_changed'));
            $quantity = $prior + $request->integer('quantity');
            $marketCart->change($canonical, 'set', $key, ['product_id' => $product->getKey(), 'variant_id' => $variantId, 'quantity' => $quantity]);

            return $request->expectsJson() ? $this->drawerResponse(__('store.added_to_cart')) : back()->with('success', __('store.added_to_cart'));
        }
        $variant = $request->integer('variant_id')
            ? ProductVariant::where('product_id', $product->id)->find($request->integer('variant_id'))
            : null;
        if ($request->attributes->has('market_preview_context')) {
            $country = $request->attributes->get('market_preview_context')['code'];
            if (! $product->isAvailableIn($country)) {
                throw ValidationException::withMessages(['product' => __('store-market.unavailable')]);
            }
            $offer = MarketPreview::offers([$product])[$product->id] ?? [];
            if (($request->filled('variant_id') && (! $product->has_variants || ! $variant))
                || ($product->has_variants && (! $variant || ! isset($offer['variants'][$variant->id])))) {
                throw ValidationException::withMessages(['variant_id' => __('store.select_variant')]);
            }
            $line = $product->has_variants ? $offer['variants'][$variant->id] : $offer;
            if (! ($line['available'] ?? false) || ! ($line['in_stock'] ?? false)) {
                throw ValidationException::withMessages(['product' => __('store-market.unavailable')]);
            }
        }
        $this->cart->add($product, $variant, $request->integer('quantity'));

        $metaEvent = $request->attributes->has('market_preview_context') ? null : app(MetaTracking::class)->record('AddToCart',
            fn () => app(MetaEventData::class)->product($product, $variant, $request->integer('quantity')));

        if ($request->expectsJson()) {
            return $this->drawerResponse(__('store.added_to_cart'), $metaEvent);
        }

        return back()->with('success', __('store.added_to_cart'))->with('meta.flash', $metaEvent ? [$metaEvent] : []);
    }

    public function update(Request $request, string $key): RedirectResponse|JsonResponse
    {
        $validated = $request->validate(['quantity' => ['required', 'integer', 'min:1', 'max:100']]);
        if (MarketCart::enabled()) {
            $cart = app(MarketCart::class);
            $line = $cart->raw($request)[$key] ?? null;
            abort_unless(is_array($line), 409, __('store-market.cart_changed'));
            $line['quantity'] = (int) $validated['quantity'];
            $cart->change($request, 'set', $key, $line);
        } else {
            $this->cart->update($key, $validated['quantity']);
        }

        if ($request->expectsJson()) {
            return $this->drawerResponse(__('store.cart_updated'));
        }

        return back()->with('success', __('store.cart_updated'));
    }

    public function destroy(Request $request, string $key): RedirectResponse|JsonResponse
    {
        if (MarketCart::enabled()) {
            app(MarketCart::class)->change($request, 'remove', $key);
        } else {
            $this->cart->remove($key);
        }

        if ($request->expectsJson()) {
            return $this->drawerResponse(__('store.item_removed'));
        }

        return back()->with('success', __('store.item_removed'));
    }

    private function drawerResponse(string $message, ?array $metaEvent = null): JsonResponse
    {
        if (MarketCart::enabled()) {
            $r = request();
            $q = app(MarketCart::class)->state($r);
            ['items' => $items, 'subtotal' => $subtotal, 'shipping' => $shipping] = $q;
            $counts = $items->filter(fn ($line) => $line['product_id'] !== null)
                ->groupBy('product_id')->map(fn ($rows) => $rows->sum('quantity'));
            $data = MarketPreview::viewData($r);

            return response()->json(['meta_event' => null, 'message' => $message, 'count' => $q['count'],
                'country' => $q['code'], 'currency' => $q['currency'], 'subtotal' => $subtotal, 'total' => $q['total'],
                'available' => $q['available'], 'shipping' => $shipping, 'revision' => $q['revision'],
                'cart_revision' => $q['revision'], 'notice' => $q['notice'], 'product_counts' => $counts,
                'formatted_subtotal' => $subtotal !== null ? $subtotal.' '.$q['currency'] : __('store-market.unavailable'),
                'html' => view('partials.cart-drawer-content', compact('items','subtotal','shipping') + $data)->render()]);
        }
        $snapshot = $this->cart->snapshot();
        ['items' => $items, 'subtotal' => $subtotal, 'shipping' => $shipping] = $snapshot;
        $productCounts = $items
            ->groupBy(fn (array $item) => (string) $item['product']->id)
            ->map(fn ($productItems) => (int) $productItems->sum('quantity'))
            ->all();

        return response()->json([
            'meta_event' => $metaEvent,
            'message' => $message,
            'count' => $snapshot['count'],
            'subtotal' => $subtotal,
            'formatted_subtotal' => number_format($subtotal, 2).' '.Setting::valueOf('currency', 'MAD'),
            'product_counts' => $productCounts,
            'html' => view('partials.cart-drawer-content', compact('items', 'subtotal', 'shipping'))->render(),
        ]);
    }
}
