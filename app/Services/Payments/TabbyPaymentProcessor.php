<?php

namespace App\Services\Payments;

use App\Exceptions\PaymentException;
use App\Models\Order;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class TabbyPaymentProcessor
{
    public function __construct(private readonly TabbyService $tabby, private readonly PaymentStatusService $payments) {}

    public function process(Order $order): Order
    {
        try {
            return Cache::lock("tabby-capture:{$order->id}", 120)->block(5, function () use ($order): Order {
                $order->refresh();
                $status = $this->tabby->getPayment($order);
                $this->payments->assertBnplStatusBelongsToOrder($order, 'tabby', $status);
                $context = ['order_id' => $order->id, 'payment_provider_reference' => $order->payment_provider_reference,
                    'environment' => $order->payment_environment, 'provider_status' => $status['status'] ?? null];
                Log::info('Tabby payment retrieved.', $context);
                $captured = collect($status['captures'] ?? [])->sum(fn ($capture) => (float) ($capture['amount'] ?? 0));
                if (strtolower((string) ($status['status'] ?? '')) === 'authorized' && $captured < (float) $order->total - 0.001
                    && $order->payment_status !== 'failed' && $order->status !== 'cancelled') {
                    if ($captured > 0.001) {
                        throw new PaymentException(__('store.payment_verification_failed'), 'tabby_partial_capture');
                    }
                    $order = DB::transaction(function () use ($order): Order {
                        $locked = Order::query()->lockForUpdate()->findOrFail($order->id);
                        $metadata = $locked->payment_metadata ?? [];
                        if ($metadata['capture_requested'] ?? false) {
                            throw new PaymentException(__('store.payment_verification_failed'), 'bnpl_operation_requires_reconciliation');
                        }
                        $metadata['capture_requested'] = true;
                        $locked->update(['payment_metadata' => $metadata]);

                        return $locked;
                    }, 3);
                    Log::info('Tabby authorized payment detected.', $context);
                    Log::info('Tabby capture requested.', $context);
                    try {
                        $capture = $this->tabby->operation($order, 'captures', [
                            'amount' => (string) $order->total,
                            'reference_id' => 'capture-'.$order->number,
                            'shipping_amount' => (string) $order->shipping_total,
                            'tax_amount' => '0.00',
                        ]);
                        $this->payments->assertBnplStatusBelongsToOrder($order, 'tabby', $capture);
                        $status = $this->tabby->getPayment($order);
                        $this->payments->assertBnplStatusBelongsToOrder($order, 'tabby', $status);
                    } catch (PaymentException $exception) {
                        Log::warning('Tabby capture failed.', $context + ['code' => $exception->errorCode]);
                        throw $exception;
                    }
                } elseif ($captured >= (float) $order->total - 0.001) {
                    Log::info('Tabby payment already captured.', $context);
                }
                $captured = collect($status['captures'] ?? [])->sum(fn ($item) => (float) ($item['amount'] ?? 0));
                if (strtolower((string) ($status['status'] ?? '')) === 'authorized') {
                    throw new PaymentException(__('store.payment_verification_failed'), 'tabby_capture_unconfirmed');
                }
                if (strtolower((string) ($status['status'] ?? '')) === 'closed' && $captured >= (float) $order->total - 0.001) {
                    Log::info('Tabby capture succeeded.', array_merge($context, ['provider_status' => 'closed']));
                }

                return $this->payments->applyBnplStatus($order, 'tabby', $status);
            });
        } catch (LockTimeoutException $exception) {
            throw new PaymentException(__('store.payment_unavailable'), 'tabby_capture_locked', previous: $exception);
        }
    }
}
