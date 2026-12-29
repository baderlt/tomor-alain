<?php

namespace Tests\Feature;

use App\Models\Country;
use App\Services\MetaEventData;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use App\Models\Order;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class AdminMarketReportingTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_can_combine_order_filters_and_keep_them_on_the_next_page(): void
    {
        $this->actingAs(User::factory()->create(['is_admin' => true]))->withSession(['locale' => 'en']);
        for ($i = 1; $i <= 26; $i++) {
            $this->order('MATCH-'.$i, 'QA', 'QAR', '51.25');
        }
        $this->order('MATCH-OMAN', 'OM', 'OMR', '13.225');
        $this->order('MATCH-WRONG-CURRENCY', 'QA', 'AED', '90.00');
        $this->order('MATCH-PENDING', 'QA', 'QAR', '45.00', 'pending');
        $this->order('OTHER', 'QA', 'QAR', '20.00');
        $this->order('OLD', null, 'MAD', '90.00');

        $filters = ['country' => 'QA', 'currency' => 'QAR', 'q' => 'MATCH', 'status' => 'confirmed'];
        $list = $this->get(route('admin.orders.index', $filters))->assertOk()
            ->assertSee('name="country"', false)->assertSee('name="currency"', false)
            ->assertSee('Showing 1–25 of 26 results')->assertSee('rel="next"', false)
            ->assertSee('Qatar')->assertSee('51.25')->assertSee('<th>Currency</th>', false)->assertSee('<bdi dir="ltr">QAR</bdi>', false);

        $orders = $list->viewData('orders');
        $this->assertSame(26, $orders->total());
        $this->assertCount(25, $orders);
        $this->assertTrue($orders->getCollection()->every(fn (Order $order) => $order->delivery_country_code === 'QA'
            && $order->currency === 'QAR' && $order->status === 'confirmed' && str_starts_with($order->number, 'MATCH-')));
        $this->withSession(['locale' => 'ar'])->get($orders->nextPageUrl())->assertOk()
            ->assertSee('عرض 26–26 من أصل 26 نتيجة')->assertSee('rel="prev"', false)
            ->assertSee('السابق')->assertDontSee('pagination.previous')
            ->assertViewHas('orders', fn ($page) => $page->count() === 1 && $page->first()->number === 'MATCH-1');
        $this->withSession(['locale' => 'fr'])->get($orders->nextPageUrl())->assertOk()
            ->assertSee('Résultats 26–26 sur 26')->assertSee('Précédent');
        $this->withSession(['locale' => 'en']);

        $legacy = $this->get(route('admin.orders.index', ['country' => 'unrecorded', 'currency' => 'MAD']))->assertOk();
        $this->assertSame(['OLD'], $legacy->viewData('orders')->pluck('number')->all());
        $this->assertContains('MAD', $legacy->viewData('currencies'));
        $legacy->assertSee('Country not recorded')->assertSee('90.00')->assertSee('<bdi dir="ltr">MAD</bdi>', false);
        $this->getJson(route('admin.orders.index', ['country' => ['QA'], 'currency' => 'XXXX']))
            ->assertUnprocessable()->assertJsonValidationErrors(['country', 'currency']);
    }

    public function test_every_order_metric_uses_the_selected_country_and_currency(): void
    {
        $this->actingAs(User::factory()->create(['is_admin' => true]))->withSession(['locale' => 'en']);
        Setting::create(['key' => 'currency_code', 'value' => 'AED', 'group' => 'general']);
        $this->travelTo(now()->setTime(12, 0));

        $this->order('OM-1', 'OM', 'OMR', '15.751')->items()->create([
            'product_name' => 'Oman item', 'sku' => 'OM-1', 'quantity' => 1, 'unit_price' => '15.751', 'line_total' => '15.751',
        ]);
        $this->order('OM-CANCELLED', 'OM', 'OMR', '99.999', 'cancelled')->items()->create([
            'product_name' => 'Cancelled item', 'sku' => 'OM-2', 'quantity' => 1, 'unit_price' => '99.999', 'line_total' => '99.999',
        ]);
        $this->order('OM-OLDER', 'OM', 'OMR', '12.001', 'pending', ['created_at' => now()->subDay()]);
        $this->order('OM-WRONG', 'OM', 'AED', '800.00');
        $this->order('AE-1', 'AE', 'AED', '11.00');
        $this->order('QA-1', 'QA', 'QAR', '110.00')->items()->create([
            'product_name' => 'Qatar item', 'sku' => 'QA-1', 'quantity' => 1, 'unit_price' => '110.00', 'line_total' => '110.00',
        ]);
        $this->order('LEGACY-AED', null, 'AED', '20.00');
        $this->order('LEGACY-MAD', null, 'MAD', '500.00');
        $this->order('OM-PREVIEW', 'OM', 'OMR', '600.123', 'confirmed', [
            'market_order_snapshot' => ['phase' => 9, 'scope' => 'staging_payment'],
        ]);

        // Reporting remains available when a country is closed to new orders.
        $this->assertFalse(Country::findOrFail('OM')->is_active);
        $om = $this->get(route('admin.dashboard', ['country' => 'OM']))->assertOk()
            ->assertViewHas('currency', 'OMR')->assertViewHas('selectedCountry', 'OM')
            ->assertSee('27.752 OMR')->assertSee('15.751 OMR')->assertSee('13.876 OMR');
        $this->assertEqualsCanonicalizing(['OM-1', 'OM-CANCELLED', 'OM-OLDER'], $om->viewData('recentOrders')->pluck('number')->all());
        $stats = $om->viewData('stats');
        $this->assertSame(3, $stats['orders']);
        $this->assertSame(1, $stats['pending_orders']);
        $this->assertSame(2, $stats['today_orders']);
        $this->assertEquals(15.751, $stats['today_revenue']);
        $this->assertEquals(27.752, $om->viewData('dailySales')->sum('revenue'));
        $this->assertSame(1, (int) $om->viewData('statusCounts')['cancelled']);
        $this->assertSame(['Oman item'], $om->viewData('topProducts')->pluck('product_name')->all());

        foreach (['AE' => ['AED', '11.00', 'AE-1'], 'QA' => ['QAR', '110.00', 'QA-1']] as $code => [$currency, $total, $number]) {
            $dashboard = $this->get(route('admin.dashboard', ['country' => $code]))->assertOk()
                ->assertViewHas('currency', $currency)->assertSee("$total $currency");
            $this->assertSame([$number], $dashboard->viewData('recentOrders')->pluck('number')->all());
        }
        $legacy = $this->get(route('admin.dashboard'))->assertOk()->assertSee('20.00 AED');
        $this->assertSame(['LEGACY-AED'], $legacy->viewData('recentOrders')->pluck('number')->all());

        $historical = $this->get(route('admin.dashboard', ['currency' => 'MAD']))->assertOk();
        $this->assertSame(['LEGACY-MAD'], $historical->viewData('recentOrders')->pluck('number')->all());
        $historical->assertSee('500.00 MAD')->assertDontSee('500.00 AED');
        $this->getJson(route('admin.dashboard', ['source' => 'preview']))->assertUnprocessable();
        config(['app.multi_country' => true, 'storefront_country.catalog_preview' => true]);
        $this->get(route('admin.dashboard', ['country' => 'OM']))->assertOk()
            ->assertViewHas('stats', fn ($stats) => (float) $stats['revenue'] === 27.752)
            ->assertDontSee('OM-PREVIEW');
        $preview = $this->get(route('admin.dashboard', ['country' => 'OM', 'source' => 'preview']))->assertOk()
            ->assertSee('Simulated orders only');
        $this->assertSame(['OM-PREVIEW'], $preview->viewData('recentOrders')->pluck('number')->all());
        $this->assertEquals(600.123, $preview->viewData('stats')['revenue']);
        $this->get(route('admin.dashboard', ['country' => 'OM', 'currency' => 'AED']))->assertOk()
            ->assertViewHas('recentOrders', fn ($rows) => $rows->pluck('number')->all() === ['OM-WRONG']);
    }

    public function test_order_details_and_print_use_saved_delivery_country_and_currency_precision(): void
    {
        $oman = $this->order('OM-INVOICE', 'OM', 'OMR', '15.751', 'confirmed', [
            'subtotal' => '14.501', 'shipping_total' => '1.250',
        ]);
        $oman->items()->create(['product_name' => 'Dates', 'sku' => 'DATE-1', 'quantity' => 1,
            'unit_price' => '14.501', 'line_total' => '14.501']);
        $qatar = $this->order('QA-INVOICE', 'QA', 'QAR', '25.50');

        $this->get(route('admin.orders.print', $oman))->assertRedirect(route('admin.login'));
        $this->actingAs(User::factory()->create(['is_admin' => false]))
            ->get(route('admin.dashboard', ['country' => 'OM']))->assertForbidden();
        $this->actingAs(User::factory()->create(['is_admin' => true]));

        foreach (['en' => 'Oman', 'fr' => 'Oman', 'ar' => 'سلطنة عُمان'] as $locale => $countryName) {
            $this->withSession(['locale' => $locale]);
            foreach (['admin.orders.show', 'admin.orders.print'] as $route) {
                $this->get(route($route, $oman))->assertOk()->assertSee($countryName)
                    ->assertSee('15.751 OMR')->assertSee('14.501 OMR')->assertSee('1.250 OMR')
                    ->assertDontSee('15.75 OMR');
                $this->get(route($route, $qatar))->assertOk()->assertSee('25.50 QAR')->assertDontSee('25.500 QAR');
            }
        }
        $this->assertSame('15.751', $oman->fresh()->total);
        $this->assertSame('OM', $oman->fresh()->delivery_country_code);
    }

    public function test_simulated_orders_are_separate_in_the_list_header_and_detail(): void
    {
        $this->actingAs(User::factory()->create(['is_admin' => true]))->withSession(['locale' => 'en']);
        $real = $this->order('LIVE-OMAN', 'OM', 'OMR', '1.234');
        $sim = $this->order('SIMULATED-OMAN', 'OM', 'OMR', '8.765', 'pending', ['market_order_snapshot' => ['scope' => 'staging_cod']]);
        $this->get(route('admin.orders.index'))->assertOk()->assertSee($real->number)->assertDontSee($sim->number);
        $this->get(route('admin.orders.show', $sim))->assertNotFound();
        $this->get(route('admin.orders.print', $sim))->assertNotFound();
        config(['app.multi_country' => true, 'storefront_country.catalog_preview' => true]);
        $this->get(route('admin.orders.index', ['source' => 'preview']))->assertOk()
            ->assertViewHas('orders', fn ($rows) => $rows->pluck('number')->all() === [$sim->number]);
        $this->get(route('admin.orders.show', $sim))->assertOk()->assertSee('read-only')->assertDontSee('name="payment_status"', false);
        $this->patch(route('admin.orders.update', $sim), ['status' => 'cancelled', 'payment_status' => 'paid'])->assertStatus(409);
        $this->assertSame('pending', $sim->fresh()->status);
    }

    public function test_staging_admin_opens_on_visible_preview_orders_and_keeps_live_data_separate(): void
    {
        $this->actingAs(User::factory()->create(['is_admin' => true]))->withSession(['locale' => 'en']);
        config(['app.multi_country' => true, 'storefront_country.catalog_preview' => true]);
        $this->order('STAGE-UAE', 'AE', 'AED', '45.00', 'pending', ['market_order_snapshot' => ['scope' => 'staging_cod']]);
        $this->order('STAGE-QATAR', 'QA', 'QAR', '72.00', 'pending', ['market_order_snapshot' => ['scope' => 'staging_cod']]);
        $this->order('LIVE-LEGACY', null, 'AED', '100.00', 'pending');

        try {
            $this->app->detectEnvironment(fn () => 'staging');
            $this->get(route('admin.dashboard'))->assertOk()->assertViewHas('source', 'preview')
                ->assertViewHas('selectedCountry', 'AE')->assertViewHas('currency', 'AED')
                ->assertViewHas('recentOrders', fn ($orders) => $orders->pluck('number')->all() === ['STAGE-UAE'])
                ->assertSee('Simulated orders only')->assertSee('STAGE-UAE')->assertDontSee('LIVE-LEGACY');
            $this->get(route('admin.orders.index'))->assertOk()->assertViewHas('source', 'preview')
                ->assertSee('STAGE-UAE')->assertSee('STAGE-QATAR')->assertDontSee('LIVE-LEGACY');
            $this->get(route('admin.dashboard', ['country' => 'QA']))->assertOk()->assertViewHas('currency', 'QAR')
                ->assertViewHas('recentOrders', fn ($orders) => $orders->pluck('number')->all() === ['STAGE-QATAR']);
            $this->get(route('admin.dashboard', ['source' => 'live']))->assertOk()->assertSee('LIVE-LEGACY')->assertDontSee('STAGE-UAE');
            $this->get(route('admin.orders.index', ['source' => 'live']))->assertOk()->assertSee('LIVE-LEGACY')->assertDontSee('STAGE-UAE');
        } finally {
            $this->app->detectEnvironment(fn () => 'testing');
        }
    }

    public function test_admin_reports_actual_orders_and_defaults_to_uae_when_preview_orders_are_hidden(): void
    {
        $this->actingAs(User::factory()->create(['is_admin' => true]))->withSession(['locale' => 'en']);
        config(['app.multi_country' => true, 'storefront_country.admin_preview_orders' => false, 'storefront_country.catalog_preview' => true]);
        $this->order('IMPORTED-UAE', 'AE', 'AED', '100.00');
        $this->order('ACTUAL-QATAR', 'QA', 'QAR', '12.34');
        $this->order('ACTUAL-OMAN', 'OM', 'OMR', '17.345');
        $this->order('SIMULATED-UAE', 'AE', 'AED', '900.00', 'confirmed', ['market_order_snapshot' => ['scope' => 'staging_cod']]);

        try {
            $this->app->detectEnvironment(fn () => 'staging');
            $this->get(route('admin.orders.index'))->assertOk()->assertDontSee('name="source"', false)
                ->assertSee('IMPORTED-UAE')->assertDontSee('SIMULATED-UAE');
            $this->get(route('admin.dashboard'))->assertOk()->assertDontSee('name="source"', false)
                ->assertViewHas('selectedCountry', 'AE')->assertViewHas('currency', 'AED')
                ->assertViewHas('stats', fn ($stats) => $stats['orders'] === 1 && (float) $stats['revenue'] === 100.0);
            foreach (['QA' => '12.34 QAR', 'OM' => '17.345 OMR'] as $country => $amount) {
                $this->get(route('admin.dashboard', ['country' => $country]))->assertOk()->assertSee($amount);
            }
            $this->getJson(route('admin.orders.index', ['source' => 'preview']))->assertUnprocessable();
        } finally {
            $this->app->detectEnvironment(fn () => 'testing');
        }
    }

    public function test_mail_render_and_tracking_payload_keep_the_saved_currency_and_precision_without_sending(): void
    {
        Http::preventStrayRequests();
        Mail::fake();
        foreach (['OM' => ['OMR', '1.234'], 'QA' => ['QAR', '5.20'], 'AE' => ['AED', '6.51']] as $country => [$currency, $amount]) {
            $order = $this->order('MAIL-'.$country, $country, $currency, $amount);
            $order->items()->create(['product_name' => 'Dates', 'sku' => 'TEST', 'quantity' => 1, 'unit_price' => $amount, 'line_total' => $amount]);
            $html = view('emails.admin-new-order', ['order' => $order->fresh()])->render();
            $this->assertStringContainsString("$amount $currency", $html);
            $payload = app(MetaEventData::class)->order($order->fresh());
            $this->assertSame($currency, $payload['currency']);
            $this->assertSame((float) $amount, $payload['value']);
            $this->assertSame((float) $amount, $payload['contents'][0]['item_price']);
        }
        Mail::assertNothingSent();
        Http::assertNothingSent();
    }

    public function test_original_admin_remains_readable_before_country_schema_is_installed(): void
    {
        // TestCase rejects anything except an isolated SQLite :memory: connection.
        $this->actingAs(User::factory()->create(['is_admin' => true]))->withSession(['locale' => 'en']);
        $this->order('HISTORICAL', null, 'MAD', '200.00');
        \Illuminate\Support\Facades\Schema::table('orders', function ($table) {
            $table->renameColumn('delivery_country_code', 'unused_fixture_country');
        });
        \Illuminate\Support\Facades\Schema::table('orders', function ($table) {
            $table->renameColumn('market_order_snapshot', 'unused_fixture_snapshot');
        });
        \Illuminate\Support\Facades\Schema::rename('countries', 'unused_fixture_countries');
        $this->get(route('admin.dashboard', ['currency' => 'MAD']))
            ->assertOk()->assertSee('200.00 MAD')->assertSee('HISTORICAL');
        $this->get(route('admin.orders.index', ['country' => 'unrecorded', 'currency' => 'MAD']))
            ->assertOk()->assertSee('HISTORICAL')->assertSee('200.00');
    }

    private function order(string $number, ?string $country, string $currency, string $total, string $status = 'confirmed', array $attributes = []): Order
    {
        return Order::create($attributes + [
            'number' => $number, 'delivery_country_code' => $country, 'currency' => $currency,
            'subtotal' => $total, 'total' => $total, 'status' => $status,
            'customer_name' => 'Test customer', 'phone' => '+971501234567',
            'city' => 'Test city', 'address' => 'Test address', 'public_token' => Str::random(64),
        ]);
    }
}
