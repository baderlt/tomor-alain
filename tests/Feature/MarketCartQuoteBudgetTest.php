<?php

namespace Tests\Feature;

use App\Models\Country;
use App\Models\Setting;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class MarketCartQuoteBudgetTest extends TestCase
{
    use RefreshDatabase;

    public function test_mixed_basket_queries_do_not_grow_and_live_prices_refresh_without_losing_rows(): void
    {
        config(['cache.default' => 'array', 'session.driver' => 'array', 'app.multi_country' => true,
            'storefront_country.catalog_preview' => true, 'storefront_country.cart_preview' => true,
            'storefront_country.geoip_source' => 'off', 'storefront_country.cloudflare_edges' => []]);
        Http::preventStrayRequests();
        $this->seed(DatabaseSeeder::class);
        foreach (['currency', 'currency_code'] as $key) {
            Setting::where('key', $key)->firstOrFail()->update(['value' => 'AED']);
        }
        $om = Country::findOrFail('OM');
        $om->update(['is_active' => true, 'exchange_rate' => '0.10000000', 'shipping_fee' => '0.125',
            'free_shipping_threshold' => '400.000', 'free_shipping_cities' => []]);

        $raw = [];
        $category = DB::table('categories')->value('id');
        for ($i = 0; $i < 120; $i++) {
            $name = 'perf-cart-'.$i;
            $variable = $i % 4 >= 2;
            $product = DB::table('products')->insertGetId(['category_id' => $category, 'name_ar' => $name,
                'name_fr' => $name, 'name_en' => $name, 'slug' => $name, 'sku' => $name, 'stock' => 9,
                'has_variants' => $variable, 'is_active' => true, 'price' => '12.35']);
            $variant = $variable ? DB::table('product_variants')->insertGetId(['product_id' => $product,
                'sku' => $name.'-v', 'name_en' => $name, 'name_ar' => $name, 'name_fr' => $name,
                'price' => '33.33', 'is_active' => true, 'stock' => 7]) : null;
            if ($i % 2 === 0) {
                DB::table($variable ? 'product_variant_country_prices' : 'product_country_prices')->insert([
                    ($variable ? 'product_variant_id' : 'product_id') => $variant ?? $product,
                    'country_code' => 'OM', 'price' => $variable ? '0.555' : '1.111',
                ]);
            }
            $raw[$product.':'.($variant ?? 'base')] = ['product_id' => $product, 'variant_id' => $variant, 'quantity' => 2];
        }

        // Warm common navigation/config caches without ever loading production Redis.
        $this->readCart([]);
        $short = array_slice($raw, 0, 12, true);
        [$small, $smallReads] = $this->readCart($short);
        [$big, $bigReads] = $this->readCart($raw);
        $this->assertSame('37.404', $small['subtotal']);
        $this->assertSame('374.040', $big['subtotal']);
        $this->assertSame('374.165', $big['total']);
        $this->assertSame(120, $big['items']->count());
        $this->assertSame($smallReads['all'], $bigReads['all'], 'More cart lines must not cause additional reads.');
        foreach ([$smallReads, $bigReads] as $reads) {
            $this->assertSame(1, $reads['product_prices']);
            $this->assertSame(1, $reads['variant_prices']);
            $this->assertSame(1, $reads['countries']);
        }
        fwrite(STDERR, PHP_EOL.'PHASE6_CART_READS='.json_encode(['12' => $smallReads, '120' => $bigReads]).PHP_EOL);

        $om->update(['exchange_rate' => '0.20000000', 'shipping_fee' => '0.777', 'free_shipping_threshold' => '500.000']);
        [$after] = $this->readCart($raw);
        $this->assertSame('648.120', $after['subtotal']);
        $this->assertSame('648.120', $after['total']);
        $om->update(['free_shipping_threshold' => '1000.000']);
        [$changed] = $this->readCart($raw);
        $this->assertSame('648.897', $changed['total']);

        $id = reset($raw)['product_id'];
        $extra = $id.':900000000';
        $stale = $raw + [$extra => ['product_id' => $id, 'variant_id' => 900000000, 'quantity' => 2]];
        [$blocked, $reads] = $this->readCart($stale);
        $this->assertSame(121, $blocked['items']->count());
        $this->assertFalse($blocked['items']->get($extra)['available']);
        $this->assertNull($blocked['subtotal']);
        $this->assertNull($blocked['total']);
        $this->assertSame($bigReads['all'], $reads['all']);
        $this->assertEquals(9, DB::table('products')->where('id', $id)->value('stock'));
        $this->assertSame(0, DB::table('orders')->count());
        Http::assertNothingSent();
    }

    private function readCart(array $lines): array
    {
        $this->app->forgetScopedInstances();
        $this->withSession(['cart.items' => $lines, 'storefront.country_choice' => 'OM', 'locale' => 'en']);
        DB::flushQueryLog();
        DB::enableQueryLog();
        try {
            $response = $this->get('/cart')->assertOk()->assertSessionHas('cart.items', $lines);
            $quote = $response->viewData('marketCartQuote');
            $this->assertIsArray($quote);
            $queries = array_column(DB::getQueryLog(), 'query');
            $reads = array_values(array_filter($queries, static fn ($q) => preg_match('/^\s*select\b/i', $q)));
            $this->assertCount(count($queries), $reads, 'Quoting must not issue writes.');
            $from = static fn (string $table) => count(array_filter($reads,
                static fn ($q) => preg_match('/\bfrom\s+["`\[]?'.$table.'\b/i', $q)));
            return [$quote, ['all' => count($reads), 'product_prices' => $from('product_country_prices'),
                'variant_prices' => $from('product_variant_country_prices'), 'countries' => $from('countries')]];
        } finally {
            DB::disableQueryLog();
        }
    }
}
