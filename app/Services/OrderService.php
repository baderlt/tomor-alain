<?php

namespace App\Services;

use App\Models\Country;
use App\Models\Order;
use App\Models\PaymentMethod;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Setting;
use App\Services\Payments\PaymentMethodFee;
use App\Services\Payments\TabbyService;
use App\Services\Payments\TamaraService;
use App\Services\Storefront\MarketPreview;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class OrderService
{
    public function __construct(
        private readonly CartService $cart,
        private readonly ShippingService $shipping
    ) {}

    public function create(array $customer, string $idempotencyKey): Order
    {
        if ($existing = Order::query()->where('idempotency_key', $idempotencyKey)->first()) {
            return $this->legacyResult($existing);
        }

        $rawItems = $this->cart->raw();
        if ($rawItems === []) {
            throw ValidationException::withMessages(['cart' => __('store.empty_cart')]);
        }

        try {
            return DB::transaction(function () use ($customer, $rawItems, $idempotencyKey) {
                $resolved = [];
                $subtotal = 0;
                $productIds = collect($rawItems)->pluck('product_id')->unique()->values();
                $variantIds = collect($rawItems)->pluck('variant_id')->filter()->unique()->values();
                $products = Product::query()->whereKey($productIds)->lockForUpdate()->get()->keyBy('id');
                $variants = ProductVariant::query()->whereKey($variantIds)->lockForUpdate()->get()->keyBy('id');
                $products->load('primaryImage');

                foreach ($rawItems as $item) {
                    $product = $products->get($item['product_id']);
                    if (! $product || ! $product->is_active
                        || (MarketPreview::enabled() && ! $product->isAvailableIn(Country::DEFAULT_CODE))) {
                        throw ValidationException::withMessages(['cart' => __('store.product_unavailable')]);
                    }

                    $variant = null;
                    if ($product->has_variants) {
                        $variant = $variants->get($item['variant_id']);
                        if (! $variant || $variant->product_id !== $product->id || ! $variant->is_active) {
                            throw ValidationException::withMessages(['cart' => __('store.select_variant')]);
                        }
                    }

                    $stock = $variant?->stock ?? $product->stock;
                    if ($item['quantity'] < 1 || $item['quantity'] > $stock) {
                        throw ValidationException::withMessages(['cart' => __('store.insufficient_stock')]);
                    }

                    $price = (float) ($variant?->current_price ?? $product->current_price);
                    $lineTotal = $price * $item['quantity'];
                    $subtotal += $lineTotal;
                    $resolved[] = compact('product', 'variant', 'price', 'lineTotal') + ['quantity' => $item['quantity']];
                }

                $shipping = $this->shipping->quote($subtotal, $customer['city'] ?? null);
                $paymentMethod = in_array($customer['payment_method'], ['tabby', 'tamara'], true)
                    ? PaymentMethod::query()->where('code', $customer['payment_method'])->first()
                    : null;
                $paymentFeePercentage = PaymentMethodFee::percentage($paymentMethod);
                $paymentFee = PaymentMethodFee::amount($subtotal, $paymentFeePercentage);
                $currency = Setting::currencyCode();
                // The current checkout only serves the UAE. Never infer a country for old orders.
                unset($customer['delivery_country_code']);
                if (config('app.multi_country')) {
                    $country = Country::active()->whereKey(Country::DEFAULT_CODE)->where('currency', $currency)->first();
                    if (! $country) {
                        throw ValidationException::withMessages(['cart' => __('store.payment_unavailable')]);
                    }
                    $customer['delivery_country_code'] = $country->code;
                }
                if (in_array($customer['payment_method'], ['tabby', 'tamara'], true) && ! $paymentMethod) {
                    throw ValidationException::withMessages(['payment_method' => __('store.payment_unavailable')]);
                }
                if ($paymentMethod) {
                    $provider = $paymentMethod->code === 'tabby' ? app(TabbyService::class) : app(TamaraService::class);
                    if (! $provider->availabilityFor($currency, $paymentMethod, $subtotal + $shipping['fee'] + $paymentFee)['available']) {
                        throw ValidationException::withMessages(['payment_method' => __('store.payment_unavailable')]);
                    }
                }

                $order = Order::create($customer + [
                    'number' => $this->nextNumber(),
                    'locale' => app()->getLocale(),
                    'status' => 'pending',
                    'payment_status' => 'pending',
                    'subtotal' => $subtotal,
                    'shipping_total' => $shipping['fee'],
                    'payment_fee_percentage' => $paymentFeePercentage,
                    'payment_fee_amount' => $paymentFee,
                    'discount_total' => 0,
                    'total' => $subtotal + $shipping['fee'] + $paymentFee,
                    'currency' => $currency,
                    'public_token' => hash('sha256', Str::uuid().Str::random(40)),
                    'idempotency_key' => $idempotencyKey,
                ]);

                foreach ($resolved as $item) {
                    $product = $item['product'];
                    $variant = $item['variant'];
                    $order->items()->create([
                        'product_id' => $product->id,
                        'product_variant_id' => $variant?->id,
                        'product_name' => $product->localized('name'),
                        'variant_name' => $variant?->localized('name'),
                        'sku' => $variant?->sku ?? $product->sku,
                        'image' => $variant?->image ?: $product->primaryImage?->path,
                        'quantity' => $item['quantity'],
                        'unit_price' => $item['price'],
                        'line_total' => $item['lineTotal'],
                        'product_snapshot' => [
                            'name_ar' => $product->name_ar, 'name_fr' => $product->name_fr, 'name_en' => $product->name_en,
                            'variant_ar' => $variant?->name_ar, 'variant_fr' => $variant?->name_fr, 'variant_en' => $variant?->name_en,
                            'image' => $variant?->image ?: $product->primaryImage?->path,
                        ],
                    ]);

                    $variant
                        ? $variant->decrement('stock', $item['quantity'])
                        : $product->decrement('stock', $item['quantity']);
                }

                if ($customer['payment_method'] !== 'tabby') {
                    $this->cart->clear();
                }

                return $order->load('items');
            }, 3);
        } catch (QueryException $exception) {
            $existing = Order::query()->where('idempotency_key', $idempotencyKey)->first();
            if ($existing) {
                return $this->legacyResult($existing);
            }

            throw $exception;
        }
    }

    /** A staged market key can never act as a public legacy checkout receipt, even after toggling the flag off. */
    private function legacyResult(Order $order): Order
    {
        // Presence of any non-null snapshot is enough; don't decrypt private historical details here.
        if ($order->getRawOriginal('market_order_snapshot') !== null) {
            $headers = ['Cache-Control' => 'private, no-store', 'Referrer-Policy' => 'no-referrer'];
            $message = __('store-market.cart_changed');
            throw new \Illuminate\Http\Exceptions\HttpResponseException(
                request()->expectsJson()
                    ? response()->json(['code' => 'market_order_conflict', 'message' => $message], 409, $headers)
                    : response($message, 409, $headers)
            );
        }

        return $order;
    }

    public function releaseFailedTabbyOrder(Order $order): void
    {
        DB::transaction(function () use ($order): void {
            $locked = Order::query()->lockForUpdate()->with('items')->findOrFail($order->id);
            $metadata = $locked->payment_metadata ?? [];
            if ($locked->payment_method !== 'tabby' || $locked->payment_status === 'paid'
                || ($metadata['stock_released'] ?? false)) {
                return;
            }
            foreach ($locked->items as $item) {
                if ($item->product_variant_id) {
                    ProductVariant::whereKey($item->product_variant_id)->increment('stock', $item->quantity);
                } else {
                    Product::whereKey($item->product_id)->increment('stock', $item->quantity);
                }
            }
            $metadata['stock_released'] = true;
            $locked->update(['status' => 'cancelled', 'payment_status' => 'failed', 'payment_metadata' => $metadata]);
        }, 3);
    }

    private function nextNumber(): string
    {
        return 'CMD-'.now()->format('Ymd').'-'.Str::upper(Str::random(10));
    }
}
