<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Setting;
use App\Services\Storefront\MarketPreview;
use Database\Seeders\DatabaseSeeder;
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
}
