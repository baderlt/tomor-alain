<?php

namespace App\Services;

use App\Models\Order;
use App\Models\Product;
use App\Models\ProductVariant;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

class CartService
{
    private const SESSION_KEY = 'cart.items';

    private ?array $resolvedSnapshot = null;

    public function __construct(private readonly ShippingService $shipping) {}

    public function raw(): array
    {
        $items = session(self::SESSION_KEY, []);
        $pending = session('checkout.tabby_pending_order');
        if ($pending) {
            $status = Order::query()->whereKey($pending)->value('payment_status');
            if ($status === 'paid') {
                if (hash('sha256', serialize($items)) === session('checkout.tabby_cart_hash')) {
                    $this->clear();
                    $items = [];
                }
                session()->forget(['checkout.tabby_pending_order', 'checkout.tabby_cart_hash']);
            } elseif ($status === 'failed' || $status === null) {
                session()->forget(['checkout.tabby_pending_order', 'checkout.tabby_cart_hash']);
            }
        }

        return $items;
    }

    public function rememberTabbyOrder(Order $order): void
    {
        session(['checkout.tabby_pending_order' => $order->id,
            'checkout.tabby_cart_hash' => hash('sha256', serialize(session(self::SESSION_KEY, [])))]);
    }

    public function add(Product $product, ?ProductVariant $variant, int $quantity): void
    {
        if (! $product->is_active) {
            throw ValidationException::withMessages(['product' => __('store.product_unavailable')]);
        }
        if ($product->has_variants && (! $variant || ! $variant->is_active || $variant->product_id !== $product->id)) {
            throw ValidationException::withMessages(['variant_id' => __('store.select_variant')]);
        }

        $available = $variant?->stock ?? $product->stock;
        $key = $this->key($product->id, $variant?->id);
        $items = $this->raw();
        $newQuantity = ($items[$key]['quantity'] ?? 0) + $quantity;

        if ($newQuantity > $available) {
            throw ValidationException::withMessages(['quantity' => __('store.insufficient_stock')]);
        }

        $items[$key] = ['product_id' => $product->id, 'variant_id' => $variant?->id, 'quantity' => $newQuantity];
        session([self::SESSION_KEY => $items]);
        $this->invalidate();
    }

    public function update(string $key, int $quantity): void
    {
        $items = $this->raw();
        if (! isset($items[$key])) {
            return;
        }

        $country = request()->attributes->get('market_preview_context')['code'] ?? null;
        $product = Product::active()->availableIn($country)->find($items[$key]['product_id']);
        $variant = $items[$key]['variant_id'] ? ProductVariant::where('product_id', $product?->id)->find($items[$key]['variant_id']) : null;
        $available = $variant?->stock ?? $product?->stock ?? 0;
        if ($quantity > $available) {
            throw ValidationException::withMessages(['quantity' => __('store.insufficient_stock')]);
        }
        $items[$key]['quantity'] = $quantity;
        session([self::SESSION_KEY => $items]);
        $this->invalidate();
    }

    public function remove(string $key): void
    {
        $items = $this->raw();
        unset($items[$key]);
        session([self::SESSION_KEY => $items]);
        $this->invalidate();
    }

    public function clear(): void
    {
        session()->forget(self::SESSION_KEY);
        $this->invalidate();
    }

    public function snapshot(?string $city = null): array
    {
        $raw = $this->raw();
        if ($this->resolvedSnapshot !== null) {
            $snapshot = $this->resolvedSnapshot;
            if ($city !== null) {
                $snapshot['shipping'] = $this->shipping->quote($snapshot['subtotal'], $city);
            }

            return $snapshot;
        }

        if ($raw === []) {
            return $this->resolvedSnapshot = [
                'items' => collect(),
                'count' => 0,
                'subtotal' => 0.0,
                'shipping' => $this->shipping->quote(0),
            ];
        }

        $country = request()->attributes->get('market_preview_context')['code'] ?? null;
        $products = Product::with('primaryImage')->availableIn($country)->whereIn('id', collect($raw)->pluck('product_id'))->get()->keyBy('id');
        $variants = ProductVariant::whereIn('id', collect($raw)->pluck('variant_id')->filter())->get()->keyBy('id');

        $items = collect($raw)->map(function (array $item, string $key) use ($products, $variants) {
            $product = $products->get($item['product_id']);
            $variant = $item['variant_id'] ? $variants->get($item['variant_id']) : null;
            if (! $product || ! $product->is_active || ($product->has_variants && (! $variant || ! $variant->is_active))) {
                return null;
            }
            $price = (float) ($variant?->current_price ?? $product->current_price);

            return [
                'key' => $key,
                'product' => $product,
                'variant' => $variant,
                'quantity' => $item['quantity'],
                'price' => $price,
                'total' => $price * $item['quantity'],
            ];
        })->filter()->values();

        $subtotal = (float) $items->sum('total');
        $this->resolvedSnapshot = [
            'items' => $items,
            'count' => (int) collect($raw)->sum('quantity'),
            'subtotal' => $subtotal,
            'shipping' => $this->shipping->quote($subtotal),
        ];

        return $city === null ? $this->resolvedSnapshot : $this->snapshot($city);
    }

    public function items(): Collection
    {
        return $this->snapshot()['items'];
    }

    public function subtotal(): float
    {
        return $this->snapshot()['subtotal'];
    }

    public function count(): int
    {
        return $this->snapshot()['count'];
    }

    public function invalidate(): void
    {
        $this->resolvedSnapshot = null;
    }

    private function key(int $productId, ?int $variantId): string
    {
        return $productId.':'.($variantId ?? 'base');
    }
}
