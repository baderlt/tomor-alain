<?php

namespace Tests\Unit;

use App\Models\Country;
use App\Models\Order;
use App\Services\Notifications\MarketWhatsAppPayload as Payload;
use App\Services\Notifications\TwilioContentWire as Wire;
use DomainException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

final class MarketWhatsAppPayloadTest extends TestCase
{
    private function country(string $cc='OM', ?string $to=null): Country
    {
        $c=new Country;
        $c->forceFill(['code'=>$cc,'is_active'=>false,'checkout_settings'=>['twilio_to'=>$to??[
            'OM'=>'+96891234567','QA'=>'+97455123456','AE'=>'+971501234567'][$cc]]]);
        return $c;
    }
    private function order(string $cc='OM',string $method='cod',string $amount='123.450'): Order
    {
        $currency=['AE'=>'AED','QA'=>'QAR','OM'=>'OMR'][$cc];
        $city='Synthetic City'; $address="Flat 3,\n   Synthetic Road"; $phone='+97455111111';
        $d=['phone'=>$phone,'contact_country'=>'QA','city'=>$city,'area'=>'North','address'=>$address,
            'postal_code'=>null,'latitude'=>null,'longitude'=>null,'maps_url'=>null];
        $s=['phase'=>$method==='cod'?8:9,'scope'=>$method==='cod'?'staging_cod':'staging_payment','delivery_country'=>$cc,
            'currency'=>$currency,'gateway'=>['method'=>$method],'amounts'=>['country'=>$cc,'currency'=>$currency,'total'=>$amount,
                'payment_method'=>$method],'delivery'=>$d,'owner'=>'private-owner','intent'=>'private-intent'];
        $o=new Order;
        $o->forceFill(['number'=>'STG-20990101-TEST','customer_name'=>'Staging customer','email'=>'fake@example.invalid',
            'city'=>$city,'address'=>$address,'phone'=>$phone,'postal_code'=>null,'payment_method'=>$method,
            'payment_status'=>'pending','public_token'=>'private-token','note'=>'private-note','total'=>$amount,
            'delivery_country_code'=>$cc,'currency'=>$currency,'market_order_snapshot'=>$s]);
        return $o;
    }

    public function test_frozen_market_and_recipient_are_not_customer_location_or_current_storefront(): void
    {
        foreach ([['AE','AED','120.20','+971501234567'],['QA','QAR','0.00','+97455123456'],['OM','OMR','12.301','+96891234567']] as [$cc,$cur,$sum,$to]) {
            $o=$this->order($cc,'cod',$sum);
            $c=$this->country($cc);
            $this->assertSame($cc,Payload::destination($o));
            $this->assertSame($to,Payload::recipient($c)); // No active-store filter on an already accepted order.
            $r=Payload::compose($o,'order_confirmed');
            $this->assertSame([$cc,$cur,$sum,'pay_on_delivery'],[$r['country'],$r['currency'],$r['amount'],$r['payment_status']]);
            $this->assertSame('+97455111111',$r['customer_phone']);
            $this->assertSame('North, Flat 3, Synthetic Road',$r['address']);
            $this->assertNull($r['maps_url']);
            $this->assertNull($r['customer_name']);
            $this->assertSame(['country','order_number','currency','amount','payment_method','payment_status','customer_name',
                'customer_phone','city','address','maps_url'],array_keys($r));
            $this->assertDoesNotMatchRegularExpression('/private-|@example|Staging customer|admin\/orders/',json_encode($r));
        }
        $old=new Order;
        $old->forceFill(['market_order_snapshot'=>null,'delivery_country_code'=>null]);
        $this->assertNull(Payload::destination($old));
        $this->reject(fn()=>Payload::compose($old,'order_confirmed'));
        $partial=new Order; $partial->exists=true;
        $this->reject(fn()=>Payload::destination($partial));
        $old->delivery_country_code='OM';
        $this->reject(fn()=>Payload::destination($old)); // A malformed non-legacy row must not route to UAE.
    }

