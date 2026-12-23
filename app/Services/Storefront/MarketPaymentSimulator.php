<?php

namespace App\Services\Storefront;

use App\Models\MarketPaymentAttempt;
use App\Services\Payments\MarketMyFatoorahTransport;
use DomainException;

/** The preview's only transport. No HTTP client, SDK, card entry, external URL or vendor credentials. */
final class MarketPaymentSimulator implements MarketMyFatoorahTransport
{
    private function attempt(array $profile,array $order): MarketPaymentAttempt
    {
        if (!MarketPayments::enabled()) { throw new DomainException('Private simulation disabled.'); }
        $a=MarketPaymentAttempt::where('public_id',$order['attempt_id'])->first();
        if (!$a || $a->account_id!==$profile['account_fingerprint'] || $a->country_code!==$profile['country']
            || $a->region!==$profile['region'] || $a->mode!=='test' || $a->currency!==$profile['currency']) {
            throw new DomainException('Unrecognized simulation context.');
        }
        return $a;
    }

    public function create(array $profile,array $order,string $requestJson): array
    {
        $a=$this->attempt($profile,$order);
        return ['IsSuccess'=>true,'Data'=>['InvoiceId'=>$a->provider_reference,'PaymentId'=>$a->provider_payment_id,
            'PaymentURL'=>'/checkout/market/payment/'.$a->public_id,'PaymentCompleted'=>false]];
    }

    public function inquire(array $profile,array $order,string $invoiceId,string $paymentId): array
    {
        $a=$this->attempt($profile,$order);
        if ($invoiceId!==$a->provider_reference || $paymentId!==$a->provider_payment_id) {throw new DomainException('Unexpected fixture identifier.');}
        $o=$a->order()->firstOrFail(); // Trusted local ledger, never echoed browser amounts or reference.
        $status=match($a->simulated_state){'paid'=>'SUCCESS','failed'=>'FAILED','cancelled'=>'CANCELED',default=>'INPROGRESS'};
        return ['IsSuccess'=>true,'Data'=>['Invoice'=>['Id'=>$invoiceId,'ExternalIdentifier'=>$o->number,'Status'=>$status==='SUCCESS'?'PAID':'PENDING'],
            'Transaction'=>['PaymentId'=>$paymentId,'Status'=>$status], 'Amount'=>['BaseCurrency'=>$a->currency,
                'ValueInBaseCurrency'=>(string)$a->amount,'PayCurrency'=>$a->currency,'ValueInPayCurrency'=>(string)$a->amount]]];
    }
}
