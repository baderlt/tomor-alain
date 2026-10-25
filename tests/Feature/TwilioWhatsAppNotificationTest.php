<?php

namespace Tests\Feature;

use App\Exceptions\NotificationException;
use App\Jobs\SendAdminWhatsAppOrderNotification;
use App\Models\NotificationChannel;
use App\Models\Order;
use App\Models\User;
use App\Services\Notifications\TwilioWhatsAppService;
use Database\Seeders\DatabaseSeeder;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Psr7\Request as Psr7Request;
use GuzzleHttp\Psr7\Response as Psr7Response;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Tests\TestCase;

class TwilioWhatsAppNotificationTest extends TestCase
{
    use RefreshDatabase;

    private string $accountSid;

    private string $authToken;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        $this->accountSid = 'AC'.str_repeat('a', 32);
        $this->authToken = str_repeat('b', 32);
    }

    public function test_admin_can_save_encrypted_credentials_without_receiving_them_back_in_html(): void
    {
        $admin = User::query()->where('email', 'admin@example.com')->firstOrFail();

        $this->actingAs($admin)->put(route('admin.settings.notifications'), [
            'twilio_whatsapp_enabled' => '1',
            'twilio_account_sid' => $this->accountSid,
            'twilio_auth_token' => $this->authToken,
            'twilio_whatsapp_from' => '+14155238886',
            'twilio_admin_whatsapp_to' => '+971501234567',
            'twilio_content_sid' => 'HX'.str_repeat('c', 32),
            'twilio_failed_content_sid' => 'HX'.str_repeat('f', 32),
        ])->assertRedirect()->assertSessionHasNoErrors();

        $channel = NotificationChannel::query()->where('code', NotificationChannel::TWILIO_WHATSAPP)->firstOrFail();
        $this->assertTrue($channel->is_active);
        $this->assertSame($this->accountSid, $channel->settings['account_sid']);
        $this->assertSame($this->authToken, $channel->settings['auth_token']);
        $this->assertSame('HX'.str_repeat('f', 32), $channel->settings['failed_content_sid']);
        $rawSettings = (string) DB::table('notification_channels')->where('id', $channel->id)->value('settings');
        $this->assertStringNotContainsString($this->accountSid, $rawSettings);
        $this->assertStringNotContainsString($this->authToken, $rawSettings);

        $page = $this->get(route('admin.settings.edit'));
        $page->assertOk()
            ->assertSee('data-settings-nav', false)
            ->assertSee('href="#settings-payments"', false)
            ->assertSee('href="#settings-notifications"', false)
            ->assertDontSee($this->accountSid)
            ->assertDontSee($this->authToken)
            ->assertSee('**************'.substr($this->accountSid, -6))
            ->assertSee('**************'.substr($this->authToken, -6));

        $this->put(route('admin.settings.notifications'), [
            'twilio_whatsapp_enabled' => '1',
            'twilio_whatsapp_from' => '+14155238886',
            'twilio_admin_whatsapp_to' => '+971501234567',
        ])->assertSessionHasNoErrors();

        $this->assertSame($this->authToken, $channel->fresh()->settings['auth_token']);
    }

    public function test_queued_job_sends_one_confirmation_and_suppresses_duplicate_delivery(): void
    {
        $this->configureChannel();
        $order = $this->order('cod', 'pending');
        $order->items()->create([
            'product_name' => 'Premium dates box',
            'sku' => 'DATES-BOX',
            'quantity' => 2,
            'unit_price' => 50,
            'line_total' => 100,
        ]);
        foreach (range(2, 6) as $position) {
            $order->items()->create([
                'product_name' => "Product {$position}",
                'sku' => "PRODUCT-{$position}",
                'quantity' => 1,
                'unit_price' => 0,
                'line_total' => 0,
            ]);
        }
        Http::fake([
            'https://api.twilio.com/*' => Http::response([
                'sid' => 'SM'.str_repeat('d', 32),
                'status' => 'queued',
            ], 201),
        ]);

        $job = new SendAdminWhatsAppOrderNotification($order->id);
        $job->handle(app(TwilioWhatsAppService::class));
        $job->handle(app(TwilioWhatsAppService::class));

        Http::assertSentCount(1);
        Http::assertSent(function (Request $request) use ($order): bool {
            return $request->url() === "https://api.twilio.com/2010-04-01/Accounts/{$this->accountSid}/Messages.json"
                && $request->hasHeader('Authorization', 'Basic '.base64_encode($this->accountSid.':'.$this->authToken))
                && $request['From'] === 'whatsapp:+14155238886'
                && $request['To'] === 'whatsapp:+971501234567'
                && str_contains($request['Body'], $order->number)
                && str_contains($request['Body'], 'Product 6')
                && ! str_contains($request['Body'], '… +1')
                && ! isset($request['ContentSid']);
        });
        $this->assertDatabaseHas('order_notification_deliveries', [
            'order_id' => $order->id,
            'channel' => NotificationChannel::TWILIO_WHATSAPP,
            'event' => 'order_confirmed',
            'status' => 'sent',
            'external_id' => 'SM'.str_repeat('d', 32),
        ]);
    }

    public function test_production_content_sid_uses_the_approved_nine_variable_template_contract(): void
    {
        $contentSid = 'HX'.str_repeat('c', 32);
        $this->configureChannel($contentSid);
        $order = $this->order('myfatoorah', 'paid');
        $order->update([
            'address' => "Test delivery address\nMap location: https://www.google.com/maps?q=25.204800,55.270800",
        ]);
        $order->items()->createMany([
            [
                'product_name' => 'Premium dates box',
                'sku' => 'DATES-BOX',
                'quantity' => 2,
                'unit_price' => 40,
                'line_total' => 80,
            ],
            [
                'product_name' => "Luxury\nGift Box",
                'sku' => 'GIFT-BOX',
                'quantity' => 1,
                'unit_price' => 20,
                'line_total' => 20,
            ],
        ]);
        Http::fake([
            'https://api.twilio.com/*' => Http::response(['sid' => 'SM'.str_repeat('e', 32)], 201),
        ]);

        (new SendAdminWhatsAppOrderNotification($order->id))->handle(app(TwilioWhatsAppService::class));

        Http::assertSentCount(1);
        Http::assertSent(function (Request $request) use ($contentSid, $order): bool {
            $variables = json_decode((string) $request['ContentVariables'], true);

            return $request['ContentSid'] === $contentSid
                && ! isset($request['Body'])
                && $variables['1'] === $order->number
                && $variables['2'] !== ''
                && $variables['3'] === '100.00 AED'
                && $variables['4'] === 'Test Customer'
                && $variables['5'] === '+971501234567'
                && str_contains($variables['6'], 'Dubai')
                && str_contains($variables['6'], 'Test delivery address')
                && ! str_contains($variables['6'], 'google.com/maps')
                && $variables['7'] === 'https://www.google.com/maps?q=25.204800,55.270800'
                && str_contains($variables['8'], '2 × Premium dates box')
                && str_contains($variables['8'], '1 × Luxury Gift Box')
                && $variables['9'] === route('admin.orders.show', $order)
                && collect($variables)->every(fn ($value) => ! str_contains((string) $value, "\n"));
        });
    }

    public function test_payment_failure_uses_its_approved_template_once_with_a_red_failure_status_fixed_in_the_template(): void
    {
        $failedContentSid = 'HX'.str_repeat('f', 32);
        $this->configureChannel('HX'.str_repeat('c', 32), $failedContentSid);
        $order = $this->order('myfatoorah', 'failed');
        $order->update([
            'address' => "Test delivery address\nMap location: https://www.google.com/maps?q=25.204800,55.270800",
        ]);
        $order->items()->createMany([
            [
                'product_name' => 'Premium dates box',
                'sku' => 'DATES-BOX',
                'quantity' => 2,
                'unit_price' => 40,
                'line_total' => 80,
            ],
            [
                'product_name' => 'Luxury Gift Box',
                'sku' => 'GIFT-BOX',
                'quantity' => 1,
                'unit_price' => 20,
                'line_total' => 20,
            ],
        ]);
        Http::fake([
            'https://api.twilio.com/*' => Http::response(['sid' => 'SM'.str_repeat('f', 32)], 201),
        ]);

        $job = new SendAdminWhatsAppOrderNotification(
            $order->id,
            SendAdminWhatsAppOrderNotification::EVENT_PAYMENT_FAILED,
        );
        $job->handle(app(TwilioWhatsAppService::class));
        $job->handle(app(TwilioWhatsAppService::class));

        Http::assertSentCount(1);
        Http::assertSent(function (Request $request) use ($failedContentSid, $order): bool {
            $variables = json_decode((string) $request['ContentVariables'], true);

            return $request['ContentSid'] === $failedContentSid
                && ! isset($request['Body'])
                && count($variables) === 8
                && $variables['1'] === $order->number
                && $variables['2'] === '100.00 AED'
                && $variables['3'] === 'Test Customer'
                && $variables['4'] === '+971501234567'
                && str_contains($variables['5'], 'Test delivery address')
                && $variables['6'] === 'https://www.google.com/maps?q=25.204800,55.270800'
                && str_contains($variables['7'], '2 × Premium dates box')
                && str_contains($variables['7'], '1 × Luxury Gift Box')
                && $variables['8'] === route('admin.orders.show', $order);
        });
        $this->assertDatabaseHas('order_notification_deliveries', [
            'order_id' => $order->id,
            'channel' => NotificationChannel::TWILIO_WHATSAPP,
            'event' => SendAdminWhatsAppOrderNotification::EVENT_PAYMENT_FAILED,
            'status' => 'sent',
            'external_id' => 'SM'.str_repeat('f', 32),
        ]);
    }

    public function test_myfatoorah_pending_and_confirmed_use_the_same_template_and_independent_durable_deliveries(): void
    {
        $contentSid = 'HX'.str_repeat('c', 32);
        $this->configureChannel($contentSid);
        $order = $this->order('myfatoorah', 'pending');
        $order->update(['payment_provider_reference' => 'invoice-123']);
        $order->items()->create([
            'product_name' => 'Premium dates box',
            'sku' => 'DATES-BOX',
            'quantity' => 2,
            'unit_price' => 50,
            'line_total' => 100,
        ]);
        Http::fake([
            'https://api.twilio.com/*' => Http::sequence()
                ->push(['sid' => 'SM'.str_repeat('d', 32)], 201)
                ->push(['sid' => 'SM'.str_repeat('e', 32)], 201),
        ]);

        $pending = new SendAdminWhatsAppOrderNotification(
            $order->id,
            SendAdminWhatsAppOrderNotification::EVENT_MYFATOORAH_PENDING_REVIEW,
        );
        $pending->handle(app(TwilioWhatsAppService::class));
        $this->travel(2)->hours();
        (new SendAdminWhatsAppOrderNotification($order->id, $pending->event))
            ->handle(app(TwilioWhatsAppService::class));

        Http::assertSentCount(1);
        $this->assertSame('pending', $order->fresh()->payment_status);
        $this->assertSame('pending', $order->fresh()->status);
        $this->assertNull($order->fresh()->paid_at);
        $this->assertNull($order->fresh()->confirmed_at);

        $order->update(['payment_status' => 'paid', 'status' => 'confirmed']);
        $confirmed = new SendAdminWhatsAppOrderNotification($order->id);
        $this->assertNotSame($pending->uniqueId(), $confirmed->uniqueId());
        $confirmed->handle(app(TwilioWhatsAppService::class));
        $confirmed->handle(app(TwilioWhatsAppService::class));

        Http::assertSentCount(2);
        $requests = Http::recorded();
        $pendingPayload = $requests[0][0]->data();
        $confirmedPayload = $requests[1][0]->data();
        $pendingVariables = json_decode($pendingPayload['ContentVariables'], true);
        $confirmedVariables = json_decode($confirmedPayload['ContentVariables'], true);
        $this->assertSame($contentSid, $pendingPayload['ContentSid']);
        $this->assertSame('Pending — confirm it in MyFatoorah', $pendingVariables['2']);
        $this->assertCount(9, $pendingVariables);
        $pendingVariables['2'] = $confirmedVariables['2'];
        $this->assertSame($confirmedVariables, $pendingVariables);
        $pendingPayload['ContentVariables'] = $confirmedPayload['ContentVariables'];
        $this->assertSame($confirmedPayload, $pendingPayload);

        foreach ([$pending->event, $confirmed->event] as $event) {
            $this->assertDatabaseHas('order_notification_deliveries', [
                'order_id' => $order->id,
                'channel' => NotificationChannel::TWILIO_WHATSAPP,
                'event' => $event,
                'status' => 'sent',
            ]);
        }
        $this->assertDatabaseCount('order_notification_deliveries', 2);
    }

    public function test_pending_text_fallback_changes_only_the_payment_line(): void
    {
        $this->configureChannel();
        $order = $this->order('myfatoorah', 'pending');
        $order->update(['payment_provider_reference' => 'invoice-123']);
        Http::fake([
            'https://api.twilio.com/*' => Http::response(['sid' => 'SM'.str_repeat('d', 32)], 201),
        ]);

        (new SendAdminWhatsAppOrderNotification(
            $order->id,
            SendAdminWhatsAppOrderNotification::EVENT_MYFATOORAH_PENDING_REVIEW,
        ))->handle(app(TwilioWhatsAppService::class));
        $order->update(['payment_status' => 'paid', 'status' => 'confirmed']);
        (new SendAdminWhatsAppOrderNotification($order->id))->handle(app(TwilioWhatsAppService::class));

        Http::assertSentCount(2);
        $requests = Http::recorded();
        $expected = explode("\n", $requests[1][0]['Body']);
        $expected[1] = 'Payment: Pending — confirm it in MyFatoorah';
        $this->assertSame(implode("\n", $expected), $requests[0][0]['Body']);
    }

    public function test_pending_event_is_not_sent_for_other_gateways_or_without_a_saved_invoice(): void
    {
        $this->configureChannel('HX'.str_repeat('c', 32));
        Http::fake();

        foreach (['cod', 'tabby', 'tamara', 'myfatoorah'] as $method) {
            $order = $this->order($method, 'pending');
            if ($method !== 'myfatoorah') {
                $order->update(['payment_provider_reference' => $method.'-reference']);
            }
            (new SendAdminWhatsAppOrderNotification(
                $order->id,
                SendAdminWhatsAppOrderNotification::EVENT_MYFATOORAH_PENDING_REVIEW,
            ))->handle(app(TwilioWhatsAppService::class));
        }

        Http::assertNothingSent();
        $this->assertDatabaseCount('order_notification_deliveries', 0);
    }

    public function test_pending_delivery_with_uncertain_provider_outcome_is_not_resent(): void
    {
        $this->configureChannel('HX'.str_repeat('c', 32));
        $order = $this->order('myfatoorah', 'pending');
        $order->update(['payment_provider_reference' => 'invoice-123']);
        Http::fake(fn () => throw new ConnectionException('Connection lost.'));

        $job = new SendAdminWhatsAppOrderNotification(
            $order->id,
            SendAdminWhatsAppOrderNotification::EVENT_MYFATOORAH_PENDING_REVIEW,
        );
        $job->handle(app(TwilioWhatsAppService::class));
        $this->assertDatabaseHas('order_notification_deliveries', [
            'order_id' => $order->id,
            'event' => $job->event,
            'status' => 'uncertain',
            'error_code' => 'connection_error',
        ]);

        Http::fake();
        (new SendAdminWhatsAppOrderNotification($order->id, $job->event))
            ->handle(app(TwilioWhatsAppService::class));
        Http::assertNothingSent();
    }

    public function test_definite_pre_send_failures_can_use_queue_retries_and_recover_once(): void
    {
        $this->configureChannel('HX'.str_repeat('c', 32));
        $failure = null;
        $calls = 0;
        Http::fake(function (Request $request, array $options) use (&$failure, &$calls) {
            $calls++;
            $this->assertFalse($options['allow_redirects']);
            $this->assertSame(8, $options['connect_timeout']);
            $this->assertSame(15, $options['timeout']);
            if ($failure) {
                $exception = $failure;
                $failure = null;
                throw $exception;
            }

            return Http::response(['sid' => 'MM'.str_repeat('d', 32)], 201);
        });

        $contexts = [
            ['errno' => 5], ['errno' => 6], ['errno' => 7],
            ['errno' => 28, 'http_code' => 0, 'request_size' => 0, 'size_upload' => 0,
                'pretransfer_time' => 0, 'starttransfer_time' => 0, 'total_time' => 8],
        ];
        foreach ($contexts as $context) {
            $order = $this->order('cod', 'pending');
            $job = new SendAdminWhatsAppOrderNotification($order->id);
            $this->assertSame('mail', $job->queue);
            $this->assertSame(4, $job->tries);
            $this->assertSame([30, 120, 600], $job->backoff());
            $failure = $this->transportFailure($context);

            try {
                $job->handle(app(TwilioWhatsAppService::class));
                $this->fail('A provably unsent request must be released to the queue retry policy.');
            } catch (NotificationException $exception) {
                $this->assertFalse($exception->deliveryUncertain);
            }
            $this->assertDatabaseHas('order_notification_deliveries', [
                'order_id' => $order->id, 'status' => 'failed', 'error_code' => 'connection_error',
            ]);

            $job->handle(app(TwilioWhatsAppService::class));
            $job->handle(app(TwilioWhatsAppService::class));
            $this->assertDatabaseHas('order_notification_deliveries', [
                'order_id' => $order->id, 'status' => 'sent', 'external_id' => 'MM'.str_repeat('d', 32),
            ]);
        }
        $this->assertSame(8, $calls);
        $this->assertDatabaseCount('order_notification_deliveries', 4);
    }

    public function test_unknown_or_possibly_submitted_cod_requests_remain_uncertain(): void
    {
        $this->configureChannel('HX'.str_repeat('c', 32));
        $failure = null;
        $calls = 0;
        Http::fake(function () use (&$failure, &$calls) {
            $calls++;
            throw $failure;
        });
        $failures = [
            $this->transportFailure(['errno' => 28, 'request_size' => 600, 'size_upload' => 200]),
            $this->transportFailure(['errno' => 28]),
            $this->transportFailure(['errno' => 52]),
            $this->transportFailure(['errno' => 35]),
            $this->transportFailure(['errno' => 6, 'request_size' => 600]),
            $this->transportFailure(['errno' => 28, 'http_code' => 0, 'request_size' => 0,
                'size_upload' => 0, 'pretransfer_time' => 0.1, 'starttransfer_time' => 0]),
            $this->transportFailure(['errno' => 6], 'https://other.example/Messages.json'),
            $this->transportFailure(['errno' => 6], response: new Psr7Response(201)),
            new ConnectionException('Outcome unknown.'),
        ];
        foreach ($failures as $failure) {
            $order = $this->order('cod', 'pending');
            $job = new SendAdminWhatsAppOrderNotification($order->id);
            $job->handle(app(TwilioWhatsAppService::class));
            $job->handle(app(TwilioWhatsAppService::class));
            $this->assertDatabaseHas('order_notification_deliveries', [
                'order_id' => $order->id, 'status' => 'uncertain', 'error_code' => 'connection_error',
            ]);
        }
        $this->assertSame(count($failures), $calls);
        $this->assertDatabaseCount('order_notification_deliveries', count($failures));
    }

    public function test_connection_diagnostics_exclude_secrets_and_customer_data(): void
    {
        $this->configureChannel();
        $order = $this->order('cod', 'pending');
        Log::spy();
        $exception = $this->transportFailure([
            'errno' => 28, 'http_code' => 0, 'request_size' => 600, 'size_upload' => 200,
            'namelookup_time' => 0.01, 'connect_time' => 0.1, 'appconnect_time' => 0.2,
            'total_time' => 15, 'url' => 'PRIVATE_URL', 'error' => 'PRIVATE_ERROR',
            'primary_ip' => 'PRIVATE_IP', 'pretransfer_time' => ['PRIVATE_VALUE'],
        ]);
        Http::fake(fn () => throw $exception);
        (new SendAdminWhatsAppOrderNotification($order->id))->handle(app(TwilioWhatsAppService::class));

        Log::shouldHaveReceived('warning')->once()->withArgs(function (string $message, array $context) use ($order): bool {
            $encoded = json_encode($context);

            return $context['order_id'] === $order->id
                && $context['curl_errno'] === 28
                && $context['failure_phase'] === 'timeout'
                && $context['delivery_uncertain'] === true
                && $context['retryable_before_send'] === false
                && $context['total_time'] === 15.0
                && ! array_key_exists('pretransfer_time', $context)
                && ! str_contains($encoded, 'PRIVATE_')
                && ! str_contains($encoded, $this->accountSid)
                && ! str_contains($encoded, $this->authToken)
                && ! str_contains($encoded, $order->phone)
                && ! array_key_exists('exception', $context);
        });
    }

    private function transportFailure(array $context, ?string $url = null, ?Psr7Response $response = null): ConnectionException
    {
        $request = new Psr7Request('POST', $url ?? "https://api.twilio.com/2010-04-01/Accounts/{$this->accountSid}/Messages.json");
        $previous = $response || ($context['errno'] ?? null) === 5
            ? new RequestException('PRIVATE_ERROR', $request, $response, null, $context)
            : new ConnectException('PRIVATE_ERROR', $request, null, $context);

        return new ConnectionException('PRIVATE_ERROR', 0, $previous);
    }

    private function configureChannel(?string $contentSid = null, ?string $failedContentSid = null): void
    {
        NotificationChannel::query()->where('code', NotificationChannel::TWILIO_WHATSAPP)->firstOrFail()->update([
            'is_active' => true,
            'settings' => array_filter([
                'account_sid' => $this->accountSid,
                'auth_token' => $this->authToken,
                'from' => '+14155238886',
                'to' => '+971501234567',
                'content_sid' => $contentSid,
                'failed_content_sid' => $failedContentSid,
            ]),
        ]);
    }

    private function order(string $paymentMethod, string $paymentStatus): Order
    {
        return Order::query()->create([
            'number' => 'CMD-'.Str::upper(Str::random(12)),
            'customer_name' => 'Test Customer',
            'phone' => '+971501234567',
            'city' => 'Dubai',
            'address' => 'Test delivery address',
            'locale' => 'en',
            'status' => $paymentStatus === 'paid' ? 'confirmed' : 'pending',
            'payment_method' => $paymentMethod,
            'payment_status' => $paymentStatus,
            'subtotal' => 100,
            'shipping_total' => 0,
            'discount_total' => 0,
            'total' => 100,
            'currency' => 'AED',
            'public_token' => hash('sha256', Str::uuid().Str::random(20)),
            'idempotency_key' => (string) Str::uuid(),
        ]);
    }
}
