<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Country;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Setting;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\TestCase;

class MarketCartShippingTest extends TestCase
{
    use RefreshDatabase;

    private Product $simple;
    private Product $parent;
    private ProductVariant $variant;
    private string $simpleKey;
    private string $variantKey;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Queue::fake();
        Mail::fake();
        $this->seed(DatabaseSeeder::class);
        config(['app.multi_country' => true, 'storefront_country.catalog_preview' => true,
            'storefront_country.cart_preview' => true, 'storefront_country.geoip_source' => 'off',
            'storefront_country.cloudflare_edges' => [], 'app.locale' => 'en']);
        app()->setLocale('en');
        // Model a single browser: Laravel's JSON test methods omit cookies by default.
        $this->withCredentials()->withCookie(config('session.cookie'), $this->app['session']->driver()->getId());
        foreach (['currency' => 'AED', 'currency_code' => 'AED', 'shipping_fee' => '5.25',
            'free_shipping_threshold' => '50.00', 'free_shipping_cities' => 'Dubai'] as $key => $value) {
            Setting::updateOrCreate(['key' => $key], ['value' => $value, 'group' => 'general']);
        }
        foreach ([['AE','5.25','50.00','Dubai'], ['QA','7.25','100.00','Doha'], ['OM','1.005','25.627','Muscat']] as [$code,$fee,$threshold,$city]) {
            Country::findOrFail($code)->update(['is_active' => true, 'shipping_fee' => $fee,
                'free_shipping_threshold' => $threshold, 'free_shipping_cities' => [$city], 'exchange_rate' => null]);
        }
        $category = Category::active()->firstOrFail();
        $make = fn ($sku, $price, $promo, $hasVariants) => Product::create([
            'category_id' => $category->id, 'slug' => $sku, 'sku' => $sku, 'name_ar' => $sku,
            'name_en' => $sku, 'name_fr' => $sku, 'price' => $price, 'promo_price' => $promo,
            'has_variants' => $hasVariants, 'stock' => $hasVariants ? 0 : 20, 'is_active' => true,
        ]);
        $this->simple = $make('quote-simple', '12.40', '10.25', false);
        $this->parent = $make('quote-variant', '80.00', null, true);
        $this->variant = $this->parent->variants()->create([
            'name_ar' => 'Box', 'name_fr' => 'Box', 'name_en' => 'Box', 'sku' => 'quote-variant-box',
            'price' => '6.50', 'promo_price' => '5.25', 'stock' => 15, 'is_active' => true,
        ]);
        foreach ([[$this->simple,'QA','22.33',null],[$this->simple,'OM','3.597','3.129'],
            [$this->variant,'QA','9.99','0.00'],[$this->variant,'OM','6.456',null],
            [$this->parent,'OM','42.019',null]] as [$owner,$code,$regular,$promo]) {
            $owner->countryPrices()->attach($code,['price' => $regular, 'promo_price' => $promo]);
        }
        $this->simpleKey = $this->simple->id.':base';
        $this->variantKey = $this->parent->id.':'.$this->variant->id;
    }

    private function storedCart(): array
    {
        return [
            $this->simpleKey => ['product_id' => $this->simple->id, 'variant_id' => null, 'quantity' => 2],
            $this->variantKey => ['product_id' => $this->parent->id, 'variant_id' => $this->variant->id, 'quantity' => 3],
        ];
    }

    private function select(string $code): void
    {
        $body = ['country' => $code];
        if (session('cart.items', []) !== []) {
            $before = $this->quote();
            $body += $this->marker($before['code'], $before);
        }
        $this->post('/storefront/country', $body, ['Accept' => 'application/json'])
            ->assertNoContent()->assertSessionHas('storefront.country_choice', $code);
    }

    private function cart(string $query = '')
    {
        return $this->get('/cart'.$query)->assertOk();
    }

    private function quote(string $query = ''): array
    {
        return $this->cart($query)->viewData('marketCartQuote');
    }

    private function marker(string $market, array $q): array
    {
        $this->assertNotEmpty($q['revision']);
        return ['storefront_market' => $market, 'cart_revision' => $q['revision']];
    }

    public function test_same_legacy_cart_requotes_ae_qa_om_ae_without_changing_stock_snapshot_or_quantities(): void
    {
        $raw = $this->storedCart();
        $this->withSession(['cart.items' => $raw]);
        $historic = Order::create(['number'=>'SYNTH-P6', 'public_token'=>str_repeat('x',64),
            'customer_name'=>'Fixture', 'phone'=>'+971501234567', 'city'=>'Dubai', 'address'=>'Fixture',
            'locale'=>'en', 'status'=>'confirmed','payment_method'=>'cod','payment_status'=>'paid',
            'currency'=>'AED','subtotal'=>'8.60','shipping_total'=>'1.25','total'=>'9.85','discount_total'=>0]);
        $line = $historic->items()->create(['product_id'=>$this->simple->id,'sku'=>$this->simple->sku,
            'product_name'=>'Historical', 'quantity'=>2,'unit_price'=>'4.30','line_total'=>'8.60']);
        $oldOrder = $historic->fresh()->getRawOriginal(); $oldLine = $line->fresh()->getRawOriginal();
        $prior = null;
        foreach ([
            ['AE','AED','10.25','5.25','36.25','5.25','41.50'],
            ['QA','QAR','22.33','0.00','44.66','7.25','51.91'],
            ['OM','OMR','3.129','6.456','25.626','1.005','26.631'],
            ['AE','AED','10.25','5.25','36.25','5.25','41.50'],
        ] as [$code,$currency,$price,$vp,$sub,$shipping,$total]) {
            $this->select($code);
            $page = $this->cart();
            $q = $page->viewData('marketCartQuote');
            $this->assertSame([$code,$currency,5,$sub,$shipping,$total], [$q['code'],$q['currency'],$q['count'],$q['subtotal'],$q['shipping']['fee'],$q['total']]);
            $this->assertSame($price, $q['items']->get($this->simpleKey)['price']);
            $this->assertSame($vp, $q['items']->get($this->variantKey)['price']);
            $this->assertTrue($q['available']);
            $this->assertSame($raw, session('cart.items'));
            if ($prior !== null) {
                $this->assertNotSame($prior, $q['revision']);
                $notice = $page->viewData('marketCartNotice');
                $this->assertNotEmpty($notice); $page->assertSee($notice);
            }
            $prior = $q['revision'];
        }
        $this->assertEquals(20, $this->simple->fresh()->stock);
        $this->assertEquals(15, $this->variant->fresh()->stock);
        $this->assertSame(1, Order::count());
        $this->assertSame($oldOrder, $historic->fresh()->getRawOriginal());
        $this->assertSame($oldLine, $line->fresh()->getRawOriginal());
        Http::assertNothingSent(); Mail::assertNothingSent(); Queue::assertNothingPushed();
    }

    public function test_shipping_uses_exact_country_thresholds_and_never_reuses_another_markets_city(): void
    {
        $this->withSession(['cart.items' => $this->storedCart()]);
        $this->select('OM');
        $plain = $this->quote();
        $this->assertSame('0.001', $plain['shipping']['remaining']);
        foreach (['?city=Muscat', '?city=Muscat&city_country=QA','?city=Doha&city_country=OM'] as $query) {
            $this->assertSame('1.005', $this->quote($query)['shipping']['fee']);
        }
        $city = $this->quote('?city=Muscat&city_country=OM');
        $this->assertTrue($city['shipping']['city_free']);
        $this->assertSame('0.000', $city['shipping']['fee']);
        $this->assertSame('25.626', $city['total']);
        $this->assertSame('1.005', $this->quote('?city=Sohar&city_country=OM')['shipping']['fee']);
        Country::findOrFail('OM')->update(['free_shipping_threshold' => '25.626']);
        $this->assertSame('0.000', $this->quote()['shipping']['fee']);
        Country::findOrFail('OM')->update(['free_shipping_threshold' => '25.625']);
        $this->assertSame('0.000', $this->quote()['shipping']['fee']);
        $this->select('QA');
        $this->assertSame('7.25', $this->quote('?city=Muscat&city_country=OM')['shipping']['fee']);
        $this->assertSame('0.00', $this->quote('?city=Doha&city_country=QA')['shipping']['fee']);
        Http::assertNothingSent();
    }

    public function test_cart_and_drawer_keep_the_original_layout_for_local_converted_and_unavailable_lines(): void
    {
        config(['storefront_country.checkout_preview' => true]);
        $this->withSession(['cart.items' => $raw = $this->storedCart()]);
        $this->select('OM');
        $this->variant->countryPrices()->detach('OM');
        $market = Country::findOrFail('OM');
        $market->update(['exchange_rate' => '0.10000000']);
        $seen = $this->cart();
        $converted = $seen->viewData('marketCartQuote');
        // Local promo wins (3.129 OMR); only the variant without a local row converts (5.25 AED).
        $this->assertSame('3.129', $converted['items'][$this->simpleKey]['price']);
        $this->assertSame('0.525', $converted['items'][$this->variantKey]['price']);
        $seen->assertSee('modern-cart-layout')->assertSee('drawer-items')->assertSee('0.525 OMR')
            ->assertDontSee(__('store-cart-market.unpriced'));
        $market->update(['exchange_rate' => null]);
        $page = $this->cart();
        $unpriced = $page->viewData('marketCartQuote');
        $this->assertNull($unpriced['total']);
        $this->assertNull($unpriced['items'][$this->variantKey]['price']);
        $dom = new \DOMDocument();
        @$dom->loadHTML('<?xml encoding="UTF-8">'.$page->getContent());
        $xpath = new \DOMXPath($dom);
        foreach (['modern-cart-item', 'drawer-item'] as $rowClass) {
            $this->assertSame(2, $xpath->query("//article[@class='".$rowClass."']")->length);
            $bad = "//article[@class='".$rowClass."' and @data-market-cart-key='".$this->variantKey."']";
            $this->assertStringContainsString(__('store-cart-market.unpriced'), $xpath->query($bad)->item(0)->textContent);
            $this->assertStringNotContainsString('0.000 OMR', $xpath->query($bad)->item(0)->textContent);
            $this->assertSame(1, $xpath->query($bad."//form[.//input[@value='DELETE']]")->length);
            $good = "//article[@class='".$rowClass."' and @data-market-cart-key='".$this->simpleKey."']";
            $this->assertStringContainsString('3.129 OMR', $xpath->query($good)->item(0)->textContent);
        }
        foreach (['modern-order-summary','drawer-summary'] as $summary) {
            $selector = "//*[@class='".$summary."']";
            $this->assertSame(1, $xpath->query($selector."//button[@disabled and @aria-disabled='true']")->length);
            $this->assertSame(0, $xpath->query($selector."//a[contains(@href,'/checkout')]")->length);
        }
        $this->assertSame(1, $xpath->query("//*[@data-mobile-cart]")->length);
        $this->assertSame($raw, session('cart.items'));
        Http::assertNothingSent(); Mail::assertNothingSent(); Queue::assertNothingPushed();
    }

    public function test_unpriced_or_disabled_variant_is_retained_with_no_partial_total_and_no_payment(): void
    {
        $this->withSession(['cart.items' => $raw = $this->storedCart()]);
        $this->select('OM');
        $old = $this->quote();
        $this->variant->countryPrices()->detach('OM');
        $missing = $this->quote();
        $this->assertNotSame($old['revision'], $missing['revision']);
        $this->assertFalse($missing['available']);
        $this->assertNull($missing['total']);
        $this->assertSame(5,$missing['count']);
        $unquoted = $missing['items']->get($this->variantKey);
        $this->assertSame(3,$unquoted['quantity']);
        $this->assertFalse($unquoted['available']);
        $this->assertNull($unquoted['price']); // Never silently use the parent OM price of 42.019.
        $this->assertSame($raw, session('cart.items'));
        $this->postJson(route('checkout.store'), $this->marker('OM',$missing) + ['payment_method'=>'cod'])->assertStatus(409);
        $this->select('QA');
        $this->variant->update(['is_active' => false]);
        $inactive = $this->quote();
        $this->assertFalse($inactive['items']->get($this->variantKey)['available']);
        $this->assertNull($inactive['total']);
        $this->assertSame($raw, session('cart.items'));
        $this->assertSame(0, Order::count());
        Http::assertNothingSent();
    }

    public function test_mutations_require_same_explicit_market_and_current_revision_and_cannot_set_prices(): void
    {
        $this->withSession(['cart.items' => $raw = $this->storedCart()]);
        $implicit = $this->quote('?country=QA');
        $this->patchJson(route('cart.update',$this->simpleKey).'?country=QA',
            $this->marker('QA',$implicit) + ['quantity'=>1])->assertStatus(409);
        $this->select('QA'); $qa = $this->quote();
        $this->select('OM'); $om = $this->quote();
        $update = route('cart.update', $this->simpleKey);
        foreach ([$this->marker('QA',$qa),$this->marker('OM',$qa),['storefront_market'=>'OM']] as $invalid) {
            $this->patchJson($update, $invalid+['quantity'=>1])->assertStatus(409);
            $this->assertSame($raw, session('cart.items'));
        }
        $this->patchJson($update.'?'.http_build_query($this->marker('OM',$om)), ['quantity'=>1])->assertStatus(409);
        $valid = $this->marker('OM',$om);
        $response=$this->patchJson($update, $valid+['quantity'=>1,'price'=>'0.01','currency'=>'AED','total'=>'0.01']);
        if ($response->getStatusCode() === 422 || $response->getStatusCode() === 409) {
            $this->assertSame($raw, session('cart.items'));
            $response = $this->patchJson($update, $this->marker('OM',$this->quote()) + ['quantity'=>1]);
        }
        $response->assertOk()->assertJsonPath('count', 4)->assertJsonPath('formatted_subtotal', '22.497 OMR');
        $this->assertSame('22.497', $this->quote()['subtotal']);
        $this->patchJson($update, $valid + ['quantity'=>2])->assertStatus(409);
        $this->assertSame(1, session('cart.items')[$this->simpleKey]['quantity']);
        $this->simple->countryPrices()->updateExistingPivot('OM',['promo_price'=>'3.128']);
        $new = $this->quote();
        $this->assertSame('22.496',$new['subtotal']);
        $quantity = $new['items']->get($this->simpleKey)['quantity'];
        $this->assertSame(1,$quantity); $this->assertSame(0,Order::count());
        $this->assertEquals(20,$this->simple->fresh()->stock);
        Http::assertNothingSent();
    }

    public function test_nonempty_cart_market_selection_is_compare_and_swap_and_disabled_market_cannot_mutate(): void
    {
        $this->withSession(['cart.items' => $raw = $this->storedCart()]);
        $this->select('QA'); $qa = $this->quote();
        $this->postJson('/storefront/country',['country'=>'OM'])->assertStatus(409);
        $this->postJson('/storefront/country',['country'=>'OM','cart_revision'=>$qa['revision']])->assertStatus(409);
        $this->postJson('/storefront/country',['country'=>'OM'] + $this->marker('QA',$qa))->assertNoContent();
        $this->postJson('/storefront/country',['country'=>'AE'] + $this->marker('QA',$qa))->assertStatus(409);
        $this->assertSame('OM',session('storefront.country_choice'));
        $this->post('/storefront/country', ['country'=>'QA'] + $this->marker('OM',$this->quote()),
            ['Referer'=>route('cart.index')])->assertRedirect(route('cart.index'));
        $this->post('/storefront/country', ['country'=>'OM'] + $this->marker('QA',$this->quote()),
            ['Referer'=>'https://outside.invalid/cart'])->assertRedirect(route('home'));
        $om = $this->quote();
        Country::findOrFail('OM')->update(['is_active'=>false]);
        $this->deleteJson(route('cart.destroy',$this->simpleKey),$this->marker('OM',$om))->assertStatus(409);
        $this->assertSame($raw,session('cart.items'));
        $this->assertNotSame('OM',$this->quote()['code']);
        Http::assertNothingSent();
    }

    public function test_two_cookie_jars_do_not_share_items_city_or_prices(): void
    {
        $name=config('session.cookie'); $a=Str::random(40); $b=Str::random(40);
        $visit=function ($id) use($name) {
            $this->app['session']->driver()->flush();
            $this->withCookie($name,$id);
        };
        foreach ([[$a,'OM',2],[$b,'QA',1]] as [$id,$code,$quantity]) {
            $visit($id);
            $this->get('/cart')->assertOk()->assertSessionMissing('storefront.country_choice');
            $this->select($code);
            $quote=$this->quote();
            $this->assertEquals(0,$quote['count']);
            $added=$this->postJson(route('cart.store',$this->simple),
                $this->marker($code,$quote)+['quantity'=>$quantity])->assertOk()
                ->assertJsonPath('count',$quantity)
                ->assertJsonPath('subtotal',$code === 'OM' ? '6.258' : '22.33')
                ->assertJsonPath('total',$code === 'OM' ? '7.263' : '29.58');
            $this->assertNotSame($quote['revision'],$added->json('revision'));
            $this->assertStringContainsString($this->simple->slug,$added->json('html'));
        }
        $visit($a);
        $om=$this->quote('?city=Muscat&city_country=OM');
        $this->assertSame(['OM',2,'6.258','0.000'],[$om['code'],$om['count'],$om['subtotal'],$om['shipping']['fee']]);
        $visit($b);
        $qa=$this->quote();
        $this->assertSame(['QA',1,'22.33','7.25'],[$qa['code'],$qa['count'],$qa['subtotal'],$qa['shipping']['fee']]);
        $this->assertNotSame($om['revision'],$qa['revision']);
        Http::assertNothingSent();
    }

    public function test_get_shipping_estimate_does_not_persist_but_confirmed_post_is_scoped_and_invalidates_stale_forms(): void
    {
        $this->withSession(['cart.items' => $raw = $this->storedCart()]);
        $this->select('OM');
        $base = $this->quote();
        $version = session('storefront.cart_version');
        $review = $this->cart('?city=Muscat&city_country=OM')
            ->assertSessionMissing('storefront.cart_city');
        $this->assertSame('0.000', $review->viewData('marketCartQuote')['shipping']['fee']);
        $this->assertSame($base['revision'], $review->viewData('marketCartRevision'));
        $this->assertSame($version, session('storefront.cart_version'));
        $this->assertSame($base['revision'], $this->quote()['revision']);
        $oldMarker = $this->marker('OM', $base);
        $endpoint = route('cart.estimate');
        $this->postJson($endpoint, $oldMarker + ['city'=>'Muscat','city_country'=>'QA'])
            ->assertStatus(409)->assertSessionMissing('storefront.cart_city');
        $this->postJson($endpoint, $oldMarker + ['city'=>'Muscat','city_country'=>'OM'])
            ->assertOk()->assertJsonPath('shipping.fee', '0.000')
            ->assertSessionHas('storefront.cart_city',['code'=>'OM','name'=>'Muscat']);
        $saved = $this->quote();
        $this->assertNotSame($base['revision'], $saved['revision']);
        $this->assertSame('0.000', $saved['shipping']['fee']);
        $this->postJson($endpoint, $oldMarker + ['city'=>'Sohar','city_country'=>'OM'])
            ->assertStatus(409)->assertSessionHas('storefront.cart_city.name','Muscat');
        $this->select('QA');
        $this->cart()->assertSessionMissing('storefront.cart_city');
        $this->assertSame('7.25',$this->quote()['shipping']['fee']);
        $this->assertSame($raw,session('cart.items'));
        Http::assertNothingSent();
    }

    public function test_explicit_ae_cod_refuses_a_quote_that_disagrees_with_the_legacy_shipping_charge(): void
    {
        $this->withSession(['cart.items' => $raw = $this->storedCart()]);
        $this->select('AE');
        // The AE quote uses legacy shipping until the first country settings save.
        Country::findOrFail('AE')->forceFill(['shipping_fee'=>'9.25','checkout_settings'=>[]])->save();
        $q = $this->quote();
        $this->assertSame('9.25',$q['shipping']['fee']);
        $this->postJson(route('checkout.store'), $this->marker('AE', $q) + [
            'idempotency_key'=>(string) Str::uuid(), 'customer_name'=>'Synthetic Cart Fixture',
            'phone'=>'+971501234567','city'=>'Al Ain','address'=>'Testing only','payment_method'=>'cod',
        ])->assertStatus(409);
        $this->assertSame(0,Order::count());
        $this->assertSame($raw,session('cart.items'));
        $this->assertEquals(20,$this->simple->fresh()->stock);
        $this->assertEquals(15,$this->variant->fresh()->stock);
        Http::assertNothingSent(); Mail::assertNothingSent(); Queue::assertNothingPushed();
    }

    public function test_phase_six_off_keeps_phase_five_guard_and_flag_off_keeps_existing_aed_cart_contract(): void
    {
        config(['storefront_country.cart_preview'=>false]);
        $this->select('OM');
        $this->get('/cart')->assertOk()->assertViewIs('store.market-unavailable');
        $this->postJson(route('cart.store',$this->simple), ['quantity'=>1,'storefront_market'=>'OM'])->assertStatus(409);
        config(['app.multi_country'=>false, 'storefront_country.catalog_preview'=>false]);
        $this->postJson(route('cart.store',$this->simple), ['quantity'=>2])
            ->assertOk()->assertJsonPath('count',2)->assertJsonPath('formatted_subtotal','20.50 AED');
        $this->get('/cart')->assertOk()->assertViewIs('store.cart')->assertSee('20.50');
        $this->assertSame(0,Order::count());
        Http::assertNothingSent();
    }
}
