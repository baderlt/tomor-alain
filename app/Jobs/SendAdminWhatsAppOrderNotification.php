<?php

namespace App\Jobs;

use App\Exceptions\NotificationException;
use App\Models\NotificationChannel;
use App\Models\Order;
use App\Models\OrderNotificationDelivery;
use App\Services\Notifications\TwilioWhatsAppService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

class SendAdminWhatsAppOrderNotification implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public const EVENT_ORDER_CONFIRMED = 'order_confirmed';

    public const EVENT_PAYMENT_FAILED = 'payment_failed';

    public const EVENT_MYFATOORAH_PENDING_REVIEW = 'myfatoorah_pending_review';

    public int $tries = 4;

    public int $uniqueFor = 3600;

    public function __construct(
        public readonly int $orderId,
        public readonly string $event = self::EVENT_ORDER_CONFIRMED,
    ) {
        // Reuse the existing notification worker configuration used by order emails.
        $this->onQueue('mail');
    }

    public function uniqueId(): string
    {
        return 'twilio-whatsapp-'.$this->event.':'.$this->orderId;
    }

    public function backoff(): array
    {
        return [30, 120, 600];
    }

    public function handle(TwilioWhatsAppService $twilio): void
    {
        if (! in_array($this->event, [self::EVENT_ORDER_CONFIRMED, self::EVENT_PAYMENT_FAILED, self::EVENT_MYFATOORAH_PENDING_REVIEW], true)
            || ! $twilio->isConfigured()
            || ($this->event === self::EVENT_PAYMENT_FAILED && ! $twilio->isPaymentFailureConfigured())) {
            return;
        }

        Cache::lock('order-notification:'.$this->uniqueId(), 30)->block(5, function () use ($twilio): void {
            $order = \App\Services\Notifications\LegacyNotificationBoundary::orders()->with('items')->find($this->orderId);
            if (! $order || !\App\Services\Notifications\LegacyNotificationBoundary::allows($order)) {
                return;
            }

            if ($this->event === self::EVENT_MYFATOORAH_PENDING_REVIEW
                && ($order->payment_method !== 'myfatoorah' || blank($order->payment_provider_reference))) {
                return;
            }

            $delivery = OrderNotificationDelivery::query()->firstOrCreate([
                'order_id' => $order->id,
                'channel' => NotificationChannel::TWILIO_WHATSAPP,
                'event' => $this->event,
            ]);

            if (in_array($delivery->status, ['sent', 'uncertain'], true)) {
                return;
            }

            $delivery->update([
                'status' => 'processing',
                'attempted_at' => now(),
                'error_code' => null,
            ]);

            try {
                $messageSid = match ($this->event) {
                    self::EVENT_PAYMENT_FAILED => $twilio->sendPaymentFailure($order),
                    self::EVENT_MYFATOORAH_PENDING_REVIEW => $twilio->sendOrderConfirmation($order, pendingMyFatoorahReview: true),
                    default => $twilio->sendOrderConfirmation($order),
                };
            } catch (NotificationException $exception) {
                $delivery->update([
                    'status' => $exception->deliveryUncertain ? 'uncertain' : 'failed',
                    'error_code' => $exception->errorCode,
                ]);

                if ($exception->deliveryUncertain) {
                    return;
                }

                throw $exception;
            }

            $delivery->update([
                'status' => 'sent',
                'external_id' => $messageSid,
                'sent_at' => now(),
                'error_code' => null,
            ]);
        });
    }

    public function failed(Throwable $exception): void
    {
        Log::error('Admin Twilio WhatsApp notification exhausted its retries.', [
            'order_id' => $this->orderId,
            'event' => $this->event,
            'code' => 'delivery_failed',
        ]);
    }
}
