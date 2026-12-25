<?php

namespace Tests\Feature;

use App\Jobs\SimulateMarketAdminNotice;
use App\Models\{Category,Country,MarketNotificationOutbox as Notice,NotificationChannel,Order,Product,Setting,User};
use App\Services\Notifications\StagingTwilioTransport;
use App\Services\Storefront\MarketNoticeDelivery;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Support\Facades\{DB,Http,Mail,Notification,Queue};
use Tests\TestCase;

/** Separate in-memory database: test real commit-before-HTTP boundaries without an enclosing test transaction. */
final class StagingTwilioTransportTest extends TestCase
{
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
        $this->assertSame('sqlite', DB::connection()->getDriverName());
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
        $this->artisan('migrate', ['--force'=>true])->assertSuccessful();
        $this->seed(DatabaseSeeder::class);
        config(['app.multi_country'=>true, 'storefront_country.catalog_preview'=>true,
            'storefront_country.cart_preview'=>true, 'storefront_country.checkout_preview'=>true,
            'storefront_country.order_preview'=>true, 'storefront_country.payment_preview'=>true,
            'storefront_country.notification_preview'=>true, 'storefront_country.geoip_source'=>'off',
            'storefront_country.cloudflare_edges'=>[], 'app.locale'=>'en']);
        config(['market_twilio.enabled'=>true,'market_twilio.schema'=>'market_notice_v1','market_twilio.template'=>'HX'.str_repeat('2',32),
            'market_twilio.recipients.OM'=>self::RECIPIENT['OM']]);
        NotificationChannel::updateOrCreate(['code'=>NotificationChannel::TWILIO_WHATSAPP],['is_active'=>true,
            'settings'=>['account_sid'=>'AC'.str_repeat('1',32),'auth_token'=>str_repeat('a',32),'from'=>'+15555550100','to'=>self::RECIPIENT['AE']]]);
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

    private function place(string $code, string $method='cod'): array
    {
        $this->choose($code);
        $review=$this->postJson(route('checkout.delivery.review'),$this->marker()+[
            'delivery_country'=>$code, 'contact_country'=>'QA','phone'=>self::PHONE, 'city'=>'Fixture City',
            'address'=>self::ADDRESS,'latitude'=>self::COORDS[$code][0], 'longitude'=>self::COORDS[$code][1],
            'location_country'=>$code,'location_confirmed'=>1])->assertOk();
        $opt=$review->json('deliveryPaymentChoices')[$method];
        $intent=['storefront_market'=>$code,'cart_revision'=>$review->json('revision'),
            'idempotency_key'=>$opt['key'],'order_review'=>$opt['token'],'payment_method'=>$method];
        $created=$this->postJson(route('checkout.market.order'),$intent)->assertCreated();
        return [Order::sole(),$intent,$created->json('payment.id')];
    }

    private function work(Notice $row): void
    {
        (new SimulateMarketAdminNotice($row->id))->handle(app(MarketNoticeDelivery::class));
    }

