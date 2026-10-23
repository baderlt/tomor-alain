<?php

namespace App\Services\Payments;

use App\Contracts\PaymentGateway;
use App\Exceptions\PaymentException;
use App\Models\Order;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;

class TamaraGateway implements PaymentGateway
{
    public function __construct(private readonly TamaraService $tamara) {}

    public function code(): string
    {
        return 'tamara';
    }

    public function initiate(Order $order): array
    {
        try {
            return Cache::lock("payment-initiation:{$order->id}", 20)->block(5, function () use ($order) {
                $order->refresh();
                if ($order->payment_provider_reference && $order->payment_redirect_url) {
                    return ['status' => $order->payment_status, 'redirect_url' => $order->payment_redirect_url];
                }
                $payment = $this->tamara->createPayment($order);
                $order->update([
                    'payment_provider_reference' => $payment['reference'],
                    'payment_redirect_url' => $payment['redirect_url'],
                    'payment_environment' => $payment['environment'],
                    'payment_metadata' => ['checkout_id' => $payment['checkout_id']],
                    'payment_region' => 'ARE',
                    'payment_initiated_at' => now(),
                ]);

                return ['status' => 'pending', 'redirect_url' => $payment['redirect_url']];
            });
        } catch (LockTimeoutException $exception) {
            throw new PaymentException(__('store.payment_unavailable'), 'initiation_locked', previous: $exception);
        }
    }
}
