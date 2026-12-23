<?php

namespace App\Services;

use App\Models\Order;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Setting;
use App\Support\AdminOrderDisplay;

class MetaEventData
{
    public function displayedProduct(Product $product): array
    {
        $product->loadMissing('activeVariants');
        $variant = $product->has_variants
            ? ($product->activeVariants->firstWhere('stock', '>', 0) ?? $product->activeVariants->first())
            : null;

        return $this->product($product, $variant);
    }

    public function product(Product $product, ?ProductVariant $variant = null, int $quantity = 1): array
    {
        $price = (float) ($variant?->current_price ?? $product->current_price);

        return $this->contents([[
            'id' => (string) ($variant?->sku ?: $product->sku),
            'quantity' => $quantity,
            'item_price' => $price,
        ]], $price * $quantity, Setting::currencyCode()) + ['content_name' => $product->localized('name')];
    }

    public function cart(array $snapshot): array
    {
        return $this->contents($snapshot['items']->map(fn (array $item) => [
            'id' => (string) ($item['variant']?->sku ?: $item['product']->sku),
            'quantity' => (int) $item['quantity'],
            'item_price' => (float) $item['price'],
        ])->all(), $snapshot['subtotal'] + $snapshot['shipping']['fee'], Setting::currencyCode());
    }

    public function order(Order $order): array
    {
        $order->loadMissing('items');

        return $this->contents($order->items->map(fn ($item) => [
            'id' => (string) $item->sku,
            'quantity' => (int) $item->quantity,
            'item_price' => (float) $item->unit_price,
        ])->all(), (float) $order->total, $order->currency) + ['order_id' => $order->number];
    }

    private function contents(array $contents, float $value, string $currency): array
    {
        return [
            'content_ids' => array_values(array_unique(array_column($contents, 'id'))),
            'content_type' => 'product',
            'contents' => $contents,
            'num_items' => array_sum(array_column($contents, 'quantity')),
            'value' => round($value, AdminOrderDisplay::scale($currency, $value)),
            'currency' => $currency,
        ];
    }
}
