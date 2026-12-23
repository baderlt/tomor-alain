<?php

namespace App\Services\Notifications;

use App\Models\Order;
use App\Services\Payments\LegacyPaymentBoundary;
use Illuminate\Database\Eloquent\Builder;

/** The pre-market notification channel is UAE-only. This boundary is independent of preview flags. */
final class LegacyNotificationBoundary
{
    public static function orders(): Builder
    {
        $q = LegacyPaymentBoundary::orders();
        $table = $q->getModel()->getTable();
        if ($q->getModel()->getConnection()->getSchemaBuilder()->hasColumn($table, 'delivery_country_code')) {
            $q->where(function ($b) {
                $b->whereNull('delivery_country_code')->orWhere('delivery_country_code', 'AE');
            });
        }
        return $q;
    }

    public static function allows(Order $order): bool
    {
        if (!$order->exists || !$order->getKey()) { return false; }
        $raw = $order->getAttributes();
        if (($raw['market_order_snapshot'] ?? null) !== null
            || (isset($raw['delivery_country_code']) && $raw['delivery_country_code'] !== 'AE')) {
            return false;
        }

        // Re-read authoritative persisted routing facts. A stale or partial model may lack either column.
        // Check the saved country in PHP as well: MySQL's default text collation isn't case-sensitive.
        $schema = $order->getConnection()->getSchemaBuilder();
        $cols = ['id'];
        foreach (['delivery_country_code','market_order_snapshot'] as $column) {
            if (array_key_exists($column, $raw) || $schema->hasColumn($order->getTable(), $column)) {
                $cols[] = $column;
            }
        }
        $facts = $order->newQuery()->toBase()->where('id', $order->getKey())->first($cols);
        return $facts !== null && ($facts->market_order_snapshot ?? null) === null
            && (($facts->delivery_country_code ?? null) === null || $facts->delivery_country_code === 'AE');
    }
}