    public function test_admin_country_binding_fails_closed_for_wrong_prefix_config_decryption_or_noncanonical_inputs(): void
    {
        $c=$this->country();
        $a=Payload::recipientFingerprint('OM','+96891234567');
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/D',$a);
        $this->assertNotSame($a,Payload::recipientFingerprint('OM','+96891234560'));
        foreach (['+97455123456','whatsapp:+96891234567','0096891234567','+96800000000','+9689123456',' +96891234567',"+96891234567\n",''] as $bad) {
            $c->checkout_settings=['twilio_to'=>$bad];
            $this->assertNull(Payload::recipient($c)); $this->reject(fn()=>Payload::recipientFingerprint('OM',$bad));
        }
        $c->checkout_settings=['twilio_to'=>'+96891234567','twilio_enabled'=>false];
        $this->assertNull(Payload::recipient($c));
        $c->setRawAttributes(['code'=>'OM','checkout_settings'=>'corrupt synthetic envelope']);
        $this->assertNull(Payload::recipient($c));
        $c->setRawAttributes(['code'=>'OM']);
        $this->assertNull(Payload::recipient($c));
    }

    public function test_tampered_frozen_country_contact_money_or_url_can_never_select_a_recipient_or_reveal_customer_data(): void
    {
        foreach ([['delivery_country','QA'],['currency','AED'],['gateway.method','myfatoorah'],['phase',10],['scope','other'],
            ['delivery.city','Other'],['delivery.address','Other'],['delivery.phone','+96891234567'],['delivery.postal_code','999'],
            ['amounts.total','123.451'],['amounts.total','123.4500'],['amounts.currency','AED'],['amounts.country','AE'],
            ['delivery.maps_url','https://external.example/'],['delivery.latitude','-90.000001']] as [$path,$val]) {
            $o=$this->order();$s=$o->market_order_snapshot;data_set($s,$path,$val);$o->market_order_snapshot=$s;
            $this->reject(fn()=>Payload::compose($o,'order_confirmed'));
        }
        foreach (['123.45001','not money'] as $invalidStoredTotal) {
            $o=$this->order();$o->setRawAttributes(array_replace($o->getAttributes(),['total'=>$invalidStoredTotal]));
            $this->reject(fn()=>Payload::compose($o,'order_confirmed'));
        }
        $o=$this->order();$o->setRawAttributes(array_replace($o->getAttributes(),['market_order_snapshot'=>'corrupt']));
        $this->reject(fn()=>Payload::destination($o));
        $o=$this->order();$s=$o->market_order_snapshot;$s['delivery']['latitude']='0.000000';$s['delivery']['longitude']='0.000001';
        $o->market_order_snapshot=$s;
        $this->assertSame('https://www.google.com/maps/search/?api=1&query=0.000000%2C0.000001',Payload::compose($o,'order_confirmed')['maps_url']);
        $s['delivery']['maps_url']='https://external.example/';$o->market_order_snapshot=$s;
        $this->reject(fn()=>Payload::compose($o,'order_confirmed'));
    }

    public function test_myfatoorah_event_status_is_not_conflated_with_final_invoice_or_cod(): void
    {
        $o=$this->order('QA','myfatoorah','50.00');
        $this->reject(fn()=>Payload::compose($o,'order_confirmed'));
        foreach (['myfatoorah_pending_review'=>'pending','payment_failed'=>'attempt_failed','payment_cancelled'=>'attempt_cancelled',
            'payment_needs_review'=>'needs_review'] as $event=>$status) {
            $this->assertSame($status,Payload::compose($o,$event)['payment_status']);
        }
        $o->payment_status='paid';
        $this->assertSame('paid',Payload::compose($o,'order_confirmed')['payment_status']);
        $this->reject(fn()=>Payload::compose($o,'unrecognized'));
        $this->reject(fn()=>Payload::compose($this->order(),'payment_failed'));
    }

