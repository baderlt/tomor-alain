<?php

namespace Tests\Feature;

use App\Models\Country;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Setting;
use App\Services\CartService;
use App\Services\OrderService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Tests\TestCase;

class CountryFoundationTest extends TestCase
{
    use RefreshDatabase;

    public function test_default_configuration_and_independent_activation(): void
    {
        $this->assertFalse(config('app.multi_country'));
        $this->assertSame(['AE'], Country::active()->pluck('code')->all());
        $this->assertSame(['AE' => 'AED', 'OM' => 'OMR', 'QA' => 'QAR'],
            Country::orderBy('code')->pluck('currency', 'code')->all());
        $this->assertSame(['AE' => '+971', 'OM' => '+968', 'QA' => '+974'],
            Country::orderBy('code')->pluck('phone_prefix', 'code')->all());

        Country::findOrFail('OM')->update(['is_active' => true, 'shipping_fee' => '1.125']);
        $this->assertSame('1.125', Country::findOrFail('OM')->shipping_fee);
        $this->assertNull(Country::findOrFail('QA')->shipping_fee);
        $this->assertSame(['AE', 'OM'], Country::active()->orderBy('code')->pluck('code')->all());
        $this->assertFalse(config('app.multi_country'));
    }

    public function test_local_prices_are_unique_per_country_and_do_not_change_base_prices_or_stock(): void
    {
        $this->seed(DatabaseSeeder::class);
        $product = Product::where('slug', 'amber-candle')->firstOrFail();
        $variant = ProductVariant::firstOrFail();
        foreach ([$product, $variant] as $item) {
            $before = $item->only('price', 'promo_price', 'current_price', 'stock');
            $item->countryPrices()->attach('OM', ['price' => '15.751', 'promo_price' => '14.999']);
            $item->countryPrices()->attach('QA', ['price' => '145.25']);
            $prices = $item->countryPrices()->get()->keyBy('code');
            $this->assertSame('15.751', (string) $prices['OM']->pivot->price);
            $this->assertSame('14.999', (string) $prices['OM']->pivot->promo_price);
            $this->assertSame(145.25, (float) $prices['QA']->pivot->price);
            $this->assertNull($prices['QA']->pivot->promo_price);
            $this->assertSame($before, $item->fresh()->only('price', 'promo_price', 'current_price', 'stock'));
        }

        $this->expectException(QueryException::class);
        $product->countryPrices()->attach('OM', ['price' => 16]);
    }

    public function test_legacy_checkout_is_unchanged_and_opt_in_snapshots_only_the_supported_default(): void
    {
        $this->seed(DatabaseSeeder::class);
        $product = Product::where('slug', 'amber-candle')->firstOrFail();
        $customer = ['customer_name' => 'Test', 'phone' => '+971501234567', 'city' => 'Dubai',
            'address' => 'Test', 'payment_method' => 'cod', 'delivery_country_code' => 'OM'];
        $service = app(OrderService::class);
        app(CartService::class)->add($product, null, 1);
        $legacy = $service->create($customer, (string) Str::uuid());
        $this->assertNull($legacy->fresh()->delivery_country_code);
        $this->assertSame('MAD', $legacy->currency);

        Setting::where('key', 'currency_code')->firstOrFail()->update(['value' => 'AED']);
        config(['app.multi_country' => true]);
        app(CartService::class)->add($product, null, 1);
        $key = (string) Str::uuid();
        $order = $service->create($customer, $key);
        $this->assertSame('AE', $order->deliveryCountry->code);
        $this->assertSame('AED', $order->currency);
        $this->assertSame($legacy->subtotal, $order->subtotal);
        $this->assertSame($order->id, $service->create($customer, $key)->id);
        $this->assertSame($product->stock - 2, $product->fresh()->stock);
        $this->assertNull($legacy->fresh()->delivery_country_code);

        Country::findOrFail('AE')->update(['is_active' => false]);
        app(CartService::class)->add($product, null, 1);
        try {
            $service->create($customer, (string) Str::uuid());
            $this->fail('An inactive country accepted a new order.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('cart', $e->errors());
        }
        $this->assertSame(2, Order::count());
        $this->assertSame($product->stock - 2, $product->fresh()->stock);
        $this->assertSame('AE', $order->fresh()->delivery_country_code);
    }

    public function test_order_and_line_amounts_retain_thousandths_after_reloading_with_no_parent_lookup(): void
    {
        $order = Order::create([
            'number' => 'TEST-OM', 'public_token' => Str::random(64), 'customer_name' => 'Test',
            'phone' => '+96890000000', 'city' => 'Muscat', 'address' => 'Test',
            'delivery_country_code' => 'OM', 'currency' => 'OMR', 'subtotal' => '31.502',
            'shipping_total' => '1.125', 'discount_total' => '0.001', 'payment_fee_amount' => '0.124',
            'total' => '32.750',
        ]);
        $line = $order->items()->create([
            'product_name' => 'Test', 'sku' => 'SKU', 'quantity' => 2,
            'unit_price' => '15.751', 'line_total' => '31.502',
        ]);

        $this->assertSame(['31.502', '1.125', '0.001', '0.124', '32.750'], array_values(
            $order->fresh()->only('subtotal', 'shipping_total', 'discount_total', 'payment_fee_amount', 'total')
        ));
        $line = OrderItem::findOrFail($line->id);
        $this->assertSame('15.751', $line->unit_price);
        $this->assertSame('31.502', $line->line_total);
        $this->assertFalse($line->relationLoaded('order'));
        $this->assertSame('15.75', (new OrderItem(['unit_price' => '15.750']))->unit_price);
        $this->assertSame('12.00', (new Order(['currency' => 'AED', 'total' => '12.000']))->total);

        $migration = require database_path('migrations/2026_12_22_000200_expand_order_amount_precision.php');
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Cannot reduce precision');
        $migration->down();
    }

    public function test_rollback_rejects_used_settings_without_deleting_data(): void
    {
        Country::findOrFail('QA')->update(['free_shipping_threshold' => '120.50']);
        $migration = require database_path('migrations/2026_12_22_000100_create_store_countries_and_prices.php');
        try {
            $migration->down();
            $this->fail('Country configuration would have been dropped.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('Country data is in use', $e->getMessage());
        }
        $this->assertSame(120.5, (float) DB::table('countries')->where('code', 'QA')->value('free_shipping_threshold'));
    }
}
