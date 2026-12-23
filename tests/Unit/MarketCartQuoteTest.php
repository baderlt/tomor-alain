<?php

namespace Tests\Unit;

use App\Models\Country;
use App\Models\Setting;
use App\Services\Storefront\MarketCartQuote;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class MarketCartQuoteTest extends TestCase
{
    use RefreshDatabase;

    private int $category;

    protected function setUp(): void
    {
        parent::setUp(); // Guarded by TestCase: exclusively disposable sqlite :memory:.
        $this->setting('currency_code', 'AED');
        $this->category = DB::table('categories')->insertGetId(['slug' => 'quote-fixture',
            'name_ar' => 'Demo', 'name_en' => 'Demo', 'name_fr' => 'Demo']);
    }

    private function setting(string $key, string $value): void
    {
        DB::table('settings')->updateOrInsert(['key' => $key], ['value' => $value]);
        Setting::clearCache();
    }

    private function country(string $code, ?string $fee = null, ?string $threshold = null, ?string $rate = null): Country
    {
        $m = Country::findOrFail($code);
        $m->is_active = true;
        $m->shipping_fee = $fee;
        $m->free_shipping_threshold = $threshold;
        $m->exchange_rate = $rate;

        return $m;
    }

    private function product(string $sku, string $price = '9.99', int $stock = 10, bool $variable = false): int
    {
        return DB::table('products')->insertGetId(['category_id' => $this->category, 'slug' => $sku, 'sku' => $sku,
            'name_ar' => $sku, 'name_en' => $sku, 'name_fr' => $sku, 'price' => $price,
            'stock' => $stock, 'is_active' => true, 'has_variants' => $variable]);
    }

    private function variant(int $p, string $sku, string $price = '4.50'): int
    {
        return DB::table('product_variants')->insertGetId(['product_id' => $p, 'sku' => $sku,
            'name_ar' => $sku, 'name_en' => $sku, 'name_fr' => $sku, 'price' => $price, 'stock' => 20, 'is_active' => true]);
    }

    private function local(int $id, string $market, string $price, ?string $promo = null, bool $variant = false): void
    {
        [$table, $key] = $variant ? ['product_variant_country_prices', 'product_variant_id'] : ['product_country_prices', 'product_id'];
        DB::table($table)->insert([$key => $id, 'country_code' => $market, 'price' => $price, 'promo_price' => $promo]);
    }

    private function line(int $id, ?int $v = null, int $qty = 1): array
    {
        return [$id.':'.($v ?? 'base') => ['product_id' => $id, 'variant_id' => $v, 'quantity' => $qty]];
    }

    private function quote(array $raw, Country $country, ?string $city = null, ?string $scope = null): array
    {
        return app(MarketCartQuote::class)->quote($raw, $country, $city, $scope);
    }

    public function test_three_decimal_variant_and_zero_promo_across_a_country_switch_ignore_session_money(): void
    {
        $a = $this->product('free-promo');
        $p = $this->product('multi', '0.01', 0, true);
        $v = $this->variant($p, 'selected', '20.50');
        $another = $this->variant($p, 'cheapest');
        $this->local($a, 'OM', '8.500', '0.000');
        $this->local($v, 'OM', '13.500', '10.125', true);
        $this->local($another, 'OM', '1.001', null, true);
        $this->local($p, 'OM', '0.001');
        $r = $this->line($a, null, 2) + $this->line($p, $v, 3);
        $r["$p:$v"] += ['price' => '0.001', 'total' => '123.45', 'currency' => 'AED'];
        $before = $r;
        $om = $this->quote($r, $this->country('OM', '1.007', '30.500'));
        $this->assertSame($before, $r);
        $this->assertSame(array_keys($r), $om['items']->keys()->all());
        $this->assertSame(5, $om['count']);
        $this->assertTrue($om['available']);
        $this->assertSame('OMR', $om['currency']);
        $this->assertSame('0.000', $om['items']["$a:base"]['price']);
        $this->assertSame('10.125', $om['items']["$p:$v"]['price']);
        $this->assertSame('13.500', $om['items']["$p:$v"]['regular_price']);
        $this->assertSame('30.375', $om['subtotal']);
        $this->assertSame('0.125', $om['shipping']['remaining']);
        $this->assertSame('31.382', $om['total']);
        // Same IDs and quantities; missing QA override => own AED price times QA units per AED, not OM money.
        $qa = $this->quote($r, $this->country('QA', '4.00', null, '0.50'));
        $this->assertSame('QAR', $qa['currency']);
        $this->assertSame('5.00', $qa['items']["$a:base"]['price']);
        $this->assertSame('10.25', $qa['items']["$p:$v"]['price']);
        $this->assertSame('40.75', $qa['subtotal']);
        $this->assertSame('44.75', $qa['total']);
    }

    public function test_shipping_uses_only_selected_country_and_explicit_same_country_city(): void
    {
        $p = $this->product('p');
        $this->local($p, 'OM', '2.111');
        $m = $this->country('OM', '0.003', '4.222');
        $m->free_shipping_cities = ['Muscat', 'صلالة'];
        $r = $this->line($p);
        $this->setting('free_shipping_cities', 'Dubai');
        foreach ([['Muscat', null], ['Muscat', 'AE'], ['Dubai', 'OM'], ['دبي', 'OM'], [null, 'OM']] as [$city, $scope]) {
            $out = $this->quote($r, $m, $city, $scope);
            $this->assertFalse($out['shipping']['city_free']);
            $this->assertSame('2.114', $out['total']);
        }
        foreach ([' MUSCAT ', 'صلالة', 'مسقط', 'Mascate', 'Salalah'] as $city) {
            $ship = $this->quote($r, $m, $city, 'OM')['shipping'];
            $this->assertTrue($ship['city_free']);
            $this->assertSame('0.000', $ship['fee']);
            $this->assertSame('city', $ship['reason']);
        }
        $threshold = $this->quote($this->line($p, null, 2), $m)['shipping'];
        $this->assertSame('threshold', $threshold['reason']);
        $this->assertSame('0.000', $threshold['remaining']);
        $m->free_shipping_threshold = '0';
        $this->assertSame('0.003', $this->quote($r, $m)['shipping']['fee']);
        $this->assertNull($this->quote($r, $m)['shipping']['threshold']);
        $m->shipping_fee = '0';
        $this->assertSame('always', $this->quote($r, $m)['shipping']['reason']);
    }

    public function test_unavailable_rows_are_preserved_not_replaced_with_parent_or_free_price(): void
    {
        $a = $this->product('quantity', '10', 1);
        $b = $this->product('options-a', '3', 0, true);
        $c = $this->product('options-b', '3', 0, true);
        $disabled = $this->product('disabled');
        DB::table('products')->where('id', $disabled)->update(['is_active' => false]);
        $v = $this->variant($b, 'other-variant');
        $off = $this->variant($b, 'disabled-variant');
        DB::table('product_variants')->where('id', $off)->update(['is_active' => false]);
        $this->local($b, 'QA', '0.01'); // Cannot price missing variant using its parent.
        $no = $this->product('missing-override');
        $r = $this->line($a, null, 2) + $this->line($b, $v) + $this->line($b)
            + $this->line($c, $v) + $this->line($b, $off) + $this->line($a, $v)
            + $this->line($disabled) + $this->line(999999) + $this->line($no)
            + ['broken' => 'invalid', 'wrong-key' => ['product_id' => $a, 'variant_id' => null, 'quantity' => 1]];
        $q = $this->quote($r, $this->country('QA', '4.00'));
        $this->assertFalse($q['available']);
        $this->assertFalse($q['lines_available']);
        $this->assertNull($q['subtotal']);
        $this->assertNull($q['total']);
        $this->assertNull($q['shipping']['fee']);
        $this->assertCount(count($r), $q['items']);
        $this->assertSame(11, $q['count']);
        $this->assertSame('insufficient_stock', $q['items']["$a:base"]['reason']);
        $this->assertSame('price_unavailable', $q['items']["$b:$v"]['reason']);
        $this->assertSame('price_unavailable', $q['items']["$no:base"]['reason']);
        foreach (["$c:$v", "$b:base", "$b:$off", "$a:$v"] as $key) {
            $this->assertSame('variant_unavailable', $q['items'][$key]['reason']);
            $this->assertNull($q['items'][$key]['variant']);
        }
        $this->assertSame('product_unavailable', $q['items']['999999:base']['reason']);
        $this->assertNull($q['items']["$disabled:base"]['product']);
        $this->assertSame('malformed', $q['items']['broken']['reason']);
        $this->assertSame('malformed', $q['items']['wrong-key']['reason']);
        $this->assertTrue($q['items']->every(fn ($l) => $l['price'] === null && $l['total'] === null));
    }

    public function test_bad_shipping_precision_or_missing_fee_never_becomes_free(): void
    {
        $p = $this->product('c');
        $this->local($p, 'QA', '0.10');
        $r = $this->line($p, null, 3);
        foreach ([[null, '0.10'], ['1.234', null], ['1.00', '-1']] as [$fee, $threshold]) {
            $m = $this->country('QA', $fee, $threshold);
            $m->free_shipping_cities = ['Doha'];
            $q = $this->quote($r, $m, 'Doha', 'QA');
            $this->assertTrue($q['lines_available']);
            $this->assertFalse($q['available']);
            $this->assertSame('0.30', $q['subtotal']);
            $this->assertNull($q['total']);
            $this->assertNull($q['shipping']['fee']);
            $this->assertFalse($q['shipping']['free']);
        }
    }

    public function test_default_uae_legacy_is_only_used_for_aed_until_admin_configured_no_decryption(): void
    {
        $p = $this->product('uae', '0.16');
        $this->setting('shipping_fee', '1.25');
        $this->setting('free_shipping_threshold', '100');
        $this->setting('free_shipping_cities', 'Al Ain;Dubai');
        $r = $this->line($p);
        $m = $this->country('AE');
        $plain = $this->quote($r, $m);
        $this->assertSame('1.41', $plain['total']);
        $this->assertSame('0.16', $this->quote($r, $m, 'Dubai', 'AE')['total']);
        $m->setRawAttributes(['code' => 'AE', 'currency' => 'AED', 'is_active' => 1, 'has_country_settings' => 1,
            'shipping_fee' => '0.600', 'free_shipping_threshold' => null, 'free_shipping_cities' => '["Sharjah"]',
            'checkout_settings' => 'NOT CIPHERTEXT: reading this would fail']);
        $this->assertSame('0.76', $this->quote($r, $m, 'Dubai', 'AE')['total']);
        $this->setting('currency_code', 'MAD');
        $this->assertSame('market_unavailable', $this->quote($r, $m)['items']["$p:base"]['reason']);
        $this->assertNull($this->quote($r, $m)['total']);
    }

    public function test_exact_large_multiplications_and_empty_or_disabled_market(): void
    {
        $id = $this->product('big', '1', 2000000010);
        $this->local($id, 'OM', '9999999999.999');
        $m = $this->country('OM', '0.001');
        $q = $this->quote($this->line($id, null, 2000000001), $m);
        $this->assertSame('20000000009997999999.999', $q['subtotal']); // beyond 64-bit and IEEE-754 precision
        $this->assertSame('20000000009998000000.000', $q['total']);
        $empty = $this->quote([], $m);
        $this->assertSame('0.000', $empty['total']);
        $this->assertFalse($empty['available']);
        $m->is_active = false;
        $this->assertNull($this->quote($this->line($id), $m)['subtotal']);
    }

    public function test_quote_batches_stock_and_selected_market_pivots_without_one_query_per_line(): void
    {
        $raw = [];
        foreach (range(1, 16) as $i) {
            $plain = $this->product('q-plain-'.$i);
            $owner = $this->product('q-parent-'.$i, '0', 0, true);
            $opt = $this->variant($owner, 'q-option-'.$i);
            $raw += $this->line($plain) + $this->line($owner, $opt);
        }
        $om = $this->country('OM', '0.150', null, '1.25'); // All pivot lookups are misses, not N+1 loads.
        Setting::currencyCode();
        foreach ([array_slice($raw, 0, 2, true), $raw] as $batch) {
            DB::enableQueryLog();
            DB::flushQueryLog();
            $quote = $this->quote($batch, $om);
            $sql = collect(DB::getQueryLog())->pluck('query');
            DB::disableQueryLog();
            $this->assertTrue($quote['available']);
            $this->assertCount(count($batch), $quote['items']);
            $this->assertCount(5, $sql); // products, images, selected variants and 2 pivot queries
            foreach (['product_country_prices', 'product_variant_country_prices'] as $table) {
                $this->assertCount(1, $sql->filter(fn ($query) => str_contains($query, '"'.$table.'"')));
            }
            $this->assertFalse($sql->contains(fn ($query) => str_contains($query, 'checkout_settings')));
        }
    }
}