    private function wire(?array $manifest=null): Wire
    {
        return new Wire('AC'.str_repeat('1',32),'stage-fixture-unit','+15550000000',$manifest ?? [
            'content_sid'=>'HX'.str_repeat('2',32),'schema'=>Wire::SCHEMA,'slots'=>Wire::SLOTS,'reviewed'=>true]);
    }

    public function test_official_form_is_pinned_to_one_market_and_template_and_uses_only_http_fake(): void
    {
        $wire=$this->wire();
        $c=$this->country();
        $o=$this->order();
        $f=Payload::recipientFingerprint('OM','+96891234567');
        $notice=Payload::compose($o,'order_confirmed');
        $req=$wire->request($c,$notice,$f);
        $url='https://api.twilio.com/2010-04-01/Accounts/AC'.str_repeat('1',32).'/Messages.json';
        $this->assertSame($url,$req['url']);
        $this->assertSame('POST',$req['method']); $this->assertFalse($req['options']['allow_redirects']); $this->assertTrue($req['options']['verify']);
        $this->assertSame('Basic '.base64_encode('AC'.str_repeat('1',32).':stage-fixture-unit'),$req['headers']['Authorization']);
        Http::preventStrayRequests();
        $response=['sid'=>'SM'.str_repeat('3',32),'status'=>'queued','account_sid'=>'AC'.str_repeat('1',32),
            'from'=>'whatsapp:+15550000000','to'=>'whatsapp:+96891234567'];
        Http::fake([$url=>Http::response($response,201)]);
        $sent=Http::withOptions($req['options'])->withHeaders($req['headers'])->asForm()->post($url,$req['form']);
        Http::assertSent(function(Request $request) use($url){
            $p=$request->data();
            if ($request->url()!==$url || $p['To']!=='whatsapp:+96891234567' || $p['From']!=='whatsapp:+15550000000') {return false;}
            $v=json_decode($p['ContentVariables'],true,12,JSON_THROW_ON_ERROR);
            return $request->method()==='POST' && !isset($p['Body'],$p['MediaUrl']) &&
                $p['ContentSid']==='HX'.str_repeat('2',32) && $v[1]==='OM' && $v[5]==='123.450 OMR' && $v[6]==='-'
                && $v[7]==='+97455111111' && $v[9]==='North, Flat 3, Synthetic Road' && $v[10]==='-';
        });
        Http::assertSentCount(1);
        $this->assertSame(['message_sid'=>$response['sid'],'submission_status'=>'queued'],$wire->readAccepted($sent->status(),$sent->json(),$req));
        $this->reject(fn()=>$wire->request($this->country('QA'),$notice,$f));
        $this->reject(fn()=>$wire->request($this->country('OM','+96891234560'),$notice,$f));
        foreach ([['status','failed'],['account_sid','wrong'],['to','whatsapp:+97455123456']] as [$k,$v]) {
            $this->reject(fn()=>$wire->readAccepted(201,array_replace($response,[$k=>$v]),$req));
        }
        $this->reject(fn()=>$wire->readAccepted(302,$response,$req));
    }

    public function test_unknown_unreviewed_or_semantically_different_content_variables_are_never_assumed_approved(): void
    {
        $m=['content_sid'=>'HX'.str_repeat('2',32),'schema'=>Wire::SCHEMA,'slots'=>Wire::SLOTS,'reviewed'=>true];
        foreach ([['schema','legacy_confirmation'],['slots',array_slice(Wire::SLOTS,0,9)],['slots',array_reverse(Wire::SLOTS)],
            ['reviewed',false],['content_sid','SM'.str_repeat('2',32)]] as [$k,$bad]) {
            $this->reject(fn()=>$this->wire(array_replace($m,[$k=>$bad])));
        }
        $this->reject(fn()=>new Wire('AC'.str_repeat('1',32),'not-synthetic','+15550000000',$m));
    }

    private function reject(callable $f): void
    {
        try { $f(); $this->fail('Invalid data accepted.'); }
        catch(DomainException $e) {
            $this->assertDoesNotMatchRegularExpression('/\+\d|Synthetic Road|private-|stage-fixture/',$e->getMessage());
        }
    }
}