    public function test_order_worker_and_authenticated_status_lookup_never_resend(): void
    {
        $this->place('OM');
        $row=Notice::sole();
        Queue::assertPushed(SimulateMarketAdminNotice::class,fn($j)=>$j->outboxId===$row->id);
        $this->assertSame(StagingTwilioTransport::MODE,$row->transport);
        $account='AC'.str_repeat('1',32); $sid='MM'.str_repeat('3',32); $requests=[];
        Http::fake(function ($r) use (&$requests,$account,$sid,$row) {
            $requests[]=[$r->method(),$r->url()];
            $this->assertSame(0,DB::transactionLevel());
            $this->assertTrue($r->hasHeader('Authorization','Basic '.base64_encode($account.':'.str_repeat('a',32))));
            $base='https://api.twilio.com/2010-04-01/Accounts/'.$account.'/Messages';
            if ($r->method()==='POST') {
                $this->assertSame('processing',$row->fresh()->status);
                $this->assertSame($base.'.json',$r->url());
                $this->assertSame('whatsapp:'.self::RECIPIENT['OM'],$r['To']);
                $this->assertSame('HX'.str_repeat('2',32),$r['ContentSid']);
                $variables=json_decode($r['ContentVariables'],true,512,JSON_THROW_ON_ERROR);
                $this->assertCount(10,$variables);
                $this->assertSame('10.392 OMR',$variables[5]);
                $this->assertSame(self::PHONE,$variables[7]);
                $this->assertFalse(isset($r->data()['Body']));
            } else {$this->assertSame($base.'/'.$sid.'.json',$r->url());}
            return Http::response(['sid'=>$sid,'account_sid'=>$account,'from'=>'whatsapp:+15555550100',
                'to'=>'whatsapp:'.self::RECIPIENT['OM'],'status'=>$r->method()==='POST'?'queued':'delivered'],$r->method()==='POST'?201:200);
        });
        $this->work($row); $this->work($row);
        $this->assertSame('accepted',$row->fresh()->status);
        $this->assertSame($sid,$row->fresh()->provider_sid);
        $this->artisan('market-notices:reconcile',['id'=>$row->id])->expectsOutput('delivered')->assertSuccessful();
        $this->artisan('market-notices:reconcile',['id'=>$row->id])->expectsOutput('delivered')->assertSuccessful();
        $this->assertSame(['POST','GET'],array_column($requests,0));
    }

    public function test_missing_consent_or_invalid_template_is_blocked_not_global_or_offline(): void
    {
        config(['market_twilio.schema'=>'legacy_confirmation_9']);
        $this->place('OM');$row=Notice::sole();$this->work($row);
        $this->assertSame('blocked',$row->fresh()->status);Http::assertNothingSent();
    }

    public function test_existing_templates_keep_country_routing_precision_and_slot_order(): void
    {
        config(['market_twilio.schema'=>'store_order_templates_v1','market_twilio.failure_template'=>'HX'.str_repeat('4',32)]);
        [$order, , $attempt] = $this->place('OM', 'myfatoorah');
        $initial = Notice::sole();
        $this->postJson(route('checkout.market.payment.simulate', $attempt), ['outcome'=>'failed'])->assertOk();
        $failure = Notice::where('event_type','payment_failed')->sole();
        $sent = [];
        Http::fake(function ($request) use ($order, &$sent) {
            $variables = json_decode($request['ContentVariables'], true, 512, JSON_THROW_ON_ERROR);
            $this->assertSame('whatsapp:'.self::RECIPIENT['OM'], $request['To']);
            $this->assertSame($order->number, $variables[1]);
            $sent[] = [$request['ContentSid'], $variables];

            return Http::response(['sid'=>'SM'.str_repeat((string) count($sent),32),'account_sid'=>'AC'.str_repeat('1',32),
                'from'=>'whatsapp:+15555550100','to'=>$request['To'],'status'=>'queued'],201);
        });
        $this->work($initial);
        $this->work($failure);
        $this->work($failure);
        $this->assertCount(2, $sent);
        $this->assertSame('HX'.str_repeat('2', 32), $sent[0][0]);
        $this->assertSame('HX'.str_repeat('4', 32), $sent[1][0]);
        $this->assertCount(9, $sent[0][1]);
        $this->assertCount(8, $sent[1][1]);
        $this->assertStringContainsString('MyFatoorah', $sent[0][1][2]);
        $this->assertSame('10.392 OMR', $sent[0][1][3]);
        $this->assertSame('10.392 OMR', $sent[1][1][2]);
        $this->assertSame(self::PHONE, $sent[0][1][5]);
        $this->assertSame(self::PHONE, $sent[1][1][4]);
        $this->assertSame($order->market_order_snapshot['delivery']['maps_url'], $sent[1][1][6]);
        $this->assertSame('3 × Fixture dates', $sent[0][1][8]);
        $this->assertSame(route('admin.orders.show', $order), $sent[1][1][8]);
    }

