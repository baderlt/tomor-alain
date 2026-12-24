<?php

namespace Tests\Feature;

use App\Models\Country;
use App\Models\MarketPaymentAttempt;
use App\Models\Order;
use App\Services\Payments\HostedMarketGateway;
use App\Services\Payments\HostedMarketMerchant;
use App\Services\Storefront\MarketPaymentProfiles;
use App\Services\Storefront\MarketPayments;
use DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class HostedMarketGatewayTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        if (DB::getDefaultConnection()!=='sqlite' || config('database.connections.sqlite.database')!==':memory:') {
            $this->markTestSkipped('Requires disposable in-memory SQLite.');
        }
        $this->artisan('migrate',['--force'=>true])->assertSuccessful();
        Http::preventStrayRequests();
        config(['app.multi_country'=>true,'storefront_country.catalog_preview'=>true,'storefront_country.cart_preview'=>true,
            'storefront_country.checkout_preview'=>true,'storefront_country.order_preview'=>true,'storefront_country.payment_preview'=>true,
            'storefront_country.notification_preview'=>false,'market_hosted.enabled'=>true,'market_hosted.origin'=>'https://shop.example.test']);
        foreach (['AE','QA','OM'] as $cc) {
            config(['market_hosted.accounts.'.$cc=>['api_key'=>'fake-merchant-credential-'.$cc,'webhook_secret'=>'fake-signature-secret-'.$cc]]);
            Country::findOrFail($cc)->forceFill(['is_active'=>true,'checkout_settings'=>['myfatoorah_enabled'=>true,'myfatoorah_environment'=>'test']])->save();
        }
    }

    private function makeOrder(string $cc='OM'): Order
    {
        $p=HostedMarketMerchant::profile($cc);
        $amount=$cc==='OM'?'4.321':'17.20';
        return Order::create(['number'=>'STG-DEMO-'.Str::upper(Str::random(12)),'public_token'=>Str::random(64),'idempotency_key'=>(string)Str::uuid(),
            'customer_name'=>'Fixture','phone'=>'Synthetic','city'=>'Fixture','address'=>'Synthetic','payment_status'=>'pending',
            'status'=>'pending','payment_method'=>'myfatoorah','subtotal'=>$amount,'total'=>$amount,'currency'=>$p['currency'],'delivery_country_code'=>$cc,
            'market_order_snapshot'=>['version'=>1,'phase'=>9,'scope'=>'staging_payment','currency'=>$p['currency'],'delivery_country'=>$cc,
                'amounts'=>['total'=>$amount],'gateway'=>['method'=>'myfatoorah','environment'=>'test','region'=>$p['region'],'account_fingerprint'=>$p['account_fingerprint']]]]);
    }

    private function created(): array
    {
        return ['IsSuccess'=>true,'Data'=>['InvoiceId'=>'763910','PaymentId'=>null,'PaymentURL'=>'https://demo.myfatoorah.com/OMN/ie/example','PaymentCompleted'=>false]];
    }

    private function payment(Order $o,string $pid='0098765'): array
    {
        return ['IsSuccess'=>true,'Data'=>['Invoice'=>['Id'=>'763910','Status'=>'PAID','ExternalIdentifier'=>$o->number],
            'Transaction'=>['PaymentId'=>$pid,'Status'=>'SUCCESS'],'Amount'=>['BaseCurrency'=>$o->currency,'PayCurrency'=>$o->currency,
                'ValueInBaseCurrency'=>$o->total,'ValueInPayCurrency'=>$o->total]]];
    }

    /** No test framework transaction: prove actual 0 transaction depth at the HTTP boundary. */
    public function test_rollback_prevents_issuance_and_each_market_uses_its_own_account(): void
    {
        foreach (['AE','QA','OM'] as $cc) {
            $o=$this->makeOrder($cc);
            DB::beginTransaction();
            $a=app(MarketPayments::class)->start($o);
            app(HostedMarketGateway::class)->issue($a);
            Http::assertNothingSent();
            DB::rollBack();
            $this->assertDatabaseMissing('market_hosted_intents',['attempt_id'=>$a->id]);
        }
        $depth=[];$accounts=[];
        Http::fake(function($req) use (&$depth,&$accounts) {
            $depth[]=DB::transactionLevel();$accounts[]=$req->header('Authorization')[0];
            $this->assertSame('https://apitest.myfatoorah.com/v3/payments',$req->url());
            $this->assertMatchesRegularExpression('~^https://shop[.]example[.]test/payments/market/myfatoorah/return/~',$req['IntegrationUrls']['Redirection']);
            return Http::response($this->created(),201);
        });
        foreach (Order::all() as $o) {
            $a=app(MarketPayments::class)->start($o);
            $this->assertSame('merchant_sandbox',$a->mode);$this->assertNull($a->provider_reference);
            app(HostedMarketGateway::class)->issue($a);app(HostedMarketGateway::class)->issue($a);
            $a->refresh();$this->assertSame('763910',$a->provider_reference);$this->assertNull($a->provider_payment_id);
            $present=app(MarketPayments::class)->present($a);
            $this->assertFalse($present['simulation']);$this->assertStringStartsWith('https://demo.myfatoorah.com/',$present['hosted_url']);
            $this->assertSame('pending',$o->fresh()->payment_status);
            try {app(MarketPayments::class)->simulate($a,'paid'); $this->fail('Simulator cannot settle a merchant attempt.');} catch (DomainException) {}
        }
        $this->assertSame([0,0,0],$depth);
        $this->assertSame(['Bearer fake-merchant-credential-AE','Bearer fake-merchant-credential-QA','Bearer fake-merchant-credential-OM'],$accounts);
    }

    public function test_authoritative_inquiry_binds_actual_amount_account_invoice_and_payment_and_only_confirms_once(): void
    {
        $o=$this->makeOrder();
        $a=app(MarketPayments::class)->start($o);
        $response=$this->payment($o);
        Http::fake(function($req) use (&$response) {
            $this->assertSame(0,DB::transactionLevel());
            $this->assertSame(['Bearer fake-merchant-credential-OM'],$req->header('Authorization'));
            return $req->method()==='POST'?Http::response($this->created(),201):Http::response($response);
        });
        $this->artisan('market-payments:dispatch-sandbox')->assertSuccessful();$a->refresh();
        $gw=app(HostedMarketGateway::class);
        foreach (['Amount.ValueInPayCurrency'=>'4.320','Amount.BaseCurrency'=>'AED','Amount.PayCurrency'=>'QAR',
                 'Invoice.Id'=>'444444','Invoice.ExternalIdentifier'=>'wrong','Transaction.PaymentId'=>'999'] as $field=>$value) {
            $saved=$response;data_set($response,'Data.'.$field,$value);
            try {$gw->signal('OM','763910','0098765',$o->number);$this->fail('Invalid observation');} catch (DomainException) {}
            $this->assertSame('pending',$o->fresh()->payment_status);$response=$saved;
        }
        try {$gw->signal('QA','763910','0098765',$o->number);$this->fail('Wrong account');} catch (DomainException) {}
        $response['Data']['Invoice']['Status']='PENDING';$response['Data']['Transaction']['Status']='FAILED';
        $gw->signal('OM','763910','0098765',$o->number);
        try {$gw->signal('OM','763910','0098765',$o->number,'SUCCESS');$this->fail('Early signed success must be retried.');} catch (DomainException) {}
        $this->assertSame('pending',$a->fresh()->status);
        $hook=['Event'=>['Code'=>1,'Name'=>'PAYMENT_STATUS_CHANGED','CountryIsoCode'=>'OMN'],'Data'=>[
            'Invoice'=>['Id'=>'763910','Status'=>'PAID','ExternalIdentifier'=>$o->number],
            'Transaction'=>['Status'=>'SUCCESS','PaymentId'=>'0098765']]];
        $signature=base64_encode(hash_hmac('sha256','Invoice.Id=763910,Invoice.Status=PAID,Transaction.Status=SUCCESS,Transaction.PaymentId=0098765,Invoice.ExternalIdentifier='.$o->number,
            config('market_hosted.accounts.OM.webhook_secret'),true));
        $path='/payments/market/myfatoorah/webhook/OM';
        $this->postJson($path,$hook,['MyFatoorah-Signature'=>$signature])->assertStatus(503);
        $response=$this->payment($o);
        $this->postJson($path,$hook,['MyFatoorah-Signature'=>$signature])->assertOk();
        $this->postJson($path,$hook,['MyFatoorah-Signature'=>$signature])->assertOk();
        $this->get('/payments/market/myfatoorah/return/'.$a->public_id.'?paymentId=0098765')->assertOk()
            ->assertHeader('Referrer-Policy', 'no-referrer')->assertSee('class="success-card"', false)
            ->assertSee(__('store.order_success'))->assertDontSee($o->number)->assertDontSee('4.321 OMR');
        $date=$o->fresh()->paid_at;
        $gw->signal('OM','763910','0098765',$o->number);
        $this->assertSame('confirmed',$o->fresh()->status);
        $this->assertEquals($date,$o->fresh()->paid_at);$this->assertSame('0098765',$a->fresh()->provider_payment_id);
        $this->assertNull(app(MarketPayments::class)->present($a->fresh())['hosted_url']);
    }

    public function test_uncertain_initiation_cannot_be_repeated_even_by_sweeper_or_checkout_replay(): void
    {
        $o=$this->makeOrder();$a=app(MarketPayments::class)->start($o);
        Http::fake(fn()=>Http::response([],503));
        $this->artisan('market-payments:dispatch-sandbox')->assertSuccessful();
        $this->artisan('market-payments:dispatch-sandbox')->assertSuccessful();
        app(HostedMarketGateway::class)->issue(app(MarketPayments::class)->start($o));
        Http::assertSentCount(1);$this->assertTrue($a->fresh()->reconciliation_required);
        $this->assertDatabaseHas('market_hosted_intents',['attempt_id'=>$a->id,'state'=>'unknown']);
        $this->expectException(DomainException::class);app(MarketPayments::class)->retry($a->fresh());
    }

    public function test_bad_hosted_url_and_secret_reuse_fail_closed_and_disabled_gate_never_connects(): void
    {
        $o=$this->makeOrder();$a=app(MarketPayments::class)->start($o);
        $bad=$this->created();$bad['Data']['PaymentURL']='https://not-myfatoorah.example/abc';
        Http::fake(fn()=>Http::response($bad,201));
        config(['market_hosted.enabled'=>false]);app(HostedMarketGateway::class)->issue($a);
        $this->get('/payments/market/myfatoorah/return/'.$a->public_id.'?paymentId=0098765')->assertNotFound();
        Http::assertNothingSent();
        config(['market_hosted.enabled'=>true]);app(HostedMarketGateway::class)->issue($a);
        $this->assertTrue($a->fresh()->reconciliation_required);
        $this->assertNull($a->fresh()->provider_reference);
        config(['market_hosted.accounts.OM.api_key'=>config('market_hosted.accounts.QA.api_key')]);
        $this->expectException(DomainException::class);HostedMarketMerchant::profile('OM');
    }
}
