<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Country;
use App\Models\MarketPaymentAttempt;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\Setting;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class MarketPaymentFlowTest extends TestCase
{
    use RefreshDatabase;

    private Product $product;
    private array $raw;
    private const ADDRESS='Synthetic delivery street 91';
    private const CITY='Test Town';

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests(); Mail::fake(); Queue::fake(); Notification::fake();
        $this->seed(DatabaseSeeder::class);
        config(['app.multi_country'=>true,'storefront_country.catalog_preview'=>true,'storefront_country.cart_preview'=>true,
            'storefront_country.checkout_preview'=>true,'storefront_country.order_preview'=>true,
            'storefront_country.payment_preview'=>true,'storefront_country.geoip_source'=>'off',
            'storefront_country.cloudflare_edges'=>[],'app.locale'=>'en']);
        $this->withCredentials()->withCookie(config('session.cookie'),$this->app['session']->driver()->getId());
        foreach (['currency'=>'AED','currency_code'=>'AED','shipping_fee'=>'5.25','free_shipping_threshold'=>'1000',
            'free_shipping_cities'=>'Dubai'] as $k=>$v) {
            Setting::updateOrCreate(['key'=>$k],['group'=>'general','value'=>$v]);
        }
        foreach ([['AE','5.25'],['QA','3.25'],['OM','1.005']] as [$c,$fee]) {
            Country::findOrFail($c)->forceFill(['is_active'=>true,'shipping_fee'=>$fee,'free_shipping_threshold'=>'1000',
                'free_shipping_cities'=>[],'checkout_settings'=>['cod_enabled'=>true,'myfatoorah_enabled'=>true,
                'myfatoorah_environment'=>'test','tabby_enabled'=>true,'tamara_enabled'=>true,
                'credentials'=>['test_api_key'=>'stage-fixture-'.strtolower($c).'-api-key','test_webhook_secret'=>'stage-fixture-'.strtolower($c).'-webhook-secret']]])->save();
        }
        $this->product=Product::create(['category_id'=>Category::active()->firstOrFail()->id,
            'name_ar'=>'Fixture box','name_fr'=>'Fixture box','name_en'=>'Fixture box',
            'sku'=>'p9-fixture','slug'=>'p9-fixture','price'=>'11.20','stock'=>8,'has_variants'=>false,'is_active'=>true]);
        foreach ([['QA','17.33'],['OM','3.129']] as [$code,$p]) {
            $this->product->countryPrices()->attach($code,['price'=>$p,'promo_price'=>null]);
        }
        $this->raw=[$this->product->id.':base'=>['product_id'=>$this->product->id,'variant_id'=>null,'quantity'=>3]];
        $this->withSession(['cart.items'=>$this->raw,'locale'=>'en']);
    }

    private function marker(): array
    {
        $page=$this->get(route('cart.index'))->assertOk();
        return ['storefront_market'=>$page->viewData('marketCartQuote')['code'],
            'cart_revision'=>$page->viewData('marketCartRevision')];
    }

    private function choose(string $code): void
    {
        $this->postJson(route('checkout.delivery.country'),$this->marker()+['country'=>$code,'confirm_change'=>'1'])->assertOk();
    }

    private function review(string $code, string $method='myfatoorah'): TestResponse
    {
        return $this->postJson(route('checkout.delivery.review'),$this->marker()+['delivery_country'=>$code,
            'contact_country'=>'QA','phone'=>'+97455123456','city'=>self::CITY,'address'=>self::ADDRESS,
        ]);
    }

    private function intent(TestResponse $review,string $method='myfatoorah'): array
    {
        $review->assertOk();
        $choice=$review->json('deliveryPaymentChoices')[$method];
        $this->assertTrue(Str::isUuid($choice['key'])); $this->assertNotEmpty($choice['token']);
        return ['storefront_market'=>$review->json('country'),'cart_revision'=>$review->json('revision'),
            'idempotency_key'=>$choice['key'],'order_review'=>$choice['token'],
            'payment_method'=>$method];
    }

    private function place(array $body): TestResponse
    {
        return $this->postJson(route('checkout.market.order'),$body);
    }

    public function test_unsettled_attempt_is_not_released_on_failure_and_late_money_is_manually_reviewed(): void
    {
        [,,$o,$a]=$this->online('OM'); $id=$a->public_id;
        $close=fn($reason)=>$this->artisan('market-stock:close',['order'=>$o->id,'reason'=>$reason,'--apply'=>true]);
        $close('cancelled')->assertFailed(); // Waiting for initial confirmation.
        $this->simulate($id,'failed')->assertOk();
        $this->assertSame(5,(int)$this->product->fresh()->stock); // A failed attempt alone has not restocked.
        $close('expired')->assertFailed();
        $this->travel(25)->hours();
        $close('expired')->expectsOutput('released')->assertSuccessful();
        $stock=(int)$this->product->fresh()->stock;
        $this->assertGreaterThan(5,$stock);
        $this->retry($id)->assertStatus(409);
        $this->simulate($id,'paid')->assertOk();
        $this->assertTrue((bool)$a->fresh()->reconciliation_required);
        $this->assertSame('cancelled',$o->fresh()->status);
        $this->assertSame('pending',$o->fresh()->payment_status);
        $close('expired')->expectsOutput('already_released')->assertSuccessful();
        $this->assertSame($stock,(int)$this->product->fresh()->stock);
        $this->noExternalEffects();
    }

    private function noExternalEffects(): void
    {
        Http::assertNothingSent(); Notification::assertNothingSent(); Mail::assertNothingSent(); Queue::assertNothingPushed();
    }

    private function originalStockConsumedOnlyOnce(): void
    {
        $this->assertSame(1,Order::count()); $this->assertSame(1,OrderItem::count());
        $this->assertEquals(5,$this->product->fresh()->stock);
        $this->noExternalEffects();
    }

    public static function markets(): array
    {
        return ['Emirates'=>['AE','AED','ARE','38.85'],'Qatar'=>['QA','QAR','QAT','55.24'],
            'Oman'=>['OM','OMR','OMN','10.392']];
    }

    private function online(string $market): array
    {
        $this->choose($market); $review=$this->review($market);
        $body=$this->intent($review);
        $res=$this->place($body)->assertCreated();
        return [$body,$res->json('payment'),Order::sole(),MarketPaymentAttempt::sole()];
    }

    private function show(string $id, string $query=''): TestResponse
    {
        return $this->getJson(route('checkout.market.payment.show',$id).$query);
    }

    private function simulate(string $id,string $outcome): TestResponse
    {
        return $this->postJson(route('checkout.market.payment.simulate',$id),['outcome'=>$outcome]);
    }

    private function retry(string $id): TestResponse
    {
        return $this->postJson(route('checkout.market.payment.retry',$id),[]);
    }

    public function test_checkout_outcomes_use_the_store_layout_without_revealing_private_order_data(): void
    {
        [, , $order, $attempt] = $this->online('OM');
        $this->product->update(['name_en' => 'Renamed catalog item']);
        $path = route('checkout.market.payment.show', $attempt->public_id);

        $this->get($path)->assertOk()->assertSee('data-market-payment-gateway', false)
            ->assertDontSee('data-market-order-receipt', false);
        $this->simulate($attempt->public_id, 'failed')->assertOk();
        $this->get($path)->assertOk()->assertHeader('Referrer-Policy', 'no-referrer')
            ->assertSee('class="store-header"', false)->assertSee('class="store-footer"', false)
            ->assertSee('class="success-card"', false)->assertSee(__('store.payment_not_completed_title'))
            ->assertSee('10.392 OMR')->assertSee('data-payment-retry', false)
            ->assertDontSee('data-meta-pixel', false)->assertDontSee(self::ADDRESS)->assertDontSee('+97455123456');
        $this->get($path.'?unexpected=1')->assertConflict()->assertSee('class="success-card"', false)
            ->assertSee('data-market-payment-conflict', false)->assertDontSee($order->number);

        $retry = $this->retry($attempt->public_id)->assertSuccessful()->json('payment.id');
        $this->post(route('checkout.market.payment.simulate', $retry), ['outcome' => 'paid'])->assertOk()
            ->assertHeader('X-Robots-Tag', 'noindex, nofollow')
            ->assertSee('class="store-header"', false)->assertSee('class="store-footer"', false)
            ->assertSee('data-market-order-receipt', false)->assertSee(__('store.order_success'))
            ->assertSee($order->number)->assertSee('Fixture box')->assertSee('10.392 OMR')
            ->assertDontSee('Renamed catalog item')->assertDontSee(self::ADDRESS)->assertDontSee($order->public_token);
        $this->originalStockConsumedOnlyOnce();
    }

    #[DataProvider('markets')]
    public function test_regional_invoice_charge_and_exact_server_verified_settlement(string $market,string $currency,string $region,string $amount): void
    {
        $this->choose($market);
        $review=$this->review($market)->assertOk();
        $options=$review->json('deliveryPaymentChoices');
        $this->assertArrayHasKey('cod',$options);$this->assertArrayHasKey('myfatoorah',$options);
        $this->assertArrayNotHasKey('tabby',$options);$this->assertArrayNotHasKey('tamara',$options);
        $this->assertSame($options['cod']['key'],$options['myfatoorah']['key']); // One checkout, regardless of tender.
        $this->assertNotSame($options['cod']['token'],$options['myfatoorah']['token']);
        $body=$this->intent($review);
        $this->place(['payment_method'=>'cod']+$body)->assertStatus(409);
        $this->assertSame(0,Order::count());$this->assertEquals(8,$this->product->fresh()->stock);
        $res=$this->place($body)->assertCreated();
        $pay=$res->json('payment'); $id=$pay['id'];
        $this->place($this->intent($review,'cod'))->assertStatus(409); // Valid sibling must not place a second order.
        $order=Order::sole();$attempt=MarketPaymentAttempt::sole();
        $this->assertSame([$id,$market,$currency,$amount,'myfatoorah',$order->number],[
            $attempt->public_id,$pay['country'],$pay['currency'],$pay['amount'],$pay['method'],$pay['order_number']]);
        $this->assertSame([$order->id,$market,$currency,$region,$amount],[
            $attempt->order_id,$attempt->country_code,$attempt->currency,$attempt->region,(string)$attempt->amount]);
        $this->assertSame(['myfatoorah',$market,$currency,$amount,'pending'],[$order->payment_method,
            $order->delivery_country_code,$order->currency,$order->total,$order->payment_status]);
        $this->assertNotEmpty($attempt->account_id);$this->assertNotEmpty($attempt->provider_reference);
        foreach (['stage-fixture-'.strtolower($market).'-api-key','stage-fixture-'.strtolower($market).'-webhook-secret',self::ADDRESS,$order->phone] as $secret) {
            $this->assertStringNotContainsString($secret,$res->getContent());
        }
        $this->show($id)->assertOk();
        $this->show($id,'?status=paid&amount=0&currency=USD');
        $this->assertSame('pending',$order->fresh()->payment_status); $this->assertNull($order->fresh()->paid_at);
        $this->simulate($id,'paid')->assertSuccessful();
        $paid=$order->fresh();
        $this->assertSame('paid',$paid->payment_status);$this->assertNotNull($paid->paid_at);
        $this->assertSame('paid',$attempt->fresh()->status);
        $this->simulate($id,'paid');
        $this->assertSame($paid->getRawOriginal('paid_at'),$order->fresh()->getRawOriginal('paid_at'));
        $this->assertSame(1,MarketPaymentAttempt::count());
        $this->originalStockConsumedOnlyOnce();
    }

    public function test_failed_retry_and_delayed_evidence_on_old_attempt_do_not_double_settle_or_decrement_inventory(): void
    {
        [$body,$pay,$order,$old]=$this->online('OM'); $id=$pay['id'];
        $this->simulate($id,'failed')->assertSuccessful();
        $this->assertSame('failed',$old->fresh()->status);$this->assertNull($order->fresh()->paid_at);
        $this->retry($id)->assertSuccessful();
        $current=MarketPaymentAttempt::where('id','<>',$old->id)->sole();
        $this->assertNotSame($old->provider_reference,$current->provider_reference);
        $this->assertSame([$old->order_id,$old->currency,(string)$old->amount,$old->account_id],
            [$current->order_id,$current->currency,(string)$current->amount,$current->account_id]);
        $this->retry($id)->assertSuccessful();
        $this->assertSame(2,MarketPaymentAttempt::count());
        $this->simulate($id,'paid')->assertOk();
        $this->assertTrue((bool)$old->fresh()->reconciliation_required);
        $this->assertNull($order->fresh()->paid_at);$this->assertNotSame('paid',$current->fresh()->status);
        $this->simulate($current->public_id,'paid')->assertSuccessful();
        // Both attempts now report collected funds: preserve evidence, never choose a winner automatically.
        $this->assertTrue((bool)$current->fresh()->reconciliation_required);
        $this->assertSame('needs_review',$current->fresh()->status);
        $this->assertNull($order->fresh()->paid_at);
        $this->assertNotSame('confirmed',$order->fresh()->status);
        $this->assertSame(2,MarketPaymentAttempt::count()); $this->originalStockConsumedOnlyOnce();
    }

    public function test_cancel_retry_preserves_original_market_despite_country_switch_and_replay_creates_no_new_charge(): void
    {
        [$body,$pay,$order,$old]=$this->online('QA'); $id=$pay['id'];
        $again=$this->place($body);
        $again->assertOk()->assertJsonPath('payment.id',$id);
        $this->assertSame(1,MarketPaymentAttempt::count());$this->assertSame(1,Order::count());
        $this->choose('OM');
        $this->simulate($id,'cancelled')->assertSuccessful();
        $this->assertNull($order->fresh()->paid_at);
        $this->retry($id)->assertSuccessful();
        $current=MarketPaymentAttempt::where('id','<>',$old->id)->sole();
        $this->assertSame(['QA','QAR','QAT','55.24'],[$current->country_code,$current->currency,$current->region,(string)$current->amount]);
        $this->simulate($current->public_id,'paid')->assertSuccessful();
        $settled=$order->fresh()->getRawOriginal('paid_at');
        $this->simulate($id,'paid')->assertOk();
        $this->assertTrue((bool)$old->fresh()->reconciliation_required);
        $this->show($current->public_id)->assertOk()->assertJsonPath('payment.status','paid')
            ->assertJsonPath('payment.needs_review',true)->assertJsonPath('payment.can_retry',false);
        $this->assertSame($settled,$order->fresh()->getRawOriginal('paid_at'));
        $this->assertSame(['QA','QAR','55.24','paid'],[$order->fresh()->delivery_country_code,
            $order->fresh()->currency,$order->fresh()->total,$order->fresh()->payment_status]);
        $this->originalStockConsumedOnlyOnce();
    }

    public function test_owner_only_private_attempt_and_untrusted_callback_cannot_authorize_payment(): void
    {
        [$body,$pay,$order,$attempt]=$this->online('QA'); $id=$pay['id'];
        $unknown=$this->getJson(route('payments.myfatoorah.callback',$order->public_token).'?paymentId=unknown');
        $this->assertContains($unknown->getStatusCode(),[403,404,409]);
        $this->assertNull($order->fresh()->paid_at);
        $this->app['session']->driver()->flush();
        $this->withCookie(config('session.cookie'),Str::random(40));
        foreach ([$this->show($id),$this->simulate($id,'paid'),$this->retry($id)] as $r) {
            $this->assertContains($r->getStatusCode(),[403,404,409]);$this->assertStringNotContainsString($order->number,$r->getContent());
        }
        $this->assertSame('pending',$order->fresh()->payment_status);
        $this->assertSame('pending',$attempt->fresh()->status); $this->originalStockConsumedOnlyOnce();
    }

    public function test_private_webhook_is_a_signal_only_and_duplicate_local_events_are_harmless(): void
    {
        [, $pay,$order,$a]=$this->online('QA');
        $event=['Event'=>['Code'=>1,'Name'=>'PAYMENT_STATUS_CHANGED','CountryIsoCode'=>'QAT'],
            'Data'=>['Invoice'=>['Id'=>$a->provider_reference,'Status'=>'PAID','ExternalIdentifier'=>$order->number],
                'Transaction'=>['Status'=>'SUCCESS','PaymentId'=>$a->provider_payment_id]]];
        // Known synthetic fixture merchant. A valid signal prompts inquiry, never proves a charge.
        $message='Invoice.Id='.$a->provider_reference.',Invoice.Status=PAID,Transaction.Status=SUCCESS,Transaction.PaymentId='
            .$a->provider_payment_id.',Invoice.ExternalIdentifier='.$order->number;
        $testHeader=['myfatoorah-signature'=>base64_encode(hash_hmac('sha256',$message,'stage-fixture-qa-webhook-secret',true))];
        $url=route('checkout.market.payment.webhook',$pay['id']);
        $this->postJson($url,$event)->assertStatus(409); // Ordinary unsigned browser signal.
        $this->postJson($url,$event,$testHeader)->assertOk();
        $this->assertNull($order->fresh()->paid_at);
        $a->forceFill(['simulated_state'=>'paid'])->save(); // Synthetic merchant ledger only, not the app's status.
        $this->postJson($url,$event,$testHeader)->assertOk()->assertJsonPath('payment.status','paid');
        $first=$order->fresh()->getRawOriginal();
        $this->postJson($url,$event,$testHeader)->assertOk()->assertJsonPath('payment.status','paid');
        $this->assertSame($first,$order->fresh()->getRawOriginal());
        $this->assertSame(1,MarketPaymentAttempt::count());$this->originalStockConsumedOnlyOnce();
    }

    private function observeFixtureTransport(): object
    {
        // Record the simulator's wire contract, never a provider network request.
        $fake=new class(app(\App\Services\Storefront\MarketPaymentSimulator::class)) implements \App\Services\Payments\MarketMyFatoorahTransport {
            public array $created=[];
            public ?array $change=null;
            public function __construct(private readonly \App\Services\Payments\MarketMyFatoorahTransport $local) {}
            public function create(array $profile,array $order,string $requestJson): array
            {
                $this->created[]=[$profile,$order,$requestJson];return $this->local->create($profile,$order,$requestJson);
            }
            public function inquire(array $profile,array $order,string $invoiceId,string $paymentId): array
            {
                $response=$this->local->inquire($profile,$order,$invoiceId,$paymentId);
                if ($this->change!==null) {
                    [$field,$value]=$this->change;
                    \Illuminate\Support\Arr::set($response,'Data.'.$field,$value);
                }
                return $response;
            }
        };
        $this->app->instance(\App\Services\Payments\MarketMyFatoorahTransport::class,$fake);
        return $fake;
    }

    public function test_smallest_omr_unit_and_receipt_currency_must_agree_in_both_merchant_and_customer_amounts(): void
    {
        $transport=$this->observeFixtureTransport();
        [$body,$pay,$order,$attempt]=$this->online('OM');$id=$pay['id'];
        $this->assertCount(1,$transport->created);
        [$scope,$economic,$json]=$transport->created[0];
        $this->assertSame(['OM','OMN','OMR','test',$attempt->account_id],
            [$scope['country'],$scope['region'],$scope['currency'],$scope['environment'],$scope['account_fingerprint']]);
        $this->assertSame('10.392',$economic['amount']);
        $this->assertMatchesRegularExpression('/"Amount"\s*:\s*10\.392\s*[,}]/',$json);
        $this->assertSame('OMR',json_decode($json,true,32,JSON_THROW_ON_ERROR)['Order']['Currency']);
        foreach ([['Amount.ValueInBaseCurrency','10.391'],['Amount.ValueInPayCurrency','10.393'],
                  ['Amount.BaseCurrency','AED'],['Amount.PayCurrency','QAR'],
                  ['Invoice.ExternalIdentifier','Different-fixture-order']] as $mismatch) {
            $transport->change=$mismatch;
            $this->simulate($id,'paid')->assertStatus(409);
            $this->assertNotSame('paid',$order->fresh()->payment_status);
            $this->assertNull($order->fresh()->paid_at); $this->assertNotSame('paid',$attempt->fresh()->status);
            $this->travel(15)->seconds();
        }
        $this->assertSame(1,MarketPaymentAttempt::count()); $this->originalStockConsumedOnlyOnce();
    }

    public function test_merchant_rotation_cannot_settle_attempt_from_a_different_account(): void
    {
        [$body,$pay,$order,$attempt]=$this->online('QA');
        $snapshot=$order->market_order_snapshot;
        $country=Country::findOrFail('QA');$cfg=$country->checkout_settings;
        $cfg['credentials']['test_api_key']='stage-fixture-qa-alternate-account';
        $country->forceFill(['checkout_settings'=>$cfg])->save();
        $this->simulate($pay['id'],'paid')->assertStatus(409);
        $this->assertSame('pending',$attempt->fresh()->simulated_state);
        $this->assertSame($attempt->account_id,$attempt->fresh()->account_id);
        $this->assertSame($snapshot,$order->fresh()->market_order_snapshot);
        $this->assertNotSame('paid',$order->fresh()->payment_status);$this->assertNull($order->fresh()->paid_at);
        $this->assertSame(1,MarketPaymentAttempt::count()); $this->originalStockConsumedOnlyOnce();
    }

    public function test_legacy_bnpl_configuration_does_not_advertise_unsafely_on_any_new_market_checkout(): void
    {
        // Plausibly configured but synthetic UAE legacy merchants. No provider is contacted.
        foreach ([
            'tabby' => ['merchant_code'=>'ae', 'test_secret_key'=>'phase9-fixture-tabby','test_webhook_secret'=>'phase9-fixture-hook'],
            'tamara' => ['test_api_token'=>'phase9-fixture-tamara','test_notification_token'=>'phase9-fixture-notice'],
        ] as $method => $settings) {
            \App\Models\PaymentMethod::where('code',$method)->firstOrFail()->update([
                'is_active'=>true,'is_live'=>false,'settings'=>$settings+['min_amount'=>1,'max_amount'=>100000],
            ]);
        }
        foreach (['AE','QA','OM'] as $market) {
            $this->choose($market);
            $page = $this->get(route('checkout.create'))->assertOk();
            $dom = new \DOMDocument();
            @$dom->loadHTML('<?xml encoding="UTF-8">'.$page->getContent());
            $xpath = new \DOMXPath($dom);
            $choices = $this->review($market)->assertOk()->json('deliveryPaymentChoices');
            foreach (['tabby','tamara'] as $method) {
                $this->assertArrayNotHasKey($method,$choices);
                $this->assertSame(0,$xpath->query("//input[@name='payment_method' and @value='".$method."']")->length);
            }
            $this->assertSame($this->raw,session('cart.items'));
        }
        $this->assertSame(0,Order::count());
        $this->assertSame(0,MarketPaymentAttempt::count());
        $this->assertSame(8,$this->product->fresh()->stock);
        Http::assertNothingSent(); Mail::assertNothingSent(); Queue::assertNothingPushed();
    }

    public function test_existing_emirates_bnpl_orders_keep_their_legacy_routes_and_are_not_sandbox_attempts(): void
    {
        $historic=[];
        foreach (['tabby','tamara'] as $provider) {
            $token=hash('sha256','history:'.$provider);
            $o=Order::create(['number'=>'LEGACY-P9-'.$provider,'public_token'=>$token,
                'phone'=>'+971501234567','customer_name'=>'Historic fixture','city'=>'Dubai','address'=>'Historic',
                'locale'=>'en','status'=>'confirmed','payment_method'=>$provider,'payment_status'=>'paid','paid_at'=>now(),
                'currency'=>'AED','subtotal'=>'8.60','shipping_total'=>'1.25','discount_total'=>0,'total'=>'9.85']);
            $historic[$o->id]=$o->fresh()->getRawOriginal();
            $this->assertNull($o->market_order_snapshot);
            $this->get(route('payments.bnpl.failed',[$provider,$token]))->assertRedirect(route('order.success',$token));
            $this->assertContains($this->show($token)->getStatusCode(),[404,409]);
        }
        $this->choose('OM'); $review=$this->review('OM')->assertOk();
        $choices=$review->json('deliveryPaymentChoices');
        foreach (['tabby','tamara'] as $provider) {
            $this->assertArrayNotHasKey($provider,$choices);
            $this->place(['payment_method'=>$provider]+$this->intent($review))->assertStatus(409);
        }
        foreach ($historic as $id=>$before) $this->assertSame($before,Order::findOrFail($id)->getRawOriginal());
        $this->assertSame(0,MarketPaymentAttempt::count()); $this->assertEquals(8,$this->product->fresh()->stock);
        $this->noExternalEffects();
    }

    public function test_cod_and_disabled_payment_preview_do_not_create_an_attempt_or_start_an_online_checkout(): void
    {
        $this->choose('OM');$review=$this->review('OM');
        $this->place($this->intent($review,'cod'))->assertCreated()->assertJsonPath('receipt.total','10.392');
        $this->assertSame(0,MarketPaymentAttempt::count()); $this->originalStockConsumedOnlyOnce();
        $this->postJson(route('cart.store',$this->product),$this->marker()+['quantity'=>1])->assertOk();
        config(['storefront_country.payment_preview'=>false]);
        $prev=$this->review('OM')->assertOk();
        $this->assertEmpty($prev->json('deliveryPaymentChoices.myfatoorah'));
        $this->assertTrue($prev->json('deliveryCanStageOrder'));
        $this->show((string)Str::uuid())->assertNotFound();
        config(['storefront_country.payment_preview'=>true]); $this->app['env']='production';
        try {
            $this->show((string)Str::uuid())->assertNotFound();
        } finally { $this->app['env']='testing'; }
        $this->assertSame(0,MarketPaymentAttempt::count());$this->originalStockConsumedOnlyOnce();
    }
}
