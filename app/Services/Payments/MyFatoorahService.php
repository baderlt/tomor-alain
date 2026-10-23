<?php

namespace App\Services\Payments;

use App\Exceptions\PaymentException;
use App\Models\Order;
use App\Models\PaymentMethod;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

class MyFatoorahService
{
    private const TEST_URL = 'https://apitest.myfatoorah.com';

    private const LIVE_URLS = [
        'KWT' => 'https://api.myfatoorah.com',
        'BHR' => 'https://api.myfatoorah.com',
        'JOD' => 'https://api.myfatoorah.com',
        'OMN' => 'https://api.myfatoorah.com',
        'ARE' => 'https://api-ae.myfatoorah.com',
        'SAU' => 'https://api-sa.myfatoorah.com',
        'QAT' => 'https://api-qa.myfatoorah.com',
        'EGY' => 'https://api-eg.myfatoorah.com',
    ];

    private const SUPPORTED_CURRENCIES = ['KWD', 'BHD', 'JOD', 'OMR', 'AED', 'SAR', 'QAR', 'EGP'];

    public function createPayment(Order $order): array
    {
        $this->assertCurrencyIsSupported($order->currency);
        $credentials = $this->credentials();

        $payload = [
            'CustomerName' => $order->customer_name,
            'NotificationOption' => 'LNK',
            'InvoiceValue' => (float) $order->total,
            'DisplayCurrencyIso' => strtoupper($order->currency),
            'CustomerReference' => $order->number,
            'UserDefinedField' => $order->public_token,
            'CallBackUrl' => route('payments.myfatoorah.callback', ['token' => $order->public_token]),
            'ErrorUrl' => route('payments.myfatoorah.failed', ['token' => $order->public_token]),
            'Language' => $order->locale === 'ar' ? 'AR' : 'EN',
        ];

        if ($order->email) {
            $payload['CustomerEmail'] = $order->email;
        }

        $response = $this->send('post', '/v2/SendPayment', $payload, credentials: $credentials);
        $invoiceId = data_get($response, 'Data.InvoiceId');
        $invoiceUrl = data_get($response, 'Data.InvoiceURL');

        if (! is_scalar($invoiceId) || ! is_string($invoiceUrl) || ! filter_var($invoiceUrl, FILTER_VALIDATE_URL)) {
            $this->logFailure('create_payment_invalid_response', $order, $response);
            throw new PaymentException(__('store.payment_unavailable'));
        }

        return [
            'invoice_id' => (string) $invoiceId,
            'redirect_url' => $invoiceUrl,
            'environment' => $credentials['environment'],
            'region' => $credentials['region'],
        ];
    }

    public function getPaymentStatus(string $key, string $keyType = 'PaymentId', ?Order $order = null): array
    {
        if (! in_array($keyType, ['PaymentId', 'InvoiceId', 'CustomerReference'], true)) {
            throw new PaymentException('Unsupported MyFatoorah payment lookup type.');
        }

        $response = $this->send('post', '/v2/GetPaymentStatus', [
            'Key' => $key,
            'KeyType' => $keyType,
        ], retry: true, credentials: $this->credentials(
            environment: $order?->payment_environment,
            region: $order?->payment_region,
        ), requireEnabled: false);
        $data = data_get($response, 'Data');

        if (! is_array($data)) {
            throw new PaymentException(__('store.payment_verification_failed'));
        }

        $transactions = is_array($data['InvoiceTransactions'] ?? null) ? $data['InvoiceTransactions'] : [];
        $successful = collect($transactions)->first(
            fn (mixed $transaction) => is_array($transaction)
                && $this->normalizeTransactionStatus($transaction['TransactionStatus'] ?? null) === 'SUCCESS'
        );
        $latest = $successful ?: collect($transactions)->last();
        $invoiceValue = $this->normalizeInvoiceValue($data);

        return [
            'invoice_id' => (string) ($data['InvoiceId'] ?? ''),
            'payment_id' => (string) (($latest['PaymentId'] ?? null) ?: ($keyType === 'PaymentId' ? $key : '')),
            'customer_reference' => (string) ($data['CustomerReference'] ?? ''),
            'invoice_status' => strtoupper((string) ($data['InvoiceStatus'] ?? '')),
            'transaction_status' => $this->normalizeTransactionStatus($latest['TransactionStatus'] ?? null),
            'amount' => $invoiceValue['amount'],
            'currency' => $invoiceValue['currency'],
            'error' => (string) (($latest['Error'] ?? null) ?: ($data['InvoiceError'] ?? '')),
        ];
    }

