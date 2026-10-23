<?php

namespace Tests\Feature;

use App\Jobs\SendAdminOrderNotification;
use App\Jobs\SendAdminWhatsAppOrderNotification;
use App\Models\Order;
use App\Models\PaymentMethod;
use App\Models\Product;
use App\Models\Setting;
use App\Models\User;
use App\Services\Payments\BnplOrderActions;
use App\Services\Payments\PaymentMethodFee;
use App\Exceptions\PaymentException;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\TestCase;

class BnplPaymentTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.locale' => 'en', 'app.fallback_locale' => 'en']);
        app()->setLocale('en');
        $this->seed(DatabaseSeeder::class);
        Setting::updateOrCreate(['key' => 'currency'], ['group' => 'general', 'value' => 'AED']);
        Setting::updateOrCreate(['key' => 'currency_code'], ['group' => 'general', 'value' => 'AED']);
        Queue::fake();
    }

    public function test_unconfigured_and_disabled_bnpl_methods_are_hidden_and_rejected(): void
    {
        $this->addProduct();
        $this->get(route('checkout.create'))
            ->assertDontSee('name="payment_method" value="tabby"', false)
            ->assertDontSee('name="payment_method" value="tamara"', false);

        foreach (['tabby', 'tamara'] as $provider) {
            $this->post(route('checkout.store'), $this->payload($provider))->assertSessionHasErrors('payment_method');
        }
        $this->assertDatabaseCount('orders', 0);
    }

    public function test_tabby_fee_uses_product_subtotal_and_is_snapshotted_in_order_and_payload(): void
    {
        $this->configure('tabby');
        $this->setFeeFixture();
        $method = PaymentMethod::where('code', 'tabby')->firstOrFail();
        $method->update(['settings' => array_merge($method->settings, ['payment_fee_percentage' => 6])]);
        $this->addProduct();
        $this->get(route('checkout.create'))->assertSee('data-tabby-fee="6.00"', false);
        Http::fake(['https://api.tabby.ai/api/v2/checkout' => Http::response([
            'status' => 'created', 'id' => 'session-1', 'payment' => ['id' => 'tabby-payment-1'],
            'configuration' => ['available_products' => ['installments' => [['web_url' => 'https://checkout.tabby.ai/test']]]],
        ])]);
        $payload = $this->payload('tabby') + ['payment_fee_amount' => '0', 'total' => '1'];
        $this->post(route('checkout.store'), $payload)->assertRedirect('https://checkout.tabby.ai/test');
        $order = Order::firstOrFail();
        $this->assertSame('100.00', $order->subtotal);
        $this->assertSame('35.00', $order->shipping_total);
        $this->assertSame('6.00', $order->payment_fee_percentage);
        $this->assertSame('6.00', $order->payment_fee_amount);
        $this->assertSame('141.00', $order->total);
        Http::assertSent(fn (Request $request) => $request->url() === 'https://api.tabby.ai/api/v2/checkout'
            && $request['payment']['amount'] === '141.00'
            && collect($request['payment']['order']['items'])->sum(fn ($item) => (float) $item['unit_price'] * $item['quantity']) === 106.0
            && $request['payment']['order']['shipping_amount'] === '35.00');
        $method->refresh()->update(['settings' => array_merge($method->settings, ['payment_fee_percentage' => 8])]);
        $this->assertSame('6.00', $order->fresh()->payment_fee_percentage);
        $this->assertSame('141.00', $order->fresh()->total);
        $this->post(route('checkout.store'), $payload)->assertRedirect('https://checkout.tabby.ai/test');
        $this->assertDatabaseCount('orders', 1);
    }

    public function test_tamara_fee_is_independent_and_cod_remains_unsurcharged(): void
    {
        $this->configure('tamara');
        $this->setFeeFixture();
        $tamara = PaymentMethod::where('code', 'tamara')->firstOrFail();
        $tamara->update(['settings' => array_merge($tamara->settings, ['payment_fee_percentage' => 8, 'min_amount' => 140])]);
        $this->addProduct();
        $this->post(route('checkout.store'), $this->payload('cod'))->assertRedirect();
        $cod = Order::firstOrFail();
        $this->assertSame('135.00', $cod->total);
        $this->assertSame('0.00', $cod->payment_fee_amount);
        $this->addProduct();
        $this->get(route('checkout.create'))->assertSee('data-tamara-fee="8.00"', false)
            ->assertSee('data-payment-fee-row="tamara"', false);
        Http::fake(['https://api-sandbox.tamara.co/checkout' => Http::response([
            'order_id' => 'tamara-order-1', 'checkout_id' => 'checkout-1',
            'status' => 'new', 'checkout_url' => 'https://checkout.tamara.co/test',
        ])]);
        $payload = $this->payload('tamara') + ['payment_fee_amount' => '0', 'total' => '1'];
        $this->post(route('checkout.store'), $payload)->assertRedirect('https://checkout.tamara.co/test');
        $tamaraOrder = Order::where('payment_method', 'tamara')->firstOrFail();
        $this->assertSame('143.00', $tamaraOrder->total);
        $this->assertSame('8.00', $tamaraOrder->payment_fee_amount);
        $this->assertSame('8.00', $tamaraOrder->payment_fee_percentage);
        Http::assertSent(fn (Request $request) => $request->url() === 'https://api-sandbox.tamara.co/checkout'
            && $request['total_amount']['amount'] === 143.0
            && $request['shipping_amount']['amount'] === 35.0
            && collect($request['items'])->sum(fn ($item) => (float) $item['total_amount']['amount']) === 108.0);
        $tamara->refresh()->update(['settings' => array_merge($tamara->settings, ['payment_fee_percentage' => 0])]);
        $this->assertSame('8.00', $tamaraOrder->fresh()->payment_fee_percentage);
        $this->assertSame('143.00', $tamaraOrder->fresh()->total);
        $this->post(route('checkout.store'), $payload)->assertRedirect('https://checkout.tamara.co/test');
        $this->assertDatabaseCount('orders', 2);
        $this->assertSame(6.25, PaymentMethodFee::amount(100, 6.25));
        $this->assertSame(0.01, PaymentMethodFee::amount(0.16, 6.25));
    }

    public function test_admin_saves_independent_encrypted_credentials_and_masks_them(): void
    {
        $admin = User::where('email', 'admin@example.com')->firstOrFail();
        $this->actingAs($admin)->put(route('admin.settings.payments'), [
            'cod_enabled' => '1', 'myfatoorah_environment' => 'test', 'myfatoorah_region' => 'ARE',
            'tabby_enabled' => '1', 'tabby_environment' => 'test', 'tabby_merchant_code' => 'ae',
            'tabby_test_secret_key' => 'tabby-new-secret', 'tabby_test_webhook_secret' => 'tabby-new-hook',
            'tabby_min_amount' => '1', 'tabby_max_amount' => '100000',
            'tabby_payment_fee_percentage' => '6.25',
            'tamara_enabled' => '1', 'tamara_environment' => 'test',
            'tamara_test_api_token' => 'tamara-new-token', 'tamara_test_notification_token' => 'tamara-new-hook',
            'tamara_min_amount' => '1', 'tamara_max_amount' => '100000',
            'tamara_payment_fee_percentage' => '7.50',
        ])->assertSessionHasNoErrors();
        foreach (['tabby' => 'tabby-new-secret', 'tamara' => 'tamara-new-token'] as $provider => $secret) {
            $method = PaymentMethod::where('code', $provider)->firstOrFail();
            $this->assertTrue($method->is_active);
            $this->assertStringNotContainsString($secret, (string) DB::table('payment_methods')->where('id', $method->id)->value('settings'));
        }
        $this->assertSame(6.25, PaymentMethodFee::percentage(PaymentMethod::where('code', 'tabby')->firstOrFail()));
        $this->assertSame(7.5, PaymentMethodFee::percentage(PaymentMethod::where('code', 'tamara')->firstOrFail()));
        $page = $this->actingAs($admin)->get(route('admin.settings.edit'));
        $page->assertOk()->assertDontSee('tabby-new-secret')->assertDontSee('tamara-new-token')
            ->assertSee('**************secret')->assertSee('**************-token');
        $this->actingAs($admin)->put(route('admin.settings.payments'), [
            'cod_enabled' => '1', 'myfatoorah_environment' => 'test', 'myfatoorah_region' => 'ARE',
            'tabby_payment_fee_percentage' => '-1',
        ])->assertSessionHasErrors('tabby_payment_fee_percentage');
        $this->actingAs($admin)->put(route('admin.settings.payments'), [
            'cod_enabled' => '1', 'myfatoorah_environment' => 'test', 'myfatoorah_region' => 'ARE',
            'tamara_payment_fee_percentage' => '-1',
        ])->assertSessionHasErrors('tamara_payment_fee_percentage');
    }

    public function test_merchant_minimum_shows_both_methods_but_blocks_under_minimum_orders(): void
    {
        foreach (['tabby', 'tamara'] as $provider) {
            $this->configure($provider);
            $method = PaymentMethod::where('code', $provider)->firstOrFail();
            $method->update(['settings' => array_merge($method->settings, ['min_amount' => 200, 'max_amount' => 100000])]);
        }
        $this->addProduct();
        $checkout = $this->get(route('checkout.create'));
        foreach (['tabby', 'tamara'] as $provider) {
            $checkout->assertSee('name="payment_method" value="'.$provider.'"', false)
                ->assertSee('data-bnpl-minimum="200.00"', false)
                ->assertSee(__('store.bnpl_minimum_caption', ['amount' => '200.00 AED']));
            $this->post(route('checkout.store'), $this->payload($provider))
                ->assertSessionHasErrors(['payment_method' => __('store.bnpl_minimum_validation', [
                    'amount' => '200.00 AED', 'provider' => __('store.payment_methods.'.$provider.'.name'),
                ])]);
        }
        $this->assertDatabaseCount('orders', 0);

        foreach (['tabby', 'tamara'] as $provider) {
            $method = PaymentMethod::where('code', $provider)->firstOrFail();
            $method->update(['settings' => array_merge($method->settings, ['min_amount' => 150])]);
        }
        $this->get(route('checkout.create'))
            ->assertSee('data-bnpl-minimum="150.00"', false)
            ->assertSee('name="payment_method" value="tabby"', false)
            ->assertSee('name="payment_method" value="tamara"', false);
    }

    public function test_tabby_missing_and_invalid_details_do_not_create_orders(): void
    {
        $this->configure('tabby');
        $this->addProduct();
        Http::fake();

        $checkout = $this->get(route('checkout.create'))
            ->assertSee('images/payments/tabby-wordmark.svg', false)
            ->assertDontSee('Buy now, pay later.')
            ->assertSee('data-bnpl-modal', false);
        $this->assertMatchesRegularExpression('/<input type="hidden" name="customer_name" value="client_[0-9]{9}">/', $checkout->getContent());
        $this->assertStringNotContainsString('<span>'.__('store.customer_name').'</span>', $checkout->getContent());

        $generatedName = $this->payload('tabby');
        $generatedName['customer_name'] = 'client_123456789';
        $this->post(route('checkout.store'), $generatedName)->assertSessionHasErrors('customer_name');

        $missing = $this->payload('tabby');
        unset($missing['email'], $missing['postal_code']);
        $this->post(route('checkout.store'), $missing)->assertSessionHasErrors(['email', 'postal_code']);
        $this->get(route('checkout.create'))->assertSee('data-open-on-load="1"', false);

        $invalid = $this->payload('tabby');
        $invalid['email'] = 'not-an-email';
        $invalid['postal_code'] = str_repeat('X', 33);
        $this->post(route('checkout.store'), $invalid)->assertSessionHasErrors(['email', 'postal_code']);

        $this->assertDatabaseCount('orders', 0);
        Http::assertNothingSent();
    }

    public function test_tamara_requires_name_but_not_email_or_postal_code(): void
    {
        $this->configure('tamara');
        $this->addProduct();
        $this->get(route('checkout.create'))->assertSee('images/payments/tamara-wordmark-en.svg', false)
            ->assertDontSee('Buy now, pay later.');
        Http::fake(['https://api-sandbox.tamara.co/checkout' => Http::response([
            'order_id' => 'tamara-order-1', 'checkout_id' => 'checkout-1',
            'status' => 'new', 'checkout_url' => 'https://checkout.tamara.co/test',
        ])]);

        $missingName = $this->payload('tamara');
        unset($missingName['customer_name'], $missingName['email'], $missingName['postal_code']);
        $this->post(route('checkout.store'), $missingName)->assertSessionHasErrors('customer_name');
        $this->assertDatabaseCount('orders', 0);

        $invalidEmail = $this->payload('tamara');
        $invalidEmail['email'] = 'not-an-email';
        $this->post(route('checkout.store'), $invalidEmail)->assertSessionHasErrors('email');
        $this->assertDatabaseCount('orders', 0);

        $withoutExtraFields = $this->payload('tamara');
        unset($withoutExtraFields['email'], $withoutExtraFields['postal_code']);
        $this->post(route('checkout.store'), $withoutExtraFields)
            ->assertRedirect('https://checkout.tamara.co/test');
        $this->assertNull(Order::firstOrFail()->email);
        Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/checkout')
            && ! array_key_exists('email', $request['consumer']));
    }

    public function test_cod_keeps_generated_customer_name_without_a_visible_name_field(): void
    {
        $this->addProduct();
        $payload = $this->payload('cod');
        unset($payload['customer_name']);

        $this->post(route('checkout.store'), $payload)->assertRedirect();

        $this->assertMatchesRegularExpression('/^client_[0-9]{9}$/', Order::firstOrFail()->customer_name);
    }

    public function test_tabby_checkout_is_idempotent_and_verified_return_marks_paid_once(): void
    {
        $this->configure('tabby');
        $this->addProduct();
        $captured = false;
        Http::fake(function (Request $request) use (&$captured) {
            if (str_ends_with($request->url(), '/checkout')) {
                return Http::response([
                    'status' => 'created', 'payment' => ['id' => 'tabby-payment-1'],
                    'configuration' => ['available_products' => ['installments' => [
                        ['web_url' => 'https://checkout.tabby.ai/test'],
                    ]]],
                ]);
            }
            if (str_ends_with($request->url(), '/captures')) {
                $captured = true;
            }

            return Http::response(array_merge($this->tabbyStatus($captured ? 'CLOSED' : 'AUTHORIZED'),
                ['captures' => $captured ? [['amount' => (string) Order::firstOrFail()->total]] : []]));
        });
        $payload = $this->payload('tabby');
        $this->post(route('checkout.store'), $payload)->assertRedirect('https://checkout.tabby.ai/test');
        $order = Order::firstOrFail();
        $this->assertSame('pending', $order->payment_status);
        $this->post(route('checkout.store'), $payload)->assertRedirect('https://checkout.tabby.ai/test');
        $this->assertDatabaseCount('orders', 1);
        Http::assertSentCount(1);
        Queue::assertNotPushed(SendAdminWhatsAppOrderNotification::class);
        Queue::assertNotPushed(SendAdminOrderNotification::class);

        $this->get(route('payments.bnpl.return', ['tabby', $order->public_token]))
            ->assertRedirect(route('order.success', $order->public_token));
        $this->get(route('payments.bnpl.return', ['tabby', $order->public_token]))
            ->assertRedirect(route('order.success', $order->public_token));
        $this->assertSame('paid', $order->fresh()->payment_status);
        $this->assertSame([], session('cart.items', []));
        Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/captures')
            && $request['amount'] === (string) $order->total
            && $request['reference_id'] === 'capture-'.$order->number);
        $this->assertSame(1, Http::recorded(fn ($request) => str_ends_with($request->url(), '/captures'))->count());
        Queue::assertPushed(SendAdminOrderNotification::class, 1);
        Queue::assertPushed(SendAdminWhatsAppOrderNotification::class, 1);
        Queue::assertPushed(SendAdminWhatsAppOrderNotification::class, fn ($job) => $job->event === SendAdminWhatsAppOrderNotification::EVENT_ORDER_CONFIRMED);
        Http::assertSent(fn (Request $request) => $request->url() === 'https://api.tabby.ai/api/v2/checkout'
            && $request['payment']['order']['reference_id'] === $order->number
            && $request['payment']['shipping_address']['zip'] === '00000'
            && $request->hasHeader('Authorization', 'Bearer tabby-test-key'));
    }

    public function test_tabby_invalid_and_duplicate_webhooks_cannot_change_a_verified_payment(): void
    {
        $order = $this->makeOrder('tabby', 'tabby-payment-1');
        $captured = false;
        Http::fake(function (Request $request) use (&$captured) {
            if (str_ends_with($request->url(), '/captures')) $captured = true;

            return Http::response(array_merge($this->tabbyStatus($captured ? 'CLOSED' : 'AUTHORIZED'),
                ['captures' => $captured ? [['amount' => '100']] : []]));
        });
        $url = route('payments.bnpl.webhook', 'tabby');
        $this->postJson($url, ['id' => 'tabby-payment-1', 'status' => 'authorized'])->assertUnauthorized();
        $this->assertSame('pending', $order->fresh()->payment_status);
        $this->postJson($url, ['id' => 'tabby-payment-1', 'status' => 'authorized'], ['X-Auth-Key' => 'tabby-hook-key'])->assertOk();
        $this->postJson($url, ['id' => 'tabby-payment-1', 'status' => 'authorized'], ['X-Auth-Key' => 'tabby-hook-key'])->assertOk();
        $this->assertSame('paid', $order->fresh()->payment_status);
        Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/captures'));
        $this->assertSame(1, Http::recorded(fn ($request) => str_ends_with($request->url(), '/captures'))->count());
    }

    public function test_tabby_webhook_completes_checkout_without_customer_return(): void
    {
        $this->configure('tabby');
        $this->addProduct();
        $captured = false;
        Http::fake(function (Request $request) use (&$captured) {
            if (str_ends_with($request->url(), '/checkout')) {
                return Http::response(['status' => 'created', 'payment' => ['id' => 'tabby-payment-1'],
                    'configuration' => ['available_products' => ['installments' => [['web_url' => 'https://checkout.tabby.ai/test']]]]]);
            }
            if (str_ends_with($request->url(), '/captures')) $captured = true;

            return Http::response(array_merge($this->tabbyStatus($captured ? 'CLOSED' : 'AUTHORIZED'),
                ['captures' => $captured ? [['amount' => (string) Order::firstOrFail()->total]] : []]));
        });
        $this->post(route('checkout.store'), $this->payload('tabby'))->assertRedirect('https://checkout.tabby.ai/test');
        $order = Order::firstOrFail();
        $this->assertNotEmpty(session('cart.items', []));
        $webhook = route('payments.bnpl.webhook', 'tabby');
        $this->postJson($webhook, ['id' => $order->payment_provider_reference, 'status' => 'authorized'],
            ['X-Auth-Key' => 'tabby-hook-key'])->assertOk();
        $this->postJson($webhook, ['id' => $order->payment_provider_reference, 'status' => 'authorized'],
            ['X-Auth-Key' => 'tabby-hook-key'])->assertOk();
        $this->assertSame('paid', $order->fresh()->payment_status);
        $this->get(route('cart.index'))->assertOk();
        $this->assertSame([], session('cart.items', []));
        $this->assertSame(1, Http::recorded(fn ($request) => str_ends_with($request->url(), '/captures'))->count());
        Queue::assertPushed(SendAdminOrderNotification::class, 1);
        Queue::assertPushed(SendAdminWhatsAppOrderNotification::class, 1);
    }

    public function test_tamara_approved_payment_is_authorised_then_confirmed(): void
    {
        $this->configure('tamara');
        $this->addProduct();
        $reads = 0;
        Http::fake(function (Request $request) use (&$reads) {
            if (str_ends_with($request->url(), '/checkout')) {
                return Http::response(['order_id' => 'tamara-order-1', 'checkout_id' => 'checkout-1',
                    'status' => 'new', 'checkout_url' => 'https://checkout.tamara.co/test']);
            }
            if (str_ends_with($request->url(), '/authorise')) {
                return Http::response(['order_id' => 'tamara-order-1', 'status' => 'authorised']);
            }
            $reads++;

            return Http::response($this->tamaraStatus($reads === 1 ? 'approved' : 'authorised'));
        });
        $this->post(route('checkout.store'), $this->payload('tamara'))->assertRedirect('https://checkout.tamara.co/test');
        $order = Order::firstOrFail();
        Queue::assertNotPushed(SendAdminWhatsAppOrderNotification::class);
        Queue::assertNotPushed(SendAdminOrderNotification::class);
        $this->get(route('payments.bnpl.return', ['tamara', $order->public_token]))
            ->assertRedirect(route('order.success', $order->public_token));
        $this->assertSame('paid', $order->fresh()->payment_status);
        Queue::assertPushed(SendAdminOrderNotification::class, 1);
        Queue::assertPushed(SendAdminWhatsAppOrderNotification::class, 1);
        Queue::assertPushed(SendAdminWhatsAppOrderNotification::class, fn ($job) => $job->event === SendAdminWhatsAppOrderNotification::EVENT_ORDER_CONFIRMED);
        Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/orders/tamara-order-1/authorise'));
    }

    public function test_failed_and_mismatched_provider_statuses_are_not_paid(): void
    {
        $order = $this->makeOrder('tabby', 'tabby-payment-1');
        Http::fake(['https://api.tabby.ai/api/v2/payments/*' => Http::response($this->tabbyStatus('REJECTED'))]);
        $this->get(route('payments.bnpl.return', ['tabby', $order->public_token]))
            ->assertRedirect(route('checkout.create'));
        $this->assertSame('failed', $order->fresh()->payment_status);
        $this->get(route('payments.bnpl.failed', ['tabby', $order->public_token]))->assertRedirect(route('checkout.create'));
        $this->post(route('payments.bnpl.retry', ['tabby', $order->public_token]))->assertRedirect(route('checkout.create'));
        Http::assertSentCount(1);

        Http::fake(['https://api.tabby.ai/api/v2/payments/*' => Http::response($this->tabbyStatus('AUTHORIZED', 1))]);
        $this->get(route('payments.bnpl.return', ['tabby', $order->public_token]))
            ->assertRedirect(route('checkout.create'));
        $this->assertSame('failed', $order->fresh()->payment_status);
    }

    public function test_provider_failure_does_not_mark_order_paid(): void
    {
        $this->configure('tabby');
        $this->addProduct();
        Http::fake(['https://api.tabby.ai/api/v2/checkout' => Http::response(['error' => 'unavailable'], 503)]);
        $this->post(route('checkout.store'), $this->payload('tabby'))
            ->assertRedirect();
        $this->assertSame('failed', Order::firstOrFail()->payment_status);
        $this->assertNotEmpty(session('cart.items', []));
    }

    public function test_tamara_webhook_requires_a_valid_notification_jwt(): void
    {
        $order = $this->makeOrder('tamara', 'tamara-order-1');
        Http::fake(['https://api-sandbox.tamara.co/orders/*' => Http::response($this->tamaraStatus('authorised'))]);
        $payload = ['order_id' => 'tamara-order-1', 'order_reference_id' => $order->number, 'event_type' => 'order_authorised'];
        $url = route('payments.bnpl.webhook', 'tamara');
        $this->postJson($url, $payload)->assertUnauthorized();
        $this->assertSame('pending', $order->fresh()->payment_status);

        $jwt = $this->tamaraJwt('tamara-hook-key');
        $this->postJson($url.'?tamaraToken='.$jwt, $payload, ['Authorization' => 'Bearer '.$jwt])->assertOk();
        $this->postJson($url.'?tamaraToken='.$jwt, $payload, ['Authorization' => 'Bearer '.$jwt])->assertOk();
        $this->assertSame('paid', $order->fresh()->payment_status);
    }

    public function test_admin_cannot_manually_mark_bnpl_order_paid(): void
    {
        $order = $this->makeOrder('tabby', 'tabby-payment-1');
        $admin = User::where('email', 'admin@example.com')->firstOrFail();
        $this->actingAs($admin)->patch(route('admin.orders.update', $order), [
            'status' => 'confirmed', 'payment_status' => 'paid',
        ])->assertSessionHasErrors('payment_status');
        $this->assertSame('pending', $order->fresh()->payment_status);
        $this->assertSame('pending', $order->status);
        Http::assertNothingSent();
    }

    public function test_tabby_capture_and_refund_follow_confirmed_provider_state(): void
    {
        $order = $this->makeOrder('tabby', 'tabby-payment-1');
        $captured = false;
        $refunded = false;
        Http::fake(function (Request $request) use (&$captured, &$refunded) {
            if (str_ends_with($request->url(), '/captures')) {
                $captured = true;
            }
            if (str_ends_with($request->url(), '/refunds')) {
                $refunded = true;
            }

            return Http::response(array_merge($this->tabbyStatus($captured ? 'CLOSED' : 'AUTHORIZED'), [
                'captures' => $captured ? [['amount' => '100']] : [],
                'refunds' => $refunded ? [['amount' => '100']] : [],
            ]));
        });
        $actions = app(BnplOrderActions::class);
        $actions->update($order, 'shipped', 'pending');
        $this->assertSame('shipped', $order->fresh()->status);
        $this->assertTrue($order->fresh()->payment_metadata['captured']);
        $actions->update($order, 'cancelled', 'refunded');
        $this->assertSame('refunded', $order->fresh()->payment_status);
        Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/captures')
            && $request['reference_id'] === 'capture-'.$order->number);
        Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/refunds')
            && $request['reference_id'] === 'refund-'.$order->number);
    }

    public function test_tamara_capture_and_pre_capture_cancellation_use_provider_api(): void
    {
        $order = $this->makeOrder('tamara', 'tamara-order-1');
        $captured = false;
        $canceled = false;
        $other = null;
        Http::fake(function (Request $request) use (&$captured, &$canceled, &$other) {
            if ($other && str_contains($request->url(), 'tamara-order-2')) {
                if (str_ends_with($request->url(), '/cancel')) {
                    $canceled = true;
                    return Http::response(['order_id' => $other->payment_provider_reference, 'status' => 'canceled']);
                }

                return Http::response(['order_id' => $other->payment_provider_reference,
                    'order_reference_id' => $other->number, 'status' => $canceled ? 'canceled' : 'authorised',
                    'total_amount' => ['amount' => 100, 'currency' => 'AED']]);
            }
            if (str_ends_with($request->url(), '/payments/capture')) {
                $captured = true;
                return Http::response(['order_id' => 'tamara-order-1', 'status' => 'fully_captured',
                    'captured_amount' => ['amount' => 100, 'currency' => 'AED']]);
            }

            return Http::response($this->tamaraStatus($captured ? 'fully_captured' : 'authorised'));
        });
        app(BnplOrderActions::class)->update($order, 'shipped', 'pending');
        $this->assertSame('shipped', $order->fresh()->status);

        $other = $this->makeOrder('tamara', 'tamara-order-2');
        $other->update(['payment_status' => 'paid']);
        app(BnplOrderActions::class)->update($other, 'cancelled', 'paid');
        $this->assertSame('refunded', $other->fresh()->payment_status);
        $this->assertSame('cancelled', $other->fresh()->status);
    }

    public function test_tamara_refund_requires_provider_confirmation_and_is_not_sent_twice(): void
    {
        $order = $this->makeOrder('tamara', 'tamara-order-1');
        $order->update(['payment_status' => 'paid', 'payment_metadata' => ['captured' => true]]);
        $refunded = false;
        Http::fake(function (Request $request) use (&$refunded) {
            if (str_contains($request->url(), '/payments/simplified-refund/')) {
                $refunded = true;
                return Http::response(['order_id' => 'tamara-order-1', 'status' => 'fully_refunded']);
            }

            return Http::response($this->tamaraStatus($refunded ? 'fully_refunded' : 'fully_captured'));
        });
        app(BnplOrderActions::class)->update($order, 'confirmed', 'refunded');
        $this->assertSame('refunded', $order->fresh()->payment_status);
        app(BnplOrderActions::class)->update($order, 'confirmed', 'refunded');
        Http::assertSentCount(3);
        Http::assertSent(fn (Request $request) => str_contains($request->url(), '/payments/simplified-refund/')
            && $request['merchant_refund_id'] === 'refund-'.$order->number);
    }

    public function test_capture_api_failure_keeps_order_unshipped_and_blocks_blind_retry(): void
    {
        $order = $this->makeOrder('tamara', 'tamara-order-1');
        $order->update(['payment_status' => 'paid', 'status' => 'confirmed']);
        Http::fake(function (Request $request) {
            if (str_ends_with($request->url(), '/payments/capture')) {
                return Http::response(['message' => 'Unavailable'], 503);
            }

            return Http::response($this->tamaraStatus('authorised'));
        });
        try {
            app(BnplOrderActions::class)->update($order, 'shipped', 'paid');
            $this->fail('Capture should fail.');
        } catch (PaymentException $exception) {
            $this->assertSame('tamara_api', $exception->errorCode);
        }
        $this->assertSame('confirmed', $order->fresh()->status);
        $this->assertTrue($order->fresh()->payment_metadata['capture_requested']);

        try {
            app(BnplOrderActions::class)->update($order, 'shipped', 'paid');
            $this->fail('An ambiguous operation must not be retried.');
        } catch (PaymentException $exception) {
            $this->assertSame('bnpl_operation_requires_reconciliation', $exception->errorCode);
        }
        Http::assertSentCount(3);
    }

    public function test_ambiguous_tamara_authorisation_is_not_sent_twice(): void
    {
        $order = $this->makeOrder('tamara', 'tamara-order-1');
        Http::fake(function (Request $request) {
            if (str_ends_with($request->url(), '/authorise')) {
                return Http::response(['message' => 'Unavailable'], 503);
            }

            return Http::response($this->tamaraStatus('approved'));
        });

        $url = route('payments.bnpl.return', ['tamara', $order->public_token]);
        $this->get($url)->assertRedirect(route('payments.bnpl.failed', ['tamara', $order->public_token]));
        $this->get($url)->assertRedirect(route('payments.bnpl.failed', ['tamara', $order->public_token]));
        $this->assertTrue($order->fresh()->payment_metadata['authorise_requested']);
        $this->assertSame('pending', $order->fresh()->payment_status);
        Http::assertSentCount(3);
    }

    public function test_ambiguous_tabby_capture_is_not_sent_twice(): void
    {
        $order = $this->makeOrder('tabby', 'tabby-payment-1');
        $order->update(['payment_status' => 'paid', 'status' => 'confirmed']);
        Http::fake(function (Request $request) {
            if (str_ends_with($request->url(), '/captures')) {
                return Http::response(['message' => 'Unavailable'], 503);
            }

            return Http::response($this->tabbyStatus('AUTHORIZED'));
        });

        foreach (['tabby_api', 'bnpl_operation_requires_reconciliation'] as $expected) {
            try {
                app(BnplOrderActions::class)->update($order, 'shipped', 'paid');
                $this->fail('An ambiguous capture must not ship the order.');
            } catch (PaymentException $exception) {
                $this->assertSame($expected, $exception->errorCode);
            }
        }
        $this->assertSame('confirmed', $order->fresh()->status);
        Http::assertSentCount(3);
    }

    public function test_marking_bnpl_order_delivered_directly_captures_payment(): void
    {
        $order = $this->makeOrder('tabby', 'tabby-payment-1');
        $captured = false;
        Http::fake(function (Request $request) use (&$captured) {
            if (str_ends_with($request->url(), '/captures')) {
                $captured = true;
            }

            return Http::response(array_merge($this->tabbyStatus($captured ? 'CLOSED' : 'AUTHORIZED'), [
                'captures' => $captured ? [['amount' => '100']] : [],
            ]));
        });

        app(BnplOrderActions::class)->update($order, 'delivered', 'pending');
        $this->assertSame('delivered', $order->fresh()->status);
        $this->assertTrue($order->fresh()->payment_metadata['captured']);
        Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/captures'));
    }

    public function test_tabby_rejected_sessions_keep_checkout_and_cart_with_approved_messages(): void
    {
        $this->configure('tabby');
        $this->addProduct();
        $reason = 'not_available';
        Http::fake(function () use (&$reason) {
            return Http::response(['status' => 'rejected', 'configuration' => ['available_products' => [],
                'products' => ['installments' => ['rejection_reason' => $reason]]]]);
        });
        foreach (['not_available' => 'tabby_rejected_general', 'order_amount_too_high' => 'tabby_rejected_high',
            'order_amount_too_low' => 'tabby_rejected_low'] as $reason => $translation) {
            $this->post(route('checkout.store'), $this->payload('tabby'))->assertRedirect(route('checkout.create'))
                ->assertSessionHas('tabby_checkout_message', __('store.'.$translation));
            $this->get(route('checkout.create'))->assertOk()->assertSee(__('store.'.$translation));
            $this->assertNotEmpty(session('cart.items', []));
            $this->assertSame('failed', Order::latest('id')->firstOrFail()->payment_status);
        }
    }

    public function test_tabby_cancel_and_failure_restore_checkout_with_cart(): void
    {
        $this->configure('tabby');
        $this->addProduct();
        $status = 'EXPIRED';
        Http::fake(function (Request $request) use (&$status) {
            if (str_ends_with($request->url(), '/checkout')) {
                return Http::response(['status' => 'created', 'payment' => ['id' => 'tabby-payment-'.Order::count()],
                    'configuration' => ['available_products' => ['installments' => [['web_url' => 'https://checkout.tabby.ai/test']]]]]);
            }

            return Http::response($this->tabbyStatus($status));
        });
        foreach (['cancel' => 'EXPIRED', 'failure' => 'REJECTED'] as $route => $status) {
            $this->post(route('checkout.store'), $this->payload('tabby'))->assertRedirect('https://checkout.tabby.ai/test');
            $order = Order::latest('id')->firstOrFail();
            $this->get(route('payments.tabby.'.$route, $order->public_token))->assertRedirect(route('checkout.create'));
            $this->get(route('checkout.create'))->assertSee(__('store.'.($route === 'cancel' ? 'tabby_cancelled' : 'tabby_rejected_general')));
            $this->assertNotEmpty(session('cart.items', []));
            $this->assertSame('failed', $order->fresh()->payment_status);
        }
    }

    public function test_tabby_mismatched_provider_payment_is_never_captured(): void
    {
        $status = [];
        Http::fake(function () use (&$status) { return Http::response($status); });
        foreach (['amount', 'currency', 'reference', 'environment'] as $mismatch) {
            $order = $this->makeOrder('tabby', 'tabby-payment-'.(Order::count() + 1));
            $status = ['id' => $order->payment_provider_reference, 'status' => 'AUTHORIZED', 'amount' => '100',
                'currency' => 'AED', 'order' => ['reference_id' => $order->number], 'is_test' => true, 'captures' => []];
            if ($mismatch === 'amount') $status['amount'] = '1';
            if ($mismatch === 'currency') $status['currency'] = 'SAR';
            if ($mismatch === 'reference') $status['order']['reference_id'] = 'other-order';
            if ($mismatch === 'environment') $status['is_test'] = false;
            $this->postJson(route('payments.bnpl.webhook', 'tabby'),
                ['id' => $order->payment_provider_reference, 'status' => 'authorized'], ['X-Auth-Key' => 'tabby-hook-key'])
                ->assertStatus(422);
            $this->assertSame('pending', $order->fresh()->payment_status);
            Http::assertNotSent(fn (Request $request) => str_ends_with($request->url(), '/captures'));
        }
    }

    public function test_tabby_public_snippets_use_configured_keys_and_order_environment_is_preserved(): void
    {
        $this->configure('tabby');
        $method = PaymentMethod::where('code', 'tabby')->firstOrFail();
        $method->update(['settings' => array_merge($method->settings, [
            'test_secret_key' => 'sk_test_private', 'live_secret_key' => 'sk_live_private',
            'test_public_key' => 'pk_test_public', 'live_public_key' => 'pk_live_public',
            'live_webhook_secret' => 'live-hook',
        ])]);
        $this->addProduct();
        $this->get(route('checkout.create'))->assertSee('Pay later with Tabby')
            ->assertSee('data-tabby-checkout-details', false)
            ->assertSee('id="tabby-checkout-card"', false)->assertSee('pk_test_public')
            ->assertSee('data-tabby-snippet="card"', false)
            ->assertSee('data-merchant-code="ae"', false)->assertDontSee('sk_test_private');
        $this->get(route('cart.index'))->assertSee('id="tabby-cart-promo"', false)
            ->assertSee('data-price="159.00"', false)->assertSee('pk_test_public');
        $this->get(route('products.show', Product::where('slug', 'amber-candle')->firstOrFail()))
            ->assertSee('id="tabby-product-promo"', false)->assertSee('pk_test_public');
        $this->get(route('cart.index'))->assertSee('id="tabby-drawer-promo"', false);
        $this->postJson(route('cart.store', Product::where('slug', 'amber-candle')->firstOrFail()), ['quantity' => 1])
            ->assertOk()->assertJsonPath('count', 2)->assertSee('tabby-drawer-promo');
        $method->update(['is_live' => true]);
        $this->get(route('checkout.create'))->assertSee('pk_live_public')->assertDontSee('sk_live_private');
        $method->refresh()->update(['settings' => array_merge($method->settings, ['live_secret_key' => 'sk_test_wrong'])]);
        $this->assertFalse(app(\App\Services\Payments\TabbyService::class)->availabilityFor('AED')['available']);
        $order = $this->makeOrder('tabby', 'tabby-payment-1');
        $method->refresh()->update(['is_live' => true, 'settings' => array_merge($method->settings, [
            'test_secret_key' => 'sk_test_private', 'live_secret_key' => 'sk_live_private',
        ])]);
        Http::fake(['https://api.tabby.ai/api/v2/payments/*' => Http::response($this->tabbyStatus('CREATED'))]);
        app(\App\Services\Payments\TabbyService::class)->getPayment($order);
        Http::assertSent(fn (Request $request) => $request->hasHeader('Authorization', 'Bearer sk_test_private'));
    }

    public function test_admin_connects_tabby_test_and_live_webhooks_once_and_reconnects_changed_secret(): void
    {
        $this->configure('tabby');
        $method = PaymentMethod::where('code', 'tabby')->firstOrFail();
        $method->update(['settings' => array_merge($method->settings, [
            'test_secret_key' => 'sk_test_one', 'live_secret_key' => 'sk_live_one',
            'test_webhook_secret' => 'test-hook', 'live_webhook_secret' => 'live-hook',
        ])]);
        $remote = ['test' => [], 'live' => []];
        Http::fake(function (Request $request) use (&$remote) {
            $environment = $request->hasHeader('Authorization', 'Bearer sk_test_one') ? 'test' : 'live';
            if ($request->method() === 'GET') return Http::response($remote[$environment]);
            $record = ['id' => $environment.'-id', 'url' => $request['url'], 'header' => $request['header']];
            $remote[$environment] = [$record];

            return Http::response($record);
        });
        $admin = User::where('email', 'admin@example.com')->firstOrFail();
        $url = fn ($env) => route('admin.settings.tabby.webhook', $env);
        $this->post($url('test'))->assertRedirect(route('admin.login'));
        $this->actingAs($admin)->post($url('test'))->assertSessionHas('success');
        $this->actingAs($admin)->post($url('test'))->assertSessionHas('success', __('admin.tabby_webhook_already_connected'));
        $this->assertSame(1, Http::recorded(fn ($request) => $request->method() === 'POST')->count());
        $this->actingAs($admin)->post($url('live'))->assertSessionHas('success');
        $this->actingAs($admin)->get(route('admin.settings.edit'))
            ->assertSee($url('test'))->assertSee($url('live'))
            ->assertSee(__('admin.tabby_webhook_connected'));
        Http::assertSent(fn (Request $request) => $request->method() === 'POST'
            && $request->hasHeader('Authorization', 'Bearer sk_test_one')
            && $request->hasHeader('X-Merchant-Code', 'ae')
            && $request['url'] === 'https://baynounh.com/payments/tabby/webhook'
            && $request['header'] === ['title' => 'X-Auth-Key', 'value' => 'test-hook']);
        Http::assertSent(fn (Request $request) => $request->method() === 'POST'
            && $request->hasHeader('Authorization', 'Bearer sk_live_one')
            && $request['header'] === ['title' => 'X-Auth-Key', 'value' => 'live-hook']);
        $registration = app(\App\Services\Payments\TabbyWebhookRegistration::class);
        $this->assertSame('connected', $registration->status($method->fresh(), 'test'));
        $this->assertSame('connected', $registration->status($method->fresh(), 'live'));
        $settings = $method->fresh()->settings;
        $this->assertSame('test-id', $settings['webhook_registration_test']['id']);
        $this->assertStringNotContainsString('test-hook', json_encode($settings['webhook_registration_test']));
        $settings['test_webhook_secret'] = 'new-test-hook';
        $method->update(['settings' => $settings]);
        $this->assertSame('reconnect_required', $registration->status($method->fresh(), 'test'));
        $this->assertSame('connected', $registration->status($method->fresh(), 'live'));
        $this->actingAs($admin)->post($url('test'))->assertSessionHas('success');
        $this->assertSame(1, Http::recorded(fn ($request) => $request->method() === 'PUT')->count());
        $this->assertSame('connected', $registration->status($method->fresh(), 'test'));
    }

    public function test_tabby_registration_changes_and_failure_preserve_previous_record(): void
    {
        $this->configure('tabby');
        $method = PaymentMethod::where('code', 'tabby')->firstOrFail();
        $settings = array_merge($method->settings, ['test_secret_key' => 'sk_test_one',
            'test_webhook_secret' => 'first-hook']);
        $method->update(['settings' => $settings]);
        $remote = [];
        $failUpdate = false;
        Http::fake(function (Request $request) use (&$remote, &$failUpdate) {
            if ($request->method() === 'GET') return Http::response(
                $request->hasHeader('Authorization', 'Bearer sk_test_new') ? [] : ($remote[0] ?? []));
            if ($failUpdate) return Http::response(['errorType' => 'internal'], 500);
            $record = ['id' => 'webhook-1', 'url' => $request['url'], 'header' => $request['header']];
            $remote = [$record];

            return Http::response($record);
        });
        $admin = User::where('email', 'admin@example.com')->firstOrFail();
        $url = route('admin.settings.tabby.webhook', 'test');
        $this->actingAs($admin)->post($url)->assertSessionHas('success');
        $original = $method->fresh()->settings['webhook_registration_test'];
        $registration = app(\App\Services\Payments\TabbyWebhookRegistration::class);
        foreach (['merchant_code' => 'other', 'test_secret_key' => 'sk_test_new'] as $name => $value) {
            $settings = $method->fresh()->settings;
            $settings[$name] = $value;
            $method->update(['settings' => $settings]);
            $this->assertSame('reconnect_required', $registration->status($method->fresh(), 'test'));
            if ($name === 'test_secret_key') {
                $this->actingAs($admin)->post($url)->assertSessionHasErrors('tabby_webhook_test');
                $this->assertSame($original, $method->fresh()->settings['webhook_registration_test']);
            }
            $settings = $method->fresh()->settings;
            $settings[$name] = $name === 'merchant_code' ? 'ae' : 'sk_test_one';
            $settings['webhook_registration_failed_test'] = false;
            $method->update(['settings' => $settings]);
        }
        $settings = $method->fresh()->settings;
        $settings['test_webhook_secret'] = 'changed-hook';
        $method->update(['settings' => $settings]);
        $failUpdate = true;
        $this->actingAs($admin)->post($url)->assertSessionHasErrors('tabby_webhook_test');
        $this->assertSame($original, $method->fresh()->settings['webhook_registration_test']);
        $this->assertSame('failed', $registration->status($method->fresh(), 'test'));
        $this->assertSame(1, Http::recorded(fn ($request) => $request->method() === 'POST')->count());
    }

    public function test_storefront_payment_visibility_is_independent_by_section(): void
    {
        $this->configure('tabby');
        $this->configure('tamara');
        PaymentMethod::where('code', 'myfatoorah')->firstOrFail()->update(['is_active' => true]);
        $product = Product::where('slug', 'amber-candle')->firstOrFail();
        $method = PaymentMethod::where('code', 'tabby')->firstOrFail();
        $method->update(['settings' => array_merge($method->settings, ['test_secret_key' => 'sk_test_visibility'])]);

        foreach ([[true, true], [false, true], [true, false], [false, false]] as [$home, $popup]) {
            $settings = $method->fresh()->settings;
            $settings['show_on_home'] = $home;
            $settings['show_in_quick_product_popup'] = $popup;
            $method->update(['settings' => $settings]);

            $homeHtml = $this->get(route('home'))->assertOk()->getContent();
            $productHtml = $this->get(route('products.show', $product))->assertOk()->getContent();
            $popupHtml = $this->get(route('products.quick-view', $product))->assertOk()->getContent();
            $this->assertSame($home, $this->paymentCardExists($homeHtml, 'home', 'tabby'));
            if ($home) {
                $this->assertLessThan(strpos($homeHtml, 'class="trust-strip"'), strpos($homeHtml, 'data-payment-strip="home"'));
                $this->assertStringContainsString(__('store.available_payment_methods_hint'), $homeHtml);
                $this->assertStringContainsString(__('store.payment_info.tabby.title'), $homeHtml);
                $this->assertStringContainsString(__('store.payment_info.tabby.benefits.0'), $homeHtml);
            }
            $this->assertSame($popup, $this->paymentCardExists($popupHtml, 'quick-popup', 'tabby'));
            $this->assertLessThan(strpos($popupHtml, 'data-payment-strip="quick-popup"'), strpos($popupHtml, 'class="btn quick-view-add"'));
            $this->assertStringContainsString('data-quick-view-payment-details', $popupHtml);
            $this->assertStringContainsString('class="quick-view-payment-toggle"', $popupHtml);
            $this->assertStringContainsString(__('store.available_payment_methods'), $popupHtml);
            if ($popup) $this->assertStringContainsString(__('store.payment_info.tabby.benefits.1'), $popupHtml);
            $this->assertTrue($this->paymentCardExists($productHtml, 'product', 'tabby'));
            foreach (['cod', 'myfatoorah', 'tamara'] as $activeCode) {
                $this->assertTrue($this->paymentCardExists($productHtml, 'product', $activeCode));
                $this->assertTrue($this->paymentCardExists($homeHtml, 'footer', $activeCode));
            }
            $this->assertStringContainsString('store-payment-card-benefits', $productHtml);
            $this->assertStringContainsString('images/payments/tabby-wordmark.svg', $productHtml);
            $this->assertStringContainsString('images/payments/myfatoorah-logo-white.png', $productHtml);
            $this->assertStringContainsString('images/payments/tamara-wordmark-', $productHtml);
            $this->assertTrue($this->paymentCardExists($homeHtml, 'footer', 'tabby'));
            $this->assertSame(1, substr_count($homeHtml, 'data-payment-info-modal'));
            $this->assertStringContainsString('images/payments/tabby-footer.svg', $homeHtml);
            $this->assertStringContainsString('images/payments/tamara-footer.svg', $homeHtml);
            $this->assertStringContainsString('data-payment-flow="'.__('store.payment_info.tabby.flow').'"', $productHtml);
            $this->assertStringContainsString('data-payment-step-one="'.__('store.payment_info.tabby.steps.0').'"', $productHtml);
            $this->assertStringContainsString('data-payment-step-three="'.__('store.payment_info.tabby.steps.2').'"', $productHtml);
            $this->assertStringContainsString('data-payment-info-step="2"', $homeHtml);
            $this->assertStringNotContainsString('tabby-test-key', $homeHtml.$productHtml.$popupHtml);
            $this->assertStringNotContainsString('tabby-hook-key', $homeHtml.$productHtml.$popupHtml);
            $this->assertStringNotContainsString('sk_test_visibility', $homeHtml.$productHtml.$popupHtml);
            if (! $home && ! $popup) {
                $this->addProduct();
                $this->get(route('checkout.create'))->assertSee('name="payment_method" value="tabby"', false)
                    ->assertSee(__('store.payment_info.tamara.short'))
                    ->assertSee(__('store.tabby_checkout_fallback'));
            }
        }

        $method->update(['is_active' => false]);
        foreach ([['home', route('home')], ['product', route('products.show', $product)], ['quick-popup', route('products.quick-view', $product)]] as [$section, $url]) {
            $this->assertFalse($this->paymentCardExists($this->get($url)->assertOk()->getContent(), $section, 'tabby'));
        }
        $this->assertFalse($this->paymentCardExists($this->get(route('home'))->getContent(), 'footer', 'tabby'));
        foreach (['ar' => 'طرق الدفع المتاحة', 'fr' => 'Moyens de paiement disponibles', 'en' => 'Available payment methods'] as $locale => $heading) {
            $this->withSession(['locale' => $locale])->get(route('home'))->assertOk()
                ->assertSee($heading)->assertSee(__('store.available_payment_methods_hint'))
                ->assertSee(__('store.payment_info.cod.title'));
        }
    }

    public function test_admin_saves_storefront_visibility_without_changing_payment_credentials(): void
    {
        $this->configure('tabby');
        $this->configure('tamara');
        $admin = User::where('email', 'admin@example.com')->firstOrFail();
        $tabby = PaymentMethod::where('code', 'tabby')->firstOrFail();
        $before = $tabby->settings;
        $this->actingAs($admin)->put(route('admin.settings.payments'), [
            'cod_enabled' => '1', 'cod_show_on_home' => '1',
            'myfatoorah_environment' => 'test', 'myfatoorah_region' => 'ARE',
            'tabby_enabled' => '1', 'tabby_environment' => 'test',
            'tabby_show_in_quick_product_popup' => '1',
            'tabby_min_amount' => '1', 'tabby_max_amount' => '100000',
            'tamara_enabled' => '1', 'tamara_environment' => 'test',
            'tamara_show_on_home' => '1',
            'tamara_min_amount' => '1', 'tamara_max_amount' => '100000',
        ])->assertSessionHasNoErrors();
        $after = $tabby->fresh()->settings;
        $this->assertFalse($after['show_on_home']);
        $this->assertTrue($after['show_in_quick_product_popup']);
        $this->assertSame($before['test_secret_key'], $after['test_secret_key']);
        $this->assertSame($before['test_webhook_secret'], $after['test_webhook_secret']);
        $this->assertTrue($tabby->fresh()->is_active);
        $this->actingAs($admin)->get(route('admin.settings.edit'))->assertOk()
            ->assertSee('name="tabby_show_on_home"', false)
            ->assertSee('name="tabby_show_in_quick_product_popup"', false);
    }

    private function paymentCardExists(string $html, string $section, string $method): bool
    {
        $document = new \DOMDocument();
        @$document->loadHTML($html);
        $xpath = new \DOMXPath($document);

        return $xpath->query('//*[@data-payment-strip="'.$section.'"]//button[contains(concat(" ", normalize-space(@class), " "), " store-payment-card-'.$method.' ")]')->length > 0;
    }

    private function addProduct(): void
    {
        $this->post(route('cart.store', Product::where('slug', 'amber-candle')->firstOrFail()), ['quantity' => 1]);
    }

    private function setFeeFixture(): void
    {
        Product::where('slug', 'amber-candle')->update(['price' => 100, 'promo_price' => null]);
        Setting::updateOrCreate(['key' => 'shipping_fee'], ['group' => 'shipping', 'value' => '35']);
        Setting::updateOrCreate(['key' => 'free_shipping_threshold'], ['group' => 'shipping', 'value' => '0']);
        Setting::updateOrCreate(['key' => 'free_shipping_cities'], ['group' => 'shipping', 'value' => '']);
    }

    private function payload(string $provider): array
    {
        return ['idempotency_key' => (string) Str::uuid(), 'customer_name' => 'Test Customer',
            'email' => 'customer@example.com', 'phone' => '0501234567', 'city' => 'دبي',
            'address' => 'Test address', 'postal_code' => '00000', 'payment_method' => $provider];
    }

    private function configure(string $provider): void
    {
        PaymentMethod::where('code', $provider)->firstOrFail()->update([
            'is_active' => true, 'is_live' => false,
            'settings' => $provider === 'tabby'
                ? ['merchant_code' => 'ae', 'test_secret_key' => 'tabby-test-key', 'test_webhook_secret' => 'tabby-hook-key',
                    'min_amount' => 1, 'max_amount' => 100000]
                : ['test_api_token' => 'tamara-test-token', 'test_notification_token' => 'tamara-hook-key',
                    'min_amount' => 1, 'max_amount' => 100000],
        ]);
    }

    private function makeOrder(string $provider, string $reference): Order
    {
        $this->configure($provider);
        $suffix = (string) (Order::count() + 1);

        return Order::create([
            'number' => 'CMD-TEST-'.$suffix, 'public_token' => str_repeat($suffix, 64),
            'idempotency_key' => (string) Str::uuid(), 'customer_name' => 'Test Customer',
            'email' => 'customer@example.com', 'phone' => '0501234567', 'city' => 'دبي',
            'address' => 'Test address', 'status' => 'pending', 'payment_method' => $provider,
            'payment_status' => 'pending', 'payment_provider_reference' => $reference,
            'payment_environment' => 'test', 'currency' => 'AED', 'subtotal' => 100,
            'shipping_total' => 0, 'discount_total' => 0, 'total' => 100,
        ]);
    }

    private function tabbyStatus(string $status, ?float $amount = null): array
    {
        return ['id' => Order::latest('id')->firstOrFail()->payment_provider_reference ?: 'tabby-payment-1', 'status' => $status, 'amount' => (string) ($amount ?? Order::latest('id')->firstOrFail()->total),
            'currency' => 'AED', 'order' => ['reference_id' => Order::latest('id')->firstOrFail()->number],
            'captures' => [], 'refunds' => []];
    }

    private function tamaraStatus(string $status): array
    {
        return ['order_id' => 'tamara-order-1', 'order_reference_id' => Order::firstOrFail()->number,
            'status' => $status, 'total_amount' => ['amount' => (float) Order::firstOrFail()->total, 'currency' => 'AED']];
    }

    private function tamaraJwt(string $secret): string
    {
        $encode = fn (array $value) => rtrim(strtr(base64_encode(json_encode($value)), '+/', '-_'), '=');
        $head = $encode(['alg' => 'HS256', 'typ' => 'JWT']);
        $body = $encode(['iss' => 'Tamara', 'exp' => time() + 600]);
        $signature = rtrim(strtr(base64_encode(hash_hmac('sha256', $head.'.'.$body, $secret, true)), '+/', '-_'), '=');

        return $head.'.'.$body.'.'.$signature;
    }
}