    public function test_countries_without_consent_keep_simulating_when_a_different_country_is_enabled(): void
    {
        $this->place('QA');
        $row=Notice::sole();
        $this->assertNull($row->transport);
        $this->work($row);
        $this->assertSame('simulated',$row->fresh()->status);
        Http::assertNothingSent();
    }

    public function test_wrong_approved_recipient_does_not_send(): void
    {
        config(['market_twilio.recipients.OM'=>self::RECIPIENT['AE']]);
        $this->place('OM');$row=Notice::sole();$this->work($row);
        $this->assertSame('blocked',$row->fresh()->status);
        $this->assertSame('recipient_missing', $row->fresh()->last_error_code);
        Http::assertNothingSent();
    }

    public function test_worker_uses_the_approved_recipient_even_when_the_stored_number_is_different(): void
    {
        $country = Country::findOrFail('OM');
        $country->forceFill(['checkout_settings' => array_replace($country->checkout_settings, ['twilio_to' => '+96892123454'])])->save();
        $this->place('OM');
        $row = Notice::sole();
        $to = 'whatsapp:'.self::RECIPIENT['OM'];
        Http::fake(function ($request) use ($to) {
            $this->assertSame($to, $request['To']);

            return Http::response([
                'sid' => 'MM'.str_repeat('3', 32), 'account_sid' => 'AC'.str_repeat('1', 32),
                'from' => 'whatsapp:+15555550100', 'to' => $to, 'status' => 'queued',
            ], 201);
        });

        $this->work($row);
        $this->assertSame('accepted', $row->fresh()->status);
        Http::assertSentCount(1);
    }

    public function test_changed_approval_does_not_reroute_a_queued_notification(): void
    {
        $this->place('OM');
        $row = Notice::sole();
        $this->approveRecipientInAdmin('OM', '+96892123454');

        $this->work($row);
        $this->assertSame('blocked', $row->fresh()->status);
        $this->assertSame('recipient_changed', $row->fresh()->last_error_code);
        Http::assertNothingSent();
    }

    public function test_worker_uses_the_new_admin_recipient_without_an_environment_number(): void
    {
        config(['market_twilio.recipients.OM' => null]);
        $replacement = '+96892123454';
        $this->approveRecipientInAdmin('OM', $replacement);
        $this->get(route('admin.countries.edit', 'OM'))->assertOk()->assertSee($replacement);
        $this->place('OM');
        $row = Notice::sole();
        $this->assertSame(StagingTwilioTransport::MODE, $row->transport);
        Http::fake(function ($request) use ($replacement) {
            $this->assertSame('whatsapp:'.$replacement, $request['To']);

            return Http::response([
                'sid' => 'MM'.str_repeat('3', 32), 'account_sid' => 'AC'.str_repeat('1', 32),
                'from' => 'whatsapp:+15555550100', 'to' => $request['To'], 'status' => 'queued',
            ], 201);
        });

        $this->work($row);
        $this->assertSame('accepted', $row->fresh()->status);
        Http::assertSentCount(1);
    }

    private function approveRecipientInAdmin(string $code, string $number): void
    {
        $this->actingAs(User::where('is_admin', true)->firstOrFail())
            ->put(route('admin.countries.update', $code), [
                'is_active' => '1', 'shipping_fee' => '1.005', 'free_shipping_threshold' => '1000',
                'cod_enabled' => '1', 'myfatoorah_enabled' => '1', 'myfatoorah_environment' => 'test',
                'twilio_approved_to' => $number, 'twilio_recipient_consent' => '1',
            ])->assertRedirect(route('admin.countries.edit', $code))->assertSessionHasNoErrors();
    }

