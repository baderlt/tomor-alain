<?php

namespace App\Services\Payments;

use App\Contracts\PaymentGateway;
use App\Exceptions\PaymentException;
use App\Models\Order;
use App\Services\AdminOrderNotificationDispatcher;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

class MyFatoorahGateway implements PaymentGateway
{
    public function __construct(
        private readonly MyFatoorahService $myFatoorah,
        private readonly AdminOrderNotificationDispatcher $notifications,
    ) {}

    public function code(): string
    {
        return 'myfatoorah';
    }

    public function initiate(Order $order): array
    {
        $invoiceCreated = false;

        try {
            $payment = Cache::lock("payment-initiation:{$order->id}", 20)->block(5, function () use ($order, &$invoiceCreated) {
                $order->refresh();
                if ($order->payment_redirect_url && $order->payment_provider_reference) {
                    return ['status' => $order->payment_status, 'redirect_url' => $order->payment_redirect_url];
                }

                $payment = $this->myFatoorah->createPayment($order);
                $invoiceCreated = $order->update([
                    'payment_provider_reference' => $payment['invoice_id'],
                    'payment_redirect_url' => $payment['redirect_url'],
                    'payment_environment' => $payment['environment'],
                    'payment_region' => $payment['region'],
                    'payment_initiated_at' => now(),
                ]);

                return ['status' => 'pending', 'redirect_url' => $payment['redirect_url']];
            });
        } catch (LockTimeoutException $exception) {
            throw new PaymentException(__('store.payment_unavailable'), 'initiation_locked', previous: $exception);
        }

        if ($invoiceCreated) {
            try {
                $this->notifications->dispatchMyFatoorahPendingReview($order);
            } catch (Throwable $exception) {
                Log::warning('MyFatoorah pending WhatsApp notification could not be dispatched.', [
                    'order_id' => $order->id,
                    'exception' => $exception::class,
                ]);
            }
        }

        return $payment;
    }
}
