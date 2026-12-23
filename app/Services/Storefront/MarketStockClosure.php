<?php

namespace App\Services\Storefront;

use App\Models\MarketPaymentAttempt;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductVariant;
use DomainException;
use Illuminate\Support\Facades\DB;

/** Explicit local/staging closure, never a reaction to a failed payment callback. */
final class MarketStockClosure
{
    public const EXPIRY_HOURS = 24;
    public function close(int $id, string $reason, bool $apply = false): string
    {
        $this->check(MarketOrderWriter::enabled() && in_array($reason, ['cancelled', 'expired'], true));
        return DB::transaction(function () use ($id, $reason, $apply) {
            $order = Order::whereKey($id)->lockForUpdate()->first();
            $this->check($order !== null);
            $facts = $order->market_order_snapshot;
            $cod = $order->payment_method === 'cod' && ($facts['phase'] ?? null) === 8 && ($facts['scope'] ?? null) === 'staging_cod';
            $fixture = $order->payment_method === 'myfatoorah' && ($facts['phase'] ?? null) === 9 && ($facts['scope'] ?? null) === 'staging_payment';
            $this->check($cod || $fixture);
            $metadata = $order->payment_metadata ?? [];
            if (isset($metadata['market_stock_release'])) {
                $this->check($order->status === 'cancelled');
                return 'already_released';
            }
            $this->check(is_array($metadata) && $order->status === 'pending' && $order->payment_status === 'pending'
                && $order->paid_at === null && $order->confirmed_at === null && !($metadata['stock_released'] ?? false));
            if ($reason === 'expired') {
                // A pending COD order is NOT a time-limited payment attempt.
                $this->check($fixture && $order->created_at && $order->created_at->lte(now()->subHours(self::EXPIRY_HOURS)));
            }
            $attempts = MarketPaymentAttempt::where('order_id', $id)->orderBy('id')->lockForUpdate()->get();
            $this->check($cod ? $attempts->isEmpty() : $attempts->isNotEmpty());
            foreach ($attempts as $a) {
                // Only the offline fixture is exhaustive here. Real, pending, ambiguous and paid
                // attempts stay reserved until an authoritative merchant reconciliation exists.
                $this->check($a->provider === 'myfatoorah' && $a->mode === 'test'
                    && $a->provider_reference === '71'.$a->getKey() && $a->provider_payment_id === '82'.$a->getKey()
                    && in_array($a->status, ['failed', 'cancelled'], true) && $a->status === $a->simulated_state
                    && !$a->paid_at && !$a->reconciliation_required);
            }
            $lines = $order->items()->orderBy('id')->lockForUpdate()->get();
            $this->check($lines->isNotEmpty());
            $targets = ['product'=>[], 'variant'=>[]]; $parents = [];
            foreach ($lines as $line) {
                $s = $line->market_price_snapshot; $pid = (int) $line->product_id; $vid = $line->product_variant_id;
                $kind = $vid === null ? 'product' : 'variant'; $target = (int) ($vid ?? $pid); $qty = (int) $line->quantity;
                $this->check(is_array($s) && $pid > 0 && $target > 0 && $qty > 0
                    && ($s['product_id'] ?? null) === $pid && array_key_exists('variant_id', $s)
                    && $s['variant_id'] === ($vid === null ? null : (int)$vid) && ($s['quantity'] ?? null) === $qty
                    && ($s['stock_target'] ?? null) === $kind && ($s['stock_target_id'] ?? null) === $target
                    && !isset($targets[$kind][$target]));
                $targets[$kind][$target] = $qty; $parents[$pid] = $pid;
            }
            $products = Product::whereIntegerInRaw('id', array_values($parents))->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $variants = ProductVariant::whereIntegerInRaw('id', array_keys($targets['variant']))->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            foreach ($lines as $line) {
                $this->check($products->has($line->product_id));
                if ($line->product_variant_id !== null) {
                    $this->check((int) $variants->get($line->product_variant_id)?->product_id === (int) $line->product_id);
                }
            }
            foreach ($targets as $kind => $rows) {
                foreach ($rows as $key => $qty) {
                    $inventory = ($kind === 'product' ? $products : $variants)->get($key);
                    $this->check($inventory !== null && $inventory->stock >= 0 && $inventory->stock <= 4294967295 - $qty);
                    if ($apply) { $this->check($inventory->increment('stock', $qty) === 1); }
                }
            }
            if (!$apply) { return 'eligible'; }
            $metadata['market_stock_release'] = ['reason'=>$reason,'at'=>now()->toIso8601String()];
            $order->forceFill(['status'=>'cancelled','payment_metadata'=>$metadata])->saveOrFail();
            return 'released';
        }, 3);
    }
    private function check(bool $condition): void
    {
        if (!$condition) { throw new DomainException('Reservation is ineligible or requires reconciliation.'); }
    }
}
