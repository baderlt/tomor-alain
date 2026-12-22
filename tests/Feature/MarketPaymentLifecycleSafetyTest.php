<?php

namespace Tests\Feature;

use App\Models\Country;
use App\Models\MarketPaymentAttempt;
use App\Models\Order;
use App\Models\User;
use App\Services\AdminOrderNotificationDispatcher;
use App\Services\Payments\MarketMyFatoorahTransport;
use App\Services\Storefront\MarketPaymentLifecycle;
use App\Services\Storefront\MarketPaymentProfiles;
use App\Services\Storefront\MarketPaymentSimulator;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\TestCase;

class MarketPaymentLifecycleSafetyTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'stage-fixture-om-webhook';
    private Order $order;
    private MarketPaymentAttempt $a;
    private string $account;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.multi_country'=>true, 'storefront_country.catalog_preview'=>true,'storefront_country.cart_preview'=>true,
            'storefront_country.checkout_preview'=>true,'storefront_country.order_preview'=>true,'storefront_country.payment_preview'=>true]);
        $this->app->bind(MarketMyFatoorahTransport::class, MarketPaymentSimulator::class);
        Http::preventStrayRequests(); Queue::fake(); Mail::fake(); Notification::fake();
        $c = Country::findOrFail('OM');
        $c->forceFill(['is_active'=>true, 'checkout_settings'=>['myfatoorah_enabled'=>true,'myfatoorah_environment'=>'test',
            'credentials'=>['test_api_key'=>'stage-fixture-om-account','test_webhook_secret'=>self::SECRET]]])->save();
        $this->account = MarketPaymentProfiles::profile($c)['account_fingerprint'];
        $this->order = Order::create(['number'=>'FIXTURE-ORDER-1','public_token'=>Str::random(64),'idempotency_key'=>(string) Str::uuid(),
            'customer_name'=>'Fixture','phone'=>'+96895111111','city'=>'Fixture','address'=>'Synthetic address','payment_status'=>'pending',
            'status'=>'pending','payment_method'=>'myfatoorah','subtotal'=>'4.321','total'=>'4.321','currency'=>'OMR','delivery_country_code'=>'OM',
            'market_order_snapshot'=>['version'=>1,'phase'=>9,'scope'=>'staging_payment','currency'=>'OMR','delivery_country'=>'OM',
                'amounts'=>['total'=>'4.321'],'gateway'=>['method'=>'myfatoorah','provider'=>'myfatoorah','environment'=>'test','region'=>'OMN','account_fingerprint'=>$this->account]]]);
        $this->a = $this->attempt(1);
    }

    protected function tearDown(): void
    {
        try {
            Http::assertNothingSent(); Queue::assertNothingPushed(); Mail::assertNothingSent(); Notification::assertNothingSent();
        } finally {
            parent::tearDown();
        }
    }

    private function attempt(int $number): MarketPaymentAttempt
    {
        return MarketPaymentAttempt::create(['order_id'=>$this->order->id,'public_id'=>(string)Str::uuid(),
            'attempt_number'=>$number,'idempotency_key'=>(string)Str::uuid(),'country_code'=>'OM','currency'=>'OMR','amount'=>'4.321',
            'provider'=>'myfatoorah','mode'=>'test','region'=>'OMN','account_id'=>$this->account,'provider_reference'=>'12345'.$number,
            'provider_payment_id'=>'0012345'.$number,'active_slot'=>1,'status'=>'pending','simulated_state'=>'pending']);
    }

    private function observation(string $state, ?MarketPaymentAttempt $attempt = null): array
    {
        $a = $attempt ?? $this->a;
        $a->update(['simulated_state'=>$state]);
        return app(MarketPaymentLifecycle::class)->reconcile($a);
    }

    /** Frozen synthetic MyFatoorah V2 fixture. Incoming status alone cannot cause settlement. */
    private function event(): array
    {
        return ['Event'=>['Code'=>1,'Name'=>'PAYMENT_STATUS_CHANGED','CountryIsoCode'=>'OMN'],
            'Data'=>['Invoice'=>['Id'=>'123451','Status'=>'PAID','ExternalIdentifier'=>'FIXTURE-ORDER-1'],
                'Transaction'=>['Status'=>'SUCCESS','PaymentId'=>'00123451']]];
    }

    private function signature(): string
    {
        return base64_encode(hash_hmac('sha256',
            'Invoice.Id=123451,Invoice.Status=PAID,Transaction.Status=SUCCESS,Transaction.PaymentId=00123451,Invoice.ExternalIdentifier=FIXTURE-ORDER-1',
            self::SECRET,true));
    }

    public function test_only_verified_observation_confirms_once_without_network_dispatch_or_stock(): void
    {
        $life = app(MarketPaymentLifecycle::class);
        $r = $life->webhook($this->a,$this->event(),$this->signature());
        $this->assertSame(['status'=>'pending','applied'=>false,'reconciliation_required'=>false],$r);
        $this->assertSame('pending',$this->order->fresh()->payment_status);
        $this->assertSame('paid',$this->observation('paid')['status']);
        $when = $this->order->fresh()->paid_at->format('c');
        $this->travel(2)->minutes();
        $again = $life->webhook($this->a,$this->event(),$this->signature());
        $this->assertFalse($again['applied']);
        $this->assertFalse($this->observation('failed')['applied']);
        $this->assertSame($when,$this->order->fresh()->paid_at->format('c'));
        $this->assertSame('confirmed',$this->order->fresh()->status);
    }

    public function test_failed_attempt_can_become_paid_but_stale_or_second_payments_require_review(): void
    {
        $this->assertSame('failed',$this->observation('failed')['status']);
        $this->assertSame('pending',$this->order->fresh()->payment_status);
        $this->assertSame('failed',$this->observation('pending')['status']);
        $this->a->update(['active_slot'=>null]);
        $b=$this->attempt(2);
        $late=$this->observation('paid');
        $this->assertSame(['status'=>'needs_review','applied'=>true,'reconciliation_required'=>true],$late);
        $this->assertSame('pending',$this->order->fresh()->payment_status);
        $double=$this->observation('paid',$b);
        $this->assertSame('needs_review',$double['status']);
        $this->assertSame('pending',$this->order->fresh()->payment_status);
        $this->assertSame(2,MarketPaymentAttempt::where('reconciliation_required',true)->count());
        $this->assertFalse($this->observation('paid',$b)['applied']);
    }

    public function test_current_attempt_may_recover_from_unsuccessful_transaction_without_retry(): void
    {
        $this->assertSame('cancelled',$this->observation('cancelled')['status']);
        $this->assertSame('pending',$this->order->fresh()->status);
        $this->assertSame('paid',$this->observation('paid')['status']);
        $this->assertSame('paid',$this->order->fresh()->payment_status);
    }

    public function test_late_payment_of_a_cancelled_or_refunded_order_does_not_reopen_it(): void
    {
        $this->order->update(['status'=>'cancelled','payment_status'=>'refunded']);
        $this->assertSame('needs_review',$this->observation('paid')['status']);
        $this->assertSame('cancelled',$this->order->fresh()->status);
        $this->assertSame('refunded',$this->order->fresh()->payment_status);
        $this->assertNull($this->order->fresh()->paid_at);
    }

    public function test_secret_and_attempt_scope_are_fail_closed(): void
    {
        $event=$this->event(); $sig=$this->signature();
        $country=$event; $country['Event']['CountryIsoCode']='QAT';
        $id=$event; $id['Data']['Invoice']['Id']='123459';
        $foreign=$event; $foreign['Data']['Invoice']['ExternalIdentifier']='FX-OTHER';
        $wrongType=$event; $wrongType['Event']['Name']='REFUND_STATUS_CHANGED';
        $this->a->update(['simulated_state'=>'paid']);
        foreach ([[$event,''],[$event,str_repeat('a',44)],[$country,$sig],[$id,$sig],[$foreign,$sig],[$wrongType,$sig]] as [$payload,$signature]) {
            try { app(MarketPaymentLifecycle::class)->webhook($this->a,$payload,$signature); $this->fail('Invalid synthetic event should not be processed'); }
            catch (DomainException $e) { $this->assertStringNotContainsString(self::SECRET,$e->getMessage()); }
        }
        $this->assertSame('pending',$this->a->fresh()->status);
        $this->assertNull($this->order->fresh()->paid_at);
        $c=Country::findOrFail('OM'); $settings=$c->checkout_settings; $settings['credentials']['test_api_key']='stage-fixture-other-account';
        $c->forceFill(['checkout_settings'=>$settings])->save();
        try { app(MarketPaymentLifecycle::class)->reconcile($this->a); $this->fail('Changed merchant identity must fail closed'); }
        catch (DomainException) { $this->assertSame('pending',$this->order->fresh()->payment_status); }
    }

    public function test_legacy_routes_and_admin_cannot_invoke_providers_or_settle_staged_orders_even_with_all_flags_off(): void
    {
        config(['app.multi_country'=>false,'storefront_country.payment_preview'=>false]);
        $this->post(route('payments.myfatoorah.retry',$this->order->public_token))->assertNotFound();
        $this->get(route('payments.myfatoorah.callback',['token'=>$this->order->public_token,'paymentId'=>'00123451']))->assertNotFound();
        $this->get(route('order.success',$this->order->public_token))->assertNotFound();
        $this->actingAs(User::factory()->create(['is_admin'=>true]))->put(route('admin.orders.update',$this->order),
            ['status'=>'confirmed','payment_status'=>'paid'])->assertStatus(409);
        $this->assertSame('pending',$this->order->fresh()->payment_status);
        app(AdminOrderNotificationDispatcher::class)->dispatch($this->order);
        app(AdminOrderNotificationDispatcher::class)->dispatchPaymentFailed($this->order);
        try { app(MarketPaymentLifecycle::class)->reconcile($this->a); $this->fail('Feature disabled'); }
        catch (DomainException) { $this->assertNull($this->order->fresh()->paid_at); }
    }
}
