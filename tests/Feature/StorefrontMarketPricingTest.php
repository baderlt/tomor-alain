<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Country;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Setting;
use App\Models\User;
use App\Services\CartService;
use App\Services\OrderService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\TestCase;

class StorefrontMarketPricingTest extends TestCase
{
    use RefreshDatabase;

    private Category $category;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        Mail::fake();
        Http::preventStrayRequests();
        $this->seed(DatabaseSeeder::class);
        config(['app.multi_country' => true, 'storefront_country.catalog_preview' => true,
            'storefront_country.geoip_source' => 'off', 'storefront_country.cloudflare_edges' => [],
            'app.locale' => 'en', 'cache.default' => 'array']);
        app()->setLocale('en');
        foreach (['currency', 'currency_code'] as $key) {
            Setting::where('key', $key)->firstOrFail()->update(['value' => 'AED']);
        }
        Country::whereKey('QA')->update(['is_active' => true, 'exchange_rate' => '1.10']);
        Country::whereKey('OM')->update(['is_active' => true, 'exchange_rate' => '0.10']);
        $this->category = Category::create(['name_ar' => 'Fixture', 'name_fr' => 'Fixture', 'name_en' => 'Fixture',
            'slug' => 'market-fixtures', 'is_active' => true]);
    }

    private function product(string $name, string $base = '70.00', ?string $sale = null, bool $variant = false): Product
    {
        return Product::create([
            'category_id' => $this->category->id, 'name_ar' => $name, 'name_en' => $name, 'name_fr' => $name,
            'slug' => Str::slug($name), 'sku' => Str::upper(Str::slug($name)),
            'price' => $base, 'promo_price' => $sale, 'stock' => $variant ? 0 : 19,
            'is_active' => true, 'is_featured' => true, 'has_variants' => $variant,
        ]);
    }

    private function variant(Product $product, string $name, int $stock, string $aed): ProductVariant
    {
        return $product->variants()->create(['sku' => $product->sku.'-'.$name,
            'name_en' => $name, 'name_ar' => $name, 'name_fr' => $name, 'stock' => $stock,
            'price' => $aed, 'sort_order' => $product->variants()->count(), 'is_active' => true]);
    }

    private function local(Product|ProductVariant $owner, string $code, string $base, ?string $sale = null): void
    {
        $owner->countryPrices()->attach($code, ['price' => $base, 'promo_price' => $sale]);
    }

    public function test_admin_can_hide_a_product_in_qatar_without_affecting_other_markets(): void
    {
        $product = $this->product('Country Visibility Fixture');
        $this->local($product, 'QA', '29.50');
        $this->product('Related Fixture');
        $this->select('QA');
        $this->get('/')->assertOk()->assertSee($product->name_en);
        $suggestions = '/search/suggestions?'.http_build_query(['q' => $product->sku]);
        $this->getJson($suggestions)->assertOk()->assertJsonCount(1, 'items');

        $this->actingAs(User::where('is_admin', true)->firstOrFail());
        $this->get(route('admin.products.edit', $product))->assertOk()
            ->assertSee('name="country_availability[AE]"', false)
            ->assertSee('name="country_availability[QA]"', false)
            ->assertSee('name="country_availability[OM]"', false);
        $form = $product->only(['name_ar', 'name_en', 'category_id', 'sku', 'slug', 'price', 'stock']) + [
            'is_active' => '1', 'is_featured' => '1',
        ];
        $url = route('admin.products.update', $product);
        $this->put($url, $form + ['country_availability' => ['SA' => '0']])->assertSessionHasErrors('country_availability');
        $this->put($url, $form + ['country_availability' => ['QA' => 'off']])->assertSessionHasErrors('country_availability.QA');
        $this->put($url, $form + ['country_availability' => ['AE' => '1', 'QA' => '0', 'OM' => '1']])->assertSessionHasNoErrors();
        $this->put($url, $form)->assertSessionHasNoErrors();
        $this->assertFalse($product->fresh()->isAvailableIn('QA'));
        $this->assertDatabaseHas('product_country_prices', ['product_id' => $product->id, 'country_code' => 'QA', 'price' => '29.50']);

        $this->get('/')->assertOk()->assertDontSee($product->name_en);
        $this->get('/products')->assertOk()->assertDontSee($product->name_en);
        $this->get('/sitemap.xml')->assertOk()->assertDontSee($product->slug);
        $this->get(route('categories.show', $this->category))->assertOk()->assertDontSee($product->name_en);
        $this->get('/products/related-fixture')->assertOk()->assertDontSee($product->name_en);
        foreach (['newest', 'price_asc'] as $sort) {
            $this->get('/search?'.http_build_query(['q' => $product->sku, 'sort' => $sort]))
                ->assertOk()->assertViewHas('products', fn ($products) => $products->total() === 0);
        }
        $this->getJson($suggestions)->assertOk()->assertJsonCount(0, 'items');
        $this->get(route('products.show', $product))->assertNotFound();
        $this->get(route('products.quick-view', $product))->assertNotFound();

        foreach (['AE', 'OM'] as $country) {
            $this->select($country);
            $this->get('/products')->assertOk()->assertSee($product->name_en);
            $this->get('/sitemap.xml')->assertOk()->assertSee($product->slug);
            $this->get(route('products.show', $product))->assertOk();
            $this->get(route('products.quick-view', $product))->assertOk();
            $this->getJson($suggestions)->assertOk()->assertJsonCount(1, 'items');
        }
        $this->put($url, $form + ['country_availability' => ['QA' => '1']])->assertSessionHasNoErrors();
        $this->select('QA');
        $this->get(route('products.show', $product))->assertOk()->assertSee('29.50 QAR');
    }

    private function money(string $html, string $amount, string $currency): void
    {
        $plain = preg_replace('/[\s\x{00a0}\x{200e}\x{200f}\x{202f}]+/u', ' ',
            html_entity_decode(strip_tags(str_replace('><', '> <', $html)), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        $a = preg_quote($amount, '/');
        $c = preg_quote($currency, '/');
        $this->assertMatchesRegularExpression('/(?:(?<![\d.])'.$a.'\s*'.$c.'|'.$c.'\s*'.$a.'(?![\d.]))/u', $plain);
    }

    private function select(string $code): void
    {
        $this->post(route('storefront.country.select'), ['country' => $code], ['Accept' => 'application/json'])
            ->assertNoContent()->assertSessionHas('storefront.country_choice', $code);
    }

    private function suggestion(Product $product, string $market): array
    {
        $response = $this->getJson('/search/suggestions?'.http_build_query(['q' => $product->sku, 'country' => $market]))->assertOk();
        return collect($response->json('items'))->firstOrFail(fn (array $item) => $item['name'] === $product->name_en);
    }

    private function schemaOffers(string $html): array
    {
        $dom = new \DOMDocument();
        $this->assertTrue($dom->loadHTML($html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING));
        $nodes = (new \DOMXPath($dom))->query('//script[@type="application/ld+json"]');
        $offers = [];
        $visit = function ($node) use (&$offers, &$visit) {
            if (! is_array($node)) { return; }
            if (($node['@type'] ?? null) === 'Offer') { $offers[] = $node; }
            foreach ($node as $child) { if (is_array($child)) { $visit($child); } }
        };
        foreach ($nodes as $node) {
            $visit(json_decode($node->textContent, true, 512, JSON_THROW_ON_ERROR));
        }
        return $offers;
    }

    private function checkoutPayload(): array
    {
        return ['idempotency_key' => (string) Str::uuid(), 'customer_name' => 'Fixture',
            'phone' => '+971501234567', 'city' => 'Dubai', 'address' => 'Fixture Street', 'payment_method' => 'cod'];
    }

    public function test_market_price_is_consistent_on_home_bestsellers_related_catalog_search_detail_popup_and_suggestions(): void
    {
        $item = $this->product('Orbit Lamp', '99.50', '59.25');
        $near = $this->product('Orbit Shade', '43.00');
        $this->local($item, 'OM', '17.456', '14.321');
        $this->local($near, 'OM', '9.765');
        // Historic sale supplies rank, not today's price (no real checkout or provider).
        app(CartService::class)->add($item, null, 1);
        $sale = app(OrderService::class)->create(['customer_name' => 'Test', 'phone' => '+971501234567',
            'city' => 'Dubai', 'address' => 'Fixture', 'payment_method' => 'cod'], (string) Str::uuid());
        $historicalPrice = $sale->items()->sole()->unit_price;
        $urls = ['/', '/products', '/categories/'.$this->category->slug, '/search?q=Orbit', '/products/'.$item->slug,
            '/products/'.$item->slug.'/quick-view', '/products/'.$near->slug];
        foreach ($urls as $url) {
            $r = $this->get($url.(str_contains($url, '?') ? '&' : '?').'country=OM')->assertOk();
            $this->money($r->getContent(), '14.321', 'OMR');
            $r->assertDontSee('59.25 AED')->assertSessionMissing('storefront.country_choice');
            if ($url === '/products') {
                $this->assertTrue($r->viewData('bestSellers')->contains('id', $item->id));
            }
        }
        $this->money($this->suggestion($item, 'OM')['price'], '14.321', 'OMR');
        $offers = $this->schemaOffers($this->get('/products/'.$item->slug.'?country=OM')->getContent());
        $this->assertContains('14.321', array_map('strval', array_column($offers, 'price')));
        $this->assertSame(['OMR'], array_values(array_unique(array_column($offers, 'priceCurrency'))));
        $this->assertSame($historicalPrice, $sale->items()->sole()->unit_price);
        Http::assertNothingSent();
    }

    public function test_zero_promo_no_sale_and_exchange_fallback_are_not_conflated(): void
    {
        $item = $this->product('Nomad Spoon', '100.00', '80.00');
        $this->local($item, 'QA', '149.59', null);
        $qa = $this->get('/products/'.$item->slug.'?country=QA')->assertOk();
        $this->money($qa->getContent(), '149.59', 'QAR');
        $this->assertNull($qa->viewData('marketOffers')[$item->id]['promo_price']);
        $om = $this->get('/products/'.$item->slug.'?country=OM')->assertOk();
        $this->money($om->getContent(), '8.000', 'OMR');
        $this->assertSame('10.000', $om->viewData('marketOffers')[$item->id]['price']);
        $zero = $this->product('Gift Spoon', '12.00');
        $this->local($zero, 'OM', '5.125', '0.000');
        $page = $this->get('/products/'.$zero->slug.'?country=OM')->assertOk();
        $this->assertTrue($page->viewData('marketOffers')[$zero->id]['available']);
        $this->money($page->getContent(), '0.000', 'OMR');
        $this->assertSame('0.000', $page->viewData('marketOffers')[$zero->id]['current_price']);
    }

    public function test_variants_use_local_stock_and_precision_and_an_unquoted_item_cannot_be_bought(): void
    {
        Country::whereKey('OM')->update(['exchange_rate' => null]);
        $p = $this->product('Variant Tin', '999.99', null, true);
        $this->local($p, 'OM', '44.321');
        $out = $this->variant($p, 'sold-out', 0, '4.00');
        $valid = $this->variant($p, 'priced', 3, '5.00');
        $missing = $this->variant($p, 'unquoted', 8, '6.00');
        $this->local($out, 'OM', '1.001');
        $this->local($valid, 'OM', '9.765', '8.002');
        foreach (['/products/'.$p->slug, '/products/'.$p->slug.'/quick-view'] as $url) {
            $r = $this->get($url.'?country=OM')->assertOk();
            $offer = $r->viewData('marketOffers')[$p->id];
            $this->assertSame($valid->id, (int) $offer['variant_id']);
            $this->assertSame('8.002', $offer['current_price']);
            $this->money($r->getContent(), '8.002', 'OMR');
            $r->assertDontSee('6.00 AED')->assertDontSee('0.000 OMR');
        }
        $schema = $this->schemaOffers($this->get('/products/'.$p->slug.'?country=OM')->getContent());
        $this->assertNotContains($missing->sku, array_column($schema, 'sku'));
        $this->assertContains('8.002', array_map('strval', array_column($schema, 'price')));
        $none = $this->product('Never Priced', '649.56');
        $page = $this->get('/products/'.$none->slug.'?country=OM')->assertOk();
        $this->assertFalse($page->viewData('marketOffers')[$none->id]['available']);
        $this->assertNull($page->viewData('marketOffers')[$none->id]['current_price']);
        $page->assertDontSee('649.56 AED')->assertDontSee('0.000 OMR');
        $this->assertSame([], $this->schemaOffers($page->getContent()));
        $this->postJson(route('cart.store', $none).'?country=OM', ['quantity' => 1])->assertStatus(409);
        $this->assertEquals(19, $none->fresh()->stock);
    }

    public function test_effective_prices_drive_numeric_sort_filter_ties_and_pagination(): void
    {
        $aeds = []; $qars = [];
        foreach (range(1, 15) as $i) {
            $p = $this->product('Lineup Entry '.$i, (string) ($i * 10));
            $aeds[$p->id] = $i * 10;
            $qars[$p->id] = $i === 3 ? 12 : 16 - $i; // Two equal prices at the page boundary.
            $this->local($p, 'QA', '35.00', (string) $qars[$p->id]);
        }
        $idsFor = function (array $query): array {
            $r = $this->get('/search?'.http_build_query(['q' => 'Lineup Entry'] + $query))->assertOk();
            return $r->viewData('products')->getCollection()->pluck('id')->all();
        };
        foreach (['AE' => $aeds, 'QA' => $qars] as $market => $map) {
            foreach (['price_asc', 'price_desc'] as $sort) {
                $q = ['country' => $market, 'sort' => $sort];
                $one = $idsFor($q + ['page' => 1]); $two = $idsFor($q + ['page' => 2]);
                $this->assertCount(12, $one); $this->assertCount(3, $two);
                $all = array_merge($one, $two);
                $this->assertCount(15, array_unique($all));
                $actual = array_map(fn ($id) => $map[$id], $all);
                $expected = array_values($map);
                if ($sort === 'price_asc') { sort($expected, SORT_NUMERIC); } else { rsort($expected, SORT_NUMERIC); }
                $this->assertSame($expected, $actual);
                $this->assertSame($two, $idsFor($q + ['page' => 2]));
            }
        }
        $filtered = $idsFor(['country' => 'QA', 'sort' => 'price_asc', 'price_min' => '12.00', 'price_max' => '12.00']);
        $this->assertEqualsCanonicalizing(array_keys($qars, 12, true), $filtered);
        $this->assertSame([], $idsFor(['country' => 'AE', 'price_min' => '12', 'price_max' => '12']));
    }

    public function test_warm_suggestions_and_pages_follow_market_language_and_an_admin_price_edit(): void
    {
        $p = $this->product('Atlas Goblet', '81.21');
        $this->local($p, 'QA', '91.13'); $this->local($p, 'OM', '15.876');
        foreach (['QA', 'OM', 'QA', 'AE'] as $code) {
            $expected = ['QA' => ['91.13', 'QAR'], 'OM' => ['15.876', 'OMR'], 'AE' => ['81.21', 'AED']][$code];
            $this->money($this->suggestion($p, $code)['price'], ...$expected);
            $this->money($this->get('/?country='.$code)->assertOk()->getContent(), ...$expected);
        }
        $this->actingAs(User::where('is_admin', true)->firstOrFail())
            ->patchJson(route('admin.products.country-prices.update', $p), ['country_prices' => ['QA' => ['price' => '94.27']]])
            ->assertNoContent();
        $this->money($this->suggestion($p, 'QA')['price'], '94.27', 'QAR');
        $this->money($this->get('/?country=QA')->assertOk()->getContent(), '94.27', 'QAR');
        $this->money($this->suggestion($p, 'OM')['price'], '15.876', 'OMR');
        $this->select('OM');
        $this->get('/language/fr')->assertRedirect();
        foreach (['/', '/products/'.$p->slug.'/quick-view', '/search?q=Atlas'] as $url) {
            $r = $this->get($url.(str_contains($url,'?') ? '&' : '?').'country=QA')->assertOk();
            $r->assertSessionHas('storefront.country_choice', 'OM')->assertSessionHas('locale', 'fr');
            $this->money($r->getContent(), '15.876', 'OMR');
        }
        $this->money($this->suggestion($p,'QA')['price'], '15.876', 'OMR');
        Http::assertNothingSent();
    }

    public function test_guarded_preview_does_not_show_or_mutate_a_legacy_cart_or_create_an_order(): void
    {
        $p = $this->product('Legacy Cart Fixture', '123.45');
        app(CartService::class)->add($p, null, 2);
        $cart = session('cart.items'); $key = $p->id.':base';
        $attempts = Order::count();
        // A stale checkout body, query-only AE, or an inferred default is not an explicit AED purchase.
        foreach (['AE', 'OM'] as $inferred) {
            $uri = route('checkout.store').'?country='.$inferred;
            $this->postJson($uri, ['storefront_market' => 'AE'] + $this->checkoutPayload())->assertStatus(409);
        }
        $this->select('OM');
        foreach (['cart.index', 'checkout.create'] as $route) {
            $url = route($route);
            $this->get($url)->assertOk()->assertViewIs('store.market-unavailable')->assertDontSee('123.45 AED')
                ->assertDontSee('246.90 AED')->assertDontSee('name="payment_method"', false);
            $this->getJson($url)->assertStatus(409);
        }
        $this->postJson(route('cart.store', $p), ['quantity' => 1, 'storefront_market' => 'AE'])->assertStatus(409);
        $this->patchJson(route('cart.update', $key), ['quantity' => 1, 'storefront_market' => 'AE'])->assertStatus(409);
        $this->deleteJson(route('cart.destroy',$key), ['storefront_market' => 'AE'])->assertStatus(409);
        $this->postJson(route('checkout.store'), ['storefront_market' => 'AE'] + $this->checkoutPayload())->assertStatus(409);
        $this->assertSame($cart, session('cart.items'));
        $this->assertSame($attempts, Order::count());
        $this->assertSame(19, (int) $p->fresh()->stock);
        $this->select('AE');
        $this->postJson(route('cart.store', $p), ['quantity' => 1])->assertStatus(409);
        $this->postJson(route('cart.store', $p).'?storefront_market=AE', ['quantity' => 1])->assertStatus(409);
        $this->postJson(route('cart.store', $p), ['quantity' => 1, 'storefront_market' => 'OM'])->assertStatus(409);
        $allowed = $this->postJson(route('cart.store', $p), ['quantity' => 1, 'storefront_market' => 'AE'])->assertOk();
        $this->money($allowed->json('formatted_subtotal'), '370.35', 'AED');
        $this->get(route('checkout.create'))->assertOk()->assertDontSee('370.35 QAR');
        $this->post(route('checkout.store'), ['storefront_market' => 'AE'] + $this->checkoutPayload())
            ->assertSessionHasNoErrors()->assertRedirect();
        $o = Order::latest('id')->firstOrFail();
        $this->assertSame('AED', $o->currency); $this->assertSame('370.35', $o->subtotal);
        $this->assertSame('123.45', $o->items()->sole()->unit_price);
        $this->assertSame(16, (int) $p->fresh()->stock);
        Http::assertNothingSent();
    }

    public function test_preview_off_preserves_unmarked_legacy_aed_checkout_and_no_local_price_queries(): void
    {
        config(['storefront_country.catalog_preview' => false, 'app.multi_country' => false]);
        $p = $this->product('Baseline Lamp', '28.91');
        $this->local($p, 'QA', '77.33'); $this->local($p, 'OM', '7.001');
        $reads = [];
        DB::listen(function (QueryExecuted $q) use (&$reads) {
            if (preg_match('/\b(?:from|join)\s+["\x60\[]?(countries|product_country_prices|product_variant_country_prices)\b/i', $q->sql)) {
                $reads[] = $q->sql;
            }
        });
        $this->money($this->get('/products/'.$p->slug.'?country=QA')->assertOk()->getContent(), '28.91', 'AED');
        $this->postJson(route('cart.store', $p), ['quantity' => 2])->assertOk()->assertJsonPath('count', 2);
        $this->post(route('checkout.store'), $this->checkoutPayload())->assertSessionHasNoErrors()->assertRedirect();
        $o = Order::latest('id')->firstOrFail();
        $this->assertSame('AED', $o->currency);
        $this->assertNull($o->delivery_country_code);
        $this->assertSame('57.82', $o->subtotal); $this->assertSame('28.91', $o->items()->sole()->unit_price);
        $this->assertEquals(17, $p->fresh()->stock); $this->assertSame([], $reads);
        Http::assertNothingSent();
    }

    public function test_missing_overrides_do_not_add_queries_per_product_or_per_variant_at_catalog_scale(): void
    {
        $seed = function (int $lo, int $hi) {
            foreach (range($lo, $hi) as $i) {
                $p = $this->product('Volume Tin '.$i, '92.00', null, true);
                $this->variant($p, 'small', 5, '82.15'); $this->variant($p, 'large', 5, '98.99');
            }
        };
        $count = function (): array {
            Cache::flush();
            DB::flushQueryLog(); DB::enableQueryLog();
            try {
                $r = $this->get('/products?country=OM')->assertOk();
                $this->money($r->getContent(), '8.215', 'OMR');
                $logs = DB::getQueryLog();
                $country = array_filter($logs, fn ($q) => preg_match('/product(?:_variant)?_country_prices/i', $q['query']));
                return [count($logs), count($country)];
            } finally {
                DB::disableQueryLog(); DB::flushQueryLog();
            }
        };
        $seed(1,12); [$small, $smallLocal] = $count();
        $seed(13,120); [$large, $largeLocal] = $count();
        $this->assertLessThanOrEqual($small + 4, $large, "Catalog SQL count for 12/120 products: $small/$large");
        $this->assertLessThanOrEqual($smallLocal + 2, $largeLocal, "Market SQL count for 12/120 products: $smallLocal/$largeLocal");
        Http::assertNothingSent();
    }
}
