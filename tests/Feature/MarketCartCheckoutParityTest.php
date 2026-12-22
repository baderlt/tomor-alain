<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Order;
use App\Models\Product;
use App\Models\Setting;
use App\Services\OrderService;
use App\Services\Storefront\MarketCart;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Tests\TestCase;

class MarketCartCheckoutParityTest extends TestCase
{
    use RefreshDatabase;

    public function test_changed_itemized_prices_rollback_even_when_total_and_shipping_are_identical(): void
    {
        Http::preventStrayRequests();
        $this->seed(DatabaseSeeder::class);
        foreach (['currency'=>'AED','currency_code'=>'AED','shipping_fee'=>'0','free_shipping_threshold'=>'','free_shipping_cities'=>''] as $k=>$v) {
            Setting::updateOrCreate(['key'=>$k], ['value'=>$v, 'group'=>'general']);
        }
        $products = [];
        foreach ([10, 20] as $price) {
            $products[] = Product::create(['category_id'=>Category::firstOrFail()->id, 'name_ar'=>'Fixture', 'name_en'=>'Fixture',
                'name_fr'=>'Fixture', 'slug'=>'parity-'.$price, 'sku'=>'parity-'.$price,'price'=>$price,
                'stock'=>4,'is_active'=>true,'has_variants'=>false]);
        }
        $raw = []; $reviewed = collect();
        foreach ($products as $i=>$p) {
            $raw[$p->id.':base'] = ['product_id'=>$p->id,'variant_id'=>null,'quantity'=>1];
            $reviewed->put($p->id.':base', ['price'=>($i === 0 ? '10.00':'20.00'),'total'=>($i === 0 ? '10.00':'20.00'),'quantity'=>1]);
        }
        $q = ['items'=>$reviewed, 'subtotal'=>'30.00', 'shipping'=>['fee'=>'0.00'], 'total'=>'30.00'];
        $this->withSession(['cart.items'=>$raw]);
        $request = Request::create('/checkout','POST');
        $request->setLaravelSession(app('session.store'));
        $payload = ['phone'=>'+971501234567','city'=>'Dubai','address'=>'Fixture','customer_name'=>'Fixture','payment_method'=>'cod'];
        $amounts = [11,19]; foreach ($products as $i=>$p) { $p->update(['price'=>$amounts[$i]]); }
        $before = Order::count();
        try {
            app(MarketCart::class)->createMatchingTestOrder($request,$q,app(OrderService::class),$payload,(string) Str::uuid());
            $this->fail('A different unit price must not commit, even if the order total stayed the same.');
        } catch (HttpExceptionInterface $e) { $this->assertSame(409, $e->getStatusCode()); }
        $this->assertSame($before, Order::count());
        $this->assertSame([4,4], array_map(fn ($p) => $p->fresh()->stock, $products));
        $this->assertSame($raw,$request->session()->get('cart.items'));
        foreach ($products as $i=>$p) { $p->update(['price'=>($i === 0 ? 10 : 20)]); }
        $order = app(MarketCart::class)->createMatchingTestOrder($request,$q,app(OrderService::class),$payload,(string) Str::uuid());
        $this->assertTrue($order->wasRecentlyCreated);
        $this->assertSame('30.00',$order->total);
        $this->assertSame($before+1, Order::count());
        $this->assertSame([3,3], array_map(fn ($p) => $p->fresh()->stock, $products));
        $this->assertFalse($request->session()->has('cart.items'));
        Http::assertNothingSent();
    }
}
