<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Country;
use App\Models\Order;
use App\Models\Product;
use App\Models\Setting;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class DynamicMarketCheckoutTest extends TestCase
{
    use RefreshDatabase;

    private Product $item;
    private array $raw;
    private const VIEW = 'store.market-delivery-checkout';

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Mail::fake(); Queue::fake(); Notification::fake();
        $this->seed(DatabaseSeeder::class);
        config(['app.multi_country'=>true, 'storefront_country.catalog_preview'=>true,
            'storefront_country.cart_preview'=>true, 'storefront_country.checkout_preview'=>true,
            'storefront_country.geoip_source'=>'off', 'storefront_country.cloudflare_edges'=>[], 'app.locale'=>'en']);
        $this->withCredentials()->withCookie(config('session.cookie'), $this->app['session']->driver()->getId());
        foreach (['currency'=>'AED','currency_code'=>'AED','shipping_fee'=>'5.25','free_shipping_threshold'=>'100','free_shipping_cities'=>'Dubai'] as $k=>$v) {
            Setting::updateOrCreate(['key'=>$k],['group'=>'general','value'=>$v]);
        }
        foreach ([['AE','5.25','Dubai'],['QA','7.25','Doha'],['OM','1.005','Muscat']] as [$code,$fee,$city]) {
            Country::findOrFail($code)->update(['is_active'=>true,'shipping_fee'=>$fee,'free_shipping_threshold'=>'100',
                'free_shipping_cities'=>[$city],'exchange_rate'=>null]);
        }
        $this->item=Product::create(['category_id'=>Category::active()->firstOrFail()->id,
            'name_en'=>'Fixture dates','name_fr'=>'Fixture dates','name_ar'=>'Fixture dates','sku'=>'delivery-fixture',
            'slug'=>'delivery-fixture','price'=>'12.40','promo_price'=>null,'stock'=>7,'is_active'=>true,'has_variants'=>false]);
        $this->item->countryPrices()->attach('QA',['price'=>'22.33','promo_price'=>null]);
        $this->item->countryPrices()->attach('OM',['price'=>'4.250','promo_price'=>'3.129']);
        $this->raw=[$this->item->id.':base'=>['product_id'=>$this->item->id,'variant_id'=>null,'quantity'=>2]];
        $this->withSession(['cart.items'=>$this->raw,'locale'=>'en']);
    }

    private function marker(): array
    {
        $page = $this->get(route('cart.index'))->assertOk();
        $q = $page->viewData('marketCartQuote');
        return ['storefront_market'=>$q['code'] ?? 'none','cart_revision'=>$page->viewData('marketCartRevision')];
    }

    private function choose(string $country, array $extra=[]): TestResponse
    {
        return $this->postJson(route('checkout.delivery.country'), ['country'=>$country]+$extra+$this->marker());
    }

    private function review(string $delivery='AE', string $contact='QA', string $phone='+97455123456', array $extra=[]): TestResponse
    {
        return $this->postJson(route('checkout.delivery.review'), $extra+[
            'delivery_country'=>$delivery,'contact_country'=>$contact,'phone'=>$phone,
            'city'=>'Synthetic District','address'=>'Synthetic House 417, Fixture Street',
        ]+$this->marker());
    }

    public function test_transitional_ae_checkout_does_not_offer_disabled_cod_or_issue_order_authority(): void
    {
        $this->choose('AE')->assertSuccessful();
        $country=Country::findOrFail('AE');
        $country->forceFill(['checkout_settings'=>['cod_enabled'=>false]])->save();
        $this->get(route('checkout.create'))->assertOk()->assertDontSee('value="cod"',false);
        $this->review('AE','AE','501234567')->assertOk()->assertJsonPath('deliveryCanTestCod',false);
        $country->forceFill(['checkout_settings'=>null])->save();
        \App\Models\PaymentMethod::where('code','cod')->firstOrFail()->update(['is_active'=>false]);
        $this->get(route('checkout.create'))->assertOk()->assertDontSee('value="cod"',false);
        $this->review('AE','AE','501234567')->assertOk()->assertJsonPath('deliveryCanTestCod',false);
        $this->unchanged();
    }

    private function unchanged(): void
    {
        $this->assertSame($this->raw, session('cart.items'));
        $this->assertEquals(7,$this->item->fresh()->stock);
        $this->assertSame(0,Order::count());
        Http::assertNothingSent(); Mail::assertNothingSent(); Queue::assertNothingPushed(); Notification::assertNothingSent();
    }

    public function test_map_country_change_requires_confirmation_and_requotes_for_the_verified_pin(): void
    {
        $this->choose('OM')->assertOk();
        $marker = $this->marker();
        $change = ['country'=>'AE', 'latitude'=>'24.94', 'longitude'=>'55.26', 'contact_country'=>'OM', 'phone'=>'501234567'];

        $this->postJson(route('checkout.delivery.country'), $change + $marker)->assertConflict();
        $this->postJson(route('checkout.delivery.country'), ['country'=>'QA', 'confirm_change'=>'1'] + $change + $marker)->assertConflict();
        $this->assertSame('OM', session('storefront.country_choice'));

        $page = $this->post(route('checkout.delivery.country'), ['confirm_change'=>'1'] + $change + $marker)->assertOk();
        $this->assertSame('AE', session('storefront.country_choice'));
        $this->assertSame('AED', $page->viewData('marketCartQuote')['currency']);
        $this->assertSame('5.25', $page->viewData('marketCartQuote')['shipping']['fee']);
        $this->assertSame('AE', $page->viewData('delivery')['contact_country']);
        $this->assertSame('501234567', $page->viewData('delivery')['phone']);
        $this->assertSame('', $page->viewData('delivery')['city']);
        $this->assertSame('24.94', $page->viewData('delivery')['latitude']);
        $this->assertStringNotContainsString('24.94', serialize(session()->all()));
        $this->unchanged();
    }

    public function test_conflicting_map_switch_recovers_to_checkout_without_replaying_or_saving_the_pin(): void
    {
        $this->choose('AE')->assertOk();
        $oldMarker = $this->marker();
        $this->choose('QA')->assertOk();

        $route = route('checkout.delivery.country');
        $request = ['country' => 'AE', 'latitude' => '25.32354', 'longitude' => '55.38774',
            'confirm_change' => '1', 'phone' => '55123456'];
        $this->postJson($route, $request + $oldMarker)->assertConflict();
        $this->post($route, $request + $oldMarker)->assertStatus(303)->assertRedirectToRoute('checkout.create');
        $this->get(route('checkout.create'))->assertOk()->assertSee(__('store-market.cart_changed'))
            ->assertSee('data-market-code="QA"', false);
        $this->get($route.'?latitude=25.32354')->assertRedirectToRoute('checkout.create');
        $this->get(route('checkout.delivery.review'))->assertRedirectToRoute('checkout.create');
        $this->assertSame('QA', session('storefront.country_choice'));
        $this->assertStringNotContainsString('25.32354', serialize(session()->all()));
        $this->assertStringNotContainsString('55123456', serialize(session()->all()));

        $this->post($route, $request + $this->marker())->assertOk()->assertCookie('store_market', 'AE');
        $this->assertSame('AE', session('storefront.country_choice'));
        $this->unchanged();
    }

    public function test_checkout_country_picker_updates_phone_prefix_and_keeps_typed_number(): void
    {
        $phone = '55123456';
        $previous = 'AE';
        foreach (['QA', 'OM', 'AE'] as $country) {
            // The header changes the market, then reloads checkout with the previous draft.
            $this->postJson(route('storefront.country.select'), $this->marker() + ['country' => $country])->assertNoContent();
            $page = $this->post(route('checkout.delivery.refresh'), [
                'delivery_country' => $previous, 'contact_country' => $previous, 'phone' => $phone,
            ])->assertOk()->assertSee('value="'.$country.'" selected', false);
            $this->assertSame($country, $page->viewData('delivery')['contact_country']);
            $this->assertSame($phone, $page->viewData('delivery')['phone']);
            $previous = $country;
        }

        $sameCountry = $this->post(route('checkout.delivery.refresh'), [
            'delivery_country' => 'AE', 'contact_country' => 'QA', 'phone' => $phone,
        ])->assertOk();
        $this->assertSame('QA', $sameCountry->viewData('delivery')['contact_country']);
        $this->assertSame($phone, $sameCountry->viewData('delivery')['phone']);
        $this->unchanged();
    }

    public function test_checkout_pin_lookup_is_local_private_and_cannot_switch_markets(): void
    {
        $url = route('checkout.delivery.location');
        $pin = ['latitude' => '25.32354', 'longitude' => '55.38774'];
        $this->choose('QA')->assertOk();
        $this->postJson($url, $pin)->assertOk()->assertExactJson(['suggestion' => null]);
        $this->assertSame('QA', session('storefront.country_choice'));
        $this->choose('AE')->assertOk();
        $revision = $this->marker()['cart_revision'];
        $result = $this->postJson($url, $pin)->assertOk()
            ->assertJsonPath('suggestion.city', 'الشارقة')
            ->assertJsonPath('suggestion.address_lines.0', 'Sharjah')
            ->assertJsonPath('suggestion.has_district', true)
            ->assertHeader('Referrer-Policy', 'no-referrer');
        $this->assertStringContainsString('no-store', $result->headers->get('Cache-Control'));
        $this->assertStringNotContainsString('25.32354', serialize(session()->all()));
        $this->assertSame($revision, $this->marker()['cart_revision']);
        $this->postJson($url.'?latitude=25.32354', $pin)->assertUnprocessable();
        $this->postJson($url, $pin + ['address' => 'Test'])->assertUnprocessable();
        $this->postJson($url, ['latitude' => ['25.32354'], 'longitude' => '55.38774'])->assertUnprocessable();
        $this->unchanged();

        $this->review('AE', 'AE', '501234567', $pin + ['city' => 'الشارقة', 'address' => 'Al Majaz'])->assertOk();
        config(['storefront_country.checkout_preview' => false]);
        $this->postJson($url, $pin)->assertNotFound();
    }

    public function test_noscript_checkout_reviews_city_and_area_without_an_extra_district_field(): void
    {
        $page = $this->get('/checkout')->assertOk();
        $page->assertSee('manual-checkout-title')->assertSee('data-use-current-location')
            ->assertDontSee('data-map-streets')->assertDontSee('data-map-resolve');
        $this->post(route('checkout.delivery.country'), ['country'=>'OM'] + $this->marker())->assertOk()
            ->assertSee('data-manual-delivery-review')->assertDontSee('name="area"', false);
        $data = ['delivery_country'=>'OM','contact_country'=>'QA','phone'=>'+97455123456',
            'city'=>'Muscat','address'=>'Synthetic District, House 12','postal_code'=>'123'];
        $review = $this->post(route('checkout.delivery.review'), $data + $this->marker())->assertOk();
        $this->assertTrue($review->viewData('deliveryReviewed'));
        $this->assertNull($review->viewData('delivery')['area']);
        $this->assertSame('Synthetic District, House 12',$review->viewData('delivery')['address']);
        $this->assertSame('OMR',$review->viewData('marketCartQuote')['currency']);
        $this->assertNull($review->viewData('deliveryMapsUrl'));
        $this->unchanged();
    }

    public function test_delivery_is_not_confirmed_by_browsing_language_or_country_hint_and_unconfirmed_review_cannot_write(): void
    {
        $page=$this->get(route('checkout.create').'?country=OM')->assertOk()->assertViewIs(self::VIEW)
            ->assertSessionMissing('storefront.delivery_confirmed');
        $markets=$page->viewData('deliveryMarkets');
        foreach (['AE','QA','OM'] as $code) {
            $this->assertArrayHasKey($code,$markets);
            $this->assertNotEmpty($markets[$code]['regions']);
        }
        $this->assertFalse((bool)$page->viewData('deliveryConfirmed'));
        $this->assertFalse((bool)$page->viewData('deliveryReviewed'));
        $this->assertSame('en',session('locale'));
        $this->assertStringContainsString('no-store',$page->headers->get('Cache-Control'));
        $this->review()->assertStatus(409)->assertSessionMissing('storefront.cart_city');
        $this->get('/language/fr')->assertRedirect();
        $this->assertSame('fr',session('locale'));
        $this->choose('OM')->assertSuccessful();
        $this->assertSame('fr',session('locale'));
        $this->get(route('checkout.create'))->assertOk()->assertViewIs(self::VIEW)->assertViewHas('deliveryConfirmed',true);
        $this->unchanged();
    }

    public function test_qatari_contact_for_emirates_delivery_and_emirati_contact_for_oman_keep_deliveries_independent(): void
    {
        $this->choose('AE')->assertSuccessful();
        $ae=$this->review('AE','QA','+٩٧٤ ٥٥١٢٣٤٥٦')->assertOk()->assertJsonPath('normalized_phone','+97455123456')
            ->assertJsonPath('reviewed',true)->assertJsonPath('country','AE')->assertJsonPath('currency','AED')
            ->assertJsonPath('subtotal','24.80')->assertJsonPath('shipping.fee','5.25')->assertJsonPath('total','30.05');
        $this->assertFalse((bool)$ae->json('deliveryCanTestCod'));
        $this->assertNull($ae->json('deliveryOrderKey'));
        $this->get('/language/ar')->assertRedirect();
        $area = 'حي الندى التجريبي ٤١٧';
        $native = $this->post(route('checkout.delivery.review'), $this->marker() + [
            'delivery_country'=>'AE','contact_country'=>'QA','phone'=>'+97455123456',
            'city'=>'Synthetic District','area'=>$area,'address'=>'Synthetic House 417, Fixture Street',
        ])->assertOk()->assertViewIs(self::VIEW)->assertSee($area);
        $this->assertSame($area,$native->viewData('delivery')['area']);
        $q=$native->viewData('marketCartQuote');
        $this->assertSame([$ae->json('currency'),$ae->json('subtotal'),$ae->json('shipping.fee'),$ae->json('total')],
            [$q['currency'],$q['subtotal'],$q['shipping']['fee'],$q['total']]);
        $this->assertStringNotContainsString($area,serialize(session()->all()));
        $this->get(route('checkout.create'))->assertOk()->assertDontSee($area);
        $this->postJson(route('checkout.store'),$this->marker()+['delivery_country'=>'AE','contact_country'=>'QA',
            'phone'=>'+97455123456','city'=>'Synthetic District','address'=>'Synthetic House 417, Fixture Street',
            'payment_method'=>'cod','idempotency_key'=>(string)Str::uuid()])->assertStatus(409);
        $this->assertSame('AE',session('storefront.country_choice'));
        $this->assertSame('Synthetic District',session('storefront.cart_city.name'));
        foreach (['+97455123456','Synthetic House 417','٥٥١٢٣٤٥٦'] as $pii) {
            $this->assertStringNotContainsString($pii,serialize(session()->all()));
        }
        $this->choose('OM',['confirm_change'=>'1'])->assertSuccessful();
        $om=$this->review('OM','AE','۰۵۰۱۲۳۴۵۶۷')->assertOk()->assertJsonPath('normalized_phone','+971501234567')
            ->assertJsonPath('country','OM')->assertJsonPath('currency','OMR')->assertJsonPath('subtotal','6.258')
            ->assertJsonPath('shipping.fee','1.005')->assertJsonPath('total','7.263');
        $this->assertFalse((bool)$om->json('deliveryCanTestCod'));
        $this->assertNull($om->json('deliveryOrderKey'));
        $this->assertNotSame($ae->json('revision'),$om->json('revision'));
        $this->assertSame('OM',session('storefront.country_choice'));
        $this->review('OM','OM','91234567',['city'=>'Muscat'])->assertOk()
            ->assertJsonPath('normalized_phone','+96891234567')->assertJsonPath('shipping.fee','0.000')->assertJsonPath('total','6.258');
        $this->postJson(route('checkout.store'),$this->marker()+['payment_method'=>'cod','idempotency_key'=>(string)Str::uuid()])->assertStatus(409);
        $this->unchanged();
    }

    public function test_phone_numbers_are_validated_against_contact_not_delivery_and_invalid_details_do_not_change_quote(): void
    {
        $this->choose('QA')->assertSuccessful(); $before=$this->marker();
        foreach ([['AE','+97455123456'],['QA','+971501234567'],['AE','04500'],
            ['OM','123'],['QA','call-me-55'],['ZZ','+97455123456']] as [$code,$phone]) {
            $this->review('QA',$code,$phone)->assertStatus(422);
            $this->assertSame($before,$this->marker());
        }
        $this->assertFalse((bool)$this->get(route('checkout.create'))->assertOk()->viewData('deliveryReviewed'));
        $this->assertSame('QA',session('storefront.country_choice'));
        $this->unchanged();
    }

    public function test_coordinates_are_optional_a_pair_and_bounded_and_a_foreign_hint_does_not_redirect_delivery(): void
    {
        $this->choose('OM')->assertSuccessful(); $before=$this->marker();
        foreach ([['latitude'=>'23.6'],['longitude'=>'58.4'],['latitude'=>'91','longitude'=>'58.4'],
            ['latitude'=>'23.6','longitude'=>'181'],['latitude'=>'bad','longitude'=>'58.4']] as $coords) {
            $this->review('OM','QA','55123456',$coords)->assertStatus(422);
            $this->assertSame($before,$this->marker());
        }
        $pin=['latitude'=>'25.2854','longitude'=>'51.5310','location_country'=>'QA'];
        $mismatch=$this->review('OM','QA','55123456',$pin);
        $this->assertContains($mismatch->getStatusCode(),[409,422]);
        $this->assertSame('OM',session('storefront.country_choice')); $this->assertSame($before,$this->marker());
        $resolved=$this->review('OM','QA','55123456',$pin+['location_confirmed'=>'1'])->assertOk()->assertJsonPath('country','OM');
        $this->assertSame('OMR',$resolved->json('currency'));
        foreach (['25.2854','51.5310'] as $pii) $this->assertStringNotContainsString($pii,serialize(session()->all()));
        $this->review('OM','QA','55123456',['city'=>'Outside the suggested list'])->assertOk()
            ->assertJsonPath('shipping.fee','1.005')->assertJsonPath('currency','OMR');
        $this->unchanged();
    }

    public function test_switching_deliveries_requires_explicit_confirmation_after_address_review_and_keeps_line_quantities(): void
    {
        $this->choose('AE')->assertSuccessful();
        $this->review('AE','QA','55123456',['city'=>'Dubai'])->assertOk()->assertJsonPath('total','24.80');
        $reviewed=$this->marker();
        $switch=route('checkout.delivery.country');
        $declined=$this->postJson($switch,['country'=>'OM']+$reviewed);
        $this->assertContains($declined->getStatusCode(),[409,422]);
        $this->assertSame('AE',session('storefront.country_choice'));
        $this->assertSame('Dubai',session('storefront.cart_city.name'));
        $this->assertSame($reviewed,$this->marker());
        $this->postJson($switch,['country'=>'OM','confirm_change'=>'1']+$reviewed)->assertSuccessful()
            ->assertSessionMissing('storefront.cart_city');
        $page=$this->get(route('checkout.create'))->assertOk()->assertViewIs(self::VIEW);
        $this->assertFalse((bool)$page->viewData('deliveryReviewed'));
        $this->assertSame('6.258',$page->viewData('marketCartQuote')['subtotal']);
        $this->assertSame('7.263',$page->viewData('marketCartQuote')['total']);
        $this->postJson($switch,['country'=>'QA','confirm_change'=>'1']+$reviewed)->assertStatus(409);
        $this->assertSame('OM',session('storefront.country_choice'));
        $this->unchanged();
    }

    public function test_stale_review_disabled_markets_and_untrusted_totals_cannot_write_or_invoke_a_provider(): void
    {
        $this->choose('OM')->assertSuccessful(); $stale=$this->marker();
        $this->item->countryPrices()->updateExistingPivot('OM',['promo_price'=>'3.125']);
        $this->review('OM','QA','55123456',$stale)->assertStatus(409);
        $this->assertNotSame($stale,$this->marker());
        $this->review('OM','QA','55123456',['total'=>'0.00','currency'=>'AED','shipping_fee'=>'0'])->assertStatus(409);
        $this->review('QA','QA','55123456')->assertStatus(409);
        $this->postJson(route('checkout.store'),$this->marker()+['payment_method'=>'myfatoorah'])->assertStatus(409);
        $this->get(route('checkout.create'))->assertOk()->assertViewHas('deliveryReviewed',false);
        Country::findOrFail('OM')->update(['is_active'=>false]);
        $blocked=$this->review('OM','QA','55123456');
        $this->assertContains($blocked->getStatusCode(),[409,422]);
        $this->assertFalse((bool)$this->get(route('checkout.create'))->assertOk()->viewData('deliveryConfirmed'));
        $this->unchanged();
    }

    public function test_delivery_posts_require_csrf_including_json_and_a_valid_token_can_review(): void
    {
        $this->app->bind(PreventRequestForgery::class, fn ($app) => new class($app, $app->make('encrypter')) extends PreventRequestForgery {
            protected function runningUnitTests() { return false; }
        });
        $marker=$this->marker(); $token=session()->token();
        $this->postJson(route('checkout.delivery.country'),['country'=>'AE']+$marker)->assertStatus(419);
        $this->assertFalse(session()->has('storefront.delivery_confirmed'));
        $this->choose('AE',['_token'=>$token])->assertSuccessful();
        $location = route('checkout.delivery.location');
        $pin = ['latitude' => '25.32354', 'longitude' => '55.38774'];
        $this->postJson($location, $pin)->assertStatus(419);
        $this->postJson($location, $pin, ['X-CSRF-TOKEN' => $token])->assertOk();
        $this->review()->assertStatus(419)->assertSessionMissing('storefront.cart_city');
        $this->review('AE','QA','55123456',['_token'=>$token])->assertOk()->assertJsonPath('reviewed',true);
        $this->unchanged();
    }

    public function test_only_a_fresh_unchanged_ae_review_can_create_one_synthetic_cod_order(): void
    {
        $this->choose('AE')->assertSuccessful();
        $valid=['city'=>'Synthetic District','address'=>'Fixture 127, Test Street','postal_code'=>'00001'];
        $review=$this->review('AE','AE','0501234567',$valid)->assertOk()
            ->assertJsonPath('normalized_phone','+971501234567')->assertJsonPath('deliveryCanTestCod',true);
        $terminal=fn ($response) => $valid+['phone'=>$response->json('normalized_phone'),
            'storefront_market'=>'AE','cart_revision'=>$response->json('revision'),
            'idempotency_key'=>$response->json('deliveryOrderKey'),'payment_method'=>'cod'];
        $body=$terminal($review);
        $this->assertTrue(Str::isUuid($body['idempotency_key']));
        $target=route('checkout.store');
        foreach ([['phone'=>'+971509876543'],['city'=>'Dubai'],['address'=>'Different fixture address'],
            ['postal_code'=>'00002'],['idempotency_key'=>(string)Str::uuid()],['cart_revision'=>'obsolete'],
            ['payment_method'=>'myfatoorah']] as $changed) {
            $this->postJson($target,$changed+$body)->assertStatus(409);
            $this->assertSame(0,Order::count());
            $this->travel(20)->seconds(); // Exercise payment binding without hitting the genuine 5/min throttle.
        }
        $this->travel(11)->minutes();
        $this->postJson($target,$body)->assertStatus(409);
        $review2=$this->review('AE','AE','0501234567',$valid)->assertOk()->assertJsonPath('deliveryCanTestCod',true);
        $this->assertNotSame($review->json('deliveryOrderKey'),$review2->json('deliveryOrderKey'));
        $this->postJson($target,$body)->assertStatus(409); // A second review supersedes the original.
        $fresh=$terminal($review2);
        $this->post($target,$fresh)->assertRedirect(route('home'));
        $order=Order::sole();
        $this->assertSame(['AED','cod','24.80','5.25','30.05','+971501234567'],
            [$order->currency,$order->payment_method,$order->subtotal,$order->shipping_total,$order->total,$order->phone]);
        $this->assertEquals(5,$this->item->fresh()->stock);
        $this->postJson($target,$fresh)->assertStatus(409);
        $this->assertSame(1,Order::count()); $this->assertEquals(5,$this->item->fresh()->stock);
        Http::assertNothingSent(); Mail::assertNothingSent(); Queue::assertNothingPushed(); Notification::assertNothingSent();
    }

    public function test_flag_off_preserves_legacy_checkout_and_preview_endpoints_do_not_write(): void
    {
        config(['storefront_country.checkout_preview'=>false]);
        $this->postJson(route('checkout.delivery.country'),['country'=>'OM']+$this->marker())->assertNotFound();
        config(['storefront_country.cart_preview'=>false,'storefront_country.catalog_preview'=>false,'app.multi_country'=>false]);
        $this->get(route('checkout.create'))->assertOk()->assertViewIs('store.checkout');
        $this->postJson(route('checkout.delivery.review'),['delivery_country'=>'AE','phone'=>'55123456'])->assertNotFound();
        $this->assertFalse(session()->has('storefront.delivery_confirmed'));
        $this->unchanged();
    }
}
