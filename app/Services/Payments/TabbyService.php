<?php

namespace App\Services\Payments;

use App\Exceptions\PaymentException;
use App\Models\Order;
use App\Models\PaymentMethod;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

class TabbyService
{
    public function snippetConfiguration(): ?array
    {
        $method = PaymentMethod::activeCheckoutMethods()->firstWhere('code', 'tabby');
        if (! $method || ! $this->availabilityFor('AED', $method)['available']) {
            return null;
        }
        $environment = $method->is_live ? 'live' : 'test';
        $publicKey = $method->settings[$environment.'_public_key'] ?? null;
        if (! is_string($publicKey) || ! str_starts_with($publicKey, $environment === 'test' ? 'pk_test_' : 'pk_')
            || $environment === 'live' && str_starts_with($publicKey, 'pk_test_')) {
            return null;
        }

        return ['public_key' => $publicKey, 'merchant_code' => $method->settings['merchant_code']];
    }

    public function availabilityFor(string $currency, ?PaymentMethod $method = null, ?float $amount = null): array
    {
        $method ??= PaymentMethod::where('code', 'tabby')->first();
        $settings = $method?->settings ?? [];
        $environment = $method?->is_live ? 'live' : 'test';
        $minimum = is_numeric($settings['min_amount'] ?? null) ? (float) $settings['min_amount'] : null;
        $maximum = is_numeric($settings['max_amount'] ?? null) ? (float) $settings['max_amount'] : null;
        $configured = (bool) $method?->is_active
            && strtoupper($currency) === 'AED'
            && filled($settings['merchant_code'] ?? null)
            && filled($settings[$environment.'_secret_key'] ?? null)
            && $this->keyMatchesEnvironment($settings[$environment.'_secret_key'] ?? null, $environment)
            && filled($settings[$environment.'_webhook_secret'] ?? null)
            && $minimum !== null && $maximum !== null && $maximum > $minimum;
        $belowMinimum = $configured && $amount !== null && $amount < $minimum;
        $aboveMaximum = $configured && $amount !== null && $amount > $maximum;

        return [
            'available' => $configured && ! $belowMinimum && ! $aboveMaximum,
            'reason' => strtoupper($currency) !== 'AED' ? 'unsupported_currency'
                : (! $configured ? 'not_configured' : ($belowMinimum ? 'below_minimum' : ($aboveMaximum ? 'above_maximum' : null))),
            'currency' => strtoupper($currency),
            'minimum_amount' => $minimum,
        ];
    }

    public function createPayment(Order $order): array
    {
        $method = PaymentMethod::where('code', 'tabby')->first();
        if (! $this->availabilityFor($order->currency, $method, (float) $order->total)['available'] || ! $order->email) {
            throw new PaymentException(__('store.payment_unavailable'), 'tabby_unavailable');
        }

        $order->loadMissing('items.product.category');
        if ($order->items->contains(fn ($item) => ! $item->product?->category)) {
            throw new PaymentException(__('store.payment_unavailable'), 'tabby_category_missing');
        }
        $items = $order->items->map(fn ($item) => [
            'title' => $item->product_name,
            'quantity' => (int) $item->quantity,
            'unit_price' => (string) $item->unit_price,
            'reference_id' => (string) $item->id,
            'category' => $item->product->category->localized('name'),
        ])->all();
        if ((float) $order->payment_fee_amount > 0) {
            $items[] = [
                'title' => __('store.payment_fee_item', ['provider' => __('store.payment_methods.tabby.name', [], $order->locale)], $order->locale),
                'quantity' => 1,
                'unit_price' => (string) $order->payment_fee_amount,
                'reference_id' => 'payment-fee-'.$order->number,
                'category' => 'Service',
            ];
        }
        $payload = [
            'payment' => [
                'amount' => (string) $order->total,
                'currency' => $order->currency,
                'description' => $order->number,
                'buyer' => ['name' => $order->customer_name, 'email' => $order->email, 'phone' => $order->phone],
                'shipping_address' => ['city' => $order->city, 'address' => $order->address, 'zip' => $order->postal_code],
                'order' => [
                    'reference_id' => $order->number,
                    'items' => $items,
                    'shipping_amount' => (string) $order->shipping_total,
                    'tax_amount' => '0.00',
                    'discount_amount' => (string) $order->discount_total,
                ],
                'buyer_history' => ['registered_since' => $order->created_at->toIso8601String()],
                'order_history' => [],
            ],
            'lang' => $order->locale === 'ar' ? 'ar' : 'en',
            'merchant_code' => $method->settings['merchant_code'],
            'merchant_urls' => [
                'success' => route('payments.bnpl.return', ['provider' => 'tabby', 'token' => $order->public_token]),
                'cancel' => route('payments.tabby.cancel', $order->public_token),
                'failure' => route('payments.tabby.failure', $order->public_token),
            ],
        ];
        $response = $this->request('post', '/api/v2/checkout', $payload, $method);
        if (($response['status'] ?? null) === 'rejected') {
            $reason = data_get($response, 'configuration.products.installments.rejection_reason', $response['rejection_reason'] ?? null);
            $message = match ($reason) {
                'order_amount_too_high' => 'tabby_rejected_high',
                'order_amount_too_low' => 'tabby_rejected_low',
                default => 'tabby_rejected_general',
            };
            Log::info('Tabby checkout session rejected.', ['order_id' => $order->id, 'payment_provider_reference' => data_get($response, 'payment.id'),
                'environment' => $method->is_live ? 'live' : 'test', 'provider_status' => 'rejected', 'rejection_reason' => is_string($reason) ? $reason : null]);
            throw new PaymentException(__('store.'.$message), 'tabby_session_rejected');
        }
        $paymentId = data_get($response, 'payment.id');
        $url = data_get($response, 'configuration.available_products.installments.0.web_url');
        if (($response['status'] ?? null) !== 'created' || ! is_string($paymentId)
            || ! is_string($url) || ! $this->validRedirect($url, 'tabby.ai')) {
            throw new PaymentException(__('store.payment_unavailable'), 'tabby_rejected');
        }
        Log::info('Tabby checkout session created.', ['order_id' => $order->id, 'payment_provider_reference' => $paymentId,
            'environment' => $method->is_live ? 'live' : 'test', 'provider_status' => 'created']);

        return ['reference' => $paymentId, 'session_id' => $response['id'] ?? null,
            'redirect_url' => $url, 'environment' => $method->is_live ? 'live' : 'test'];
    }

