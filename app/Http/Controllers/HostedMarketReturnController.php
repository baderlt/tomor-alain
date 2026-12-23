<?php

namespace App\Http\Controllers;

use App\Models\MarketPaymentAttempt;
use App\Services\Payments\HostedMarketGateway;
use App\Services\Payments\HostedMarketMerchant;
use App\Services\Payments\HostedMarketTransport;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class HostedMarketReturnController
{
    public function __invoke(Request $r, string $attempt, HostedMarketGateway $gateway): Response
    {
        $headers=MarketPaymentController::HEADERS;
        if (!HostedMarketMerchant::enabled()) {return response('',404,$headers);}
        $id=$r->query->all()['paymentId']??null;
        if (!HostedMarketTransport::id($id)) {return response('',400,$headers);}
        try {
            $row=MarketPaymentAttempt::where('public_id',$attempt)->where('mode',HostedMarketGateway::MODE)->first();
            if (!$row) {return response('',404,$headers);}
            $gateway->reconcile($row,$id);
        } catch (\Throwable) {return response('Payment status is being checked. Do not pay again.',503,$headers);}
        // A browser return discloses no customer, order, or financial information.
        return response('Payment status received. You can return to the store.',200,$headers);
    }
}
