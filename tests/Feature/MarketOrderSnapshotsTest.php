<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Country;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Setting;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class MarketOrderSnapshotsTest extends TestCase
{
    use RefreshDatabase;

    private Product $simple;
    private Product $family;
    private ProductVariant $variant;
    private array $cart;
    private const ADDRESS = 'Private synthetic street 417';
    private const CITY = 'Synthetic City';
    private const AREA = 'Reference District East';
    private const PHONE = '+97455123456';

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests(); Mail::fake(); Queue::fake(); Notification::fake();
        $this->seed(DatabaseSeeder::class);
        config(['app.multi_country'=>true,'storefront_country.catalog_preview'=>true,
            'storefront_country.cart_preview'=>true,'storefront_country.checkout_preview'=>true,
            'storefront_country.order_preview'=>true,'storefront_country.geoip_source'=>'off',
            'storefront_country.cloudflare_edges'=>[],'app.locale'=>'en']);
        $this->withCredentials()->withCookie(config('session.cookie'), $this->app['session']->driver()->getId());
        foreach (['currency'=>'AED','currency_code'=>'AED','shipping_fee'=>'5.25',
            'free_shipping_threshold'=>'1000','free_shipping_cities'=>'Dubai'] as $key=>$value) {
            Setting::updateOrCreate(['key'=>$key],['group'=>'general','value'=>$value]);
        }
        foreach ([['AE','5.25','Dubai'],['QA','2.20','Doha'],['OM','1.005','Muscat']] as [$c,$fee,$city]) {
            Country::findOrFail($c)->forceFill(['is_active'=>true,'shipping_fee'=>$fee,'exchange_rate'=>$c==='QA'?'1.20':null,
                'free_shipping_threshold'=>'1000','free_shipping_cities'=>[$city], 'checkout_settings'=>['cod_enabled'=>true]])->save();
        }
        $cat=Category::active()->firstOrFail();
        $new=fn($sku,$price,$sale,$isFamily)=>Product::create(['sku'=>$sku,'slug'=>$sku,'category_id'=>$cat->id,
            'name_ar'=>$sku,'name_fr'=>$sku,'name_en'=>$sku,'price'=>$price,'promo_price'=>$sale,
            'stock'=>$isFamily?41:10,'has_variants'=>$isFamily,'is_active'=>true]);
        $this->simple=$new('snap-simple','12.40','10.25',false);
        $this->family=$new('snap-family','90.00',null,true);
        $this->variant=$this->family->variants()->create(['sku'=>'snap-box','name_en'=>'Gift box','name_fr'=>'Gift box',
            'name_ar'=>'Gift box','price'=>'6.50','promo_price'=>'5.25','stock'=>9,'is_active'=>true]);
        foreach ([[$this->simple,'OM','3.597','3.129'],[$this->variant,'OM','5.000','4.000'],[$this->simple,'QA','8.99','0.00']] as [$owner,$c,$p,$promo]) {
            $owner->countryPrices()->attach($c,['price'=>$p,'promo_price'=>$promo]);
        }
        $this->cart=[
            $this->simple->id.':base'=>['product_id'=>$this->simple->id,'variant_id'=>null,'quantity'=>2],
            $this->family->id.':'.$this->variant->id=>['product_id'=>$this->family->id,'variant_id'=>$this->variant->id,'quantity'=>2],
        ];
        $this->withSession(['cart.items'=>$this->cart,'locale'=>'en']);
    }

    public function test_detected_market_uses_the_storefront_without_a_second_country_picker(): void
    {
        config(['storefront_country.cloudflare_edges' => ['1.1.1.1/32']]);
        $this->withServerVariables(['REMOTE_ADDR' => '1.1.1.1', 'STORE_CF_ORIGIN_VERIFIED' => '1'])
            ->withHeader('CF-IPCountry', 'OM');
        $page = $this->get('/products/snap-simple')->assertOk()->assertSee('3.129 OMR')
            ->assertSee('data-cart-add', false)->assertDontSee('market-preview-notice', false);
        $this->assertSame(1, substr_count($page->getContent(), 'data-market-picker'));
        $this->get('/cart')->assertOk()->assertSee('class="drawer-item"', false)
            ->assertSee('class="modern-cart-layout"', false)->assertSee('15.263 OMR');
        $this->get('/checkout')->assertOk()->assertSee('class="checkout-form"', false)
            ->assertSee('data-location-picker', false)->assertSee('name="contact_country"', false)
            ->assertSee('name="note"', false)->assertDontSee('data-delivery-country-form', false)
            ->assertSessionMissing('storefront.delivery_confirmed');
        $this->assertSame(0, Order::count());
    }

    public function test_only_a_manual_choice_survives_the_session_and_a_disabled_country_cannot_be_restored(): void
    {
        $this->get('/cart?country=OM')->assertOk()->assertHeader('X-Storefront-Market', 'AE')
            ->assertCookieMissing('store_market')->assertSessionMissing('storefront.country_choice');
        $this->postJson(route('storefront.country.select'), ['country' => 'OM'] + $this->marker())
            ->assertNoContent()->assertCookie('store_market', 'OM');
        $this->withSession(['storefront.country_choice' => null])->withCookie('store_market', 'OM');
        config(['storefront_country.cloudflare_edges' => ['1.1.1.1/32']]);
        $this->withServerVariables(['REMOTE_ADDR' => '1.1.1.1', 'STORE_CF_ORIGIN_VERIFIED' => '1'])
            ->withHeader('CF-IPCountry', 'QA');
        $this->get('/cart')->assertOk()->assertHeader('X-Storefront-Market', 'OM');
        Country::whereKey('OM')->update(['is_active' => false]);
        $this->get('/cart')->assertOk()->assertHeader('X-Storefront-Market', 'QA');
        $this->noNewOrder();
    }

    public function test_note_is_bound_to_the_server_review_and_not_echoed_on_the_receipt(): void
    {
        $this->choose('QA');
        $this->review('QA', ['note' => str_repeat('x', 1501)])->assertUnprocessable()->assertJsonValidationErrors('note');
        $body = $this->body($this->review('QA', ['note' => 'Private delivery instructions']));
        $this->submit($body + ['note' => 'Changed'])->assertConflict();
        $this->submit($body)->assertCreated()->assertDontSee('Private delivery instructions');
        $this->assertSame('Private delivery instructions', Order::sole()->note);
    }

    private function marker(): array
    {
        $page=$this->get(route('cart.index'))->assertOk();
        return ['storefront_market'=>$page->viewData('marketCartQuote')['code'],'cart_revision'=>$page->viewData('marketCartRevision')];
    }

    private function choose(string $c): void
    {
        $this->postJson(route('checkout.delivery.country'),$this->marker()+['country'=>$c,'confirm_change'=>'1'])->assertOk();
    }

    private function review(string $c, array $extra=[]): TestResponse
    {
        return $this->postJson(route('checkout.delivery.review'),$extra+$this->marker()+['delivery_country'=>$c,
            'contact_country'=>'QA','phone'=>self::PHONE,'city'=>self::CITY,'area'=>self::AREA,'address'=>self::ADDRESS,
            'postal_code'=>'10001','latitude'=>'25.2854','longitude'=>'51.5310','location_country'=>'QA','location_confirmed'=>'1']);
    }

    private function body(TestResponse $review): array
    {
        $review->assertOk()->assertJsonPath('deliveryCanStageOrder',true);
        $this->assertTrue(Str::isUuid($review->json('deliveryStageKey')));
        $this->assertNotEmpty($review->json('deliveryStageToken'));
        return ['storefront_market'=>$review->json('country'),'cart_revision'=>$review->json('revision'),
            'payment_method'=>'cod','idempotency_key'=>$review->json('deliveryStageKey'),'order_review'=>$review->json('deliveryStageToken')];
    }

    private function submit(array $body): TestResponse
    {
        return $this->postJson(route('checkout.market.order'),$body);
    }

    public function test_disabling_a_product_in_qatar_blocks_an_existing_review_and_direct_cart_add(): void
    {
        $this->choose('QA');
        $review = $this->body($this->review('QA'));
        $this->simple->update(['available_in_qa' => false]);
        $this->family->update(['available_in_qa' => false]);
        $this->submit($review)->assertConflict();
        $this->noNewOrder();

        $this->get(route('cart.index'))->assertOk()->assertViewHas('marketCartQuote', fn (array $quote) =>
            ! $quote['available'] && $quote['items']->every(fn (array $line) => $line['reason'] === 'product_unavailable'));
        $this->postJson(route('cart.store', $this->family), $this->marker() + ['quantity' => 1, 'variant_id' => $this->variant->id])
            ->assertUnprocessable()->assertJsonValidationErrors('product');

        foreach (['AE', 'OM'] as $country) {
            $this->choose($country);
            $this->get(route('cart.index'))->assertOk()->assertViewHas('marketCartQuote', fn (array $quote) =>
                $quote['code'] === $country && $quote['available'] && $quote['items']->every(fn (array $line) => $line['available']));
        }
        $this->submit($this->body($this->review('OM')))->assertCreated();
        $this->assertSame('OM', Order::sole()->delivery_country_code);
        $this->noExternalEffects();
    }

    public function test_cash_checkout_uses_the_original_receipt_layout(): void
    {
        $this->choose('OM');
        $body = $this->body($this->review('OM'));

        $this->post(route('checkout.market.order'), ['cart_revision' => 'stale'] + $body)->assertConflict()
            ->assertSee('class="success-card"', false)->assertSee('data-market-order-conflict', false)
            ->assertDontSee('data-market-order-receipt', false);
        $this->post(route('checkout.market.order'), $body)->assertCreated()
            ->assertHeader('Referrer-Policy', 'no-referrer')
            ->assertSee('class="store-header"', false)->assertSee('class="store-footer"', false)
            ->assertSee('class="success-card"', false)->assertSee('data-market-order-receipt', false)
            ->assertSee('15.263 OMR')->assertDontSee(self::ADDRESS)->assertDontSee(self::PHONE);
        $this->noExternalEffects();
    }

    public function test_stale_final_submission_recovers_the_private_draft_without_creating_an_order(): void
    {
        $this->choose('QA');
        $body = $this->body($this->review('QA', ['note' => 'Synthetic delivery note']));
        $this->choose('OM');

        $checkout = $this->post(route('checkout.market.order'), $body)->assertOk()
            ->assertHeader('Referrer-Policy', 'no-referrer')
            ->assertSee('data-delivery-refreshed', false)
            ->assertDontSee('data-market-order-receipt', false)
            ->assertSessionMissing('_old_input');
        $delivery = $checkout->viewData('delivery');
        $this->assertSame('OM', $delivery['delivery_country']);
        $this->assertSame('OM', $delivery['contact_country']);
        $this->assertSame(self::PHONE, $delivery['phone']);
        $this->assertSame(self::ADDRESS, $delivery['address']);
        $this->assertSame('Synthetic delivery note', $delivery['note']);
        $this->assertSame('', $delivery['city']);
        $this->assertSame('', $delivery['postal_code']);
        $this->assertNull($delivery['latitude']);
        $this->assertDatabaseCount('orders', 0);
        $this->assertStringNotContainsString(self::ADDRESS, serialize(session()->all()));
        $this->noExternalEffects();
    }

    public function test_explicit_cod_closure_restores_snapshot_targets_once_and_leaves_prices_immutable(): void
    {
        $this->choose('OM');
        $this->submit($this->body($this->review('OM')))->assertCreated();
        $o=Order::sole();
        $inventory=fn()=>[(int)$this->simple->fresh()->stock,(int)$this->family->fresh()->stock,(int)$this->variant->fresh()->stock];
        $this->assertSame([8,41,7],$inventory());
        $this->artisan('market-stock:close', ['order'=>$o->id,'reason'=>'cancelled'])->expectsOutput('eligible')->assertSuccessful();
        $this->assertSame([8,41,7],$inventory());
        $this->artisan('market-stock:close', ['order'=>$o->id,'reason'=>'expired','--apply'=>true])->assertFailed();
        $this->artisan('market-stock:close', ['order'=>$o->id,'reason'=>'cancelled','--apply'=>true])->expectsOutput('released')->assertSuccessful();
        $this->artisan('market-stock:close', ['order'=>$o->id,'reason'=>'cancelled','--apply'=>true])->expectsOutput('already_released')->assertSuccessful();
        $this->assertSame([10,41,9],$inventory());
        $this->assertSame('cancelled',$o->fresh()->status);
        $this->assertSame($o->market_order_snapshot,$o->fresh()->market_order_snapshot);
        $this->noExternalEffects();
    }

    private function noExternalEffects(): void
    {
        Http::assertNothingSent(); Notification::assertNothingSent(); Mail::assertNothingSent(); Queue::assertNothingPushed();
    }

    private function noNewOrder(): void
    {
        $this->assertSame(0,Order::count()); $this->assertSame(0,OrderItem::count());
        $this->assertSame($this->cart,session('cart.items'));
        $this->assertSame([10,41,9],[(int)$this->simple->fresh()->stock,(int)$this->family->fresh()->stock,(int)$this->variant->fresh()->stock]);
        $this->noExternalEffects();
    }

    public static function markets(): array
    {
        return [
            'AED, original price list'=>['AE','AED','37.80','6.80','31.00','5.25','0.00','36.25',
                ['12.40','10.25','4.30','20.50','base'],['6.50','5.25','2.50','10.50','base']],
            'QAR, explicit zero and converted variant'=>['QA','QAR','33.58','20.98','12.60','2.20','0.00','14.80',
                ['8.99','0.00','17.98','0.00','local'],['7.80','6.30','3.00','12.60','converted']],
            'OMR, discounted thousandths and whole-price variant'=>['OM','OMR','17.194','2.936','14.258','1.005','0.000','15.263',
                ['3.597','3.129','0.936','6.258','local'],['5.000','4.000','2.000','8.000','local']],
        ];
    }

    #[DataProvider('markets')]
    public function test_review_creates_exact_immutable_order_and_line_snapshots(string $c,string $ccy,string $gross,string $discount,
        string $net,string $fee,string $paymentFee,string $total,array $simpleMoney,array $variantMoney): void
    {
        $this->choose($c);
        $review=$this->review($c);
        $body=$this->body($review);
        foreach ([self::ADDRESS,self::PHONE] as $private) $this->assertStringNotContainsString($private,$body['order_review']);
        $res=$this->submit($body)->assertCreated();
        $order=Order::sole();
        $receipt=$res->json('receipt');
        $this->assertFalse($receipt['replayed']);
        foreach (['order_review','deliveryStageToken','idempotency_key','public_token','phone','address','latitude','longitude','owner','intent'] as $privateKey) {
            $this->assertArrayNotHasKey($privateKey,$receipt);
        }
        $this->assertSame([$order->number,$c,$ccy,$gross,$discount,$net,$fee,$paymentFee,$total],
            array_map(fn ($k)=>$receipt[$k],['number','country','currency','regular_subtotal','discount_total',
                'subtotal','shipping_total','payment_fee_amount','total']));
        $this->assertSame([$c,$ccy,'cod',$discount,$net,$fee,$paymentFee,$total,self::PHONE,self::CITY],
            [$order->delivery_country_code,$order->currency,$order->payment_method,$order->discount_total,$order->subtotal,
             $order->shipping_total,$order->payment_fee_amount,$order->total,$order->phone,$order->city]);
        $this->assertCount(2,$receipt['items']);
        $lines=$order->items()->get()->keyBy('sku');
        foreach ([['snap-simple',$this->simple->id,null,$simpleMoney],['snap-box',$this->family->id,$this->variant->id,$variantMoney]] as [$sku,$pid,$vid,$expected]) {
            $line=$lines->get($sku);
            $this->assertNotNull($line);
            $this->assertSame(2,(int)$line->quantity);
            $this->assertEquals($pid,$line->product_id); $this->assertSame($vid,$line->product_variant_id);
            $this->assertSame($expected[1],$line->unit_price);
            $this->assertSame($expected[3],$line->line_total);
            $snap=$line->market_price_snapshot;
            $this->assertSame($expected,array_map(fn ($k)=>$snap[$k],['regular_price','unit_price','line_discount','line_total','price_source']));
            $this->assertSame($pid,$snap['product_id']);$this->assertSame($vid,$snap['variant_id']);
            $this->assertSame($sku,$snap['sku']);
            $found=collect($receipt['items'])->firstWhere('regular_price',$expected[0]);
            $this->assertNotNull($found);
            $this->assertSame([$expected[1],$expected[2],$expected[3],2],[$found['unit_price'],$found['line_discount'],$found['line_total'],$found['quantity']]);
        }
        $this->assertSame([8,41,7],[(int)$this->simple->fresh()->stock,(int)$this->family->fresh()->stock,(int)$this->variant->fresh()->stock]);
        $private=$order->market_order_snapshot;
        $this->assertIsArray($private);
        $this->assertSame([1,8,'staging_cod'],[$private['version'],$private['phase'],$private['scope']]);
        $delivery=$private['delivery']; $gateway=$private['gateway']; $amounts=$private['amounts'];
        $this->assertSame(['QA',self::PHONE,self::CITY,self::AREA,self::ADDRESS,'10001'],
            array_map(fn($k)=>$delivery[$k],['contact_country','phone','city','area','address','postal_code']));
        $this->assertSame(['cod','staging','pending',['AE'=>'ARE','QA'=>'QAT','OM'=>'OMN'][$c]],
            array_map(fn($k)=>$gateway[$k],['method','environment','status','region']));
        $this->assertSame([$gross,$discount,$net,$fee,$paymentFee,$total],array_map(fn($k)=>$amounts[$k],
            ['regular_subtotal','discount_total','subtotal','shipping_total','payment_fee_amount','total']));
        $this->assertNotEmpty($private['owner']);$this->assertNotEmpty($private['intent']);
        $encoded=json_encode($private,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);
        foreach ([self::ADDRESS,self::AREA,'25.2854','51.5310'] as $value) {
            $this->assertStringContainsString($value,$encoded);
            $this->assertStringNotContainsString($value,(string)$order->getRawOriginal('market_order_snapshot'));
            $this->assertStringNotContainsString($value,$res->getContent());
        }
        $old=$order->getRawOriginal(); $oldLines=$lines->map->getRawOriginal()->all();
        $this->simple->update(['name_en'=>'Renamed after ordering','price'=>'41.25','promo_price'=>null]);
        $this->variant->update(['sku'=>'new-stock-code','name_en'=>'New gift box','promo_price'=>'1.00']);
        Country::findOrFail($c)->update(['shipping_fee'=>'10','exchange_rate'=>'2.0']);
        $this->assertSame($old,$order->fresh()->getRawOriginal());
        $this->assertSame($oldLines,$order->items()->get()->keyBy('sku')->map->getRawOriginal()->all());
        $this->noExternalEffects();
    }

    public function test_unchanged_grand_total_cannot_mask_changed_skus_or_discount_amounts(): void
    {
        $this->choose('OM');
        $body=$this->body($this->review('OM'));
        $this->simple->countryPrices()->updateExistingPivot('OM',['promo_price'=>'3.229']);
        $this->variant->countryPrices()->updateExistingPivot('OM',['promo_price'=>'3.900']);
        $this->assertSame('15.263',$this->get(route('cart.index'))->assertOk()->viewData('marketCartQuote')['total']);
        $this->submit($body)->assertStatus(409); $this->noNewOrder();

        $fresh=$this->body($this->review('OM'));
        $this->simple->countryPrices()->updateExistingPivot('OM',['price'=>'3.697']); // Only the regular subtotal/discount changed.
        $this->submit($fresh)->assertStatus(409); $this->noNewOrder();
    }

    public function test_stale_rate_source_stock_and_unsupported_payment_prevent_all_writes(): void
    {
        $this->choose('QA');
        $review=$this->body($this->review('QA'));
        $this->variant->countryPrices()->attach('QA',['price'=>'7.80','promo_price'=>'6.30']); // same value, local instead of converted
        $this->submit($review)->assertStatus(409); $this->noNewOrder();
        $live=$this->body($this->review('QA'));
        $this->submit(['payment_method'=>'myfatoorah']+$live)->assertStatus(409);
        $this->submit(['total'=>'0.00']+$live)->assertStatus(409);
        $this->noNewOrder();
        $this->variant->update(['stock'=>1]);
        $this->submit($live)->assertStatus(409);
        $this->assertSame($this->cart,session('cart.items'));
        $this->assertEquals(10,$this->simple->fresh()->stock); $this->assertEquals(1,$this->variant->fresh()->stock);
        $this->assertSame(0,Order::count()); $this->noExternalEffects();
    }

    public function test_exact_same_browser_replay_does_not_consume_a_new_cart_or_stock_twice(): void
    {
        $this->choose('OM'); $body=$this->body($this->review('OM'));
        $first=$this->submit($body)->assertCreated();
        $originalNumber=$first->json('receipt.number');
        $new=[$this->simple->id.':base'=>['product_id'=>$this->simple->id,'variant_id'=>null,'quantity'=>1]];
        $this->postJson(route('cart.store',$this->simple),$this->marker()+['quantity'=>1])->assertOk()->assertJsonPath('count',1);
        $this->assertSame($new,session('cart.items'));
        $this->submit($body)->assertOk()->assertJsonPath('receipt.number',$originalNumber)->assertJsonPath('receipt.replayed',true)->assertJsonPath('receipt.total','15.263');
        $this->assertSame($new,session('cart.items'));
        $this->submit(['cart_revision'=>'different']+$body)->assertStatus(409);
        $sessionName=config('session.cookie');
        $this->app['session']->driver()->flush();
        $this->withCookie($sessionName,Str::random(40));
        $foreign=$this->submit($body)->assertStatus(409);
        $this->assertStringNotContainsString($originalNumber,$foreign->getContent());
        $this->assertSame(1,Order::count());$this->assertSame(2,OrderItem::count());
        $this->assertEquals(8,$this->simple->fresh()->stock);$this->assertEquals(7,$this->variant->fresh()->stock);
        $this->noExternalEffects();
    }

    public function test_superseded_expired_and_wrong_market_review_tokens_cannot_create_an_order(): void
    {
        $this->choose('OM'); $body=$this->body($this->review('OM'));
        $this->submit(['storefront_market'=>'QA']+$body)->assertStatus(409);
        $this->submit(['idempotency_key'=>(string)Str::uuid()]+$body)->assertStatus(409);
        $this->submit(['order_review'=>'']+$body)->assertStatus(409);
        $next=$this->body($this->review('OM',['address'=>'New synthetic street 33']));
        $this->assertNotSame($body['idempotency_key'],$next['idempotency_key']);
        $this->submit($body)->assertStatus(409);
        $this->travel(1)->days();
        $this->submit($next)->assertStatus(409);
        $this->noNewOrder();
    }

    public function test_mid_write_database_failure_rolls_back_and_same_valid_intent_can_retry(): void
    {
        $this->choose('AE');$body=$this->body($this->review('AE'));
        // TestCase requires SQLite :memory:. Inject a deterministic local fault on the second real line insert.
        $this->assertSame('sqlite',DB::connection()->getDriverName());
        $this->assertSame(':memory:',DB::connection()->getDatabaseName());
        DB::unprepared("CREATE TEMP TRIGGER phase8_test_second_line BEFORE INSERT ON order_items
            WHEN (SELECT COUNT(*) FROM order_items WHERE order_id = NEW.order_id) >= 1
            BEGIN SELECT RAISE(ABORT, 'synthetic second-line write failure'); END");
        try {
            $failed=$this->submit($body);
            $failed->assertStatus(503)->assertJsonPath('code','market_order_retry');
            foreach ([self::ADDRESS,self::PHONE,'synthetic second-line write failure','INSERT INTO'] as $secret) {
                $this->assertStringNotContainsString($secret,$failed->getContent());
            }
        } finally {
            DB::unprepared('DROP TRIGGER IF EXISTS temp.phase8_test_second_line');
        }
        $this->noNewOrder();
        $this->submit($body)->assertCreated()->assertJsonPath('receipt.total','36.25');
        $this->assertSame(1,Order::count()); $this->assertSame(2,OrderItem::count()); $this->noExternalEffects();
    }

    public function test_older_orders_keep_original_snapshot_and_phase_off_or_production_rejects_new_path(): void
    {
        $old=Order::create(['number'=>'HISTORY-08','public_token'=>str_repeat('a',64),'customer_name'=>'Historic',
            'phone'=>'+971501234567','city'=>'Historic city','address'=>'Historic address','locale'=>'en',
            'status'=>'confirmed','payment_method'=>'cod','payment_status'=>'paid','currency'=>'AED',
            'subtotal'=>'8.60','shipping_total'=>'1.25','total'=>'9.85','discount_total'=>0]);
        $line=$old->items()->create(['product_id'=>$this->simple->id,'sku'=>'history-item','product_name'=>'Historical',
            'quantity'=>2,'unit_price'=>'4.30','line_total'=>'8.60']);
        $before=$old->fresh()->getRawOriginal();$beforeLine=$line->fresh()->getRawOriginal();
        $this->assertNull($old->fresh()->market_order_snapshot);$this->assertNull($line->fresh()->market_price_snapshot);
        $this->choose('OM');$body=$this->body($this->review('OM'));
        config(['storefront_country.order_preview'=>false]);
        $this->submit($body)->assertNotFound();
        $prior=$this->review('OM')->assertOk();
        $this->assertEmpty($prior->json('deliveryStageToken'));
        config(['storefront_country.order_preview'=>true]);
        $this->app['env']='production'; // Same isolated in-memory database; exercise only the environment gate.
        try {$this->submit(['_token'=>session()->token()]+$body)->assertNotFound();} finally {$this->app['env']='testing';}
        $this->assertSame(1,Order::count());
        $this->assertSame($before,$old->fresh()->getRawOriginal()); $this->assertSame($beforeLine,$line->fresh()->getRawOriginal());
        $this->assertSame($this->cart,session('cart.items'));
        $this->submit($this->body($this->review('OM')))->assertCreated();
        $this->assertSame(2,Order::count()); $this->assertSame(3,OrderItem::count());
        $this->assertSame($before,$old->fresh()->getRawOriginal()); $this->assertSame($beforeLine,$line->fresh()->getRawOriginal());
        $this->noExternalEffects();
    }

    public function test_disabled_local_cod_never_issues_or_accepts_order_authority(): void
    {
        $this->choose('QA');$body=$this->body($this->review('QA'));
        Country::findOrFail('QA')->forceFill(['checkout_settings'=>['cod_enabled'=>false]])->save();
        $this->submit($body)->assertStatus(409);
        $denied=$this->review('QA')->assertOk();
        $this->assertFalse((bool)$denied->json('deliveryCanStageOrder'));
        $this->assertEmpty($denied->json('deliveryStageToken'));
        $this->noNewOrder();
    }
}