    public function getPayment(Order $order): array
    {
        if (! $order->payment_provider_reference) {
            throw new PaymentException(__('store.payment_verification_failed'), 'tabby_missing_reference');
        }

        return $this->request('get', '/api/v2/payments/'.rawurlencode($order->payment_provider_reference), null,
            PaymentMethod::where('code', 'tabby')->firstOrFail(), $order->payment_environment);
    }

    public function operation(Order $order, string $operation, ?array $payload = null): array
    {
        $path = '/api/v2/payments/'.rawurlencode($order->payment_provider_reference).'/'.$operation;

        return $this->request('post', $path, $payload, PaymentMethod::where('code', 'tabby')->firstOrFail(), $order->payment_environment);
    }

    public function verifyWebhook(string $header, ?string $value, ?string $environment = null): bool
    {
        if ($header !== 'X-Auth-Key' || ! is_string($value) || $value === '') {
            return false;
        }
        $settings = PaymentMethod::where('code', 'tabby')->first()?->settings ?? [];
        foreach ([$environment ?? 'test', $environment ?? 'live'] as $candidate) {
            $secret = $settings[$candidate.'_webhook_secret'] ?? null;
            if (is_string($secret) && $secret !== '' && hash_equals($secret, $value)) {
                return true;
            }
        }

        return false;
    }

    private function request(string $verb, string $path, ?array $payload, PaymentMethod $method, ?string $environment = null): array
    {
        $environment ??= $method->is_live ? 'live' : 'test';
        $key = $method->settings[$environment.'_secret_key'] ?? null;
        if (! is_string($key) || $key === '' || ! $this->keyMatchesEnvironment($key, $environment)) {
            throw new PaymentException(__('store.payment_unavailable'), 'tabby_credentials');
        }
        try {
            $request = Http::withToken($key)->acceptJson()->connectTimeout(5)->timeout(15);
            $response = $verb === 'get'
                ? $request->get('https://api.tabby.ai'.$path)
                : ($payload === null ? $request->send('POST', 'https://api.tabby.ai'.$path)
                    : $request->post('https://api.tabby.ai'.$path, $payload));
        } catch (Throwable $exception) {
            Log::warning('Tabby API connection failed.', ['exception' => $exception::class]);
            throw new PaymentException(__('store.payment_unavailable'), 'tabby_connection', previous: $exception);
        }
        if (! $response->successful() || ! is_array($response->json())) {
            Log::warning('Tabby API request failed.', ['status' => $response->status(), 'path' => $path]);
            throw new PaymentException(__('store.payment_unavailable'), 'tabby_api');
        }

        return $response->json();
    }

    private function keyMatchesEnvironment(mixed $key, string $environment): bool
    {
        if (! is_string($key)) {
            return false;
        }

        return $environment === 'test' ? ! (str_starts_with($key, 'sk_') && ! str_starts_with($key, 'sk_test_'))
            : ! str_starts_with($key, 'sk_test_');
    }

    private function validRedirect(string $url, string $domain): bool
    {
        $host = parse_url($url, PHP_URL_HOST);

        return parse_url($url, PHP_URL_SCHEME) === 'https'
            && is_string($host) && ($host === $domain || str_ends_with($host, '.'.$domain));
    }
}
