<?php

namespace App\Services\Payments;

use App\Exceptions\PaymentException;
use App\Models\Order;
use App\Services\AdminOrderNotificationDispatcher;
use App\Services\MetaTracking;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class PaymentStatusService
{
    public function __construct(private readonly AdminOrderNotificationDispatcher $notifications,
        private readonly \App\Services\OrderService $orders) {}

    public function applyMyFatoorahStatus(Order $order, array $status): Order
    {
        $notify = false;
        $notifyPaymentFailed = false;

        $order = DB::transaction(function () use ($order, $status, &$notify, &$notifyPaymentFailed) {
            $locked = LegacyPaymentBoundary::orders()->lockForUpdate()->findOrFail($order->id);
            $this->assertStatusBelongsToOrder($locked, $status);

            if ($locked->payment_status === 'paid') {
                return $locked;
            }

            $invoiceStatus = strtoupper((string) ($status['invoice_status'] ?? ''));
            $transactionStatus = strtoupper((string) ($status['transaction_status'] ?? ''));
            $updates = array_filter([
                'payment_provider_transaction_id' => $status['payment_id'] ?? null,
            ], fn (mixed $value) => $value !== null && $value !== '');

            if ($invoiceStatus === 'PAID' && $transactionStatus === 'SUCCESS') {
                $updates += [
                    'payment_status' => 'paid',
                    'paid_at' => now(),
                    'status' => $locked->status === 'pending' ? 'confirmed' : $locked->status,
                    'confirmed_at' => $locked->confirmed_at ?? now(),
                ];
                $notify = true;
            } elseif (in_array($transactionStatus, ['FAILED', 'CANCELED'], true)) {
                $updates['payment_status'] = 'failed';
                $notifyPaymentFailed = $locked->payment_status !== 'failed';
            }

            if ($updates !== []) {
                $locked->update($updates);
            }

            return $locked->refresh();
        }, 3);

        if ($notify) {
            app(MetaTracking::class)->purchase($order);
            $this->notifications->dispatch($order);
        } elseif ($notifyPaymentFailed) {
            $this->notifications->dispatchPaymentFailed($order);
        }

        Log::info('MyFatoorah payment status processed.', [
            'order_id' => $order->id,
            'invoice_id' => $status['invoice_id'] ?? null,
            'payment_status' => $order->payment_status,
        ]);

        return $order;
    }

    public function applyBnplStatus(Order $order, string $provider, array $status): Order
    {
        $notify = false;
        $failed = false;
        $order = DB::transaction(function () use ($order, $provider, $status, &$notify, &$failed) {
            $locked = LegacyPaymentBoundary::orders()->lockForUpdate()->findOrFail($order->id);
            $this->assertBnplStatusBelongsToOrder($locked, $provider, $status);

            $providerStatus = strtolower((string) ($status['status'] ?? ''));
            $metadata = $locked->payment_metadata ?? [];
            $updates = [];
            $tabbyCaptured = collect($status['captures'] ?? [])->sum(fn ($capture) => (float) ($capture['amount'] ?? 0));
            $successful = $provider === 'tabby'
                ? $providerStatus === 'closed' && $tabbyCaptured >= (float) $locked->total - 0.001
                : in_array($providerStatus, ['authorised', 'fully_captured', 'partially_captured'], true);
            $rejected = $provider === 'tabby'
                ? in_array($providerStatus, ['rejected', 'expired'], true)
                    || ($providerStatus === 'closed' && $tabbyCaptured <= 0.001)
                : in_array($providerStatus, ['declined', 'expired', 'canceled'], true);
            $refunded = $provider === 'tabby'
                ? $providerStatus === 'closed' && ($tabbyCaptured <= 0.001
                    || collect($status['refunds'] ?? [])->sum(fn ($refund) => (float) ($refund['amount'] ?? 0)) >= (float) $locked->total - 0.001)
                : $providerStatus === 'fully_refunded';

            if ($refunded && $locked->payment_status === 'paid') {
                $updates['payment_status'] = 'refunded';
            } elseif ($successful && in_array($locked->payment_status, ['pending', 'failed'], true)
                && $locked->status !== 'cancelled') {
                $updates += [
                    'payment_status' => 'paid', 'paid_at' => now(),
                    'status' => $locked->status === 'pending' ? 'confirmed' : $locked->status,
                    'confirmed_at' => $locked->confirmed_at ?? now(),
                ];
                $notify = true;
            } elseif ($rejected && $locked->payment_status === 'pending') {
                $updates['payment_status'] = 'failed';
                $failed = true;
            }

            if ($provider === 'tabby') {
                $metadata['captured'] = ($metadata['captured'] ?? false) || $tabbyCaptured >= (float) $locked->total - 0.001;
            } else {
                $metadata['captured'] = ($metadata['captured'] ?? false) || $providerStatus === 'fully_captured';
            }
            $metadata['provider_status'] = $providerStatus;
            $updates['payment_metadata'] = $metadata;
            $locked->update($updates);

            return $locked->refresh();
        }, 3);

        if ($notify) {
            app(MetaTracking::class)->purchase($order);
            $this->notifications->dispatch($order);
        } elseif ($failed) {
            if ($provider === 'tabby') {
                $this->orders->releaseFailedTabbyOrder($order);
                $order->refresh();
            }
            $this->notifications->dispatchPaymentFailed($order);
        }

        return $order;
    }

    public function assertBnplStatusBelongsToOrder(Order $order, string $provider, array $status): void
    {
        $reference = (string) ($status['id'] ?? $status['order_id'] ?? '');
        $merchantReference = (string) data_get($status, $provider === 'tabby' ? 'order.reference_id' : 'order_reference_id', '');
        $amount = $provider === 'tabby' ? ($status['amount'] ?? null) : data_get($status, 'total_amount.amount');
        $currency = $provider === 'tabby' ? ($status['currency'] ?? null) : data_get($status, 'total_amount.currency');
        $environmentMatches = $provider !== 'tabby' || ! array_key_exists('is_test', $status)
            || is_bool($status['is_test']) && $status['is_test'] === ($order->payment_environment === 'test');
        if ($order->payment_method !== $provider || $reference === ''
            || ! hash_equals((string) $order->payment_provider_reference, $reference)
            || ! hash_equals($order->number, $merchantReference)
            || ! hash_equals(strtoupper($order->currency), strtoupper((string) $currency))
            || ! is_numeric($amount) || abs((float) $order->total - (float) $amount) > 0.001
            || ! $environmentMatches) {
            if ($provider === 'tabby') {
                Log::warning('Tabby payment mismatch rejected.', ['order_id' => $order->id,
                    'payment_provider_reference' => $order->payment_provider_reference,
                    'environment' => $order->payment_environment, 'provider_status' => $status['status'] ?? null]);
            }
            throw new PaymentException(__('store.payment_verification_failed'), 'status_mismatch');
        }
    }

    private function assertStatusBelongsToOrder(Order $order, array $status): void
    {
        $receivedCurrency = strtoupper(trim((string) ($status['currency'] ?? '')));

        if ($order->payment_method !== 'myfatoorah'
            || ! hash_equals((string) $order->payment_provider_reference, (string) ($status['invoice_id'] ?? ''))
            || (($status['customer_reference'] ?? '') !== ''
                && ! hash_equals($order->number, (string) $status['customer_reference']))
            || $receivedCurrency === ''
            || ! hash_equals(strtoupper($order->currency), $receivedCurrency)
            || abs((float) $order->total - (float) ($status['amount'] ?? 0)) > 0.001) {
            Log::warning('Rejected mismatched MyFatoorah payment status.', [
                'order_id' => $order->id,
                'received_invoice_id' => $status['invoice_id'] ?? null,
                'received_customer_reference' => $status['customer_reference'] ?? null,
                'received_currency' => $receivedCurrency,
            ]);

            throw new PaymentException(__('store.payment_verification_failed'), 'status_mismatch');
        }
    }
}
