<?php

namespace App\Http\Controllers;

use App\Http\Requests\CartItemRequest;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Setting;
use App\Services\CartService;
use App\Services\Storefront\MarketPreview;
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
        $snapshot = $this->cart->snapshot();

        return view('store.cart', [
            'items' => $snapshot['items'],
            'subtotal' => $snapshot['subtotal'],
            'shipping' => $snapshot['shipping'],
        ]);
    }

    public function store(CartItemRequest $request, Product $product): RedirectResponse|JsonResponse
    {
        $variant = $request->integer('variant_id')
            ? ProductVariant::where('product_id', $product->id)->find($request->integer('variant_id'))
            : null;
        if ($request->attributes->has('market_preview_context')) {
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
        $this->cart->update($key, $validated['quantity']);

        if ($request->expectsJson()) {
            return $this->drawerResponse(__('store.cart_updated'));
        }

        return back()->with('success', __('store.cart_updated'));
    }

    public function destroy(Request $request, string $key): RedirectResponse|JsonResponse
    {
        $this->cart->remove($key);

        if ($request->expectsJson()) {
            return $this->drawerResponse(__('store.item_removed'));
        }

        return back()->with('success', __('store.item_removed'));
    }

    private function drawerResponse(string $message, ?array $metaEvent = null): JsonResponse
    {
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