    public function test_activating_does_not_send_already_queued_simulations(): void
    {
        config(['market_twilio.enabled'=>false]); $this->place('OM');$row=Notice::sole();
        config(['market_twilio.enabled'=>true]); $this->work($row);
        $this->assertNull($row->transport);$this->assertSame('simulated',$row->fresh()->status);
        Http::assertNothingSent();
    }

    public function test_no_post_from_outer_transaction_or_without_explicit_staging_mode(): void
    {
        $this->place('OM'); $row=Notice::sole();
        DB::transaction(function () use ($row) {
            $this->assertSame('deferred',app(MarketNoticeDelivery::class)->process($row->id));
            $this->assertSame('pending',$row->fresh()->status);
        });
        config(['market_twilio.enabled'=>false]); $this->work($row);
        $this->assertSame('pending',$row->fresh()->status);
        config(['market_twilio.enabled'=>true]); $env=app()->environment();
        try {app()->detectEnvironment(fn()=>'production'); $this->assertFalse(StagingTwilioTransport::selected());$this->work($row);}
        finally {app()->detectEnvironment(fn()=>$env);}
        $this->assertSame('pending',$row->fresh()->status); Http::assertNothingSent();
    }

    public function test_rejection_can_retry_but_unmatched_provider_receipt_cannot_mark_delivered(): void
    {
        $this->place('OM'); $row=Notice::sole(); $sid='SM'.str_repeat('7',32);
        $ok=['sid'=>$sid,'account_sid'=>'AC'.str_repeat('1',32),'from'=>'whatsapp:+15555550100','to'=>'whatsapp:'.self::RECIPIENT['OM']];
        Http::fakeSequence()->push(['code'=>20429],429)->push($ok+['status'=>'queued'],201)
            ->push(array_replace($ok,['to'=>'whatsapp:'.self::RECIPIENT['AE'],'status'=>'delivered']),200)
            ->push($ok+['status'=>'undelivered'],200);
        $this->work($row); $this->assertSame('retryable',$row->fresh()->status);
        $this->work($row); Http::assertSentCount(1);
        $this->travel(31)->seconds(); $this->work($row);
        $this->assertSame('accepted',$row->fresh()->status);
        $this->artisan('market-notices:reconcile',['id'=>$row->id])->expectsOutput('unverified')->assertFailed();
        $this->assertSame('accepted',$row->fresh()->status);
        $this->artisan('market-notices:reconcile',['id'=>$row->id])->expectsOutput('not_delivered')->assertSuccessful();
        $this->work($row); Http::assertSentCount(4);
    }

