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
            $row->refresh();
        } catch (\Throwable) {return MarketPaymentController::renderHostedStatus('pending', 503);}
        // A browser return discloses no customer, order, or financial information.
        return MarketPaymentController::renderHostedStatus($row->reconciliation_required ? 'needs_review' : $row->status, 200);
    }
}
