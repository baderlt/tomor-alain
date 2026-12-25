<?php

namespace App\Http\Controllers;

use App\Services\Storefront\MarketCheckout;
use App\Services\Storefront\MarketOrderReview;
use App\Services\Storefront\MarketOrderWriter;
use DomainException;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

final class MarketOrderController
{
    public function __invoke(Request $request, MarketOrderReview $review): Response
    {
        $headers=['Cache-Control'=>'private, no-store','Referrer-Policy'=>'no-referrer','X-Robots-Tag'=>'noindex, nofollow'];
        if (! MarketOrderWriter::enabled()) { return response('Not Found',404,$headers); }
        try {
            $receipt=$review->submit($request);
        } catch (DomainException|ValidationException) {
            if (! $request->expectsJson() && ($draft = $review->recoverDraft($request)) !== null) {
                return app(MarketDeliveryController::class)->refreshedCheckout($request, app(MarketCheckout::class), $draft);
            }
            return $request->expectsJson()
                ? response()->json(['code'=>'market_order_changed','message'=>__('store-order-preview.stale_note')],409,$headers)
                : response()->view('store.market-order-conflict',[],409,$headers);
        } catch (\Throwable $e) {
            // QueryException may embed personal address/phone in SQL bindings. Never pass it to the default reporter.
            \Illuminate\Support\Facades\Log::warning('Staged market order could not complete.', ['type'=>get_class($e)]);
            return $request->expectsJson() ? response()->json(['code'=>'market_order_retry'],503,$headers)
                : response()->view('store.market-order-conflict',[],503,$headers);
        }
        $status=$receipt['replayed'] ? 200 : 201;
        if (isset($receipt['payment'])) {
            $payment = $receipt['payment'];
            if (! $request->expectsJson() && ($payment['status'] !== 'pending' || $payment['needs_review'])) {
                return redirect()->route('checkout.market.payment.show', ['attempt' => $payment['id']], 303, $headers);
            }

            return MarketPaymentController::render($request, $payment, $status);
        }
        return $request->expectsJson() ? response()->json(['receipt'=>$receipt],$status,$headers)
            : response()->view('store.market-order-receipt',compact('receipt'),$status,$headers);
    }
}
