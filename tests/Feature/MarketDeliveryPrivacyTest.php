<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Order;
use App\Models\PaymentMethod;
use App\Models\Product;
use App\Models\Setting;
use App\Services\Storefront\MarketCart;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Tests\TestCase;

class MarketDeliveryPrivacyTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        $this->seed(DatabaseSeeder::class);
        config(['app.multi_country'=>true,'storefront_country.catalog_preview'=>true,'storefront_country.cart_preview'=>true,
            'storefront_country.checkout_preview'=>true,'storefront_country.geoip_source'=>'off','storefront_country.cloudflare_edges'=>[]]);
        foreach (['currency'=>'AED','currency_code'=>'AED','shipping_fee'=>'0','free_shipping_threshold'=>'','free_shipping_cities'=>''] as $k=>$v) {
            Setting::updateOrCreate(['key'=>$k],['value'=>$v,'group'=>'general']);
        }
        $this->withCredentials()->withCookie(config('session.cookie'),$this->app['session']->driver()->getId());
    }

    private function basket(): array
    {
        $items = []; $products = [];
        foreach ([10,20] as $price) {
            $p = Product::create(['category_id'=>Category::firstOrFail()->id,'name_ar'=>'Fixture','name_en'=>'Fixture','name_fr'=>'Fixture',
                'slug'=>'review-'.$price,'sku'=>'review-'.$price,'price'=>$price,'stock'=>7,'is_active'=>true,'has_variants'=>false]);
            $products[]=$p; $items[$p->id.':base']=['product_id'=>$p->id,'variant_id'=>null,'quantity'=>1];
        }
        $this->withSession(['cart.items'=>$items,'storefront.country_choice'=>'AE','storefront.delivery_confirmed'=>'AE']);
        return [$products,$items];
    }

    public function test_unchanged_total_with_swapped_line_prices_cannot_save_a_stale_shipping_draft(): void
    {
        [$p,$items] = $this->basket();
        $this->withSession(['storefront.cart_city'=>['code'=>'AE','name'=>'Original city'],'storefront.cart_version'=>4]);
        $r=Request::create('/checkout/delivery/review','POST'); $r->setLaravelSession(app('session.store'));
        $cart=app(MarketCart::class); $q=$cart->state($r);
        $this->assertSame('30.00',$q['subtotal']);
        $p[0]->update(['price'=>11]); $p[1]->update(['price'=>19]);
        try { $cart->acceptReviewedCity($r,'AE','New city'); $this->fail('Stale itemized prices must fail.'); }
        catch (HttpExceptionInterface $e) { $this->assertSame(409,$e->getStatusCode()); }
        $this->assertSame('Original city',session('storefront.cart_city.name'));
        $this->assertSame(4,session('storefront.cart_version'));
        $this->assertSame($items,session('cart.items'));
        $this->assertSame(0,Order::count());
    }

    public function test_query_is_never_saved_and_failed_final_form_does_not_flash_private_address_or_contact(): void
    {
        [, $items]=$this->basket();
        $page=$this->get(route('checkout.create').'?phone=secret-query-contact&latitude=19.123456')->assertOk();
        $this->assertSame(route('checkout.create'),session('_previous.url'));
        $this->assertStringNotContainsString('secret-query-contact',serialize(session()->all()));
        $v=$this->postJson(route('checkout.delivery.review'),['delivery_country'=>'AE','contact_country'=>'AE',
            'phone'=>'0501234567','city'=>'Al Ain','area'=>'Fixture District','address'=>'Fixture road',
            'storefront_market'=>'AE','cart_revision'=>$page->viewData('marketCartRevision')])->assertOk();
        $this->assertTrue($v->json('deliveryCanTestCod'));
        PaymentMethod::where('code','cod')->update(['is_active'=>false]);
        $this->post(route('checkout.store'),['payment_method'=>'cod','phone'=>'+971501234567','city'=>'Al Ain',
            'address'=>"Fixture District\r\nFixture road",'storefront_market'=>'AE','cart_revision'=>$v->json('revision'),
            'idempotency_key'=>$v->json('deliveryOrderKey')])->assertStatus(409)->assertSessionMissing('_old_input'); // COD was explicitly disabled after the review.
        $state=serialize(session()->all());
        foreach (['Fixture District','Fixture road','501234567','19.123456'] as $private) { $this->assertStringNotContainsString($private,$state); }
        $this->assertSame($items,session('cart.items')); $this->assertSame(0,Order::count());
        Http::assertNothingSent();
    }
}
