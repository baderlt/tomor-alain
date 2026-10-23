<?php

namespace App\Services\Payments;

use App\Exceptions\PaymentException;
use App\Models\Order;
use App\Models\PaymentMethod;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

class TamaraService
{
    public function availabilityFor(string $currency, ?PaymentMethod $method = null, ?float $amount = null): array
    {
        $method ??= PaymentMethod::where('code', 'tamara')->first();
        $settings = $method?->settings ?? [];
        $environment = $method?->is_live ? 'live' : 'test';
        $minimum = is_numeric($settings['min_amount'] ?? null) ? (float) $settings['min_amount'] : null;
        $maximum = is_numeric($settings['max_amount'] ?? null) ? (float) $settings['max_amount'] : null;
        $configured = (bool) $method?->is_active
            && strtoupper($currency) === 'AED'
            && filled($settings[$environment.'_api_token'] ?? null)
            && filled($settings[$environment.'_notification_token'] ?? null)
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
        $method = PaymentMethod::where('code', 'tamara')->first();
        if (! $this->availabilityFor($order->currency, $method, (float) $order->total)['available']) {
            throw new PaymentException(__('store.payment_unavailable'), 'tamara_unavailable');
        }
        $order->loadMissing('items');
        $name = preg_split('/\s+/u', trim($order->customer_name), 2);
        $firstName = $name[0] ?: $order->customer_name;
        $lastName = $name[1] ?? $firstName;
        $money = fn ($amount) => ['amount' => (float) $amount, 'currency' => $order->currency];
        $items = $order->items->map(fn ($item) => [
            'name' => $item->product_name,
            'quantity' => (int) $item->quantity,
            'reference_id' => (string) $item->id,
            'type' => 'Physical',
            'sku' => (string) ($item->sku ?: $item->id),
            'unit_price' => $money($item->unit_price),
            'total_amount' => $money($item->line_total),
        ])->all();
        if ((float) $order->payment_fee_amount > 0) {
            $items[] = [
                'name' => __('store.payment_fee_item', ['provider' => __('store.payment_methods.tamara.name', [], $order->locale)], $order->locale),
                'quantity' => 1,
                'reference_id' => 'payment-fee-'.$order->number,
                'type' => 'Digital',
                'sku' => 'FEE-'.$order->number,
                'unit_price' => $money($order->payment_fee_amount),
                'total_amount' => $money($order->payment_fee_amount),
            ];
        }
        $payload = [
            'total_amount' => $money($order->total),
            'shipping_amount' => $money($order->shipping_total),
            'tax_amount' => $money(0),
            'order_reference_id' => $order->number,
            'order_number' => $order->number,
            'items' => $items,
            'consumer' => array_filter(['first_name' => $firstName, 'last_name' => $lastName,
                'phone_number' => $order->phone, 'email' => $order->email], fn ($value) => $value !== null && $value !== ''),
            'country_code' => 'AE',
            'description' => $order->number,
            'merchant_url' => [
                'success' => route('payments.bnpl.return', ['provider' => 'tamara', 'token' => $order->public_token]),
                'cancel' => route('payments.bnpl.return', ['provider' => 'tamara', 'token' => $order->public_token]),
                'failure' => route('payments.bnpl.return', ['provider' => 'tamara', 'token' => $order->public_token]),
            ],
            'shipping_address' => [
                'first_name' => $firstName, 'last_name' => $lastName,
                'phone_number' => $order->phone, 'country_code' => 'AE',
                'city' => $order->city, 'region' => $order->city, 'line1' => $order->address,
            ],
            'locale' => $order->locale === 'ar' ? 'ar_SA' : 'en_US',
            'platform' => 'Laravel',
            'is_mobile' => false,
        ];
        $response = $this->request('post', '/checkout', $payload, $method);
        $reference = $response['order_id'] ?? null;
        $url = $response['checkout_url'] ?? null;
        $host = is_string($url) ? parse_url($url, PHP_URL_HOST) : null;
        if (! is_string($reference) || ! is_string($url)
            || parse_url($url, PHP_URL_SCHEME) !== 'https'
            || ! is_string($host) || ! ($host === 'tamara.co' || str_ends_with($host, '.tamara.co'))) {
            throw new PaymentException(__('store.payment_unavailable'), 'tamara_invalid_response');
        }

        return ['reference' => $reference, 'checkout_id' => $response['checkout_id'] ?? null,
            'redirect_url' => $url, 'environment' => $method->is_live ? 'live' : 'test'];
    }

