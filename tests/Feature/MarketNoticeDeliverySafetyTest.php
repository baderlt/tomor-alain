<?php

namespace Tests\Feature;

use App\Models\Country;
use App\Models\MarketNotificationOutbox;
use App\Models\Order;
use App\Services\Notifications\MarketWhatsAppOfflineSink;
use App\Services\Notifications\MarketWhatsAppPayload;
use App\Services\Storefront\MarketNoticeDelivery;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\TestCase;

final class MarketNoticeDeliverySafetyTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN = '+96895111111';
    private const CUSTOMER = '+97455111111';
    private const ADDRESS = 'Synthetic private address';
    private Country $country;
    private Order $order;

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['catalog_preview','cart_preview','checkout_preview','order_preview','payment_preview','notification_preview'] as $key) {
            config(['storefront_country.'.$key => true]);
        }
        config(['app.multi_country' => true]);
        Queue::fake(); Mail::fake(); Notification::fake(); Http::preventStrayRequests(); Http::fake();
        $this->country = Country::findOrFail('OM');
        $this->settings(self::ADMIN);
        $this->order = $this->makeOrder();
    }

    protected function tearDown(): void
    {
        try {
            Http::assertNothingSent(); Mail::assertNothingSent(); Notification::assertNothingSent(); Queue::assertNothingPushed();
        } finally { parent::tearDown(); }
    }

    private function settings(?string $phone): void
    {
        $this->country->forceFill(['checkout_settings' => ['twilio_to'=>$phone]])->save();
    }

    private function makeOrder(string $method = 'cod'): Order
    {
        $delivery=['city'=>'Synthetic city','address'=>self::ADDRESS,'contact_country'=>'QA','phone'=>self::CUSTOMER];
        return Order::create(['number'=>'FIX-'.Str::upper(Str::random(12)),'idempotency_key'=>(string)Str::uuid(),'public_token'=>Str::random(64),
            'customer_name'=>'Staging customer','delivery_country_code'=>'OM','currency'=>'OMR','phone'=>self::CUSTOMER,'city'=>$delivery['city'],'address'=>self::ADDRESS,
            'status'=>'pending','payment_status'=>'pending','payment_method'=>$method,'subtotal'=>'4.321','total'=>'4.321',
            'market_order_snapshot'=>['version'=>1,'phase'=>$method==='cod'?8:9,'scope'=>$method==='cod'?'staging_cod':'staging_payment',
                'delivery_country'=>'OM','currency'=>'OMR','delivery'=>$delivery,'gateway'=>['method'=>$method],
                'amounts'=>['country'=>'OM','currency'=>'OMR','payment_method'=>$method,'total'=>'4.321']]]);
    }

    private function stamp(string $event = 'order_confirmed', array $override = []): MarketNotificationOutbox
    {
        return MarketNotificationOutbox::create(array_replace(['order_id'=>$this->order->getKey(),'event_type'=>$event,'event_key'=>$event,
            'channel'=>'twilio_whatsapp','country_code'=>'OM','currency'=>'OMR','status'=>'pending',
            'recipient_fingerprint'=>MarketWhatsAppPayload::recipientFingerprint('OM',self::ADMIN)], $override));
    }

    private function worker(string $outcome = 'simulated'): MarketNoticeDelivery
    {
        return new MarketNoticeDelivery(new MarketWhatsAppOfflineSink($outcome));
    }

    public function test_only_matching_admin_route_is_simulated_once_without_storing_contact_data(): void
    {
        $row=$this->stamp(); $worker=$this->worker();
        $this->assertSame('simulated',$worker->process($row->id));
        $accepted=$row->refresh()->accepted_at->format('c');
        $this->settings('+96895222222');
        $this->travel(10)->minutes();
        $this->assertSame('simulated',$worker->process($row->id));
        $this->assertSame($accepted,$row->refresh()->accepted_at->format('c'));
        $this->assertSame(1,$row->attempts);
        $safe=json_encode((array)DB::table('market_notification_outbox')->where('id',$row->id)->first(),JSON_THROW_ON_ERROR);
        foreach ([self::CUSTOMER,self::ADMIN,self::ADDRESS,'Synthetic city','http:','https:'] as $forbidden) {
            $this->assertStringNotContainsString($forbidden,$safe);
        }
    }

    public function test_changed_destination_and_missing_or_wrong_market_destination_never_reroute(): void
    {
        foreach (['+96895222222' => 'recipient_changed','+971501111111' => 'recipient_unavailable','' => 'recipient_unavailable'] as $target=>$reason) {
            $this->order=$this->makeOrder(); $row=$this->stamp(); $this->settings($target);
            $this->assertSame('blocked',$this->worker()->process($row->id));
            $this->assertSame($reason,$row->refresh()->last_error_code);
            $this->assertSame(0,$row->attempts); $this->assertNull($row->accepted_at);
            $this->settings(self::ADMIN);
            $this->assertSame('blocked',$this->worker()->process($row->id));
        }
    }

    public function test_proven_pre_accept_retry_backs_off_and_revalidates_destination_and_cap(): void
    {
        $row=$this->stamp(); $reject=$this->worker('retryable');
        foreach ([30,120,600] as $i=>$seconds) {
            $this->assertSame('retryable',$reject->process($row->id));
            $this->assertSame($i+1,$row->refresh()->attempts);
            $this->assertNull($row->accepted_at);
            $this->assertSame('retryable',$this->worker()->process($row->id));
            $this->assertSame($i+1,$row->refresh()->attempts);
            $this->travel($seconds+1)->seconds();
        }
        $this->assertSame('blocked',$reject->process($row->id));
        $this->assertSame('retry_exhausted',$row->refresh()->last_error_code);
        $this->assertSame(4,$row->attempts);
        $this->order=$this->makeOrder(); $row=$this->stamp();
        $this->assertSame('retryable',$reject->process($row->id)); $this->travel(31)->seconds(); $this->settings('+96895222222');
        $this->assertSame('blocked',$this->worker()->process($row->id)); $this->assertSame('recipient_changed',$row->refresh()->last_error_code);
    }

    public function test_timeout_or_abandoned_claim_never_retried_blindly(): void
    {
        $row=$this->stamp();
        $this->assertSame('uncertain',$this->worker('uncertain')->process($row->id));
        $this->travel(2)->hours();
        $this->assertSame('uncertain',$this->worker()->process($row->id));
        $this->assertSame(1,$row->refresh()->attempts); $this->assertNull($row->accepted_at);
        $this->order=$this->makeOrder(); $row=$this->stamp('order_confirmed',[
            'status'=>'processing','lease_token'=>(string)Str::uuid(),'lease_expires_at'=>now()->addMinute()]);
        $this->assertSame('processing',$this->worker()->process($row->id));
        $this->travel(61)->seconds();
        $this->assertSame('uncertain',$this->worker()->process($row->id));
        $this->assertSame('claim_uncertain',$row->refresh()->last_error_code); $this->assertNull($row->accepted_at);
        $this->assertNull($row->lease_token); $this->assertNull($row->lease_expires_at);
    }

    public function test_settlement_suppresses_delayed_failure_notice_not_manual_review(): void
    {
        $cod=$this->stamp(); $this->order->update(['status'=>'cancelled']);
        $this->assertSame('suppressed',$this->worker()->process($cod->id));
        $this->assertSame('event_obsolete',$cod->refresh()->last_error_code);
        $this->order=$this->makeOrder('myfatoorah');
        $failed=$this->stamp('payment_failed');
        $pending=$this->stamp('myfatoorah_pending_review');
        $review=$this->stamp('payment_needs_review');
        $this->order->update(['payment_status'=>'paid','paid_at'=>now(),'status'=>'confirmed']);
        foreach ([$failed,$pending] as $row) {
            $this->assertSame('suppressed',$this->worker()->process($row->id));
            $this->assertSame('event_obsolete',$row->refresh()->last_error_code);
            $this->assertSame(0,$row->attempts);
        }
        $this->assertSame('simulated',$this->worker()->process($review->id));
    }

    public function test_mismatched_event_currency_or_corrupt_snapshot_fails_closed(): void
    {
        foreach ([['event_key'=>'unrelated'],['currency'=>'AED'],[]] as $i=>$overrides) {
            $this->order=$this->makeOrder(); $row=$this->stamp('order_confirmed',$overrides);
            if ($i===2) { DB::table('orders')->where('id',$this->order->id)->update(['market_order_snapshot'=>'invalid synthetic stamp']); }
            $this->assertSame('blocked',$this->worker()->process($row->id));
            $this->assertNull($row->refresh()->accepted_at); $this->assertSame(0,$row->attempts);
        }
    }

    public function test_legacy_sender_dispatcher_and_jobs_never_route_non_uae_or_stamped_orders_to_the_global_contact(): void
    {
        config(['storefront_country.notification_preview'=>false,'app.multi_country'=>false]);
        $dispatch=app(\App\Services\AdminOrderNotificationDispatcher::class);
        $wa=app(\App\Services\Notifications\TwilioWhatsAppService::class);
        $mail=app(\App\Services\AdminOrderNotifier::class);
        $model=$this->order;
        $id=$model->getKey();
        $partial=Order::whereKey($id)->firstOrFail(['id','payment_method']);
        // Even a previously loaded null/AE model cannot route a subsequently saved foreign destination.
        DB::table('orders')->where('id',$id)->update(['market_order_snapshot'=>null,'delivery_country_code'=>'AE']);
        $stale=Order::findOrFail($id);
        $this->assertTrue(\App\Services\Notifications\LegacyNotificationBoundary::allows($stale));
        DB::table('countries')->insert(['code'=>'XX','currency'=>'XXX','phone_prefix'=>'+00','is_active'=>false]);
        foreach (['OM','QA','XX'] as $foreign) {
            DB::table('orders')->where('id',$id)->update(['delivery_country_code'=>$foreign]);
            foreach ([$partial,$stale] as $candidate) {
                $this->assertFalse(\App\Services\Notifications\LegacyNotificationBoundary::allows($candidate));
                $dispatch->dispatch($candidate); $dispatch->dispatchPaymentFailed($candidate); $dispatch->dispatchMyFatoorahPendingReview($candidate);
                $mail->notify($candidate);
                foreach (['sendOrderConfirmation','sendPaymentFailure'] as $method) {
                    try {$wa->$method($candidate); $this->fail('Foreign order must not reach the global sender');}
                    catch (\App\Exceptions\NotificationException $x) {$this->assertSame('ineligible_order',$x->errorCode);}
                }
            }
            (new \App\Jobs\SendAdminOrderNotification($id))->handle($mail);
            (new \App\Jobs\SendAdminWhatsAppOrderNotification($id))->handle($wa);
            $this->assertFalse(\App\Services\Notifications\LegacyNotificationBoundary::orders()->whereKey($id)->exists());
        }
        DB::table('orders')->where('id',$id)->update(['delivery_country_code'=>null]);
        $this->assertTrue(\App\Services\Notifications\LegacyNotificationBoundary::allows($partial));
        $this->assertTrue(\App\Services\Notifications\LegacyNotificationBoundary::orders()->whereKey($id)->exists());
        DB::table('orders')->where('id',$id)->update(['market_order_snapshot'=>'unreadable fixture']);
        $this->assertFalse(\App\Services\Notifications\LegacyNotificationBoundary::allows($partial));
        $mail->notify($partial);
        $this->assertDatabaseCount('order_notification_deliveries',0);
    }

    public function test_production_and_disabled_flags_never_process_even_existing_row(): void
    {
        $row=$this->stamp();
        config(['storefront_country.order_preview'=>false]);
        $this->assertSame('disabled',$this->worker()->process($row->id));
        config(['storefront_country.order_preview'=>true]);
        $this->app->detectEnvironment(fn () =>'production');
        try { $this->assertSame('disabled',$this->worker()->process($row->id)); }
        finally { $this->app->detectEnvironment(fn () =>'testing'); }
        $this->assertSame('pending',$row->refresh()->status);
        $this->assertSame(0,$row->attempts); $this->assertNull($row->accepted_at);
    }
}
