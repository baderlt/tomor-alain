<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Setting;
use App\Models\User;
use App\Services\CartService;
use App\Services\OrderService;
use Brick\Math\BigDecimal;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\TestCase;

class MultiCountryProductPricingTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        Mail::fake();
        Http::preventStrayRequests();
        $this->seed(DatabaseSeeder::class);
    }

    private function admin(): void
    {
        $this->actingAs(User::where('is_admin', true)->firstOrFail());
    }

    private function form(string $sku = 'PHASE3-P'): array
    {
        return [
            'category_id' => Category::active()->firstOrFail()->id,
            'name_en' => 'Fixture '.$sku, 'sku' => $sku,
            'price' => '80.25', 'promo_price' => '70.25', 'stock' => 0,
            'has_variants' => '1', 'is_active' => '1',
            'country_prices' => [
                'QA' => ['price' => '91.23', 'promo_price' => '88.55'],
                'OM' => ['price' => '9.321', 'promo_price' => '8.876'],
            ],
            'variants' => [[
                'name_en' => 'Large', 'sku' => $sku.'-L',
                'price' => '99.50', 'promo_price' => '88.75', 'stock' => 8, 'is_active' => '1',
                'country_prices' => [
                    'QA' => ['price' => '112.31', 'promo_price' => '108.51'],
                    'OM' => ['price' => '11.763', 'promo_price' => '10.349'],
                ],
            ]],
        ];
    }

    private function createFixture(string $sku = 'PHASE3-P'): Product
    {
        $this->post(route('admin.products.store'), $this->form($sku))
            ->assertRedirect()->assertSessionHasNoErrors();

        return Product::where('sku', $sku)->firstOrFail();
    }

    private function patchPrices(Product $product, array $data)
    {
        return $this->patch(route('admin.products.country-prices.update', $product), $data);
    }

    private function assertPrice(Product|ProductVariant $item, string $country, string $price, ?string $promo): void
    {
        $row = $item->countryPrices()->where('countries.code', $country)->firstOrFail()->pivot;
        $this->assertTrue(BigDecimal::of((string) $row->price)->isEqualTo($price));
        if ($promo === null) {
            $this->assertNull($row->promo_price);
        } else {
            $this->assertTrue(BigDecimal::of((string) $row->promo_price)->isEqualTo($promo));
        }
    }

    public function test_full_admin_create_and_edit_persist_exact_prices_without_cloning_inventory(): void
    {
        $this->admin();
        $this->get(route('admin.products.create'))->assertOk()->assertSee('QAR')->assertSee('OMR');
        $productsBefore = Product::count();
        $variantsBefore = ProductVariant::count();
        $product = $this->createFixture();
        $variant = $product->variants()->sole();
        $this->assertPrice($product, 'QA', '91.23', '88.55');
        $this->assertPrice($product, 'OM', '9.321', '8.876');
        $this->assertPrice($variant, 'QA', '112.31', '108.51');
        $this->assertPrice($variant, 'OM', '11.763', '10.349');
        $this->get(route('admin.products.edit', $product))->assertOk()->assertSee('9.321')->assertSee('QAR')->assertSee('OMR');

        $form = $this->form();
        $form['variants'][0]['id'] = $variant->id;
        $form['country_prices'] = ['QA' => ['price' => '92.22']];
        $form['variants'][0]['country_prices'] = ['OM' => ['price' => '12.004', 'promo_price' => '10.001']];
        $this->put(route('admin.products.update', $product), $form)->assertSessionHasNoErrors();
        $this->assertPrice($product, 'QA', '92.22', '88.55');
        $this->assertPrice($product, 'OM', '9.321', '8.876');
        $this->assertPrice($variant, 'OM', '12.004', '10.001');
        $this->assertPrice($variant, 'QA', '112.31', '108.51');
        $this->assertEquals([$variant->id], $product->variants()->pluck('id')->all());
        $this->assertSame($productsBefore + 1, Product::count());
        $this->assertSame($variantsBefore + 1, ProductVariant::count());
        $this->assertSame('80.25', $product->fresh()->price);
        $this->assertSame('99.50', $variant->fresh()->price);
        $this->assertEquals(8, $variant->fresh()->stock);
        $this->assertDatabaseMissing('product_country_prices', ['country_code' => 'AE']);
        $this->assertDatabaseMissing('product_variant_country_prices', ['country_code' => 'AE']);
    }

    public function test_existing_simple_uae_product_accepts_local_prices_without_creating_a_variant(): void
    {
        $this->admin();
        $product = Product::where('slug', 'amber-candle')->firstOrFail();
        $legacy = $product->only(['id', 'sku', 'stock', 'price', 'promo_price']);
        $this->assertSame(0, $product->countryPrices()->count());
        $this->assertSame(0, $product->variants()->count());
        $this->patchPrices($product, ['country_prices' => [
            'QA' => ['price' => '122.11'], 'OM' => ['price' => '12.345', 'promo_price' => '11.001'],
        ]])->assertSessionHasNoErrors();
        $this->assertPrice($product, 'QA', '122.11', null);
        $this->assertPrice($product, 'OM', '12.345', '11.001');
        $this->assertSame($legacy, $product->fresh()->only(array_keys($legacy)));
        $this->assertSame(0, $product->variants()->count());
    }

    public function test_blank_omitted_and_cleared_overrides_have_distinct_meanings(): void
    {
        $this->admin();
        $product = $this->createFixture();
        $variant = $product->variants()->sole();

        $this->patchPrices($product, ['country_prices' => ['QA' => ['price' => '', 'promo_price' => '']]])
            ->assertSessionHasNoErrors();
        $this->assertPrice($product, 'QA', '91.23', '88.55');
        $this->patchPrices($product, ['country_prices' => ['OM' => ['promo_price' => '8.001']]])
            ->assertSessionHasNoErrors();
        $this->assertPrice($product, 'OM', '9.321', '8.001');
        $this->patchPrices($product, [
            'country_prices' => ['QA' => ['price' => '96.00', 'promo_price' => '']],
            'variants' => [['id' => $variant->id, 'country_prices' => ['OM' => ['clear' => '1']]]],
        ])->assertSessionHasNoErrors();
        $this->assertPrice($product, 'QA', '96', null);
        $this->assertPrice($product, 'OM', '9.321', '8.001');
        $this->patchPrices($product, ['country_prices' => ['OM' => ['promo_price' => null]]])
            ->assertSessionHasNoErrors();
        $this->assertPrice($product, 'OM', '9.321', null);
        $this->assertPrice($variant, 'QA', '112.31', '108.51');
        $this->assertDatabaseMissing('product_variant_country_prices', ['product_variant_id' => $variant->id, 'country_code' => 'OM']);
        $this->patchPrices($product, ['variants' => [[
            'id' => $variant->id, 'country_prices' => ['OM' => ['promo_price' => '5.20']],
        ]]])->assertSessionHasErrors();
        $this->patchPrices($product, ['country_prices' => ['OM' => ['clear' => '1']]])->assertSessionHasNoErrors();
        $this->assertDatabaseMissing('product_country_prices', ['product_id' => $product->id, 'country_code' => 'OM']);
        $this->assertSame('70.25', $product->fresh()->current_price);
    }

    public function test_invalid_money_or_market_rejects_the_whole_edit(): void
    {
        $this->admin();
        $product = $this->createFixture();
        $variant = $product->variants()->sole();
        foreach ([
            ['QA' => ['price' => '2.999']],
            ['OM' => ['price' => '2.0001']],
            ['OM' => ['price' => '-1']],
            ['OM' => ['price' => '10000000000.000']],
            ['QA' => ['price' => '10', 'promo_price' => '10']],
            ['QA' => ['price' => '10', 'promo_price' => '11']],
            ['QA' => ['price' => '80']], // Would place the saved promo above the new regular price.
            ['AE' => ['price' => '2.50']],
            ['XX' => ['price' => '2.50']],
        ] as $bad) {
            $this->patchPrices($product, [
                'variants' => [['id' => $variant->id, 'country_prices' => ['OM' => ['price' => '19']]]],
                'country_prices' => $bad,
            ])->assertSessionHasErrors();
            $this->assertPrice($variant, 'OM', '11.763', '10.349');
            $this->assertPrice($product, 'QA', '91.23', '88.55');
            $this->assertPrice($product, 'OM', '9.321', '8.876');
        }

        $full = $this->form();
        $full['price'] = '120';
        $full['variants'][0]['id'] = $variant->id;
        $full['variants'][0]['country_prices']['OM']['price'] = '0.0019';
        $this->put(route('admin.products.update', $product), $full)->assertSessionHasErrors();
        $this->assertSame('80.25', $product->fresh()->price);
        $this->assertPrice($variant, 'OM', '11.763', '10.349');
    }

    public function test_variant_ids_must_be_owned_and_distinct_before_any_writes(): void
    {
        $this->admin();
        $product = $this->createFixture();
        $mine = $product->variants()->sole();
        $other = $this->createFixture('PHASE3-OTHER')->variants()->sole();

        $row = ['id' => $mine->id, 'country_prices' => ['OM' => ['price' => '14']]];
        foreach ([[$row, ['id' => $other->id] + $row], [$row, $row]] as $bad) {
            $this->patchPrices($product, [
                'country_prices' => ['QA' => ['price' => '200']], 'variants' => $bad,
            ])->assertSessionHasErrors();
            $this->assertPrice($product, 'QA', '91.23', '88.55');
            $this->assertPrice($mine, 'OM', '11.763', '10.349');
            $this->assertPrice($other, 'OM', '11.763', '10.349');
        }

        $full = $this->form();
        $full['variants'][0]['id'] = $other->id;
        $full['variants'][0]['sku'] = $other->sku; // No SKU collision to mask an ownership error.
        $full['variants'][0]['country_prices']['QA']['price'] = '222.00';
        $this->put(route('admin.products.update', $product), $full)->assertSessionHasErrors();
        $this->assertSame($mine->id, $product->variants()->sole()->id);
        $this->assertPrice($other, 'QA', '112.31', '108.51');
    }

    public function test_sparse_edits_preserve_uae_storefront_order_history_and_inventory_with_flag_off(): void
    {
        $this->admin();
        config(['app.multi_country' => false]);
        foreach (['currency', 'currency_code'] as $key) {
            Setting::where('key', $key)->firstOrFail()->update(['value' => 'AED']);
        }
        $product = $this->createFixture();
        $variant = $product->variants()->sole();
        app(CartService::class)->add($product, $variant, 2);
        $order = app(OrderService::class)->create([
            'customer_name' => 'Fixture Customer', 'phone' => '+971501234567',
            'city' => 'Dubai', 'address' => 'Fixture Street', 'payment_method' => 'cod',
        ], (string) Str::uuid());
        $line = $order->items()->sole();
        $this->assertSame('AED', $order->currency);
        $this->assertNull($order->delivery_country_code);
        $this->assertSame('88.75', $line->unit_price);
        $this->assertSame('177.50', $line->line_total);
        $snapshot = $line->getRawOriginal();
        $stock = $variant->fresh()->stock;
        $this->assertEquals(6, $stock);
        $this->patchPrices($product, [
            'country_prices' => ['QA' => ['price' => '155.23']],
            'variants' => [['id' => $variant->id, 'country_prices' => ['OM' => ['price' => '22.571']]]],
        ])->assertSessionHasNoErrors();
        $this->assertPrice($product, 'QA', '155.23', '88.55');
        $this->assertPrice($variant, 'OM', '22.571', '10.349');
        $this->assertSame($snapshot, $line->fresh()->getRawOriginal());
        $this->assertEquals([$variant->id], $product->variants()->pluck('id')->all());
        $this->assertEquals(0, $product->fresh()->stock);
        $this->assertSame($stock, $variant->fresh()->stock);
        $this->assertSame('70.25', $product->fresh()->current_price);
        $this->assertSame('88.75', $variant->fresh()->current_price);
        $this->get(route('products.show', $product))->assertOk()
            ->assertSee('88.75 AED')->assertDontSee('22.571')->assertDontSee('155.23');
        Http::assertNothingSent();
    }

    public function test_editor_completeness_and_json_receipt_before_taking_any_price_or_inventory_action(): void
    {
        $this->admin();
        $product = $this->createFixture();
        $variant = $product->variants()->sole();
        $url = route('admin.products.country-prices.update', $product);
        $patch = ['country_price_form' => '1', 'country_prices' => ['QA' => ['price' => '123.45']]];

        $truncated = ['country_price_form' => '1'] + $this->form();
        unset($truncated['variants']);
        $truncated['has_variants'] = '0';
        $truncated['price'] = '150';
        $this->put(route('admin.products.update', $product), $truncated)
            ->assertSessionHasErrors('country_price_form_complete');
        $this->patchJson($url, $patch)->assertUnprocessable()->assertJsonValidationErrors('country_price_form_complete');
        $this->assertPrice($product, 'QA', '91.23', '88.55');
        $this->assertSame('80.25', $product->fresh()->price);
        $this->assertSame($variant->id, $product->variants()->sole()->id);
        $this->assertEquals(8, $variant->fresh()->stock);

        $marked = ['country_price_form_complete' => '1'] + $patch;
        $this->patchJson($url, ['stock' => 99] + $marked)->assertUnprocessable()->assertJsonValidationErrors('stock');
        $this->patchJson($url, ['variants' => [['id' => $variant->id, 'stock' => 99]]] + $marked)
            ->assertUnprocessable()->assertJsonValidationErrors('variants.0');
        $this->assertPrice($product, 'QA', '91.23', '88.55');
        $normal = $this->form();
        $normal['variants'][0]['id'] = $variant->id.'oops';
        $normal['variants'][0]['stock'] = 99;
        $this->put(route('admin.products.update', $product), $normal)->assertSessionHasErrors('variants.0.id');
        $this->assertSame($variant->id, $product->variants()->sole()->id);
        $this->assertEquals(8, $variant->fresh()->stock);
        $this->patchJson($url, $marked)->assertNoContent();
        $this->assertPrice($product, 'QA', '123.45', '88.55');
        $this->assertPrice($variant, 'OM', '11.763', '10.349');
    }

    public function test_localized_form_exposes_correct_scales_fields_and_edit_only_save(): void
    {
        $this->admin();
        $product = $this->createFixture();
        $this->get(route('admin.products.create'))->assertOk()->assertDontSee('data-price-only-url=', false);
        foreach (['ar' => 'rtl', 'fr' => 'ltr', 'en' => 'ltr'] as $lang => $dir) {
            $response = $this->withSession(['locale' => $lang])->get(route('admin.products.edit', $product))->assertOk()
                ->assertSee('dir="'.$dir.'"', false)->assertSee('QAR')->assertSee('OMR')
                ->assertSee('name="country_prices[QA][clear]"', false)
                ->assertSee('name="variants[0][country_prices][OM][price]"', false)
                ->assertSee('data-variant-price-name="[country_prices][OM][price]"', false)
                ->assertSee('data-price-only-url="'.route('admin.products.country-prices.update', $product).'"', false)
                ->assertDontSee('catalog-pricing.');
            $doc = new \DOMDocument();
            $this->assertTrue($doc->loadHTML($response->getContent(), LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING));
            $xpath = new \DOMXPath($doc);
            foreach ([
                ['country_prices[QA][price]', '91.23', '0.01'],
                ['variants[0][country_prices][OM][price]', '11.763', '0.001'],
            ] as [$name, $value, $step]) {
                $nodes = $xpath->query(sprintf('//input[@name="%s" and @value="%s" and @step="%s"]', $name, $value, $step));
                $this->assertSame(1, $nodes->length, $lang.': '.$name);
            }
        }
    }

    public function test_unauthenticated_and_non_admin_users_cannot_write_local_prices(): void
    {
        $product = Product::where('slug', 'amber-candle')->firstOrFail();
        $payload = ['country_prices' => ['QA' => ['price' => '21.25']]];
        $this->patchPrices($product, $payload)->assertRedirect(route('admin.login'));
        $this->actingAs(User::factory()->create(['is_admin' => false]));
        $this->patchPrices($product, $payload)->assertForbidden();
        $this->put(route('admin.products.update', $product), $this->form())->assertForbidden();
        $this->post(route('admin.products.store'), $this->form())->assertForbidden();
        $this->assertDatabaseMissing('product_country_prices', ['product_id' => $product->id]);
    }
}
