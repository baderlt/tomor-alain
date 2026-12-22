<?php

namespace App\Jobs;

use App\Models\Order;
use App\Services\AdminOrderNotifier;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Throwable;

class SendAdminOrderNotification implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 4;

    public function __construct(public readonly int $orderId)
    {
        $this->onQueue('mail');
    }

    public function backoff(): array
    {
        return [30, 120, 600];
    }

    public function handle(AdminOrderNotifier $notifier): void
    {
        if ($order = \App\Services\Payments\LegacyPaymentBoundary::orders()->with('items')->find($this->orderId)) {
            $notifier->notify($order);
        }
    }

    public function failed(Throwable $exception): void
    {
        Log::error('Admin order notification job exhausted its retries.', [
            'order_id' => $this->orderId,
            'message' => $exception->getMessage(),
        ]);
    }
}
