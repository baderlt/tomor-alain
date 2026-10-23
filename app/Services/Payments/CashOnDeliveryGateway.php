<?php

namespace App\Services\Payments;

use App\Contracts\PaymentGateway;
use App\Models\Order;

class CashOnDeliveryGateway implements PaymentGateway
{
    public function code(): string
    {
        return 'cod';
    }

    public function initiate(Order $order): array
    {
        return ['status' => 'pending', 'redirect_url' => route('order.success', $order->public_token)];
    }
}
