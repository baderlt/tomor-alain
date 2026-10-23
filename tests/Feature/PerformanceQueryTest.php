<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Support\StorefrontCache;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class PerformanceQueryTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['cache.default' => 'array', 'session.driver' => 'array']);
        $this->seed(DatabaseSeeder::class);
    }

    public function test_storefront_query_budgets(): void
    {
        $product = Product::where('slug', 'amber-candle')->firstOrFail();
        $variantProduct = Product::where('slug', 'atlas-pure-honey')->firstOrFail();

        $homeCold = $this->queriesFor(fn () => $this->get(route('home'))->assertOk(), true);
        $homeWarm = $this->queriesFor(fn () => $this->get(route('home'))->assertOk());
        $this->assertTrue(Cache::has(StorefrontCache::HOME_KEY));
        $catalog = $this->queriesFor(fn () => $this->get(route('products.index'))->assertOk(), true);
        $detail = $this->queriesFor(fn () => $this->get(route('products.show', $variantProduct))->assertOk(), true);

        $this->post(route('cart.store', $product), ['quantity' => 1])->assertRedirect();
        $cart = $this->queriesFor(fn () => $this->get(route('cart.index'))->assertOk(), true);
        $checkout = $this->queriesFor(fn () => $this->get(route('checkout.create'))->assertOk(), true);

        $metrics = compact('homeCold', 'homeWarm', 'catalog', 'detail', 'cart', 'checkout');
        fwrite(STDERR, PHP_EOL.'QUERY_METRICS='.json_encode($metrics).PHP_EOL);

        $this->assertLessThanOrEqual(12, $homeCold);
        $this->assertLessThanOrEqual(2, $homeWarm);
        $this->assertLessThanOrEqual(8, $catalog);
        $this->assertLessThanOrEqual(9, $detail);
        $this->assertLessThanOrEqual(5, $cart);
        $this->assertLessThanOrEqual(5, $checkout);
    }

    private function queriesFor(callable $request, bool $flushCache = false): int
    {
        if ($flushCache) {
            Cache::flush();
        }
        DB::flushQueryLog();
        DB::enableQueryLog();
        $request();
        $count = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $count;
    }
}
