<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Country;
use App\Jobs\SendAdminOrderNotification;
use App\Jobs\SendAdminWhatsAppOrderNotification;
use App\Jobs\SendMetaEvent;
use App\Jobs\SimulateMarketAdminNotice;
use App\Models\MarketNotificationOutbox as Notice;
use App\Models\NotificationChannel;
use App\Services\AdminOrderNotificationDispatcher;
use App\Services\AdminOrderNotifier;
use App\Services\MetaTracking;
use App\Services\Notifications\TwilioWhatsAppService;
use App\Services\Notifications\MarketWhatsAppPayload;
use App\Services\Notifications\MarketWhatsAppOfflineSink;
use App\Services\Storefront\MarketNoticeDelivery;
use App\Models\Order;
use App\Models\Product;
use App\Models\Setting;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class MarketNotificationFlowTest extends TestCase
{
    use RefreshDatabase;

    private const RECIPIENT = ['AE' => '+971501234561', 'QA' => '+97433123452', 'OM' => '+96892123453'];
    private const PHONE = '+97455123456';
    private const ADDRESS = 'Fixture door 12, test street';
    private const COORDS = ['AE'=>['25.2048','55.2708'], 'QA'=>['25.2854','51.5310'], 'OM'=>['23.5880','58.3829']];
    private Product $product;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Mail::fake(); Notification::fake(); Queue::fake();
        $this->seed(DatabaseSeeder::class);
        config(['app.multi_country'=>true, 'storefront_country.catalog_preview'=>true,
            'storefront_country.cart_preview'=>true, 'storefront_country.checkout_preview'=>true,
            'storefront_country.order_preview'=>true, 'storefront_country.payment_preview'=>true,
            'storefront_country.notification_preview'=>true, 'storefront_country.geoip_source'=>'off',
            'storefront_country.cloudflare_edges'=>[], 'app.locale'=>'en']);
        $this->withCredentials()->withCookie(config('session.cookie'),$this->app['session']->driver()->getId());
        foreach (['currency'=>'AED','currency_code'=>'AED','shipping_fee'=>'5.25','free_shipping_threshold'=>'1000'] as $key=>$val) {
            Setting::updateOrCreate(['key'=>$key],['group'=>'general','value'=>$val]);
        }
        foreach (['AE'=>'5.25','QA'=>'3.25','OM'=>'1.005'] as $code=>$fee) {
            Country::findOrFail($code)->forceFill(['is_active'=>true, 'shipping_fee'=>$fee,
                'free_shipping_threshold'=>'1000','free_shipping_cities'=>[], 'checkout_settings'=>[
                'cod_enabled'=>true, 'myfatoorah_enabled'=>true, 'myfatoorah_environment'=>'test',
                'twilio_to'=>self::RECIPIENT[$code], 'credentials'=>[
                    'test_api_key'=>'stage-fixture-'.strtolower($code).'-api-key',
                    'test_webhook_secret'=>'stage-fixture-'.strtolower($code).'-webhook-secret']]])->save();
        }
        $this->product=Product::create(['category_id'=>Category::active()->firstOrFail()->id,
            'name_ar'=>'Fixture dates','name_en'=>'Fixture dates','name_fr'=>'Fixture dates',
            'sku'=>'p10-fixture','slug'=>'p10-fixture','price'=>'11.20','stock'=>8,'has_variants'=>false,'is_active'=>true]);
        foreach (['QA'=>'17.33','OM'=>'3.129'] as $code=>$price) {
            $this->product->countryPrices()->attach($code,['price'=>$price]);
        }
        $this->withSession(['cart.items'=>[$this->product->id.':base'=>[
            'product_id'=>$this->product->id,'variant_id'=>null,'quantity'=>3]], 'locale'=>'en']);
    }

    private function marker(): array
    {
        $page=$this->get(route('cart.index'))->assertOk();
        return ['storefront_market'=>$page->viewData('marketCartQuote')['code'], 'cart_revision'=>$page->viewData('marketCartRevision')];
    }

    private function choose(string $code): void
    {
        $this->postJson(route('checkout.delivery.country'),$this->marker()+['country'=>$code,'confirm_change'=>'1'])->assertOk();
    }

    private function place(string $code, string $method='cod', array $delivery=[]): array
    {
        $this->choose($code);
        $review=$this->postJson(route('checkout.delivery.review'),$this->marker()+$delivery+[
            'delivery_country'=>$code, 'contact_country'=>'QA','phone'=>self::PHONE, 'city'=>'Fixture City',
            'address'=>self::ADDRESS,'latitude'=>self::COORDS[$code][0], 'longitude'=>self::COORDS[$code][1],
            'location_country'=>$code,'location_confirmed'=>1])->assertOk();
        $opt=$review->json('deliveryPaymentChoices')[$method];
        $intent=['storefront_market'=>$code,'cart_revision'=>$review->json('revision'),
            'idempotency_key'=>$opt['key'],'order_review'=>$opt['token'],'payment_method'=>$method];
        $created=$this->postJson(route('checkout.market.order'),$intent)->assertCreated();
        return [Order::sole(),$intent,$created->json('payment.id')];
    }

    public static function markets(): array
    {
        return [['AE','AED','38.85'],['QA','QAR','55.24'],['OM','OMR','10.392']];
    }

    private function ensureNoExternalDelivery(Order $order): void
    {
        Http::assertNothingSent(); Mail::assertNothingSent(); Notification::assertNothingSent();
        foreach ([SendAdminWhatsAppOrderNotification::class,SendAdminOrderNotification::class,SendMetaEvent::class] as $legacy) {
            Queue::assertNotPushed($legacy);
        }
        $this->assertDatabaseMissing('order_notification_deliveries',['order_id'=>$order->id]);
        $this->assertDatabaseMissing('meta_events',['order_id'=>$order->id]);
    }

    private function configureLegacyChannel(): void
    {
        NotificationChannel::where('code',NotificationChannel::TWILIO_WHATSAPP)->firstOrFail()->update([
            'is_active'=>true, 'settings'=>['account_sid'=>'AC'.str_repeat('a',32),'auth_token'=>str_repeat('b',32),
                'from'=>'+14155550109','to'=>'+971501234599','failed_content_sid'=>'HX'.str_repeat('f',32)]]);
    }

    private function setRecipient(string $country,?string $to): void
    {
        $market=Country::findOrFail($country); $settings=$market->checkout_settings;
        $settings['twilio_to']=$to;
        $market->forceFill(['checkout_settings'=>$settings])->save();
    }

    private function state(string $id,string $outcome): void
    {
        $this->postJson(route('checkout.market.payment.simulate',$id),['outcome'=>$outcome])->assertOk();
    }

    private function events(Order $order): array
    {
        return Notice::where('order_id',$order->id)->orderBy('id')->pluck('event_type')->all();
    }

    public function test_authoritative_payment_lifecycle_records_each_business_event_once_even_after_retry_or_country_switch(): void
    {
        [$order,$intent,$old]=$this->place('OM','myfatoorah');
        $this->postJson(route('checkout.market.order'),$intent)->assertOk();
        $this->getJson(route('checkout.market.payment.show',$old).'?status=paid')->assertStatus(409);
        $this->assertSame(['myfatoorah_pending_review'],$this->events($order));
        $this->choose('AE');
        $this->state($old,'failed'); $this->state($old,'failed');
        $retry=$this->postJson(route('checkout.market.payment.retry',$old))->assertCreated()->json('payment.id');
        $this->postJson(route('checkout.market.payment.retry',$old))->assertOk();
        $this->state($retry,'paid'); $this->state($retry,'paid');
        $this->state($old,'paid'); $this->state($old,'paid'); // evidence only, not a second sale
        $this->assertSame(['myfatoorah_pending_review','payment_failed','order_confirmed','payment_needs_review'],$this->events($order));
        $this->assertSame(['OM'],Notice::where('order_id',$order->id)->distinct()->pluck('country_code')->all());
        $this->assertSame(['OMR'],Notice::where('order_id',$order->id)->distinct()->pluck('currency')->all());
        $this->assertSame('paid',$order->fresh()->payment_status);
        $this->assertSame(1,Order::count()); $this->assertEquals(5,$this->product->fresh()->stock);
        $this->ensureNoExternalDelivery($order);
    }

    public function test_cancellation_is_distinct_from_failure_or_confirmation_and_not_repeated(): void
    {
        [$order,,$attempt]=$this->place('QA','myfatoorah');
        $this->state($attempt,'cancelled'); $this->state($attempt,'cancelled');
        $this->assertSame(['myfatoorah_pending_review','payment_cancelled'],$this->events($order));
        $this->assertNull($order->fresh()->paid_at);
        $this->ensureNoExternalDelivery($order);
    }

    public function test_flag_off_never_misroutes_staged_order_to_legacy_mail_twilio_or_meta(): void
    {
        config(['storefront_country.notification_preview'=>false]);
        $this->configureLegacyChannel();
        [$order]=$this->place('OM');
        Queue::assertNothingPushed();
        config(['meta.pixel_id'=>'1234567']);
        app(AdminOrderNotificationDispatcher::class)->dispatch($order);
        app(AdminOrderNotificationDispatcher::class)->dispatchPaymentFailed($order);
        app(MetaTracking::class)->checkout($order); app(MetaTracking::class)->purchase($order);
        (new SendAdminWhatsAppOrderNotification($order->id))->handle(app(TwilioWhatsAppService::class));
        (new SendAdminOrderNotification($order->id))->handle(app(AdminOrderNotifier::class));
        $this->assertSame(0,Notice::count());
        $this->ensureNoExternalDelivery($order);
    }

    public function test_historical_order_without_market_snapshot_keeps_its_original_uae_delivery(): void
    {
        $this->configureLegacyChannel();
        $o=Order::create(['number'=>'HIST-P10-TEST','public_token'=>str_repeat('1',64),'customer_name'=>'Legacy fixture',
            'phone'=>'+971501234577','city'=>'Dubai','address'=>'Historical fixture', 'locale'=>'en','status'=>'pending',
            'payment_method'=>'cod','payment_status'=>'pending','currency'=>'AED','subtotal'=>'100.00','total'=>'100.00']);
        $before=$o->fresh()->getRawOriginal();
        $this->assertNull($o->market_order_snapshot);
        Http::fake(['https://api.twilio.com/*'=>Http::response(['sid'=>'SM'.str_repeat('d',32),'status'=>'queued'],201)]);
        $job=new SendAdminWhatsAppOrderNotification($o->id);
        $job->handle(app(TwilioWhatsAppService::class)); $job->handle(app(TwilioWhatsAppService::class));
        Http::assertSentCount(1);
        Http::assertSent(fn ($r)=>$r['To']==='whatsapp:+971501234599' && str_contains($r['Body'],'100.00 AED'));
        $this->assertSame($before,$o->fresh()->getRawOriginal()); $this->assertSame(0,Notice::count());
    }

    #[DataProvider('markets')]
    public function test_order_uses_frozen_delivery_country_recipient_and_exact_quote_not_current_browser(string $code,string $currency,string $amount): void
    {
        [$order,$intent]=$this->place($code);
        $this->postJson(route('checkout.market.order'),$intent)->assertOk();
        $this->choose($code==='OM'?'AE':'OM');
        // Closing a market to new sales cannot invalidate its existing order's valid destination.
        if ($code!=='AE') { Country::whereKey($code)->update(['is_active'=>false]); }
        $n=Notice::sole();
        $this->assertSame([$order->id,$code,$currency,'order_confirmed','twilio_whatsapp'],[
            $n->order_id,$n->country_code,$n->currency,$n->event_type,$n->channel]);
        $this->assertSame(MarketWhatsAppPayload::recipientFingerprint($code,self::RECIPIENT[$code]),$n->recipient_fingerprint);
        $this->assertNotSame(self::RECIPIENT[$code],self::PHONE);
        $payload=MarketWhatsAppPayload::compose($order,'order_confirmed');
        $this->assertSame([$order->number,$code,$amount,$currency,self::PHONE,null],[
            $payload['order_number'],$payload['country'],$payload['amount'],$payload['currency'],$payload['customer_phone'],$payload['customer_name']]);
        $this->assertSame('Fixture City',$payload['city']); $this->assertStringContainsString(self::ADDRESS,$payload['address']);
        $this->assertSame($order->market_order_snapshot['delivery']['maps_url'],$payload['maps_url']);
        $this->assertStringContainsString('google.com/maps', $payload['maps_url']);
        Queue::assertPushedOn('market-notifications-preview',SimulateMarketAdminNotice::class);
        Queue::assertPushed(SimulateMarketAdminNotice::class,1);
        $job=Queue::pushed(SimulateMarketAdminNotice::class)->first();
        foreach ([self::ADDRESS,self::PHONE,self::RECIPIENT[$code],$order->public_token] as $pii) {
            $this->assertStringNotContainsString($pii,serialize($job));
            $this->assertStringNotContainsString($pii,json_encode($n->getRawOriginal(),JSON_THROW_ON_ERROR));
        }
        $this->app->call([$job,'handle']); $this->app->call([$job,'handle']);
        $done=$n->fresh();
        $this->assertSame(['simulated',1],[$done->status,$done->attempts]);
        $this->assertNotNull($done->accepted_at);
        $this->assertSame(1,Order::count()); $this->assertEquals(5,$this->product->fresh()->stock);
        $this->ensureNoExternalDelivery($order);
    }

    public static function invalidRoutes(): array
    {
        return [['QA',null],['QA',self::RECIPIENT['OM']],['OM','invalid'],['OM',self::RECIPIENT['AE']]];
    }

    public static function mapAddresses(): array
    {
        $pin = 'https://www.google.com/maps?q=25.204800,55.270800';

        return [
            'checkout address with a localized map line' => [self::ADDRESS."\r\nرابط الموقع: ".$pin, self::ADDRESS],
            'pin as the only address' => ['Position sur la carte: '.$pin, 'Fixture City'],
            'map link for different coordinates' => [self::ADDRESS."\nMap location: https://www.google.com/maps?q=25.000000,55.000000", null],
            'unrelated URL alongside the matching line' => [self::ADDRESS." https://example.test/\nMap location: ".$pin, null],
        ];
    }

    #[DataProvider('mapAddresses')]
    public function test_notice_separates_only_the_checkout_map_line_that_matches_the_saved_pin(string $address, ?string $expected): void
    {
        [$order]=$this->place('AE', delivery: ['address' => $address]);
        $notice=Notice::sole();
        $status=app(MarketNoticeDelivery::class)->process($notice->id);

        if ($expected === null) {
            $this->assertSame('blocked', $status);
            $this->assertSame('invalid_snapshot', $notice->fresh()->last_error_code);
            $this->assertSame(0, $notice->fresh()->attempts);
        } else {
            $this->assertSame('simulated', $status);
            $this->assertSame(1, $notice->fresh()->attempts);
            $payload=MarketWhatsAppPayload::compose($order, 'order_confirmed');
            $this->assertSame($expected, $payload['address']);
            $this->assertSame('https://www.google.com/maps/search/?api=1&query=25.204800%2C55.270800', $payload['maps_url']);
        }

        $this->assertSame(str_replace("\r\n", "\n", $address), $order->fresh()->address);
        $this->ensureNoExternalDelivery($order);
    }

    #[DataProvider('invalidRoutes')]
    public function test_invalid_recipient_never_defaults_to_uae_or_customer(string $code,?string $invalid): void
    {
        $this->configureLegacyChannel(); $this->setRecipient($code,$invalid);
        [$order]=$this->place($code);
        $row=Notice::sole();
        $this->assertSame($code,$row->country_code);
        $this->assertSame('blocked',app(MarketNoticeDelivery::class)->process($row->id));
        $this->assertNull($row->fresh()->accepted_at);
        $this->assertSame(0,$row->fresh()->attempts);
        $this->ensureNoExternalDelivery($order);
    }

    public function test_later_payment_event_cannot_be_redirected_by_a_changed_recipient(): void
    {
        [$o,,$id]=$this->place('QA','myfatoorah');
        $initial=Notice::sole(); $original=$initial->recipient_fingerprint;
        $this->assertNotNull($original);
        $this->setRecipient('QA','+97433123459');
        $this->choose('AE'); $this->state($id,'paid');
        $paid=Notice::where('order_id',$o->id)->where('event_type','order_confirmed')->sole();
        $this->assertSame('QA',$paid->country_code);
        $worker=app(MarketNoticeDelivery::class);
        $this->assertSame('blocked',$worker->process($paid->id));
        $this->assertSame('blocked',$worker->process($initial->id));
        $this->assertNull($paid->fresh()->accepted_at);
        $this->assertNotSame(MarketWhatsAppPayload::recipientFingerprint('QA','+97433123459'),$paid->fresh()->recipient_fingerprint);
        $this->assertSame('paid',$o->fresh()->payment_status); $this->ensureNoExternalDelivery($o);
    }

    public function test_late_worker_skips_obsolete_pending_and_failed_notices_but_confirms_paid_once(): void
    {
        [$o,,$id]=$this->place('QA','myfatoorah');
        $this->state($id,'failed');
        $next=$this->postJson(route('checkout.market.payment.retry',$id))->assertCreated()->json('payment.id');
        $this->state($next,'paid');
        $w=app(MarketNoticeDelivery::class);
        foreach (Notice::where('order_id',$o->id)->orderBy('id')->get() as $row) {
            $obsolete=$row->event_type!=='order_confirmed';
            $this->assertSame($obsolete?'suppressed':'simulated',$w->process($row->id));
            $this->assertSame($obsolete?0:1,$row->fresh()->attempts);
            $this->assertSame($obsolete?'event_obsolete':null,$row->fresh()->last_error_code);
        }
        $this->ensureNoExternalDelivery($o);
    }

    public function test_retryable_failure_obeys_backoff_and_uncertain_outcome_is_not_resent(): void
    {
        [$o]=$this->place('OM');
        $row=Notice::sole(); $retry=new MarketNoticeDelivery(new MarketWhatsAppOfflineSink('retryable'));
        $uncertain=new MarketNoticeDelivery(new MarketWhatsAppOfflineSink('uncertain'));
        $this->assertSame('retryable',$retry->process($row->id)); $this->assertSame(1,$row->fresh()->attempts);
        $this->assertSame('retryable',$retry->process($row->id)); $this->assertSame(1,$row->fresh()->attempts);
        $this->travel(31)->seconds();
        $this->assertSame('uncertain',$uncertain->process($row->id));
        $this->travel(1)->day();
        $this->assertSame('uncertain',app(MarketNoticeDelivery::class)->process($row->id));
        $this->assertSame(2,$row->fresh()->attempts); $this->assertNull($row->fresh()->accepted_at);
        $this->ensureNoExternalDelivery($o);
    }

    public function test_admin_preview_is_masked_guest_and_non_admin_cannot_see_it_and_production_refuses_to_process(): void
    {
        [$o]=$this->place('OM'); $n=Notice::sole();
        $url=route('admin.market-notifications.show',$o);
        $this->assertContains($this->getJson($url)->status(),[401,403,404]);
        $user=User::factory()->create(['is_admin'=>false]);
        $this->actingAs($user)->getJson($url)->assertForbidden();
        $admin=User::where('is_admin',true)->firstOrFail(); $this->actingAs($admin);
        $resp=$this->getJson($url)->assertOk();
        $view=$resp->json('noticePreview');
        $this->assertSame([$o->number,'OM','OMR','10.392',true],[
            $view['number'],$view['country'],$view['currency'],$view['amount'],$view['simulation']]);
        $this->assertSame('order_confirmed',$view['events'][0]['event']);
        $this->assertNotEmpty($view['recipient_masked']);
        $private=[self::PHONE,self::ADDRESS,self::RECIPIENT['OM'],$n->recipient_fingerprint,$o->public_token,'stage-fixture-om-api-key','google.com/maps'];
        foreach ($private as $x) $this->assertStringNotContainsString($x,$resp->getContent());
        foreach (['en'=>'ltr','fr'=>'ltr','ar'=>'rtl'] as $locale=>$dir) {
            $this->get(route('locale',$locale))->assertRedirect();
            $html=$this->get($url)->assertOk()->assertSee($o->number)->assertSee('lang="'.$locale.'"',false)
                ->assertSee('dir="'.$dir.'"',false)->assertSee(__('market-notification-preview.order_confirmed',[],$locale));
            foreach ($private as $x) $html->assertDontSee($x);
        }
        $this->app['env']='production';
        try {
            $this->getJson($url)->assertNotFound();
            $this->assertSame('disabled',app(MarketNoticeDelivery::class)->process($n->id));
        } finally { $this->app['env']='testing'; }
        $this->assertNull($n->fresh()->accepted_at); $this->assertSame(0,$n->fresh()->attempts);
        $this->ensureNoExternalDelivery($o);
    }
}