    public function verifyWebhookSignature(array $payload, ?string $signature): bool
    {
        if (! is_string($signature) || $signature === '') {
            return false;
        }

        $signedData = implode(',', [
            'Invoice.Id='.$this->signatureValue($payload, 'Data.Invoice.Id'),
            'Invoice.Status='.$this->signatureValue($payload, 'Data.Invoice.Status'),
            'Transaction.Status='.$this->signatureValue($payload, 'Data.Transaction.Status'),
            'Transaction.PaymentId='.$this->signatureValue($payload, 'Data.Transaction.PaymentId'),
            'Invoice.ExternalIdentifier='.$this->signatureValue($payload, 'Data.Invoice.ExternalIdentifier'),
        ]);
        foreach ($this->webhookSecrets() as $secret) {
            $expected = base64_encode(hash_hmac('sha256', $signedData, $secret, true));
            if (hash_equals($expected, trim($signature))) {
                return true;
            }
        }

        return false;
    }

    public function isAvailableFor(string $currency, ?PaymentMethod $method = null): bool
    {
        return $this->availabilityFor($currency, $method)['available'];
    }

    public function availabilityFor(string $currency, ?PaymentMethod $method = null): array
    {
        $currency = strtoupper(trim($currency));

        try {
            $credentials = $this->credentials($method);
        } catch (PaymentException) {
            return ['available' => false, 'reason' => 'not_configured', 'currency' => $currency];
        }

        $reason = match (true) {
            ! $credentials['enabled'] => 'disabled',
            $credentials['api_key'] === '' => 'missing_credentials',
            ! in_array($currency, self::SUPPORTED_CURRENCIES, true) => 'unsupported_currency',
            default => null,
        };

        return [
            'available' => $reason === null,
            'reason' => $reason,
            'currency' => $currency,
            'supported_currencies' => self::SUPPORTED_CURRENCIES,
        ];
    }

    private function send(
        string $method,
        string $path,
        array $payload,
        bool $retry = false,
        ?array $credentials = null,
        bool $requireEnabled = true,
    ): array {
        $credentials ??= $this->credentials();
        if (($requireEnabled && ! $credentials['enabled']) || $credentials['api_key'] === '') {
            throw new PaymentException(__('store.payment_unavailable'), reportable: false);
        }

        try {
            $request = $this->client($credentials);
            if ($retry) {
                $request = $request->retry(2, 200, throw: false);
            }
            $response = $method === 'post'
                ? $request->post($path, $payload)
                : $request->get($path, $payload);
        } catch (ConnectionException $exception) {
            Log::warning('MyFatoorah connection failed.', ['message' => $exception->getMessage()]);
            throw new PaymentException(__('store.payment_unavailable'), 'connection_error', previous: $exception);
        } catch (Throwable $exception) {
            Log::error('Unexpected MyFatoorah client error.', ['exception' => $exception::class, 'message' => $exception->getMessage()]);
            throw new PaymentException(__('store.payment_unavailable'), 'client_error', previous: $exception);
        }

        return $this->normalizeResponse($response);
    }

    private function client(array $credentials): PendingRequest
    {
        return Http::baseUrl($credentials['base_url'])
            ->acceptJson()
            ->asJson()
            ->withToken($credentials['api_key'])
            ->withOptions(['force_ip_resolve' => 'v4'])
            ->connectTimeout(5)
            ->timeout(15);
    }

