<?php

namespace App\Services\Payments;

use App\Models\PaymentMethod;

class PaymentMethodFee
{
    public static function percentage(?PaymentMethod $method): float
    {
        if (! in_array($method?->code, ['tabby', 'tamara'], true)) {
            return 0;
        }

        return (float) ($method->settings['payment_fee_percentage'] ?? 0);
    }

    public static function amount(float $subtotal, float $percentage): float
    {
        $subtotalCents = (int) round($subtotal * 100);
        $percentageBasisPoints = (int) round($percentage * 100);

        return round($subtotalCents * $percentageBasisPoints / 10000) / 100;
    }
}
