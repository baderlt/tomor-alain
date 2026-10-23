<?php

namespace App\Services;

use App\Models\Order;
use App\Models\Setting;

class OrderWhatsAppService
{
    private const MAX_ITEMS = 8;

    public function paymentFallbackUrl(Order $order): ?string
    {
        $phone = preg_replace('/\D+/', '', (string) Setting::valueOf('whatsapp', ''));
        if (! is_string($phone) || preg_match('/^\d{8,15}$/', $phone) !== 1) {
            return null;
        }

        $order->loadMissing('items');
        $lines = [
            __('store.whatsapp_payment_failed_intro'),
            __('store.whatsapp_order_reference', ['number' => $order->number]),
            __('store.order_summary').':',
        ];

        foreach ($order->items->take(self::MAX_ITEMS) as $item) {
            $name = trim($item->product_name.($item->variant_name ? ' — '.$item->variant_name : ''));
            $lines[] = __('store.whatsapp_order_item', [
                'quantity' => $item->quantity,
                'name' => str($name)->limit(80)->toString(),
            ]);
        }

        $remainingItems = $order->items->count() - self::MAX_ITEMS;
        if ($remainingItems > 0) {
            $lines[] = __('store.whatsapp_more_items', ['count' => $remainingItems]);
        }

        $lines[] = __('store.whatsapp_order_total', [
            'total' => number_format((float) $order->total, 2),
            'currency' => $order->currency,
        ]);
        $lines[] = __('store.whatsapp_alternative_payment_request');

        return 'https://wa.me/'.$phone.'?text='.rawurlencode(implode("\n", $lines));
    }
}