    public function getOrder(Order $order): array
    {
        if (! $order->payment_provider_reference) {
            throw new PaymentException(__('store.payment_verification_failed'), 'tamara_missing_reference');
        }

        return $this->request('get', '/orders/'.rawurlencode($order->payment_provider_reference), null,
            PaymentMethod::where('code', 'tamara')->firstOrFail(), $order->payment_environment);
    }

    public function operation(Order $order, string $operation, ?array $payload = null): array
    {
        $id = rawurlencode($order->payment_provider_reference);
        $path = match ($operation) {
            'authorise' => "/orders/{$id}/authorise",
            'cancel' => "/orders/{$id}/cancel",
            'capture' => '/payments/capture',
            'refund' => "/payments/simplified-refund/{$id}",
        };

        return $this->request('post', $path, $payload, PaymentMethod::where('code', 'tamara')->firstOrFail(), $order->payment_environment);
    }

    public function verifyWebhook(?string $token, ?string $environment = null): bool
    {
        if (! is_string($token) || substr_count($token, '.') !== 2) {
            return false;
        }
        [$head, $body, $signature] = explode('.', $token);
        $header = json_decode(base64_decode(strtr($head, '-_', '+/'), true) ?: '', true);
        $claims = json_decode(base64_decode(strtr($body, '-_', '+/'), true) ?: '', true);
        if (! is_array($header) || ($header['alg'] ?? null) !== 'HS256'
            || ! is_array($claims) || ! is_numeric($claims['exp'] ?? null)
            || (int) $claims['exp'] <= time()) {
            return false;
        }
        $settings = PaymentMethod::where('code', 'tamara')->first()?->settings ?? [];
        foreach ([$environment ?? 'test', $environment ?? 'live'] as $candidate) {
            $secret = $settings[$candidate.'_notification_token'] ?? null;
            if (is_string($secret) && $secret !== '') {
                $expected = rtrim(strtr(base64_encode(hash_hmac('sha256', $head.'.'.$body, $secret, true)), '+/', '-_'), '=');
                if (hash_equals($expected, $signature)) {
                    return true;
                }
            }
        }

        return false;
    }

    private function request(string $verb, string $path, ?array $payload, PaymentMethod $method, ?string $environment = null): array
    {
        $environment ??= $method->is_live ? 'live' : 'test';
        $key = $method->settings[$environment.'_api_token'] ?? null;
        if (! is_string($key) || $key === '') {
            throw new PaymentException(__('store.payment_unavailable'), 'tamara_credentials');
        }
        $base = $environment === 'live' ? 'https://api.tamara.co' : 'https://api-sandbox.tamara.co';
        try {
            $request = Http::withToken($key)->acceptJson()->connectTimeout(5)->timeout(15);
            $response = $verb === 'get' ? $request->get($base.$path)
                : ($payload === null ? $request->send('POST', $base.$path) : $request->post($base.$path, $payload));
        } catch (Throwable $exception) {
            Log::warning('Tamara API connection failed.', ['exception' => $exception::class]);
            throw new PaymentException(__('store.payment_unavailable'), 'tamara_connection', previous: $exception);
        }
        if (! $response->successful() || ($response->body() !== '' && ! is_array($response->json()))) {
            Log::warning('Tamara API request failed.', ['status' => $response->status(), 'path' => $path]);
            throw new PaymentException(__('store.payment_unavailable'), 'tamara_api');
        }

        return $response->json() ?? [];
    }
}
