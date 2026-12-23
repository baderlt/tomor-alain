<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\User;
use App\Services\MetaTracking;
use App\Services\OrderService;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\TestCase;

class MarketOrderSafetyBoundaryTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.multi_country' => false]);
        Queue::fake();
        Http::preventStrayRequests();
    }

    private function order(string $method = 'cod', bool $stamped = false, string $status = 'pending'): Order
    {
        return Order::create([
            'number' => 'FIXTURE-'.Str::uuid(), 'public_token' => Str::random(64),
            'idempotency_key' => (string) Str::uuid(), 'customer_name' => 'Synthetic',
            'phone' => '+971501234567', 'city' => 'Fixture', 'address' => 'synthetic-private-street',
            'currency' => 'AED', 'subtotal' => '12.00', 'total' => '12.00',
            'payment_method' => $method, 'payment_status' => $status,
            'market_order_snapshot' => $stamped ? ['version' => 1, 'fixture' => true] : null,
        ]);
    }

    public function test_public_receipt_formats_the_orders_original_currency_without_exposing_stage_receipts(): void
    {
        foreach ([['OMR','2.559','2.559 OMR'],['AED','2.50','2.50 AED']] as [$currency,$amount,$label]) {
            $o=$this->order();
            $o->forceFill(['currency'=>$currency,'total'=>$amount,'subtotal'=>$amount])->save();
            $this->get(route('order.success',$o->public_token))->assertOk()->assertSeeText($label);
        }
        $this->get(route('order.success',$this->order(stamped:true)->public_token))->assertNotFound();
        Http::assertNothingSent();
    }

    private function product(bool $variants = false): Product
    {
        $category = Category::create(['name_fr' => 'Fixture', 'name_ar' => 'Fixture', 'name_en' => 'Fixture', 'slug' => (string) Str::uuid()]);
        return Product::create(['category_id' => $category->getKey(), 'name_fr' => 'Fixture', 'name_ar' => 'Fixture', 'name_en' => 'Fixture',
            'slug' => (string) Str::uuid(), 'sku' => 'FX-'.Str::random(12), 'price' => '6.00', 'has_variants' => $variants,
            'stock' => 8, 'is_active' => true]);
    }

    private function item(Order $order, Product $product, ?ProductVariant $variant = null): void
    {
        $order->items()->create(['product_id' => $product->getKey(), 'product_variant_id' => $variant?->getKey(), 'product_name' => 'Synthetic',
            'sku' => $variant?->sku ?? $product->sku, 'quantity' => 2, 'unit_price' => '6.00', 'line_total' => '12.00']);
    }

    public function test_legacy_checkout_never_returns_a_staged_order_even_when_all_flags_off(): void
    {
        $service = app(OrderService::class);
        $legacy = $this->order();
        $this->assertTrue($legacy->is($service->create([], $legacy->idempotency_key)));
        $staged = $this->order(stamped: true);
        try {
            $service->create([], $staged->idempotency_key);
            $this->fail('A preview idempotency key cannot retrieve a receipt or enter a legacy payment path.');
        } catch (HttpResponseException $e) {
            $r = $e->getResponse();
            $this->assertSame(409, $r->getStatusCode());
            $this->assertTrue($r->headers->hasCacheControlDirective('no-store'));
            $this->assertStringNotContainsString($staged->public_token, $r->getContent());
            $this->assertStringNotContainsString($staged->address, $r->getContent());
        }
        Queue::assertNothingPushed();
        Http::assertNothingSent();
    }

    public function test_unique_key_collision_after_precheck_cannot_return_a_staged_order(): void
    {
        $staged = $this->order(stamped: true);
        $target = (string) Str::uuid();
        $p = $this->product();
        $raw = [$p->getKey().':base' => ['product_id' => $p->getKey(), 'variant_id' => null, 'quantity' => 2]];
        $this->withSession(['cart.items' => $raw]);
        // Deterministically place the competing row after the result of the first lookup, before the attempted insert.
        $injected = false;
        DB::listen(function (QueryExecuted $event) use (&$injected, $target, $staged): void {
            if (! $injected && str_starts_with(strtolower($event->sql), 'select') && str_contains($event->sql, 'idempotency_key')
                && in_array($target, $event->bindings, true)) {
                $injected = true;
                DB::table('orders')->where('id', $staged->getKey())->update(['idempotency_key' => $target]);
            }
        });
        try {
            app(OrderService::class)->create(['phone' => '+971501234567', 'customer_name' => 'Synthetic',
                'city' => 'Fixture', 'address' => 'fixture', 'payment_method' => 'cod'], $target);
            $this->fail('The database duplicate-key fallback must never hand a marked order to the old checkout.');
        } catch (HttpResponseException $e) {
            $this->assertSame(409, $e->getResponse()->getStatusCode());
            $this->assertStringNotContainsString($staged->public_token, $e->getResponse()->getContent());
        }
        $this->assertTrue($injected);
        $this->assertSame(1, Order::count());
        $this->assertSame(8, (int) $p->fresh()->stock);
        $this->assertSame($raw, session('cart.items'));
        Queue::assertNothingPushed();
        Http::assertNothingSent();
    }

    public function test_public_receipt_will_not_expose_or_track_a_marked_order_or_dispatch_notifications(): void
    {
        $staged = $this->order(stamped: true);
        $tracking = $this->mock(MetaTracking::class);
        $tracking->shouldNotReceive('claimOrderBrowserEvents', 'purchase', 'checkout');
        $r = $this->get(route('order.success', $staged->public_token));
        $r->assertNotFound()->assertDontSee($staged->address)->assertDontSee($staged->number);
        $this->assertTrue($r->headers->hasCacheControlDirective('no-store'));
        Queue::assertNothingPushed();
        Http::assertNothingSent();
    }

    public function test_ordinary_admin_cod_cancellation_does_not_invent_a_restock_for_new_or_old_orders(): void
    {
        $p = $this->product();
        $this->actingAs(User::factory()->create(['is_admin' => true]));
        foreach ([false, true] as $stamped) {
            $o = $this->order(stamped: $stamped);
            $this->item($o, $p);
            foreach ([1, 2] as $attempt) {
                $response = $this->put(route('admin.orders.update', $o), ['status' => 'cancelled', 'payment_status' => 'failed']);
                if ($stamped) { $response->assertStatus(409); } else { $response->assertRedirect(); }
                $this->assertSame($stamped ? 'pending' : 'cancelled', $o->fresh()->status);
                $this->assertSame(8, (int) $p->fresh()->stock);
            }
        }
        Queue::assertNothingPushed();
        Http::assertNothingSent();
    }

    public function test_existing_tabby_only_reservation_release_restores_the_correct_skus_exactly_once(): void
    {
        $base = $this->product();
        $owner = $this->product(true);
        $variant = ProductVariant::create(['product_id' => $owner->getKey(), 'name_fr' => 'Fixture', 'name_ar' => 'Fixture',
            'name_en' => 'Fixture', 'sku' => 'VAR-FIXTURE', 'price' => '6.00', 'stock' => 4, 'is_active' => true]);
        $service = app(OrderService::class);

        foreach ([['cod', 'failed'], ['tamara', 'failed'], ['myfatoorah', 'failed'], ['tabby', 'paid']] as [$method, $status]) {
            $o = $this->order($method, false, $status);
            $this->item($o, $base);
            $service->releaseFailedTabbyOrder($o);
            $this->assertSame(8, (int) $base->fresh()->stock);
            $this->assertFalse((bool) ($o->fresh()->payment_metadata['stock_released'] ?? false));
        }
        $o = $this->order('tabby', false, 'failed');
        $this->item($o, $base);
        $this->item($o, $owner, $variant);
        foreach ([1, 2] as $attempt) {
            $service->releaseFailedTabbyOrder($o);
            $this->assertTrue($o->fresh()->payment_metadata['stock_released']);
            $this->assertSame(10, (int) $base->fresh()->stock);
            $this->assertSame(6, (int) $variant->fresh()->stock);
            $this->assertSame(8, (int) $owner->fresh()->stock);
        }
        Queue::assertNothingPushed();
        Http::assertNothingSent();
    }
}