    private function normalizeResponse(Response $response): array
    {
        $body = $response->json();
        if ($response->successful() && is_array($body) && ($body['IsSuccess'] ?? false) === true) {
            return $body;
        }

        $code = (string) (data_get($body, 'ValidationErrors.0.Error') ?? data_get($body, 'ValidationErrors.0.Code') ?? $response->status());
        $message = (string) (data_get($body, 'ValidationErrors.0.Error') ?? data_get($body, 'Message') ?? 'Unknown gateway error');
        Log::warning('MyFatoorah API request failed.', [
            'status' => $response->status(),
            'code' => $code,
            'message' => str($message)->limit(500)->toString(),
        ]);

        throw new PaymentException(__('store.payment_unavailable'), $code);
    }

    private function credentials(
        ?PaymentMethod $method = null,
        ?string $environment = null,
        ?string $region = null,
    ): array {
        $method ??= PaymentMethod::query()->where('code', 'myfatoorah')->first();
        if (! $method) {
            throw new PaymentException(__('store.payment_unavailable'), reportable: false);
        }

        $settings = $method->settings ?? [];
        $environment = in_array($environment, ['test', 'live'], true)
            ? $environment
            : ($method->is_live ? 'live' : 'test');
        $region = strtoupper($region ?: (string) ($settings['region'] ?? 'KWT'));

        return [
            'enabled' => $method->is_active,
            'environment' => $environment,
            'region' => $region,
            'api_key' => trim((string) ($settings[$environment.'_api_key'] ?? '')),
            'webhook_secret' => trim((string) ($settings[$environment.'_webhook_secret'] ?? '')),
            'base_url' => $environment === 'test'
                ? self::TEST_URL
                : (self::LIVE_URLS[$region] ?? self::LIVE_URLS['KWT']),
        ];
    }

    private function webhookSecrets(): array
    {
        $method = PaymentMethod::query()->where('code', 'myfatoorah')->first();
        $settings = $method?->settings ?? [];

        return array_values(array_unique(array_filter([
            trim((string) ($settings['test_webhook_secret'] ?? '')),
            trim((string) ($settings['live_webhook_secret'] ?? '')),
        ])));
    }

    private function signatureValue(array $payload, string $key): string
    {
        $value = data_get($payload, $key);

        return is_scalar($value) ? (string) $value : '';
    }

    private function normalizeTransactionStatus(mixed $status): string
    {
        $normalized = strtoupper(trim((string) $status));

        return $normalized === 'SUCCSS' ? 'SUCCESS' : $normalized;
    }

    /**
     * MyFatoorah returns InvoiceValue in the account's settlement currency,
     * while InvoiceDisplayValue contains the amount and currency charged to
     * the customer (for example: "300.000 AED"). Verification must use the
     * latter when it is available.
     *
     * @return array{amount: float, currency: string}
     */
    private function normalizeInvoiceValue(array $data): array
    {
        $displayValue = trim((string) ($data['InvoiceDisplayValue'] ?? ''));
        if (preg_match('/^([0-9]+(?:\.[0-9]+)?)\s+([A-Z]{3})$/i', $displayValue, $matches) === 1) {
            return [
                'amount' => (float) $matches[1],
                'currency' => strtoupper($matches[2]),
            ];
        }

        return [
            'amount' => (float) ($data['InvoiceValue'] ?? 0),
            'currency' => strtoupper(trim((string) ($data['InvoiceCurrency'] ?? ''))),
        ];
    }

    private function assertCurrencyIsSupported(string $currency): void
    {
        if (! in_array(strtoupper($currency), self::SUPPORTED_CURRENCIES, true)) {
            throw new PaymentException(__('store.payment_currency_unsupported'), 'unsupported_currency', false);
        }
    }

    private function logFailure(string $event, Order $order, array $response): void
    {
        Log::warning('MyFatoorah payment operation failed.', [
            'event' => $event,
            'order_id' => $order->id,
            'is_success' => $response['IsSuccess'] ?? null,
            'message' => str((string) ($response['Message'] ?? ''))->limit(500)->toString(),
        ]);
    }
}
