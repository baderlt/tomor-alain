<?php

namespace Tests\Feature;

use App\Models\Country;
use App\Models\Setting;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class MarketCheckoutQueryBudgetTest extends TestCase
{
    use RefreshDatabase;

    public function test_delivery_page_prices_in_batches_and_never_reads_historical_or_private_payment_records(): void
    {
        config(['cache.default' => 'array', 'session.driver' => 'array', 'app.multi_country' => true,
            'storefront_country.catalog_preview' => true, 'storefront_country.cart_preview' => true,
            'storefront_country.checkout_preview' => true, 'storefront_country.geoip_source' => 'off']);
        Http::preventStrayRequests();
        $this->withCredentials()->withCookie(config('session.cookie'), $this->app['session']->driver()->getId());
        $this->seed(DatabaseSeeder::class);
        foreach (['currency', 'currency_code'] as $key) {
            Setting::where('key', $key)->update(['value' => 'AED']);
        }
        $om = Country::findOrFail('OM');
        $om->update(['is_active' => true, 'shipping_fee' => '0.215', 'free_shipping_threshold' => '900.000',
            'exchange_rate' => '0.10000000', 'free_shipping_cities' => ['Fixture City']]);

        $category = DB::table('categories')->value('id');
        $raw = [];
        for ($i = 0; $i < 120; $i++) {
            $variable = $i % 2 === 1;
            $name = 'delivery-perf-'.$i;
            $product = DB::table('products')->insertGetId(['category_id' => $category, 'slug' => $name,
                'sku' => $name, 'name_en' => $name, 'name_ar' => $name, 'name_fr' => $name, 'stock' => 10,
                'price' => '1.25', 'has_variants' => $variable, 'is_active' => true]);
            $variant = $variable ? DB::table('product_variants')->insertGetId(['product_id' => $product,
                'sku' => $name.'-v', 'name_en' => $name, 'name_ar' => $name, 'name_fr' => $name, 'stock' => 8,
                'price' => '10.00', 'is_active' => true]) : null;
            if ($variable) {
                DB::table('product_variant_country_prices')->insert([
                    'product_variant_id' => $variant, 'country_code' => 'OM', 'price' => '0.333']);
            }
            $raw[$product.':'.($variant ?? 'base')] = ['product_id' => $product, 'variant_id' => $variant,
                'quantity' => $variable ? 3 : 2];
        }
        // Start cold, including caches warmed by this synthetic seeder, to detect unintended credential reads.
        Cache::store('array')->flush();
        $small = array_slice($raw, 0, 12, true);
        $this->page($small);
        [$q12, $reads12] = $this->page($small);
        [$q120, $reads120] = $this->page($raw);
        $this->assertSame(12, $q12['items']->count());
        $this->assertSame(120, $q120['items']->count());
        $this->assertSame('7.494', $q12['subtotal']);
        $this->assertSame('74.940', $q120['subtotal']);
        $this->assertSame('75.155', $q120['total']);
        $this->assertSame($reads12, $reads120, 'Extra lines must not trigger extra reads in checkout.');
        $this->assertLessThanOrEqual(8, $reads120);
        fwrite(STDERR, PHP_EOL.'PHASE7_CHECKOUT_READS='.json_encode(['12' => $reads12, '120' => $reads120]).PHP_EOL);

        $post12 = $this->review($small, '7.709');
        $post120 = $this->review($raw, '75.155');
        $this->assertSame($post12, $post120);
        $this->assertLessThanOrEqual(14, $post120);
        fwrite(STDERR, PHP_EOL.'PHASE7_REVIEW_READS='.json_encode(['12' => $post12, '120' => $post120]).PHP_EOL);

        $om->update(['shipping_fee' => '0.876']);
        [$fresh] = $this->page($raw, 'QA');
        $this->assertSame('75.816', $fresh['total'], 'Another country cannot supply this delivery city.');
        [$free] = $this->page($raw, 'OM');
        $this->assertTrue($free['shipping']['city_free']);
        $this->assertSame('74.940', $free['total']);
        $this->assertSame(array_keys($raw), $free['items']->keys()->all());
        $this->assertEquals(10, DB::table('products')->where('id', reset($raw)['product_id'])->value('stock'));
        $this->assertSame(0, DB::table('orders')->count());
        Cache::store('array')->flush();
        [$ae] = $this->page($small, null, 'AE');
        $this->assertSame('AED', $ae['currency']);
        Http::assertNothingSent();
    }

    private function page(array $lines, ?string $cityCountry = null, string $code = 'OM'): array
    {
        $this->app->forgetScopedInstances();
        $this->withSession(['cart.items' => $lines, 'storefront.country_choice' => $code,
            'storefront.delivery_confirmed' => $code, 'locale' => 'en', 'storefront.cart_city' => $cityCountry ? [
                'code' => $cityCountry, 'name' => 'Fixture City',
            ] : null]);
        $this->app['session.store']->save(); // Persist this synthetic session before the middleware starts the next request.
        DB::flushQueryLog();
        DB::enableQueryLog();
        try {
            $response = $this->get(route('checkout.create'))->assertOk()->assertViewIs('store.market-delivery-checkout')
                ->assertSessionHas('cart.items', $lines);
            $quote = $response->viewData('marketCartQuote');
            $this->assertIsArray($quote);
            $this->assertSame($code === 'OM' ? 'OMR' : 'AED', $quote['currency']);
            $queries = array_column(DB::getQueryLog(), 'query');
            $this->assertReadOnlyPublicProjection($queries);
            return [$quote, count($queries)];
        } finally {
            DB::disableQueryLog();
        }
    }

    private function review(array $lines, string $expected): int
    {
        [$q] = $this->page($lines);
        $this->app->forgetScopedInstances();
        DB::flushQueryLog();
        DB::enableQueryLog();
        try {
            $this->postJson(route('checkout.delivery.review'), ['storefront_market' => 'OM',
                'delivery_country' => 'OM', 'contact_country' => 'QA', 'phone' => '55123456',
                'city' => 'Manual test city', 'address' => 'Synthetic address', 'cart_revision' => $q['revision']])
                ->assertOk()->assertJsonPath('country', 'OM')->assertJsonPath('currency', 'OMR')
                ->assertJsonPath('total', $expected)->assertSessionHas('cart.items', $lines);
            $queries = array_column(DB::getQueryLog(), 'query');
            $this->assertReadOnlyPublicProjection($queries);
            return count($queries);
        } finally {
            DB::disableQueryLog();
        }
    }

    private function assertReadOnlyPublicProjection(array $queries): void
    {
        $countryReads = 0;
        foreach ($queries as $sql) {
            $this->assertMatchesRegularExpression('/^\s*select\b/i', $sql, 'Delivery step must not write to SQL.');
            // The AE legacy-only bridge may query the public activation bit for its one method,
            // never the settings/keys or any other column. The rest of the budget stays strict.
            if (preg_match('/^select ["\x60]?is_active["\x60]? from ["\x60]?payment_methods["\x60]? where ["\x60]?code["\x60]? = \? limit 1$/i', trim($sql))) {
                continue;
            }
            $this->assertDoesNotMatchRegularExpression('/\b(?:orders|order_items|payment_methods|customers)\b/i', $sql,
                'No order history, customer records or payment credentials needed to collect delivery.');
            if (preg_match('/\bfrom\s+["\x60\[]?countries\b/i', $sql)) {
                $countryReads++;
                $projection = preg_replace('/\bcheckout_settings\s+is\s+null\b/i', 'missing_country_settings', $sql);
                $this->assertDoesNotMatchRegularExpression('/\*|\bcheckout_settings\b/i', $projection,
                    'A boolean country-settings presence projection is permitted; selecting ciphertext is not.');
            }
        }
        $this->assertSame(1, $countryReads);
    }
}
