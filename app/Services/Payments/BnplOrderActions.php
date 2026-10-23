<?php

namespace App\Services\Payments;

use App\Exceptions\PaymentException;
use App\Models\Order;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;

class BnplOrderActions
{
    public function __construct(
        private readonly TabbyService $tabby,
        private readonly TamaraService $tamara,
        private readonly PaymentStatusService $payments,
    ) {}

    public function update(Order $order, string $status, string $requestedPaymentStatus): Order
    {
        try {
            return Cache::lock("bnpl-action:{$order->id}", 120)->block(5, function () use ($order, $status, $requestedPaymentStatus) {
                $order->refresh();
                if ($requestedPaymentStatus !== $order->payment_status
                    && ! ($requestedPaymentStatus === 'refunded' && $order->payment_status === 'paid')) {
                    throw new PaymentException(__('store.payment_verification_failed'), 'manual_bnpl_status');
                }
                if ($status === 'cancelled' && $order->payment_status === 'pending') {
                    throw new PaymentException(__('store.payment_verification_failed'), 'bnpl_pending_cancellation');
                }
                if (in_array($status, ['shipped', 'delivered'], true) && $order->status !== $status) {
                    $this->capture($order);
                }
                if ($requestedPaymentStatus === 'refunded' && $order->payment_status === 'paid') {
                    $this->refundOrCancel($order);
                } elseif ($status === 'cancelled' && $order->status !== 'cancelled' && $order->payment_status === 'paid') {
                    $this->refundOrCancel($order);
                }
                $order->refresh();
                $order->update(['status' => $status]);

                return $order->refresh();
            });
        } catch (LockTimeoutException $exception) {
            throw new PaymentException(__('store.payment_unavailable'), 'bnpl_action_locked', previous: $exception);
        }
    }

    private function capture(Order $order): void
    {
        if ($order->payment_method === 'tabby') {
            if (app(TabbyPaymentProcessor::class)->process($order)->payment_status !== 'paid') {
                throw new PaymentException(__('store.payment_verification_failed'), 'bnpl_not_authorized');
            }

            return;
        }
        $order = $this->sync($order);
        if ($order->payment_status !== 'paid') {
            throw new PaymentException(__('store.payment_verification_failed'), 'bnpl_not_authorized');
        }
        if (($order->payment_metadata['captured'] ?? false) === true) {
            return;
        }
        $this->markRequested($order, 'capture_requested');
        $result = $this->tamara->operation($order, 'capture', [
            'order_id' => $order->payment_provider_reference,
            'total_amount' => $this->money($order, $order->total),
            'shipping_info' => ['shipped_at' => now()->toIso8601String()],
        ]);
        if (($result['status'] ?? null) !== 'fully_captured'
            || (string) ($result['order_id'] ?? '') !== $order->payment_provider_reference
            || ! hash_equals($order->currency, (string) data_get($result, 'captured_amount.currency'))
            || abs((float) data_get($result, 'captured_amount.amount') - (float) $order->total) > 0.001) {
            throw new PaymentException(__('store.payment_verification_failed'), 'tamara_capture_unconfirmed');
        }
        $metadata = $order->payment_metadata ?? [];
        $metadata['captured'] = true;
        $order->update(['payment_metadata' => $metadata]);
        $this->sync($order);
    }

    private function refundOrCancel(Order $order): void
    {
        $order = $this->sync($order);
        if ($order->payment_status === 'refunded') {
            return;
        }
        if ($order->payment_status !== 'paid') {
            throw new PaymentException(__('store.payment_verification_failed'), 'bnpl_not_paid');
        }
        $captured = (bool) ($order->payment_metadata['captured'] ?? false);
        if ($order->payment_method === 'tabby') {
            $this->markRequested($order, $captured ? 'refund_requested' : 'cancel_requested');
            if ($captured) {
                $result = $this->tabby->operation($order, 'refunds', [
                    'amount' => (string) $order->total,
                    'reference_id' => 'refund-'.$order->number,
                    'reason' => 'Order refund',
                ]);
                $this->assertTabbyResponse($order, $result);
            } else {
                $result = $this->tabby->operation($order, 'close');
                $this->assertTabbyResponse($order, $result);
            }
        } elseif ($captured) {
            $this->markRequested($order, 'refund_requested');
            $result = $this->tamara->operation($order, 'refund', [
                'total_amount' => $this->money($order, $order->total),
                'comment' => 'Order refund '.$order->number,
                'merchant_refund_id' => 'refund-'.$order->number,
            ]);
            if (($result['status'] ?? null) !== 'fully_refunded'
                || (string) ($result['order_id'] ?? '') !== $order->payment_provider_reference) {
                throw new PaymentException(__('store.payment_verification_failed'), 'tamara_refund_unconfirmed');
            }
        } else {
            $this->markRequested($order, 'cancel_requested');
            $result = $this->tamara->operation($order, 'cancel', [
                'total_amount' => $this->money($order, $order->total),
            ]);
            if (($result['status'] ?? null) !== 'canceled'
                || (string) ($result['order_id'] ?? '') !== $order->payment_provider_reference) {
                throw new PaymentException(__('store.payment_verification_failed'), 'tamara_cancel_unconfirmed');
            }
        }
        $order = $this->sync($order);
        if ($order->payment_status !== 'refunded' && ! $captured
            && ($order->payment_metadata['provider_status'] ?? null) === ($order->payment_method === 'tabby' ? 'closed' : 'canceled')) {
            $order->update(['payment_status' => 'refunded']);
        }
        if ($order->payment_status !== 'refunded') {
            throw new PaymentException(__('store.payment_verification_failed'), 'bnpl_refund_unconfirmed');
        }
    }

    private function sync(Order $order): Order
    {
        $status = $order->payment_method === 'tabby'
            ? $this->tabby->getPayment($order)
            : $this->tamara->getOrder($order);

        return $this->payments->applyBnplStatus($order, $order->payment_method, $status);
    }

    private function money(Order $order, mixed $amount): array
    {
        return ['amount' => (float) $amount, 'currency' => $order->currency];
    }

    private function markRequested(Order $order, string $key): void
    {
        $metadata = $order->payment_metadata ?? [];
        if ($metadata[$key] ?? false) {
            throw new PaymentException(__('store.payment_verification_failed'), 'bnpl_operation_requires_reconciliation');
        }
        $metadata[$key] = true;
        $order->update(['payment_metadata' => $metadata]);
    }

    private function assertTabbyResponse(Order $order, array $result): void
    {
        if ((string) ($result['id'] ?? '') !== $order->payment_provider_reference
            || (string) data_get($result, 'order.reference_id') !== $order->number
            || (string) ($result['currency'] ?? '') !== $order->currency
            || abs((float) ($result['amount'] ?? 0) - (float) $order->total) > 0.001) {
            throw new PaymentException(__('store.payment_verification_failed'), 'tabby_operation_mismatch');
        }
    }
}
