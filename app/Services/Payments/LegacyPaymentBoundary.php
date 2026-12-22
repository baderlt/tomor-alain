<?php

namespace App\Services\Payments;

use App\Models\Order;
use Illuminate\Database\Eloquent\Builder;

/** Legacy payment ingress must never resolve a synthetic market order, even after turning the preview off. */
final class LegacyPaymentBoundary
{
    public static function orders(): Builder
    {
        $order = new Order;
        $query = $order->newQuery();

        // The legacy installation still works before the additive snapshot migration has been applied.
        if ($order->getConnection()->getSchemaBuilder()->hasColumn($order->getTable(), 'market_order_snapshot')) {
            $query->whereNull('market_order_snapshot');
        }

        return $query;
    }

    public static function marked(Order $order): bool
    {
        $facts = $order->getRawOriginal();
        if (array_key_exists('market_order_snapshot', $facts)) {
            return $facts['market_order_snapshot'] !== null;
        }

        // A partially loaded model must not silently bypass the boundary.
        return $order->exists && ! self::orders()->whereKey($order->getKey())->exists();
    }
}
