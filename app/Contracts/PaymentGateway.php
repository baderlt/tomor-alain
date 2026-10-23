<?php

namespace App\Contracts;

use App\Models\Order;

interface PaymentGateway
{
    public function code(): string;

    public function initiate(Order $order): array;
}
