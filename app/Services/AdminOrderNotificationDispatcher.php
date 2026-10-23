<?php

namespace App\Services;

use App\Jobs\SendAdminOrderNotification;
use App\Jobs\SendAdminWhatsAppOrderNotification;
use App\Models\Order;

class AdminOrderNotificationDispatcher
{
    public function dispatch(Order $order): void
    {
        SendAdminOrderNotification::dispatch($order->id)->afterCommit();
        SendAdminWhatsAppOrderNotification::dispatch($order->id)->afterCommit();
    }

    public function dispatchPaymentFailed(Order $order): void
    {
        SendAdminWhatsAppOrderNotification::dispatch(
            $order->id,
            SendAdminWhatsAppOrderNotification::EVENT_PAYMENT_FAILED,
        )->afterCommit();
    }

    public function dispatchMyFatoorahPendingReview(Order $order): void
    {
        SendAdminWhatsAppOrderNotification::dispatch(
            $order->id,
            SendAdminWhatsAppOrderNotification::EVENT_MYFATOORAH_PENDING_REVIEW,
        )->afterCommit();
    }
}
