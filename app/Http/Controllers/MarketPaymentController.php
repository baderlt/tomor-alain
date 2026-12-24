<?php

namespace App\Http\Controllers;

use App\Models\MarketPaymentAttempt;
use App\Services\Storefront\MarketOrderReview;
use App\Services\Storefront\MarketPayments;
use App\Services\Storefront\MarketPaymentLifecycle;
use DomainException;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class MarketPaymentController
{
    public const HEADERS=['Cache-Control'=>'private, no-store','Referrer-Policy'=>'no-referrer','X-Robots-Tag'=>'noindex, nofollow'];

    public function __invoke(Request $r,string $attempt): Response
    {
        if (!MarketPayments::enabled()) {return response('Not Found',404,self::HEADERS);}
        $authorized=false;
        $owner=hash_hmac('sha256','market-order-session:'.$r->session()->getId(),(string)config('app.key'));
        try {
            $a=MarketPaymentAttempt::where('public_id',$attempt)->first();
            $o=$a?->order()->first(); $s=$o?->market_order_snapshot;
            if (!$a || !is_array($s) || ($s['phase']??null)!==9 || ($s['scope']??null)!=='staging_payment'
                || !is_string($s['owner']??null) || !hash_equals($s['owner'],$owner)) {return response('Not Found',404,self::HEADERS);}
            $authorized=true;
            $service=app(MarketPayments::class);
            $b=$r->isJson() ? $r->json()->all() : $r->request->all();
            unset($b['_token']);
            if ($r->query->count() || $r->allFiles()!==[]) {throw new DomainException();}
            $status=200;
            if ($r->routeIs('checkout.market.payment.simulate')) {
                if (array_keys($b)!==['outcome'] || !is_string($b['outcome'])) {throw new DomainException();}
                $service->simulate($a,$b['outcome']); $a->refresh();
            } elseif ($r->routeIs('checkout.market.payment.retry')) {
                if($b!==[]) {throw new DomainException();}
                $a=$service->retry($a); $status=$a->wasRecentlyCreated?201:200;
            } elseif ($r->routeIs('checkout.market.payment.webhook')) {
                if(strlen($r->getContent())>32000) {throw new DomainException();}
                app(MarketPaymentLifecycle::class)->webhook($a,$b,(string)$r->header('myfatoorah-signature'));
                $a->refresh();
            } elseif ($r->routeIs('checkout.market.payment.callback')) {
                if($b!==[]) {throw new DomainException();}
                app(MarketPaymentLifecycle::class)->reconcile($a);
                $a->refresh();
            } elseif ($b!==[]) {throw new DomainException();}
            $payment = $service->present($a);
            if (! $r->expectsJson() && $payment['status'] === 'paid' && ! $payment['needs_review']) {
                $receipt = app(MarketOrderReview::class)->receipt($a->order()->with('items')->firstOrFail(), includeImages: true);

                return response()->view('store.market-order-receipt', [
                    'receipt' => $receipt,
                    'payment' => $payment,
                    'simulatedPayment' => $payment['simulation'],
                ], $status, self::HEADERS);
            }

            return self::render($r,$payment,$status);
        } catch (DomainException|\Illuminate\Contracts\Encryption\DecryptException) {
            return $r->expectsJson()?response()->json(['code'=>'market_payment_conflict'],409,self::HEADERS)
                :response()->view('store.market-payment-conflict',['attempt'=>$authorized?$attempt:null],409,self::HEADERS);
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('Staged payment unavailable.',['type'=>get_class($e)]);
            return $r->expectsJson()?response()->json(['code'=>'market_payment_unavailable'],503,self::HEADERS)
                :response()->view('store.market-payment-conflict',['attempt'=>$authorized?$attempt:null],503,self::HEADERS);
        }
    }

    public static function render(Request $r,array $payment,int $status): Response
    {
        if ($r->expectsJson()) {return response()->json(['payment'=>$payment],$status,self::HEADERS);}
        if (($payment['simulation']??true)===false) {
            if ($url=$payment['hosted_url']??null) {return redirect()->away($url,303,self::HEADERS);}
            return self::renderHostedStatus($payment['needs_review'] ? 'needs_review' : $payment['status']);
        }
        return response()->view($payment['status']==='pending' && !$payment['needs_review']?'store.market-payment-gateway':'store.market-payment-result',
            compact('payment'),$status,self::HEADERS);
    }

    public static function renderHostedStatus(string $status, ?int $code = null): Response
    {
        return response()->view('store.market-hosted-status', ['status' => $status],
            $code ?? ($status === 'paid' ? 200 : 202), self::HEADERS);
    }
}
