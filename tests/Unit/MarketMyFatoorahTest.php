<?php

namespace Tests\Unit;

use App\Services\Payments\MarketMyFatoorahProvider;
use App\Services\Payments\MarketMyFatoorahTransport;
use DomainException;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class MarketMyFatoorahFixtureTransport implements MarketMyFatoorahTransport
{
    public array $start = [];
    public array $result = [];
    public array $last = [];
    public int $count = 0;
    public bool $fail = false;

    public function create(array $profile,array $order,string $requestJson): array
    {
        $this->count++;
        $this->last=[$profile,$order,$requestJson];
        if ($this->fail) { throw new RuntimeException('private fixture diagnostics'); }
        return $this->start;
    }
    public function inquire(array $profile,array $order,string $invoiceId,string $paymentId): array
    {
        $this->count++;
        $this->last=[$profile,$order,$invoiceId,$paymentId];
        if ($this->fail) { throw new RuntimeException('private fixture diagnostics'); }
        return $this->result;
    }
}

final class MarketMyFatoorahTest extends TestCase
{
    private const ID='550e8400-e29b-41d4-a716-446655440000';
    private const PATH='/checkout/market/payment/'.self::ID;
    private const INVOICE='70100';
    private const PAYMENT='0070012345678901234567';

    private function fixture(string $cc='OM', string $amount='12.345'): array
    {
        [$cur,$region] = ['AE'=>['AED','ARE'],'OM'=>['OMR','OMN'],'QA'=>['QAR','QAT']][$cc];
        $key='stage-fixture-demo-'.$cc;
        $fingerprint=MarketMyFatoorahProvider::fingerprint($cc,$cur,$region,'test',$key);
        $scope=['country'=>$cc,'currency'=>$cur,'region'=>$region,'environment'=>'test','account_fingerprint'=>$fingerprint];
        $profile=$scope+['api_key'=>$key,'webhook_secret'=>'stage-fixture-private-webhook'];
        $order=$scope+['amount'=>$amount,'attempt_id'=>self::ID,'merchant_reference'=>'STG-20990101-X11','customer_phone'=>'NOT-FOR-TRANSPORT'];
        $t=new MarketMyFatoorahFixtureTransport();
        $t->start=['IsSuccess'=>true,'Data'=>['InvoiceId'=>self::INVOICE,'PaymentId'=>self::PAYMENT,
            'PaymentURL'=>self::PATH,'PaymentCompleted'=>false]];
        $t->result=['IsSuccess'=>true,'Data'=>[
            'Invoice'=>['Id'=>self::INVOICE,'ExternalIdentifier'=>$order['merchant_reference'],'Status'=>'PAID'],
            'Transaction'=>['PaymentId'=>self::PAYMENT,'Status'=>'SUCCESS'],
            'Amount'=>['BaseCurrency'=>$cur,'ValueInBaseCurrency'=>$amount,'PayCurrency'=>$cur,'ValueInPayCurrency'=>$amount,
                'DisplayCurrency'=>'USD','ValueInDisplayCurrency'=>'1.99','ReceivableAmount'=>'0.01']]];
        return [new MarketMyFatoorahProvider($t),$t,$profile,$order];
    }

