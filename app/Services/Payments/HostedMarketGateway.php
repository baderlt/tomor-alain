<?php

namespace App\Services\Payments;

use App\Models\MarketPaymentAttempt;
use App\Models\Order;
use App\Services\Storefront\MarketNotifications;
use App\Services\Storefront\MarketPaymentProfiles;
use DomainException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

class HostedMarketGateway
{
    public const MODE='merchant_sandbox';

    public function __construct(private readonly HostedMarketTransport $transport) {}

    /** Persist alongside the order, without a provider call. */
    public function enqueue(MarketPaymentAttempt $a): void
    {
        $this->check(HostedMarketMerchant::enabled() && $a->mode===self::MODE && DB::transactionLevel()>0);
        DB::table('market_hosted_intents')->insert(['attempt_id'=>$a->id,'state'=>'queued','created_at'=>now(),'updated_at'=>now()]);
    }

    private function ledger(int $id): \Illuminate\Database\Query\Builder
    {
        return DB::table('market_hosted_intents')->where('attempt_id',$id);
    }

    private function scope(MarketPaymentAttempt $a,Order $o): array
    {
        $p=MarketPaymentProfiles::forOrder($o);
        $this->check(($p['transport']??null)==='hosted' && $a->mode===self::MODE && $a->provider==='myfatoorah'
            && $a->order_id===$o->id && $a->account_id===$p['account_fingerprint'] && $a->region===$p['region']
            && $a->country_code===$p['country'] && $a->country_code===$o->delivery_country_code
            && $a->currency===$p['currency'] && $a->currency===$o->currency && $a->amount===$o->total);
        return [$p,array_replace(MarketPaymentProfiles::economic($o,$a),['environment'=>'test'])];
    }

    /** At most one outbound POST per durable intent. A timed-out claim is held, never automatically retried. */
    public function issue(MarketPaymentAttempt $a): void
    {
        if (!HostedMarketMerchant::enabled() || $a->mode!==self::MODE || DB::transactionLevel()!==0) {return;}
        $payload=DB::transaction(function() use ($a) {
            $o=Order::whereKey($a->order_id)->lockForUpdate()->firstOrFail();
            $row=MarketPaymentAttempt::whereKey($a->id)->lockForUpdate()->firstOrFail();
            $intent=$this->ledger($row->id)->lockForUpdate()->first();
            if (!$intent || $intent->state!=='queued') {return null;}
            try {
                $data=$this->scope($row,$o);
                $this->check($row->active_slot===1 && !$row->reconciliation_required && $row->status==='pending'
                    && $o->payment_status==='pending' && $o->status==='pending');
            } catch(DomainException) {
                $this->ledger($row->id)->update(['state'=>'unknown','updated_at'=>now()]);
                $row->forceFill(['reconciliation_required'=>true])->save();
                return null;
            }
            $this->ledger($row->id)->update(['state'=>'claiming','claimed_at'=>now(),'updated_at'=>now()]);
            return $data;
        },3);
        if (!$payload) {return;}
        try {
            $created=$this->transport->create(...$payload);
            DB::transaction(function() use ($a,$created) {
                $o=Order::whereKey($a->order_id)->lockForUpdate()->firstOrFail();
                $row=MarketPaymentAttempt::whereKey($a->id)->lockForUpdate()->firstOrFail();
                $intent=$this->ledger($row->id)->lockForUpdate()->first();
                $this->check($intent && $intent->state==='claiming' && $row->provider_reference===null);
                $this->scope($row,$o);
                $row->forceFill(['provider_reference'=>$created['invoice_id']])->save();
                $this->ledger($row->id)->update(['state'=>'ready','hosted_url'=>Crypt::encryptString($created['redirect_url']),'updated_at'=>now()]);
            },3);
        } catch (\Throwable) {$this->hold($a->id);}
    }

    public function hold(int $id): void
    {
        DB::transaction(function() use ($id) {
            $row=MarketPaymentAttempt::whereKey($id)->lockForUpdate()->first();
            if ($row && $this->ledger($id)->where('state','claiming')->update(['state'=>'unknown','updated_at'=>now()])) {
                $row->forceFill(['reconciliation_required'=>true])->save();
            }
        },3);
    }

