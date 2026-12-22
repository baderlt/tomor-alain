<?php

namespace Tests\Unit;

use App\Services\Payments\MarketMyFatoorahV3Wire;
use DomainException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

final class MarketMyFatoorahV3WireTest extends TestCase
{
    private const UUID='550e8400-e29b-41d4-a716-446655440000';
    private const INVOICE='888123';
    private const PAY='07012345678900000211';

    private function profile(string $country='OM',string $mode='live'): array
    {
        $wire=new MarketMyFatoorahV3Wire($country,$mode,'stage-fixture-wire-'.$country,'https://merchant.example.test');
        $order=$wire->scope()+['attempt_id'=>self::UUID, 'amount'=>$country==='OM'?'9999999999.999':'9999999999.99',
            'merchant_reference'=>'STG-20990101-WIRE'];
        return [$wire,$order];
    }

    private function start(string $url): array
    {
        return ['IsSuccess'=>true,'Data'=>['InvoiceId'=>self::INVOICE,'PaymentId'=>null,
            'PaymentCompleted'=>false,'PaymentURL'=>$url]];
    }
    private function settled(array $order): array
    {
        return ['IsSuccess'=>true,'Data'=>[
            'Invoice'=>['Id'=>self::INVOICE,'ExternalIdentifier'=>$order['merchant_reference'],'Status'=>'PAID'],
            'Transaction'=>['PaymentId'=>self::PAY,'Status'=>'SUCCESS'],
            'Amount'=>['BaseCurrency'=>$order['currency'],'ValueInBaseCurrency'=>$order['amount'],
                'PayCurrency'=>$order['currency'],'ValueInPayCurrency'=>$order['amount'],
                'DisplayCurrency'=>'USD','ValueInDisplayCurrency'=>'1','ReceivableAmount'=>'0.01']
        ]];
    }

    public function test_documented_regional_profiles_and_sandbox_descriptors_send_only_through_http_fake(): void
    {
        Http::preventStrayRequests();
        $replies=[];
        Http::fake(function(Request $request) use (&$replies) {
            $k=$request->method().' '.$request->url();
            $this->assertArrayHasKey($k,$replies); // No fallback to the network under any circumstances.
            return Http::response($replies[$k],$request->method()==='POST'?201:200);
        });
        foreach ([
            ['AE','live','api-ae.myfatoorah.com','ae.myfatoorah.com'],
            ['QA','live','api-qa.myfatoorah.com','qa.myfatoorah.com'],
            ['OM','live','api.myfatoorah.com','portal.myfatoorah.com'],
            ['OM','test','apitest.myfatoorah.com','demo.myfatoorah.com'],
        ] as [$cc,$mode,$api,$portal]) {
            [$w,$order]=$this->profile($cc,$mode);
            $create=$w->createRequest($order);
            $get=$w->inquiryRequest($order,self::PAY);
            $this->assertSame('https://'.$api.'/v3/payments',$create['url']);
            $this->assertSame($create['url'].'/'.self::PAY,$get['url']);
            $this->assertSame('Bearer stage-fixture-wire-'.$cc,$create['headers']['Authorization']);
            $this->assertFalse($create['options']['allow_redirects']);
            $this->assertTrue($create['options']['verify']);
            $this->assertNull($get['body']);
            $url='https://'.$portal.'/OMN/ie/123-abc';
            $replies['POST '.$create['url']]=$this->start($url);
            $replies['GET '.$get['url']]=$this->settled($order);
            // Only this test has an HTTP sender; neither business service nor wire encoder has one.
            $req=Http::withOptions($create['options'])->withHeaders($create['headers'])->withBody($create['body'],'application/json');
            $response=$req->send($create['method'],$create['url']);
            $this->assertSame($url,$w->readCreated($response->status(),$response->json())['redirect_url']);
            $this->assertStringContainsString('"Amount":'.$order['amount'].',',$create['body']);
            $body=json_decode($create['body'],true,10,JSON_THROW_ON_ERROR);
            $this->assertSame($order['currency'],$body['Order']['Currency']);
            $this->assertSame($order['merchant_reference'],$body['Order']['ExternalIdentifier']);
            $this->assertSame('https://merchant.example.test/checkout/market/payment/return/'.self::UUID,$body['IntegrationUrls']['Redirection']);
            $reply=Http::withOptions($get['options'])->withHeaders($get['headers'])->send($get['method'],$get['url']);
            $r=$w->readInquiry($order,self::INVOICE,self::PAY,$reply->status(),$reply->json());
            $this->assertSame($order['amount'],$r['amount']);
            $this->assertSame('paid',$r['status']);
            $this->assertSame($order['account_fingerprint'],$r['account_fingerprint']);
        }
        Http::assertSentCount(8);
    }

    public function test_untrusted_redirects_status_and_environment_mixups_are_rejected(): void
    {
        [$w,$o]=$this->profile('QA');
        foreach ([
            '/local','//qa.myfatoorah.com/X','http://qa.myfatoorah.com/X','https://ae.myfatoorah.com/ie/ok',
            'https://demo.myfatoorah.com/ie/X','https://qa.myfatoorah.com.foreign.test/ie/X','https://qa.myfatoorah.com@foreign.test/X',
            'https://user@qa.myfatoorah.com/ie/X','https://qa.myfatoorah.com:443/ie/X','https://qa.myfatoorah.com/ie/A#X',
            'https://qa.myfatoorah.com/ie/A%0AX','https://qa.myfatoorah.com/ie\\X','https://qa.myfatoorah.com/'
        ] as $bad) { $this->reject(fn()=>$w->readCreated(201,$this->start($bad))); }
        $this->reject(fn()=>$w->readCreated(302,$this->start('https://qa.myfatoorah.com/ie/X')));
        $this->reject(fn()=>$w->readInquiry($o,self::INVOICE,self::PAY,401,$this->settled($o)));
        $result=$this->settled($o);
        $result['Data']['Amount']['PayCurrency']='USD';
        $result['Data']['Amount']['DisplayCurrency']=$o['currency'];
        $result['Data']['Amount']['ValueInDisplayCurrency']=$o['amount'];
        $this->reject(fn()=>$w->readInquiry($o,self::INVOICE,self::PAY,200,$result));
        [$foreign,$q2]=$this->profile('QA','test');
        $this->reject(fn()=>$foreign->createRequest($o));
        $this->reject(fn()=>$w->createRequest($q2));
        $this->reject(fn()=>$w->inquiryRequest($o,'../other'));
        $this->reject(fn()=>new MarketMyFatoorahV3Wire('QA','live','not-a-synthetic-key','https://merchant.example.test'));
        $this->reject(fn()=>new MarketMyFatoorahV3Wire('QA','live','stage-fixture-ok','https://owner@merchant.example.test'));
    }

    private function reject(callable $check): void
    {
        try { $check(); $this->fail('Unsafe protocol envelope accepted.'); }
        catch (DomainException $e) { $this->assertDoesNotMatchRegularExpression('/stage-fixture|Bearer/',$e->getMessage()); }
    }
}