    public function test_three_country_profiles_emit_exact_numbers_with_only_simulated_merchant_scope(): void
    {
        foreach ([['AE','9999999999.99'],['QA','0.01'],['OM','9999999999.999']] as [$cc,$amount]) {
            [$p,$t,$profile,$order]=$this->fixture($cc,$amount);
            $new=$p->create($profile,$order,self::PATH);
            $this->assertSame(['invoice_id'=>self::INVOICE,'payment_id'=>self::PAYMENT,'redirect_url'=>self::PATH],$new);
            [$safe,$context,$json]=$t->last;
            $this->assertSame($profile['account_fingerprint'],$safe['account_fingerprint']);
            $this->assertArrayNotHasKey('api_key',$safe);
            $this->assertArrayNotHasKey('webhook_secret',$safe);
            $this->assertArrayNotHasKey('customer_phone',$context);
            $this->assertStringContainsString('"Amount":'.$amount.',',$json); // NUMERIC exact JSON, no double conversion.
            $payload=json_decode($json,true,12,JSON_THROW_ON_ERROR);
            $this->assertSame($profile['currency'],$payload['Order']['Currency']);
            $this->assertSame($order['merchant_reference'],$payload['Order']['ExternalIdentifier']);
            $this->assertSame('LINK',$payload['NotificationOption']);
            $this->assertSame(self::PATH,$payload['IntegrationUrls']['Redirection']);
            $result=$p->verify($profile,$order,self::INVOICE,self::PAYMENT);
            $this->assertSame('paid',$result['status']);
            $this->assertSame($amount,$result['amount']);
            $this->assertSame(self::PAYMENT,$result['payment_id']); // Leading digits preserved.
            $this->assertArrayNotHasKey('api_key',$result);
        }
    }

    public function test_minor_units_do_not_come_from_display_currency_or_receivables(): void
    {
        [$p,$t,$profile,$order]=$this->fixture('QA','10.00');
        $t->result['Data']['Amount']['ValueInBaseCurrency']='10';
        $t->result['Data']['Amount']['ValueInPayCurrency']='10.0';
        $this->assertSame('paid',$p->verify($profile,$order,self::INVOICE,self::PAYMENT)['status']);
        foreach ([['BaseCurrency','USD'],['PayCurrency','AED'],['ValueInBaseCurrency','9.99'],
            ['ValueInPayCurrency','9.99'],['ValueInBaseCurrency',null],['ValueInPayCurrency',null],
            ['ValueInBaseCurrency','10.001'],['ValueInBaseCurrency','10.000'],['ValueInPayCurrency',10.0],
            ['ValueInBaseCurrency','1e1'],['ValueInPayCurrency','+10.00'],['ValueInBaseCurrency','010.00']] as [$key,$bad]) {
            $f=$t->result;
            $t->result['Data']['Amount']['DisplayCurrency']='QAR';
            $t->result['Data']['Amount']['ValueInDisplayCurrency']='10.00';
            $t->result['Data']['Amount'][$key]=$bad;
            $this->reject(fn()=>$p->verify($profile,$order,self::INVOICE,self::PAYMENT));
            $t->result=$f;
        }
    }

    public function test_only_successful_transaction_on_paid_invoice_is_paid_others_never_authorize_shipment(): void
    {
        [$p,$t,$profile,$order]=$this->fixture();
        foreach (['FAILED'=>'failed','CANCELED'=>'canceled','INPROGRESS'=>'pending','AUTHORIZE'=>'pending'] as $s=>$observation) {
            $t->result['Data']['Invoice']['Status']='PENDING';
            $t->result['Data']['Transaction']['Status']=$s;
            $r=$p->verify($profile,$order,self::INVOICE,self::PAYMENT);
            $this->assertSame('pending',$r['status']);
            $this->assertSame($observation,$r['observation']);
            $this->assertSame($s,$r['transaction_status']);
        }
        foreach ([['PENDING','SUCCESS'],['PAID','AUTHORIZE'],['PAID','FAILED'],['PAID','REFUNDED'],['?','?']] as [$i,$s]) {
            $t->result['Data']['Invoice']['Status']=$i;
            $t->result['Data']['Transaction']['Status']=$s;
            $this->reject(fn()=>$p->verify($profile,$order,self::INVOICE,self::PAYMENT));
        }
    }

