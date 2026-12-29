<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Setting;
use App\Services\Storefront\MarketNotifications;
use App\Services\Storefront\MarketOrderWriter;
use App\Services\Storefront\MarketPayments;
use App\Services\Storefront\MarketPreview;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class MarketPreviewRolloutSafetyTest extends TestCase
{
    use RefreshDatabase;

    public function test_production_never_enables_catalogue_preview_and_both_flags_are_required(): void
    {
        config(['app.multi_country' => true, 'storefront_country.catalog_preview' => true]);
        $original = $this->app->environment();
        try {
            $this->app->detectEnvironment(fn () => 'production');
            $this->assertFalse(MarketPreview::enabled());
        } finally {
            $this->app->detectEnvironment(fn () => $original);
        }
        $this->assertTrue(MarketPreview::enabled());
        config(['storefront_country.catalog_preview' => false]);
        $this->assertFalse(MarketPreview::enabled());
        config(['storefront_country.catalog_preview' => true, 'app.multi_country' => false]);
        $this->assertFalse(MarketPreview::enabled());
    }

    public function test_explicit_ae_cannot_initiate_remote_payment_or_dispatch_orders_in_preview(): void
    {
        Http::preventStrayRequests();
        Queue::fake();
        Mail::fake();
        $this->seed(DatabaseSeeder::class);
        foreach (['currency','currency_code'] as $key) {
            Setting::where('key', $key)->firstOrFail()->update(['value' => 'AED']);
        }
        config(['app.multi_country' => true, 'storefront_country.catalog_preview' => true]);
        $this->postJson(route('storefront.country.select'), ['country' => 'AE'])->assertNoContent();
        $count = Order::count();
        $items = OrderItem::count();
        foreach (['myfatoorah','tabby','tamara'] as $provider) {
            $this->postJson(route('checkout.store'), ['storefront_market' => 'AE', 'payment_method' => $provider])
                ->assertStatus(409)->assertJsonPath('code', 'market_purchase_unavailable');
        }
        $this->assertSame($count, Order::count());
        $this->assertSame($items, OrderItem::count());
        Http::assertNothingSent();
        Mail::assertNothingSent();
        Queue::assertNothingPushed();
    }

    public function test_public_catalog_ignores_staging_writers_and_blocks_checkout(): void
    {
        Http::preventStrayRequests();
        Queue::fake();
        Mail::fake();
        $this->seed(DatabaseSeeder::class);
        Setting::whereIn('key', ['currency', 'currency_code'])->update(['value' => 'AED']);
        Setting::clearCache();
        $this->withoutMiddleware(PreventRequestForgery::class);
        config(['app.multi_country' => true, 'storefront_country.public_catalog' => true,
            'storefront_country.catalog_preview' => true, 'storefront_country.order_preview' => true,
            'storefront_country.payment_preview' => true, 'storefront_country.notification_preview' => true,
            'session.driver' => 'file', 'session.block_store' => 'file']);

        try {
            $this->app->detectEnvironment(fn () => 'production');
            $this->assertTrue(MarketPreview::enabled());
            $this->assertFalse(MarketOrderWriter::enabled());
            $this->assertFalse(MarketPayments::enabled());
            $this->assertFalse(MarketNotifications::enabled());

            $this->get(route('products.index'))->assertOk()->assertHeader('X-Storefront-Market', 'AE');
            $this->get(route('checkout.create'))->assertOk()->assertViewIs('store.ordering-unavailable')
                ->assertDontSee('data-delivery-review-form', false);
            $this->postJson(route('checkout.market.order'))->assertNotFound();
            $this->postJson(route('checkout.delivery.review'))->assertNotFound();
            $this->postJson(route('checkout.delivery.location'))->assertNotFound();
            $this->postJson(route('checkout.store'))->assertStatus(409)
                ->assertJsonPath('message', __('store-market.ordering_unavailable'));
        } finally {
            $this->app->detectEnvironment(fn () => 'testing');
        }

        $this->assertDatabaseCount('orders', 0);
        Http::assertNothingSent();
        Mail::assertNothingSent();
        Queue::assertNothingPushed();
    }
}
