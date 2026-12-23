<?php

namespace Tests\Feature;

use App\Exceptions\PaymentException;
use App\Jobs\SendAdminOrderNotification;
use App\Jobs\SendAdminWhatsAppOrderNotification;
use App\Models\Order;
use App\Models\PaymentMethod;
use App\Models\Product;
use App\Models\Setting;
use App\Models\User;
use App\Services\AdminOrderNotificationDispatcher;
use App\Services\Payments\MyFatoorahGateway;
use App\Services\Payments\MyFatoorahService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\TestCase;

class MyFatoorahPaymentTest extends TestCase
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
        $this->configureMyFatoorah();
    }

    public function test_checkout_creates_one_invoice_and_pending_alert_then_confirms_payment_once(): void
    {
        Queue::fake();
        Http::fake([
            'https://apitest.myfatoorah.com/v2/SendPayment' => Http::response([
                'IsSuccess' => true,
                'Message' => 'Invoice Created Successfully!',
                'Data' => [
                    'InvoiceId' => 7654321,
                    'InvoiceURL' => 'https://demo.myfatoorah.com/ie/test-invoice',
                ],
            ]),
        ]);

        $product = Product::where('slug', 'amber-candle')->firstOrFail();
        $idempotencyKey = (string) Str::uuid();
        $this->post(route('cart.store', $product), ['quantity' => 1]);
        $payload = [
            'idempotency_key' => $idempotencyKey,
            'phone' => '0501234567',
            'city' => 'دبي',
            'address' => 'Test address',
            'payment_method' => 'myfatoorah',
        ];

        $first = $this->post(route('checkout.store'), $payload);
        $order = Order::firstOrFail();
        $first->assertRedirect('https://demo.myfatoorah.com/ie/test-invoice');
        $this->assertSame('7654321', $order->payment_provider_reference);
        $this->assertSame('test', $order->payment_environment);
        $this->assertSame('ARE', $order->payment_region);
        $this->assertSame('pending', $order->payment_status);
        $this->assertSame('pending', $order->status);
        $this->assertNull($order->confirmed_at);
        $this->assertNull($order->paid_at);
        Queue::assertNotPushed(SendAdminOrderNotification::class);
        Queue::assertPushed(SendAdminWhatsAppOrderNotification::class, 1);
        Queue::assertPushed(SendAdminWhatsAppOrderNotification::class, fn ($job) => $job->orderId === $order->id
            && $job->event === SendAdminWhatsAppOrderNotification::EVENT_MYFATOORAH_PENDING_REVIEW);

        $second = $this->post(route('checkout.store'), $payload);
        $second->assertRedirect('https://demo.myfatoorah.com/ie/test-invoice');
        $this->assertDatabaseCount('orders', 1);
        Queue::assertPushed(SendAdminWhatsAppOrderNotification::class, 1);
        Queue::assertNotPushed(SendAdminOrderNotification::class);
        Http::assertSentCount(1);
        Http::assertSent(function (Request $request) use ($order) {
            return $request->url() === 'https://apitest.myfatoorah.com/v2/SendPayment'
                && $request->hasHeader('Authorization', 'Bearer test-api-key')
                && $request['CustomerReference'] === $order->number
                && $request['InvoiceValue'] === (float) $order->total;
        });

        Http::fake([
            'https://apitest.myfatoorah.com/v2/GetPaymentStatus' => Http::response(
                $this->paidStatusResponse($order, (float) $order->total),
            ),
        ]);
        $callback = route('payments.myfatoorah.callback', ['token' => $order->public_token, 'paymentId' => 'payment-123']);
        $this->get($callback)->assertRedirect(route('order.success', $order->public_token));
        $this->get($callback)->assertRedirect(route('order.success', $order->public_token));

        $this->assertSame('paid', $order->fresh()->payment_status);
        Queue::assertPushed(SendAdminOrderNotification::class, 1);
        Queue::assertPushed(SendAdminWhatsAppOrderNotification::class, 2);
        $this->assertCount(1, Queue::pushed(SendAdminWhatsAppOrderNotification::class,
            fn ($job) => $job->event === SendAdminWhatsAppOrderNotification::EVENT_ORDER_CONFIRMED));
        $this->assertCount(1, Queue::pushed(SendAdminWhatsAppOrderNotification::class,
            fn ($job) => $job->event === SendAdminWhatsAppOrderNotification::EVENT_MYFATOORAH_PENDING_REVIEW));
    }

    public function test_pending_alert_is_dispatched_only_after_invoice_details_are_saved(): void
    {
        $order = $this->myFatoorahOrder();
        $order->update(['payment_provider_reference' => null]);
        $persistedAtDispatch = null;
        Http::fake([
            'https://apitest.myfatoorah.com/v2/SendPayment' => Http::response([
                'IsSuccess' => true,
                'Data' => ['InvoiceId' => 7654321, 'InvoiceURL' => 'https://demo.myfatoorah.com/ie/test-invoice'],
            ]),
        ]);
        $this->mock(AdminOrderNotificationDispatcher::class)
            ->shouldReceive('dispatchMyFatoorahPendingReview')->once()
            ->andReturnUsing(function (Order $notified) use (&$persistedAtDispatch): void {
                $persistedAtDispatch = $notified->fresh()->only([
                    'id', 'payment_provider_reference', 'payment_redirect_url',
                    'payment_environment', 'payment_region', 'payment_status', 'status',
                    'confirmed_at', 'paid_at', 'payment_initiated_at',
                ]);
            });

        $gateway = app(MyFatoorahGateway::class);
        $first = $gateway->initiate($order);
        $this->assertSame($first, $gateway->initiate($order));
        Http::assertSentCount(1);
        $this->assertNotNull($persistedAtDispatch);
        $this->assertNotNull($persistedAtDispatch['payment_initiated_at']);
        unset($persistedAtDispatch['payment_initiated_at']);
        $this->assertSame([
            'id' => $order->id,
            'payment_provider_reference' => '7654321',
            'payment_redirect_url' => 'https://demo.myfatoorah.com/ie/test-invoice',
            'payment_environment' => 'test',
            'payment_region' => 'ARE',
            'payment_status' => 'pending',
            'status' => 'pending',
            'confirmed_at' => null,
            'paid_at' => null,
        ], $persistedAtDispatch);
    }

    public function test_failed_invoice_creation_does_not_dispatch_a_pending_alert(): void
    {
        Queue::fake();
        $order = $this->myFatoorahOrder();
        $order->update(['payment_provider_reference' => null]);
        Http::fake([
            'https://apitest.myfatoorah.com/v2/SendPayment' => Http::response([
                'IsSuccess' => false,
                'Message' => 'Invoice creation rejected.',
            ], 422),
        ]);

        try {
            app(MyFatoorahGateway::class)->initiate($order);
            $this->fail('Invoice creation should have failed.');
        } catch (PaymentException) {
            $this->assertNull($order->fresh()->payment_provider_reference);
            Queue::assertNotPushed(SendAdminWhatsAppOrderNotification::class);
            Queue::assertNotPushed(SendAdminOrderNotification::class);
        }
    }

    public function test_pending_alert_is_not_enqueued_for_a_rolled_back_invoice_save(): void
    {
        config(['queue.default' => 'database']);
        $order = $this->myFatoorahOrder();
        $order->update(['payment_provider_reference' => null]);
        Http::fake([
            'https://apitest.myfatoorah.com/v2/SendPayment' => Http::response([
                'IsSuccess' => true,
                'Data' => ['InvoiceId' => 7654321, 'InvoiceURL' => 'https://demo.myfatoorah.com/ie/test-invoice'],
            ]),
        ]);

        DB::beginTransaction();
        try {
            app(MyFatoorahGateway::class)->initiate($order);
            $this->assertDatabaseCount('jobs', 0);
        } finally {
            DB::rollBack();
        }

        $this->assertNull($order->fresh()->payment_provider_reference);
        $this->assertDatabaseCount('jobs', 0);
        Http::assertSentCount(1);
    }

    public function test_pending_notification_dispatch_failure_preserves_the_created_invoice_redirect(): void
    {
        Log::spy();
        $order = $this->myFatoorahOrder();
        $order->update(['payment_provider_reference' => null]);
        Http::fake([
            'https://apitest.myfatoorah.com/v2/SendPayment' => Http::response([
                'IsSuccess' => true,
                'Data' => ['InvoiceId' => 7654321, 'InvoiceURL' => 'https://demo.myfatoorah.com/ie/test-invoice'],
            ]),
        ]);
        $this->mock(AdminOrderNotificationDispatcher::class)
            ->shouldReceive('dispatchMyFatoorahPendingReview')->once()
            ->andThrow(new \RuntimeException('Queue unavailable.'));

        $payment = app(MyFatoorahGateway::class)->initiate($order);

        $this->assertSame('https://demo.myfatoorah.com/ie/test-invoice', $payment['redirect_url']);
        $this->assertSame('7654321', $order->fresh()->payment_provider_reference);
        $this->assertSame('pending', $order->fresh()->payment_status);
        Log::shouldHaveReceived('warning')->once()->with(
            'MyFatoorah pending WhatsApp notification could not be dispatched.',
            ['order_id' => $order->id, 'exception' => \RuntimeException::class],
        );
    }

    public function test_checkout_defaults_to_cod_and_renders_compact_payment_choices(): void
    {
        $product = Product::where('slug', 'amber-candle')->firstOrFail();
        $this->post(route('cart.store', $product), ['quantity' => 1]);

        $response = $this->get(route('checkout.create'));

        $response->assertOk();
        $document = new \DOMDocument;
        $document->loadHTML($response->getContent(), LIBXML_NOERROR | LIBXML_NOWARNING);
        $choices = (new \DOMXPath($document))
            ->query('//*[@id="checkout-order-form"]//*[contains(concat(" ", normalize-space(@class), " "), " payment-methods-grid ")]')
            ->item(0);
        $this->assertNotNull($choices);
        $content = $document->saveHTML($choices);
        $this->assertStringContainsString('payment-choice-myfatoorah', $content);
        $this->assertStringContainsString(__('store.payment_methods.myfatoorah.name'), $content);
        $this->assertStringContainsString(__('store.payment_methods.cod.name'), $content);
        $this->assertStringContainsString('payment-choice-icon', $content);
        $this->assertStringNotContainsString(e(__('store.payment_methods.myfatoorah.description')), $content);
        $this->assertStringNotContainsString(e(__('store.payment_methods.cod.description')), $content);
        $this->assertStringNotContainsString('myfatoorah-logo-white.png', $content);
        $this->assertLessThan(
            strpos($content, '<label class="payment-choice payment-choice-myfatoorah'),
            strpos($content, '<label class="payment-choice payment-choice-cod'),
        );
        $this->assertMatchesRegularExpression(
            '/<input[^>]+name="payment_method"[^>]+value="cod"[^>]+checked/',
            $content,
        );
    }

    public function test_verified_callback_marks_payment_once_and_rejects_mismatched_amounts(): void
    {
        Queue::fake();
        $order = $this->myFatoorahOrder();
        PaymentMethod::where('code', 'myfatoorah')->firstOrFail()->update([
            'is_active' => false,
            'is_live' => true,
        ]);
        Http::fake([
            'https://apitest.myfatoorah.com/v2/GetPaymentStatus' => Http::response($this->paidStatusResponse($order)),
        ]);

        $callback = route('payments.myfatoorah.callback', ['token' => $order->public_token, 'paymentId' => 'payment-123']);
        $this->get($callback)->assertRedirect(route('order.success', $order->public_token));
        $this->get($callback)->assertRedirect(route('order.success', $order->public_token));

        $order->refresh();
        $this->assertSame('paid', $order->payment_status);
        $this->assertSame('confirmed', $order->status);
        $this->assertSame('payment-123', $order->payment_provider_transaction_id);
        $this->assertNotNull($order->paid_at);
        Queue::assertPushed(SendAdminOrderNotification::class, 1);
        Queue::assertPushed(SendAdminWhatsAppOrderNotification::class, 1);

        $other = $this->myFatoorahOrder('invoice-456');
        Http::fake([
            'https://apitest.myfatoorah.com/v2/GetPaymentStatus' => Http::response(
                $this->paidStatusResponse($other, amount: 1.00)
            ),
        ]);
        $this->get(route('payments.myfatoorah.callback', ['token' => $other->public_token, 'paymentId' => 'payment-456']))
            ->assertRedirect(route('payments.myfatoorah.failed', $other->public_token));
        $this->assertSame('pending', $other->fresh()->payment_status);
    }

    public function test_webhook_requires_a_valid_signature_and_api_confirmation(): void
    {
        Queue::fake();
        $order = $this->myFatoorahOrder();
        $payload = [
            'Event' => ['Code' => 1, 'Name' => 'PAYMENT_STATUS_CHANGED'],
            'Data' => [
                'Invoice' => ['Id' => 'invoice-123', 'Status' => 'PAID', 'ExternalIdentifier' => ''],
                'Transaction' => ['Status' => 'SUCCESS', 'PaymentId' => 'payment-123'],
            ],
        ];

        $this->postJson(route('payments.myfatoorah.webhook'), $payload, ['myfatoorah-signature' => 'invalid'])
            ->assertUnauthorized();
        Http::assertNothingSent();

        Http::fake([
            'https://apitest.myfatoorah.com/v2/GetPaymentStatus' => Http::response($this->paidStatusResponse($order)),
        ]);
        $signedData = 'Invoice.Id=invoice-123,Invoice.Status=PAID,Transaction.Status=SUCCESS,Transaction.PaymentId=payment-123,Invoice.ExternalIdentifier=';
        $signature = base64_encode(hash_hmac('sha256', $signedData, 'test-webhook-secret', true));

        $this->postJson(route('payments.myfatoorah.webhook'), $payload, ['myfatoorah-signature' => $signature])
            ->assertOk();
        $this->assertSame('paid', $order->fresh()->payment_status);
        Queue::assertPushed(SendAdminOrderNotification::class, 1);
        Queue::assertPushed(SendAdminWhatsAppOrderNotification::class, 1);
    }

    public function test_error_callback_verifies_failure_without_a_webhook(): void
    {
        Queue::fake();
        $order = $this->myFatoorahOrder();
        $order->items()->create([
            'product_name' => 'Premium dates box',
            'sku' => 'DATES-BOX',
            'quantity' => 2,
            'unit_price' => 50,
            'line_total' => 100,
        ]);
        Http::fake([
            'https://apitest.myfatoorah.com/v2/GetPaymentStatus' => Http::response([
                'IsSuccess' => true,
                'Message' => 'Success',
                'Data' => [
                    'InvoiceId' => $order->payment_provider_reference,
                    'InvoiceStatus' => 'Pending',
                    'InvoiceValue' => 8.333,
                    'InvoiceDisplayValue' => '100.000 AED',
                    'CustomerReference' => $order->number,
                    'InvoiceTransactions' => [[
                        'TransactionStatus' => 'FAILED',
                        'PaymentId' => 'failed-payment-123',
                        'Error' => 'AUTHENTICATION_UNSUCCESSFUL',
                    ]],
                ],
            ]),
        ]);

        $response = $this->get(route('payments.myfatoorah.failed', [
            'token' => $order->public_token,
            'paymentId' => 'failed-payment-123',
        ]));
        $response->assertOk()
            ->assertSee(__('store.payment_authentication_failed'))
            ->assertSee(__('store.send_order_whatsapp'))
            ->assertSee('class="btn payment-whatsapp-button"', false);
        preg_match('/class="btn payment-whatsapp-button" href="([^"]+)"/', $response->getContent(), $matches);
        parse_str((string) parse_url(html_entity_decode($matches[1] ?? ''), PHP_URL_QUERY), $query);
        $this->assertStringContainsString($order->number, $query['text'] ?? '');
        $this->assertStringContainsString('2 × Premium dates box', $query['text'] ?? '');
        $this->assertStringContainsString('100.00 AED', $query['text'] ?? '');

        $order->refresh();
        $this->assertSame('failed', $order->payment_status);
        $this->assertSame('failed-payment-123', $order->payment_provider_transaction_id);
        $this->assertSame('pending', $order->status);
        Queue::assertPushed(
            SendAdminWhatsAppOrderNotification::class,
            fn (SendAdminWhatsAppOrderNotification $job) => $job->orderId === $order->id
                && $job->event === SendAdminWhatsAppOrderNotification::EVENT_PAYMENT_FAILED,
        );
        Queue::assertNotPushed(SendAdminOrderNotification::class);
    }

    public function test_admin_can_save_secrets_without_ever_receiving_them_back_in_html(): void
    {
        $admin = User::where('email', 'admin@example.com')->firstOrFail();

        $this->actingAs($admin)->put(route('admin.settings.payments'), [
            'cod_enabled' => '1',
            'myfatoorah_enabled' => '1',
            'myfatoorah_environment' => 'live',
            'myfatoorah_region' => 'ARE',
            'myfatoorah_test_api_key' => 'new-test-api-secret',
            'myfatoorah_live_api_key' => 'new-live-api-secret',
            'myfatoorah_test_webhook_secret' => 'new-test-webhook-secret',
            'myfatoorah_live_webhook_secret' => 'new-live-webhook-secret',
        ])->assertRedirect()->assertSessionHasNoErrors();

        $method = PaymentMethod::where('code', 'myfatoorah')->firstOrFail();
        $this->assertTrue($method->is_active);
        $this->assertTrue($method->is_live);
        $this->assertSame('ARE', $method->settings['region']);
        $this->assertSame('new-live-api-secret', $method->settings['live_api_key']);
        $this->assertStringNotContainsString('new-live-api-secret', (string) DB::table('payment_methods')->where('id', $method->id)->value('settings'));

        $page = $this->actingAs($admin)->get(route('admin.settings.edit'));
        $page->assertOk()
            ->assertDontSee('new-test-api-secret')
            ->assertDontSee('new-live-api-secret')
            ->assertDontSee('new-test-webhook-secret')
            ->assertDontSee('new-live-webhook-secret')
            ->assertSee('**************secret');

        $this->actingAs($admin)->put(route('admin.settings.payments'), [
            'cod_enabled' => '1',
            'myfatoorah_enabled' => '1',
            'myfatoorah_environment' => 'live',
            'myfatoorah_region' => 'ARE',
        ])->assertSessionHasNoErrors();
        $this->assertSame('new-live-api-secret', $method->fresh()->settings['live_api_key']);
    }

    public function test_test_mode_works_with_only_an_api_key_and_no_webhook(): void
    {
        Queue::fake();
        $admin = User::where('email', 'admin@example.com')->firstOrFail();
        $method = PaymentMethod::where('code', 'myfatoorah')->firstOrFail();
        $method->update([
            'is_active' => false,
            'is_live' => false,
            'settings' => ['region' => 'ARE'],
        ]);

        $this->actingAs($admin)->put(route('admin.settings.payments'), [
            'cod_enabled' => '1',
            'myfatoorah_enabled' => '1',
            'myfatoorah_environment' => 'test',
            'myfatoorah_region' => 'ARE',
            'myfatoorah_test_api_key' => 'test-api-key-only',
        ])->assertRedirect()->assertSessionHasNoErrors();

        $method->refresh();
        $this->assertTrue($method->is_active);
        $this->assertFalse($method->is_live);
        $this->assertSame('test-api-key-only', $method->settings['test_api_key']);
        $this->assertArrayNotHasKey('test_webhook_secret', $method->settings);

        $order = $this->myFatoorahOrder();
        Http::fake([
            'https://apitest.myfatoorah.com/v2/GetPaymentStatus' => Http::response($this->paidStatusResponse($order)),
        ]);

        $this->get(route('payments.myfatoorah.callback', [
            'token' => $order->public_token,
            'paymentId' => 'payment-123',
        ]))->assertRedirect(route('order.success', $order->public_token));

        $this->assertSame('paid', $order->fresh()->payment_status);
        Http::assertSent(fn (Request $request) => $request->url() === 'https://apitest.myfatoorah.com/v2/GetPaymentStatus'
            && $request->hasHeader('Authorization', 'Bearer test-api-key-only'));
    }

    public function test_live_mode_uses_the_selected_regional_api_and_live_key(): void
    {
        $method = PaymentMethod::where('code', 'myfatoorah')->firstOrFail();
        $method->update(['is_live' => true]);
        $order = $this->myFatoorahOrder();
        Http::fake([
            'https://api-ae.myfatoorah.com/v2/SendPayment' => Http::response([
                'IsSuccess' => true,
                'Message' => 'Invoice Created Successfully!',
                'Data' => ['InvoiceId' => 123, 'InvoiceURL' => 'https://ae.myfatoorah.com/invoice/123'],
            ]),
        ]);

        $payment = app(MyFatoorahService::class)->createPayment($order);

        $this->assertSame('123', $payment['invoice_id']);
        Http::assertSent(fn (Request $request) => $request->url() === 'https://api-ae.myfatoorah.com/v2/SendPayment'
            && $request->hasHeader('Authorization', 'Bearer live-api-key'));
    }

    public function test_unsupported_currency_explains_checkout_unavailability_and_blocks_order_creation(): void
    {
        Setting::where('key', 'currency')->update(['value' => 'MAD']);
        Setting::where('key', 'currency_code')->update(['value' => 'MAD']);
        $product = Product::where('slug', 'amber-candle')->firstOrFail();
        $this->post(route('cart.store', $product), ['quantity' => 1]);

        $this->get(route('checkout.create'))
            ->assertOk()
            ->assertSee('value="myfatoorah"', false)
            ->assertSee('payment-choice-disabled', false)
            ->assertSee(__('store.myfatoorah_currency_unavailable', ['currency' => 'MAD']));

        $this->post(route('checkout.store'), [
            'idempotency_key' => (string) Str::uuid(),
            'phone' => '0501234567',
            'city' => 'دبي',
            'address' => 'Test address',
            'payment_method' => 'myfatoorah',
        ])->assertSessionHasErrors('payment_method');

        $this->assertDatabaseCount('orders', 0);
        Http::assertNothingSent();
    }

    private function configureMyFatoorah(): void
    {
        PaymentMethod::where('code', 'myfatoorah')->firstOrFail()->update([
            'is_active' => true,
            'is_live' => false,
            'settings' => [
                'region' => 'ARE',
                'test_api_key' => 'test-api-key',
                'live_api_key' => 'live-api-key',
                'test_webhook_secret' => 'test-webhook-secret',
                'live_webhook_secret' => 'live-webhook-secret',
            ],
        ]);
    }

    private function myFatoorahOrder(string $invoiceId = 'invoice-123'): Order
    {
        return Order::create([
            'number' => 'CMD-'.Str::upper(Str::random(12)),
            'customer_name' => 'Payment Customer',
            'phone' => '0501234567',
            'city' => 'دبي',
            'address' => 'Test address',
            'locale' => 'en',
            'status' => 'pending',
            'payment_method' => 'myfatoorah',
            'payment_status' => 'pending',
            'payment_provider_reference' => $invoiceId,
            'payment_environment' => 'test',
            'payment_region' => 'ARE',
            'subtotal' => 100,
            'shipping_total' => 0,
            'discount_total' => 0,
            'total' => 100,
            'currency' => 'AED',
            'public_token' => hash('sha256', Str::uuid().Str::random(20)),
            'idempotency_key' => (string) Str::uuid(),
        ]);
    }

    private function paidStatusResponse(Order $order, float $amount = 100.00): array
    {
        return [
            'IsSuccess' => true,
            'Message' => 'Success',
            'Data' => [
                'InvoiceId' => $order->payment_provider_reference,
                'InvoiceStatus' => 'Paid',
                'InvoiceValue' => round($amount / 12, 3),
                'InvoiceDisplayValue' => number_format($amount, 3, '.', '').' '.$order->currency,
                'CustomerReference' => $order->number,
                'InvoiceTransactions' => [[
                    'TransactionStatus' => 'SUCCESS',
                    'PaymentId' => str_replace('invoice', 'payment', $order->payment_provider_reference),
                ]],
            ],
        ];
    }
}
