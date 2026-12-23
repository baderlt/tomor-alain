<?php

namespace App\Services\Storefront;

use App\Models\MarketPaymentAttempt;
use App\Models\Order;
use App\Services\Payments\MarketMyFatoorahProvider;
use DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class MarketPayments
{
    public function __construct(private readonly MarketMyFatoorahProvider $gateway) {}

    public static function enabled(): bool
    {
        return MarketOrderWriter::enabled() && config('storefront_country.payment_preview')===true;
    }

    private function check(bool $ok): void
    {
        if (!$ok) {throw new DomainException('Staged payment unavailable.');}
    }

    public function start(Order $order): MarketPaymentAttempt
    {
        $this->check(self::enabled());
        return DB::transaction(function() use ($order){
            $o=Order::whereKey($order->getKey())->lockForUpdate()->firstOrFail();
            $first=MarketPaymentAttempt::where('order_id',$o->id)->orderBy('attempt_number')->lockForUpdate()->first();
            return $first ?? $this->create($o,1);
        },3);
    }

    public function retry(MarketPaymentAttempt $previous): MarketPaymentAttempt
    {
        $this->check(self::enabled() && $previous->mode==='test');
        return DB::transaction(function() use ($previous){
            $o=Order::whereKey($previous->order_id)->lockForUpdate()->firstOrFail();
            $a=MarketPaymentAttempt::whereKey($previous->getKey())->where('order_id',$o->id)->lockForUpdate()->firstOrFail();
            $next=MarketPaymentAttempt::where('order_id',$o->id)->where('attempt_number',$a->attempt_number+1)->lockForUpdate()->first();
            if ($next) {return $next;} // Repeating a retry on a retired source never creates a third attempt.
            $this->check(in_array($a->status,['failed','cancelled'],true) && !$a->reconciliation_required
                && !MarketPaymentAttempt::where('order_id',$o->id)->where('reconciliation_required',true)->exists());
            if($a->active_slot!==null){$a->active_slot=null; $a->save();}
            return $this->create($o,$a->attempt_number+1);
        },3);
    }

    private function create(Order $o,int $sequence): MarketPaymentAttempt
    {
        $p=MarketPaymentProfiles::forOrder($o,true);
        $this->check($sequence<=20 && $o->status==='pending' && !in_array($o->payment_status,['paid','refunded','needs_review'],true)
            && preg_match('/[1-9]/',(string)$o->total)===1);
        $a=MarketPaymentAttempt::create(['order_id'=>$o->id,'public_id'=>(string)Str::uuid(),'attempt_number'=>$sequence,
            'idempotency_key'=>(string)Str::uuid(),'country_code'=>$p['country'],'currency'=>$p['currency'],'amount'=>(string)$o->total,
            'provider'=>'myfatoorah','mode'=>($p['transport']??null)==='hosted' ? \App\Services\Payments\HostedMarketGateway::MODE : 'test','region'=>$p['region'],'account_id'=>$p['account_fingerprint'],
            'status'=>'pending','simulated_state'=>'pending','active_slot'=>1]);
        if ($a->mode===\App\Services\Payments\HostedMarketGateway::MODE) {
            app(\App\Services\Payments\HostedMarketGateway::class)->enqueue($a);
            return $a;
        }
        $a->provider_reference='71'.$a->getKey();
        $a->provider_payment_id='82'.$a->getKey();
        $a->save();
        $started=$this->gateway->create($p,MarketPaymentProfiles::economic($o,$a),'/checkout/market/payment/'.$a->public_id);
        $this->check($started['invoice_id']===$a->provider_reference && $started['payment_id']===$a->provider_payment_id);
        return $a;
    }

    public function simulate(MarketPaymentAttempt $attempt,string $outcome): void
    {
        $this->check(self::enabled() && $attempt->mode==='test' && in_array($outcome,['paid','failed','cancelled'],true));
        // The simulated provider is separate from application reconciliation. Its paid observation cannot be downgraded.
        DB::transaction(function() use($attempt,$outcome){
            $o=Order::whereKey($attempt->order_id)->lockForUpdate()->firstOrFail();
            $a=MarketPaymentAttempt::whereKey($attempt->getKey())->lockForUpdate()->firstOrFail();
            $p=MarketPaymentProfiles::forOrder($o);
            $this->check($a->account_id===$p['account_fingerprint'] && $a->country_code===$p['country'] && $a->currency===$p['currency']);
            if ($a->simulated_state!=='paid' && $a->simulated_state!==$outcome) {
                $this->check($a->simulated_state==='pending' || $outcome==='paid');
                $a->simulated_state=$outcome;
                $a->save();
            }
        },3);
        app(MarketPaymentLifecycle::class)->reconcile($attempt->fresh());
    }

    public function present(MarketPaymentAttempt $a): array
    {
        if ($a->mode===\App\Services\Payments\HostedMarketGateway::MODE) {return app(\App\Services\Payments\HostedMarketGateway::class)->present($a);}
        $o=$a->order()->firstOrFail();
        $needsReview=(bool)$a->reconciliation_required || MarketPaymentAttempt::where('order_id',$o->id)->where('reconciliation_required',true)->exists();
        $retry=!$needsReview && in_array($a->status,['failed','cancelled'],true) && $a->attempt_number<20 &&
            $o->status==='pending' && !in_array($o->payment_status,['paid','refunded','needs_review'],true)
            && !MarketPaymentAttempt::where('order_id',$o->id)->where('attempt_number','>',$a->attempt_number)->exists();
        if ($retry) { try { MarketPaymentProfiles::forOrder($o,true); } catch(DomainException){$retry=false;} }
        return ['id'=>$a->public_id,'order_number'=>$o->number,'method'=>'myfatoorah','country'=>$a->country_code,
            'currency'=>$a->currency,'amount'=>(string)$a->amount,'payment_fee_amount'=>(string)$o->payment_fee_amount,
            'status'=>$a->status,'can_retry'=>$retry,'simulation'=>true,'needs_review'=>$needsReview];
    }
}