    public function present(MarketPaymentAttempt $a): array
    {
        $o=$a->order()->firstOrFail();
        $this->scope($a,$o);
        $intent=$this->ledger($a->id)->first();
        $this->check($intent!==null);
        $url=null;
        if ($intent->state==='ready' && !$a->reconciliation_required && $a->status==='pending' && $o->status==='pending' && $o->payment_status==='pending') {
            $url=Crypt::decryptString($intent->hosted_url);
            MarketMyFatoorahV3Wire::checkedCreated('demo.myfatoorah.com',200,['IsSuccess'=>true,'Data'=>[
                'InvoiceId'=>$a->provider_reference,'PaymentCompleted'=>false,'PaymentURL'=>$url]]);
        }
        return ['id'=>$a->public_id,'status'=>$a->status,'simulation'=>false,'can_retry'=>false,'hosted_url'=>$url,
            'gateway_state'=>$intent->state,'needs_review'=>(bool)$a->reconciliation_required];
    }

    /** A valid signal merely triggers an authenticated inquiry using the stored account. */
    public function signal(string $country,string $invoiceId,string $paymentId,string $orderReference,?string $expectedTransaction=null): void
    {
        $p=HostedMarketMerchant::profile($country);
        $this->check(HostedMarketTransport::id($invoiceId) && HostedMarketTransport::id($paymentId));
        $a=MarketPaymentAttempt::where('mode',self::MODE)->where('provider','myfatoorah')->where('country_code',$country)
            ->where('account_id',$p['account_fingerprint'])->where('provider_reference',$invoiceId)
            ->whereHas('order',fn($q)=>$q->where('number',$orderReference))->first();
        $this->check($a!==null);
        $this->reconcile($a,$paymentId,$expectedTransaction==='SUCCESS');
    }

    public function reconcile(MarketPaymentAttempt $a,string $paymentId,bool $expectPaid=false): void
    {
        $this->check(DB::transactionLevel()===0 && HostedMarketTransport::id($paymentId));
        $o=$a->order()->firstOrFail();
        [$profile,$economic]=$this->scope($a,$o);
        $this->check(HostedMarketTransport::id($a->provider_reference) && $this->ledger($a->id)->whereIn('state',['ready','paid'])->exists());
        try {$obs=$this->transport->inquiry($profile,$economic,$a->provider_reference,$paymentId);}
        catch (\Throwable) {throw new DomainException('Sandbox payment inquiry could not be verified.');}
        // An individual failed/canceled transaction is not a terminal invoice. Do not restock or create another payment.
        if ($obs['observation']!=='paid') {
            // When a signed success precedes final API visibility, return retryable and never cache it as handled.
            $this->check(!$expectPaid && $obs['observation']!=='pending');
            return;
        }
        DB::transaction(function() use ($a,$paymentId,$obs) {
            $o=Order::whereKey($a->order_id)->lockForUpdate()->firstOrFail();
            $r=MarketPaymentAttempt::whereKey($a->id)->lockForUpdate()->firstOrFail();
            [$p,$e]=$this->scope($r,$o);
            $this->check($obs['invoice_id']===$r->provider_reference && $obs['payment_id']===$paymentId
                && $obs['merchant_reference']===$e['merchant_reference'] && $obs['amount']===$r->amount
                && $obs['currency']===$r->currency && $obs['account_fingerprint']===$p['account_fingerprint']);
            if ($r->status==='paid' && $r->provider_payment_id===$paymentId) {return;}
            $other=MarketPaymentAttempt::where('order_id',$o->id)->whereKeyNot($r->id)
                ->where(fn($q)=>$q->where('status','paid')->orWhereNotNull('paid_at')->orWhere('reconciliation_required',true))->lockForUpdate()->first(['id']);
            if ($r->status!=='pending' || $r->reconciliation_required || $r->active_slot!==1 || $other
                || $o->status!=='pending' || $o->payment_status!=='pending' || $o->paid_at!==null) {
                if (!$r->reconciliation_required) {
                    $r->forceFill(['status'=>'needs_review','reconciliation_required'=>true])->save();
                    if (MarketNotifications::enabled()) {MarketNotifications::record($o,'payment_needs_review');}
                }
                return;
            }
            $r->forceFill(['provider_payment_id'=>$paymentId,'status'=>'paid','paid_at'=>now()])->save();
            $o->forceFill(['status'=>'confirmed','payment_status'=>'paid','paid_at'=>now(),'confirmed_at'=>$o->confirmed_at??now()])->save();
            $this->ledger($r->id)->update(['state'=>'paid','hosted_url'=>null,'updated_at'=>now()]);
            if (MarketNotifications::enabled()) {MarketNotifications::record($o,'order_confirmed');}
        },3);
    }

    private function check(bool $ok): void
    {
        if (!$ok) {throw new DomainException('Sandbox payment state unavailable.');}
    }
}
