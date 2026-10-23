<?php

namespace App\Services;

use App\Contracts\PaymentGateway;
use App\Services\Payments\CashOnDeliveryGateway;
use App\Services\Payments\MyFatoorahGateway;
use App\Services\Payments\TabbyGateway;
use App\Services\Payments\TamaraGateway;
use InvalidArgumentException;

class PaymentManager
{
    public const SUPPORTED_GATEWAYS = ['cod', 'myfatoorah', 'tabby', 'tamara'];

    public function gateway(string $code): PaymentGateway
    {
        return match ($code) {
            'cod' => app(CashOnDeliveryGateway::class),
            'myfatoorah' => app(MyFatoorahGateway::class),
            'tabby' => app(TabbyGateway::class),
            'tamara' => app(TamaraGateway::class),
            default => throw new InvalidArgumentException("Payment gateway [{$code}] is not implemented."),
        };
    }
}
