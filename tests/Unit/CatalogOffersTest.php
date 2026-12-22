<?php

namespace Tests\Unit;

use App\Models\Country;
use App\Models\Product;
use App\Services\ProductSearchService;
use App\Services\Storefront\CatalogOffers;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class CatalogOffersTest extends TestCase
{
    use RefreshDatabase;

    private int $category;

    protected function setUp(): void
    {
        parent::setUp(); // Tests\TestCase refuses every database except in-memory SQLite.
        $this->category = DB::table('categories')->insertGetId(['name_ar' => 'Test', 'name_en' => 'Test',
            'name_fr' => 'Test', 'slug' => 'catalog-offer-fixture']);
    }

    private function market(string $code, ?string $rate = null): Country
    {
        $country = Country::findOrFail($code);
        $country->is_active = true;
        $country->exchange_rate = $rate;

        return $country;
    }

    private function product(string $sku, string $base = '40.00', bool $variants = false): int
    {
        return DB::table('products')->insertGetId(['category_id' => $this->category, 'name_en' => $sku,
            'name_fr' => $sku, 'name_ar' => $sku, 'sku' => $sku, 'slug' => $sku, 'price' => $base,
            'is_active' => true, 'has_variants' => $variants, 'stock' => 5, 'created_at' => '2026-01-01 10:00:00']);
    }

    private function variant(int $owner, string $sku, int $stock, bool $active = true): int
    {
        return DB::table('product_variants')->insertGetId(['product_id' => $owner, 'name_en' => $sku, 'name_fr' => $sku,
            'name_ar' => $sku, 'sku' => $sku, 'price' => '20.00', 'stock' => $stock, 'is_active' => $active, 'sort_order' => 2]);
    }

    private function local(int $id, string $price, ?string $promo = null, string $country = 'OM', bool $variant = false): void
    {
        [$table, $fk] = $variant ? ['product_variant_country_prices', 'product_variant_id']
            : ['product_country_prices', 'product_id'];
        DB::table($table)->insert([$fk => $id, 'country_code' => $country, 'price' => $price, 'promo_price' => $promo]);
    }

    public function test_every_surface_can_share_the_same_sellable_offer_and_explicit_missing_state(): void
    {
        $id = $this->product('options', '0.01', true);
        $this->local($id, '0.001'); // A parent's quote is not the price of an unpriced variation.
        $a = $this->variant($id, 'option-first', 1);
        $b = $this->variant($id, 'option-second', 2);
        $sold = $this->variant($id, 'option-empty', 0);
        $none = $this->variant($id, 'option-no-price', 4);
        $off = $this->variant($id, 'option-disabled', 3, false);
        $this->local($a, '16.750', null, 'OM', true);
        $this->local($b, '11.750', '10.125', 'OM', true);
        $this->local($sold, '0.001', null, 'OM', true);
        $this->local($off, '0.002', null, 'OM', true);
        $simple = $this->product('free-sale');
        $this->local($simple, '10.001', '0.000');
        $m = $this->market('OM');
        $offers = app(CatalogOffers::class);
        $products = Product::whereKey([$id, $simple])->get();
        $out = $offers->forProducts($products, $m);
        $this->assertSame($b, $out[$id]['variant_id']);
        $this->assertSame('10.125', $out[$id]['current_price']);
        $this->assertSame('11.750', $out[$id]['price']);
        $this->assertTrue($out[$id]['from']);
        $this->assertFalse($out[$id]['variants'][$sold]['in_stock']);
        $this->assertFalse($out[$id]['variants'][$none]['available']);
        $this->assertArrayNotHasKey($off, $out[$id]['variants']);
        $this->assertSame('0.000', $out[$simple]['current_price']);
        $this->assertSame('OMR', $out[$simple]['currency']);
        DB::table('product_variants')->whereIn('id', [$a, $b])->update(['stock' => 0]);
        $soldOut = $offers->forProducts($products, $m)[$id];
        $this->assertTrue($soldOut['available']);
        $this->assertFalse($soldOut['in_stock']);
        $this->assertNull($soldOut['variant_id']);
        $this->assertSame($sold, $soldOut['display_variant_id']);
        $this->assertSame('0.001', $soldOut['current_price']);
        $qa = $offers->forProducts($products, $this->market('QA'))[$id];
        $this->assertFalse($qa['available']);
        $this->assertNull($qa['current_price']);
    }

    public function test_bulk_missing_overrides_do_not_issue_a_query_per_product_or_variant(): void
    {
        $ids = [];
        for ($i = 0; $i < 25; $i++) {
            $ids[] = $this->product('plain-'.$i);
            $p = $this->product('variable-'.$i, '30.00', true);
            $ids[] = $p;
            $this->variant($p, 'v-'.$i, 2);
        }
        $qa = $this->market('QA', '0.5');
        $all = Product::whereKey($ids)->get();
        $present = app(CatalogOffers::class);
        foreach ([$all->take(2), $all] as $batch) {
            DB::enableQueryLog();
            DB::flushQueryLog();
            $quotes = $present->forProducts($batch, $qa);
            $queries = collect(DB::getQueryLog())->pluck('query');
            DB::disableQueryLog();
            $this->assertCount(3, $queries); // One variant projection + two narrow pivots.
            $this->assertSame(1, $queries->filter(fn ($q) => str_contains($q, '"product_country_prices"'))->count());
            $this->assertSame(1, $queries->filter(fn ($q) => str_contains($q, '"product_variant_country_prices"'))->count());
            $this->assertFalse($queries->contains(fn ($q) => str_contains($q, 'checkout_settings')));
            $this->assertCount($batch->count(), $quotes);
            $this->assertSame('20.00', $quotes[$ids[0]]['current_price']);
            $this->assertSame('10.00', $quotes[$ids[1]]['current_price']);
        }
    }

    public function test_effective_price_order_filter_and_total_are_global_before_pagination(): void
    {
        $search = app(ProductSearchService::class);
        $market = $this->market('OM');
        $ids = [];
        foreach (range(1, 26) as $n) {
            $id = $this->product('search-'.str_pad((string) $n, 2, '0', STR_PAD_LEFT), (string) (100 - $n));
            $ids[] = $id;
            $this->local($id, sprintf('%d.750', $n));
        }
        $unpriced = $this->product('search-unpriced');
        $special = $this->product('search-options', '999', true);
        $discount = $this->variant($special, 'in-search', 3);
        $this->local($discount, '8.000', '0.000', 'OM', true);
        $this->local($special, '888.000');
        $page = $search->marketSearch(['sort' => 'price_asc', 'page' => 2], $market);
        $this->assertSame(28, $page->total());
        $this->assertSame(array_slice($ids, 11, 12), $page->getCollection()->pluck('id')->all());
        $last = $search->marketSearch(['sort' => 'price_desc', 'page' => 3], $market);
        $this->assertSame([$ids[1], $ids[0], $special, $unpriced], $last->getCollection()->pluck('id')->all());
        $this->assertSame([$special], $search->marketSearch(['price_min' => '0', 'price_max' => '0.000'], $market)
            ->getCollection()->pluck('id')->all());
        $exact = $search->marketSearch(['price_min' => '15.750', 'price_max' => '15.750'], $market);
        $this->assertSame([$ids[14]], $exact->getCollection()->pluck('id')->all());
        $this->assertSame('15.750', app(CatalogOffers::class)->forProducts($exact, $market)[$ids[14]]['current_price']);
        $this->assertSame([], $search->marketSearch(['price_min' => '7.99', 'price_max' => '8.01'], $market)
            ->getCollection()->pluck('id')->all());
        $this->assertSame(0, $page->getCollection()->filter(fn ($p) => $p->id === $unpriced)->count());
        $this->assertSame([$ids[0], $ids[1]], $search->applySort($search->adminQuery(['price_max' => '99']), 'price_desc')
            ->take(2)->pluck('id')->all()); // Admin still sorts raw AED prices.
    }

    public function test_ties_are_stable_and_country_scale_is_validated(): void
    {
        $a = $this->product('tied-a', '2');
        $b = $this->product('tied-b', '2');
        $qa = $this->market('QA', '1.005');
        $search = app(ProductSearchService::class);
        $this->assertSame([$b, $a], $search->marketSearch(['sort' => 'price_asc'], $qa)->getCollection()->pluck('id')->all());
        $this->expectException(ValidationException::class);
        $search->marketSearch(['price_max' => '2.012'], $qa);
    }
}