    public function test_hosted_settlement_and_whatsapp_use_independent_gates_and_one_regional_recipient(): void
    {
        config(['market_hosted.enabled'=>true,'market_hosted.origin'=>'https://staging.example.test',
            'market_hosted.accounts.OM'=>['api_key'=>'synthetic-provider-access-for-oman','webhook_secret'=>'synthetic-signature-secret-for-oman']]);
        $invoice='888123';$payment='07012345678900000211';$recipient='whatsapp:'.self::RECIPIENT['OM'];
        $reference=null;$submits=0;
        Http::fake(function ($r) use ($invoice,$payment,$recipient,&$reference,&$submits) {
            if ($r->url()==='https://apitest.myfatoorah.com/v3/payments' && $r->method()==='POST') {
                return Http::response(['IsSuccess'=>true,'Data'=>['InvoiceId'=>$invoice,'PaymentId'=>null,
                    'PaymentCompleted'=>false,'PaymentURL'=>'https://demo.myfatoorah.com/pay/123']],201);
            }
            if ($r->url()==='https://apitest.myfatoorah.com/v3/payments/'.$payment && $r->method()==='GET') {
                return Http::response(['IsSuccess'=>true,'Data'=>[
                    'Invoice'=>['Id'=>$invoice,'ExternalIdentifier'=>$reference,'Status'=>'PAID'],
                    'Transaction'=>['PaymentId'=>$payment,'Status'=>'SUCCESS'],
                    'Amount'=>['BaseCurrency'=>'OMR','ValueInBaseCurrency'=>'10.392','PayCurrency'=>'OMR','ValueInPayCurrency'=>'10.392']
                ]],200);
            }
            if ($r->url()==='https://api.twilio.com/2010-04-01/Accounts/AC'.str_repeat('1',32).'/Messages.json' && $r->method()==='POST') {
                $submits++;
                $v=json_decode($r['ContentVariables'],true,512,JSON_THROW_ON_ERROR);
                if ($r['To']!==$recipient || $v[1]!=='OM' || $v[4]!=='Paid' || $v[5]!=='10.392 OMR') {throw new \LogicException('Unexpected regional routing or total.');}
                return Http::response(['sid'=>'SM'.str_repeat('4',32),'account_sid'=>'AC'.str_repeat('1',32),
                    'from'=>'whatsapp:+15555550100','to'=>$recipient,'status'=>'queued'],201);
            }
            throw new \LogicException('Unexpected endpoint in synthetic integration.');
        });
        [$order]=$this->place('OM','myfatoorah');$reference=$order->number;
        $this->assertSame(0,$submits);
        $gateway=app(\App\Services\Payments\HostedMarketGateway::class);
        $gateway->signal('OM',$invoice,$payment,$reference);
        $gateway->signal('OM',$invoice,$payment,$reference);
        $this->assertSame('paid',$order->fresh()->payment_status);
        $this->assertSame(5,(int)$this->product->fresh()->stock);
        $this->assertSame(1,Notice::where('event_type','order_confirmed')->count());
        $this->assertFalse(\App\Services\Notifications\LegacyNotificationBoundary::allows($order->fresh()));
        $this->work(Notice::where('event_type','myfatoorah_pending_review')->sole());
        $confirmed=Notice::where('event_type','order_confirmed')->sole();
        $this->work($confirmed);$this->work($confirmed);
        $this->assertSame('suppressed',Notice::where('event_type','myfatoorah_pending_review')->sole()->status);
        $this->assertSame('accepted',$confirmed->fresh()->status);
        $this->assertSame(1,$submits);
        Queue::assertNotPushed(\App\Jobs\SendAdminWhatsAppOrderNotification::class);
        $this->assertDatabaseMissing('order_notification_deliveries',['order_id'=>$order->id]);
    }

    public function test_closed_stock_reservation_never_emits_a_stale_pending_whatsapp(): void
    {
        [$order,,$id]=$this->place('OM','myfatoorah');
        $pending=Notice::where('event_type','myfatoorah_pending_review')->sole();
        $this->postJson(route('checkout.market.payment.simulate',$id),['outcome'=>'failed'])->assertOk();
        $this->artisan('market-stock:close',['order'=>$order->id,'reason'=>'cancelled','--apply'=>true])->assertSuccessful();
        $this->assertSame('cancelled',$order->fresh()->status);
        $this->work($pending);
        $this->assertSame('suppressed',$pending->fresh()->status);
        $this->assertSame(0,(int)$pending->fresh()->attempts);
        $this->assertSame(8,(int)$this->product->fresh()->stock);
        $this->assertSame('pending',Notice::where('event_type','payment_failed')->sole()->status);
        Http::assertNothingSent();
    }

    public function test_ambiguous_submission_never_repeats_and_cannot_be_labeled_delivered(): void
    {
        $this->place('OM'); $row=Notice::sole();
        Http::fake(['*'=>Http::response(['status'=>'queued'],201)]);
        $this->work($row);$this->work($row);
        $this->assertSame('uncertain',$row->fresh()->status);$this->assertNull($row->fresh()->provider_sid);
        $this->artisan('market-notices:reconcile',['id'=>$row->id])->expectsOutput('uncertain')->assertFailed();
        Http::assertSentCount(1);
    }
}