    public function test_invoice_payment_and_order_reference_must_all_match(): void
    {
        [$p,$t,$profile,$order]=$this->fixture();
        foreach ([['Invoice','Id','70101'],['Invoice','Id',70100],['Invoice','ExternalIdentifier','ANOTHER-ORDER'],
            ['Transaction','PaymentId','70012345678901234567'],['Transaction','PaymentId',null]] as [$section,$field,$val]) {
            $old=$t->result;
            $t->result['Data'][$section][$field]=$val;
            $this->reject(fn()=>$p->verify($profile,$order,self::INVOICE,self::PAYMENT));
            $t->result=$old;
        }
        $t->result['IsSuccess']='true';
        $this->reject(fn()=>$p->verify($profile,$order,self::INVOICE,self::PAYMENT));
    }

    public function test_cross_merchant_country_and_mode_confusion_refused_before_local_inquiry(): void
    {
        [$p,$t,$profile,$order]=$this->fixture();
        foreach (['environment'=>'live','country'=>'QA','currency'=>'AED','region'=>'ARE',
            'account_fingerprint'=>str_repeat('0',64),'amount'=>'0.000','attempt_id'=>'../missing','merchant_reference'=>"a\nb"] as $k=>$v) {
            $this->reject(fn()=>$p->verify($profile,array_replace($order,[$k=>$v]),self::INVOICE,self::PAYMENT));
        }
        foreach (['api_key'=>'stage-fixture-another','environment'=>'live','region'=>'ARE',
            'api_key_wrong'=>'actual-key-not-accepted'] as $k=>$v) {
            $this->reject(fn()=>$p->verify(array_replace($profile,[$k==='api_key_wrong'?'api_key':$k=>$v]),$order,self::INVOICE,self::PAYMENT));
        }
        foreach (['','0','A123','007/../../','00000',str_repeat('9',65)] as $id) {
            $this->reject(fn()=>$p->verify($profile,$order,self::INVOICE,$id));
        }
        $this->assertSame(0,$t->count);
    }

    public function test_creation_accepts_only_bound_local_simulator_url_never_egress_or_uncertain_completed_payload(): void
    {
        [$p,$t,$profile,$order]=$this->fixture();
        foreach (['https://demo.myfatoorah.com/anything','//foreign.test','/checkout/market/payment/different',self::PATH.'?q=1'] as $bad) {
            $this->reject(fn()=>$p->create($profile,$order,$bad));
            $t->start['Data']['PaymentURL']=$bad;
            $this->reject(fn()=>$p->create($profile,$order,self::PATH));
        }
        $t->start['Data']['PaymentURL']=self::PATH;
        $t->start['Data']['PaymentCompleted']=true;
        $this->reject(fn()=>$p->create($profile,$order,self::PATH));
        $t->start['Data']['PaymentCompleted']=false;
        $t->start['Data']['PaymentId']=null; // Documented hosted-link response is valid even before payment attempt.
        $this->assertNull($p->create($profile,$order,self::PATH)['payment_id']);
    }

    public function test_amount_is_positive_canonical_fixed_point_with_exact_country_precision(): void
    {
        foreach (['0.000','-1.001','1.00','1.0001','0001.000','1e5','10000000000.000'] as $bad) {
            [$p,$t,$profile,$order]=$this->fixture('OM',$bad);
            $this->reject(fn()=>$p->create($profile,$order,self::PATH));
            $this->assertSame(0,$t->count);
        }
    }

    public function test_exception_does_not_expose_raw_provider_problem_credential_or_payload(): void
    {
        [$p,$t,$profile,$order]=$this->fixture();
        $t->fail=true;
        $this->reject(fn()=>$p->create($profile,$order,self::PATH));
        $this->reject(fn()=>$p->verify($profile,$order,self::INVOICE,self::PAYMENT));
    }

    private function reject(callable $f): void
    {
        try { $f(); $this->fail('The ambiguous provider result was accepted.'); }
        catch (DomainException $e) {
            $this->assertDoesNotMatchRegularExpression('/private fixture diagnostics|stage-fixture-/',$e->getMessage());
        }
    }
}
