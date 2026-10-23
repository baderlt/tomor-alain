<?php

namespace Tests\Feature;

use App\Jobs\SendMetaEvent;
use App\Models\MetaEvent;
use App\Models\Order;
use App\Models\PaymentMethod;
use App\Models\Product;
use App\Models\Setting;
use App\Services\MetaConversionsApiService;
use App\Services\MetaCustomerData;
use App\Services\MetaEventData;
use App\Services\MetaTracking;
use App\Services\Payments\PaymentStatusService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\TestCase;

class MetaTrackingTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        config(['meta.pixel_id' => '1402377402105823', 'meta.capi_enabled' => true,
            'meta.access_token' => 'unit-test-token', 'meta.test_event_code' => '', 'meta.api_version' => 'v26.0']);
        Queue::fake();
        Http::preventStrayRequests();
    }

    public function test_storefront_pixel_is_scoped_and_product_payload_matches_displayed_variant(): void
    {
        $home = $this->get('/')->assertOk();
        $home->assertSee('storeMetaConfig', false)->assertDontSee('unit-test-token');
        $this->assertSame(1, substr_count($home->getContent(), 'window.storeMetaConfig ='));
        $this->get(route('admin.login'))->assertDontSee('storeMetaConfig', false);
        $product = Product::where('has_variants', true)->firstOrFail();
        $product->load('activeVariants');
        $variant = $product->activeVariants->firstWhere('stock', '>', 0) ?? $product->activeVariants->first();
        $response = $this->get(route('products.show', $product))->assertOk();
        $event = MetaEvent::where('event_name', 'ViewContent')->sole();
        $this->assertSame([$variant->sku], $event->payload['custom_data']['content_ids']);
        $this->assertEquals((float) $variant->current_price, $event->payload['custom_data']['value']);
        $response->assertSee($event->event_id);
        $this->assertDatabaseMissing('meta_events', ['event_name' => 'PageView']);
        Http::assertNothingSent();
    }

    public function test_successful_ajax_add_uses_added_quantity_promo_price_and_shared_id(): void
    {
        $product = $this->product();
        $product->update(['price' => 100, 'promo_price' => 75]);
        $response = $this->postJson(route('cart.store', $product), ['quantity' => 2])->assertOk();
        $event = MetaEvent::where('event_name', 'AddToCart')->sole();
        $response->assertJsonPath('meta_event.event_id', $event->event_id)
            ->assertJsonPath('meta_event.custom_data.content_ids.0', $product->sku)
            ->assertJsonPath('meta_event.custom_data.contents.0.quantity', 2)
            ->assertJsonPath('meta_event.custom_data.value', 150);
        $this->assertEquals(150, $event->payload['custom_data']['value']);
        Queue::assertPushed(SendMetaEvent::class);
        Http::assertNothingSent();
    }

    public function test_rejected_add_and_cart_updates_do_not_emit_add_to_cart(): void
    {
        $product = $this->product();
        $this->postJson(route('cart.store', $product), ['quantity' => 100000])->assertUnprocessable();
        $this->assertDatabaseCount('meta_events', 0);
        $this->postJson(route('cart.store', $product), ['quantity' => 1])->assertOk();
        $this->patchJson(route('cart.update', $product->id.':base'), ['quantity' => 2])->assertOk();
        $this->deleteJson(route('cart.destroy', $product->id.':base'))->assertOk();
        $this->assertDatabaseCount('meta_events', 1);
    }

    public function test_non_ajax_add_shares_event_on_next_page_and_checkout_uses_snapshot(): void
    {
        Setting::updateOrCreate(['key' => 'currency_code'], ['value' => 'AED', 'group' => 'general']);
        $product = $this->product();
        $this->post(route('cart.store', $product), ['quantity' => 2])->assertRedirect();
        $added = MetaEvent::where('event_name', 'AddToCart')->sole();
        $this->get(route('checkout.create'))->assertOk()->assertSee($added->event_id);
        $event = MetaEvent::where('event_name', 'InitiateCheckout')->sole();
        $this->assertSame('AED', $event->payload['custom_data']['currency']);
        $this->assertSame(2, $event->payload['custom_data']['num_items']);
        $this->assertGreaterThanOrEqual((float) $product->current_price * 2, $event->payload['custom_data']['value']);
    }

    public function test_cod_purchase_uses_order_snapshot_and_claims_browser_only_once(): void
    {
        [$order, $input] = $this->checkout();
        $purchase = MetaEvent::where('event_name', 'Purchase')->sole();
        $payment = MetaEvent::where('event_name', 'AddPaymentInfo')->sole();
        $this->assertEquals((float) $order->total, $purchase->payload['custom_data']['value']);
        $this->assertSame($order->currency, $purchase->payload['custom_data']['currency']);
        $this->assertSame($order->items->first()->sku, $purchase->payload['custom_data']['contents'][0]['id']);
        $this->assertSame(2, $purchase->payload['custom_data']['contents'][0]['quantity']);
        $this->post(route('checkout.store'), $input)->assertRedirect();
        $this->assertSame(1, MetaEvent::where('event_name', 'Purchase')->count());
        $this->get(route('order.success', $order->public_token))->assertOk()
            ->assertSee($purchase->event_id)->assertSee($payment->event_id)->assertDontSee('unit-test-token');
        $this->get(route('order.success', $order->public_token))->assertOk()->assertDontSee($purchase->event_id);
        $this->assertSame($purchase->event_id, $purchase->payload['event_id']);
    }

    public function test_invalid_checkout_never_creates_payment_or_purchase(): void
    {
        $this->post(route('checkout.store'), [])->assertSessionHasErrors();
        $this->assertDatabaseCount('meta_events', 0);
        $this->get(route('checkout.create'))->assertRedirect(route('cart.index'));
        $this->assertDatabaseCount('meta_events', 0);
    }

    public function test_online_purchase_waits_for_verified_payment_and_reuses_checkout_context(): void
    {
        [$order] = $this->checkout();
        // Create a pending online order from the exact same trusted order fixture.
        MetaEvent::where('event_name', 'Purchase')->delete();
        $order->update(['payment_method' => 'myfatoorah', 'payment_provider_reference' => '1234']);
        app(MetaTracking::class)->purchase($order);
        $this->get(route('order.success', $order->public_token))->assertOk();
        $this->assertDatabaseMissing('meta_events', ['event_name' => 'Purchase']);
        $status = ['invoice_status' => 'PAID', 'transaction_status' => 'SUCCESS', 'invoice_id' => '1234',
            'customer_reference' => $order->number, 'amount' => (float) $order->total, 'currency' => $order->currency, 'payment_id' => '987'];
        app(PaymentStatusService::class)->applyMyFatoorahStatus($order, $status);
        app(PaymentStatusService::class)->applyMyFatoorahStatus($order, $status);
        $purchase = MetaEvent::where('event_name', 'Purchase')->sole();
        $context = MetaEvent::where('event_name', 'AddPaymentInfo')->sole();
        $this->assertSame($context->payload['user_data'], $purchase->payload['user_data']);
        $this->assertSame(route('checkout.create'), $purchase->payload['event_source_url']);
    }

    public function test_delivery_payload_and_retries_keep_identity_and_never_repeat_success(): void
    {
        [$order] = $this->checkout();
        $event = MetaEvent::where('event_name', 'Purchase')->sole();
        $api = app(MetaConversionsApiService::class);
        Http::fake(['graph.facebook.com/*' => Http::sequence()->push([], 503)->push(['events_received' => 1])]);
        config(['meta.test_event_code' => 'TEST123']);
        $api->deliver($event->id);
        $this->assertNull($event->fresh()->sent_at);
        $api->deliver($event->id); // Active lease/backoff: no second HTTP request.
        Http::assertSentCount(1);
        $this->travel(2)->minutes();
        $api->deliver($event->id);
        $api->deliver($event->id);
        Http::assertSentCount(2);
        $this->assertNotNull($event->fresh()->sent_at);
        Http::assertSent(fn ($request) => $request->hasHeader('Authorization', 'Bearer unit-test-token')
            && $request['data'][0]['event_id'] === $event->event_id
            && $request['data'][0]['event_name'] === 'Purchase'
            && $request['data'][0]['action_source'] === 'website'
            && (float) $request['data'][0]['custom_data']['value'] === (float) $order->total
            && $request['test_event_code'] === 'TEST123');
    }

    public function test_matching_normalizes_uae_phone_email_and_keeps_browser_identifiers_unhashed(): void
    {
        $request = Request::create('/checkout', 'POST', [], ['_fbp' => 'fb.1.1750000000000.12345', '_fbc' => 'fb.1.1750000000000.ClickId'], [], [
            'REMOTE_ADDR' => '203.0.113.2', 'HTTP_USER_AGENT' => 'Test Browser',
        ]);
        $order = new Order(['phone' => '050 123 4567', 'email' => ' TEST@Example.COM ', 'city' => 'Abu Dhabi', 'customer_name' => 'client_123456789']);
        $data = app(MetaCustomerData::class)->fromRequest($request, $order);
        $this->assertSame([hash('sha256', '971501234567')], $data['ph']);
        $this->assertSame([hash('sha256', 'test@example.com')], $data['em']);
        $this->assertSame([hash('sha256', 'abudhabi')], $data['ct']);
        $this->assertSame('fb.1.1750000000000.12345', $data['fbp']);
        $this->assertSame('fb.1.1750000000000.ClickId', $data['fbc']);
        $this->assertSame('203.0.113.2', $data['client_ip_address']);
        $this->assertArrayNotHasKey('fn', $data);
        $this->assertArrayNotHasKey('external_id', $data);
    }

    public function test_missing_configuration_and_tracking_storage_failure_do_not_break_checkout(): void
    {
        config(['meta.access_token' => '']);
        [$order] = $this->checkout();
        $this->assertFalse(MetaEvent::where('event_name', 'Purchase')->sole()->capi_enabled);
        Http::assertNothingSent();
        config(['meta.pixel_id' => '']);
        $this->get('/')->assertOk()->assertDontSee('storeMetaConfig');
        $this->assertNotNull($order->id);
    }

    public function test_tracking_exception_is_isolated_from_cart_and_order(): void
    {
        $this->mock(MetaEventData::class, function ($mock) {
            $mock->shouldReceive('product')->andThrow(new \RuntimeException('simulated tracking failure'));
            $mock->shouldReceive('order')->andThrow(new \RuntimeException('simulated tracking failure'));
        });
        [$order] = $this->checkout();
        $this->assertNotNull($order->id);
        $this->assertDatabaseCount('meta_events', 0);
        Http::assertNothingSent();
    }

    public function test_transaction_rollback_never_records_checkout_events(): void
    {
        [$order] = $this->checkout();
        MetaEvent::query()->delete();
        $order->wasRecentlyCreated = true;
        DB::beginTransaction();
        app(MetaTracking::class)->checkout($order);
        DB::rollBack();
        $this->assertDatabaseCount('meta_events', 0);
        Http::assertNothingSent();
    }

    public function test_quick_view_prefetch_does_not_track_until_display_notification(): void
    {
        $product = $this->product();
        $this->get(route('products.quick-view', $product))->assertOk()->assertSee('data-meta-view-url');
        $this->assertDatabaseCount('meta_events', 0);
        $response = $this->postJson(route('meta.product-view', $product), ['value' => 0.01])->assertOk();
        $event = MetaEvent::sole();
        $response->assertJsonPath('meta_event.event_id', $event->event_id);
        $this->assertEquals((float) $product->current_price, $event->payload['custom_data']['value']);
        $product->update(['is_active' => false]);
        $this->postJson(route('meta.product-view', $product))->assertNotFound();
        $this->assertDatabaseCount('meta_events', 1);
    }

    public function test_click_identifier_is_real_and_customer_payload_is_encrypted_at_rest(): void
    {
        $this->get('/?fbclid=Real_Click_123')->assertOk();
        [$order] = $this->checkout();
        $event = MetaEvent::where('event_name', 'Purchase')->sole();
        $this->assertMatchesRegularExpression('/^fb\.1\.[0-9]{13}\.Real_Click_123$/', $event->payload['user_data']['fbc']);
        $stored = DB::table('meta_events')->where('id', $event->id)->value('payload');
        $this->assertStringNotContainsString('Real_Click_123', $stored);
        $this->assertStringNotContainsString(hash('sha256', '971501234567'), $stored);
        $this->assertArrayNotHasKey('payload', $event->toArray());
        $data = app(MetaCustomerData::class)->fromRequest(Request::create('/'));
        $this->assertArrayNotHasKey('fbc', $data);
        $this->assertArrayNotHasKey('fbp', $data);
    }

    public function test_meta_cookies_survive_laravel_cookie_middleware(): void
    {
        $this->withCredentials()->withUnencryptedCookies(['_fbp' => 'fb.1.1750000000000.123', '_fbc' => 'fb.1.1750000000000.Click'])
            ->postJson(route('cart.store', $this->product()), ['quantity' => 1])->assertOk();
        $data = MetaEvent::sole()->payload['user_data'];
        $this->assertSame('fb.1.1750000000000.123', $data['fbp']);
        $this->assertSame('fb.1.1750000000000.Click', $data['fbc']);
    }

    public function test_scheduler_recovers_missing_purchase_without_resending_delivered_events(): void
    {
        [$order] = $this->checkout();
        MetaEvent::where('event_name', 'Purchase')->delete();
        Http::fake(['graph.facebook.com/*' => Http::response(['events_received' => 1])]);
        $this->artisan('meta:deliver')->assertSuccessful();
        $purchase = MetaEvent::where('event_name', 'Purchase')->sole();
        $this->assertNotNull($purchase->sent_at);
        $count = Http::recorded()->count();
        $this->artisan('meta:deliver')->assertSuccessful();
        Http::assertSentCount($count);
        $this->assertSame(1, MetaEvent::where('event_name', 'Purchase')->count());
    }

    public function test_real_online_checkout_does_not_purchase_at_gateway_initiation(): void
    {
        Setting::updateOrCreate(['key' => 'currency_code'], ['value' => 'AED', 'group' => 'general']);
        PaymentMethod::where('code', 'myfatoorah')->firstOrFail()->update([
            'is_active' => true, 'is_live' => false,
            'settings' => ['region' => 'ARE', 'test_api_key' => 'test-key'],
        ]);
        Http::fake(['https://apitest.myfatoorah.com/v2/SendPayment' => Http::response([
            'IsSuccess' => true, 'Data' => ['InvoiceId' => 1234, 'InvoiceURL' => 'https://demo.myfatoorah.com/ie/test'],
        ])]);
        $this->postJson(route('cart.store', $this->product()), ['quantity' => 1])->assertOk();
        $this->post(route('checkout.store'), [
            'idempotency_key' => (string) Str::uuid(), 'phone' => '0501234567', 'city' => 'Dubai',
            'address' => 'Example street', 'payment_method' => 'myfatoorah',
        ])->assertRedirect('https://demo.myfatoorah.com/ie/test');
        $this->assertDatabaseMissing('meta_events', ['event_name' => 'Purchase']);
        $this->assertSame(1, MetaEvent::where('event_name', 'AddPaymentInfo')->count());
        $order = Order::sole();
        $this->get(route('order.success', $order->public_token))->assertOk();
        $this->assertDatabaseMissing('meta_events', ['event_name' => 'Purchase']);
        Http::assertSentCount(1);
    }

    private function product(): Product
    {
        return Product::where('slug', 'amber-candle')->firstOrFail();
    }

    private function checkout(): array
    {
        $this->postJson(route('cart.store', $this->product()), ['quantity' => 2])->assertOk();
        $input = ['idempotency_key' => (string) Str::uuid(), 'phone' => '0501234567',
            'email' => 'buyer@example.com', 'city' => 'Dubai', 'address' => 'Example street',
            'payment_method' => 'cod', 'total' => 0.01];
        $this->post(route('checkout.store'), $input)->assertRedirect();

        return [Order::with('items')->firstOrFail(), $input];
    }
}
