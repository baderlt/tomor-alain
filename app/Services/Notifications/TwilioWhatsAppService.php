<?php

namespace App\Services\Notifications;

use App\Exceptions\NotificationException;
use App\Models\NotificationChannel;
use App\Models\Order;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Lang;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use JsonException;

class TwilioWhatsAppService
{
    private const API_BASE = 'https://api.twilio.com/2010-04-01/Accounts';

    private const MYFATOORAH_PENDING_PAYMENT = 'Pending — confirm it in MyFatoorah';

    public function isConfigured(): bool
    {
        $channel = NotificationChannel::configuration(NotificationChannel::TWILIO_WHATSAPP);
        $settings = $channel?->settings ?? [];

        return (bool) $channel?->is_active
            && $this->validSid($settings['account_sid'] ?? null, 'AC')
            && filled($settings['auth_token'] ?? null)
            && $this->validAddress($settings['from'] ?? null)
            && $this->validAddress($settings['to'] ?? null);
    }

    public function isPaymentFailureConfigured(): bool
    {
        $settings = NotificationChannel::configuration(NotificationChannel::TWILIO_WHATSAPP)?->settings ?? [];

        return $this->isConfigured()
            && $this->validSid($settings['failed_content_sid'] ?? null, 'HX');
    }

    public function sendOrderConfirmation(Order $order, bool $pendingMyFatoorahReview = false): string
    {
        $channel = NotificationChannel::configuration(NotificationChannel::TWILIO_WHATSAPP);
        $settings = $channel?->settings ?? [];

        if (! $this->isConfigured()) {
            throw new NotificationException('Twilio WhatsApp is not configured.', 'not_configured');
        }

        $order->loadMissing('items');
        $accountSid = (string) $settings['account_sid'];
        $payload = [
            'From' => $this->whatsAppAddress((string) $settings['from']),
            'To' => $this->whatsAppAddress((string) $settings['to']),
        ];

        if ($this->validSid($settings['content_sid'] ?? null, 'HX')) {
            $payload['ContentSid'] = $settings['content_sid'];
            $payload['ContentVariables'] = $this->confirmationContentVariables($order, $pendingMyFatoorahReview);
        } else {
            $payload['Body'] = $this->messageBody($order, $pendingMyFatoorahReview);
        }

        return $this->send($order, $accountSid, (string) $settings['auth_token'], $payload);
    }

    public function sendPaymentFailure(Order $order): string
    {
        $channel = NotificationChannel::configuration(NotificationChannel::TWILIO_WHATSAPP);
        $settings = $channel?->settings ?? [];

        if (! $this->isPaymentFailureConfigured()) {
            throw new NotificationException('Twilio WhatsApp payment-failure template is not configured.', 'not_configured');
        }

        $order->loadMissing('items');
        $accountSid = (string) $settings['account_sid'];
        $payload = [
            'From' => $this->whatsAppAddress((string) $settings['from']),
            'To' => $this->whatsAppAddress((string) $settings['to']),
            'ContentSid' => (string) $settings['failed_content_sid'],
            'ContentVariables' => $this->paymentFailureContentVariables($order),
        ];

        return $this->send($order, $accountSid, (string) $settings['auth_token'], $payload);
    }

    private function send(Order $order, string $accountSid, string $authToken, array $payload): string
    {

        try {
            $response = Http::acceptJson()
                ->asForm()
                ->withBasicAuth($accountSid, $authToken)
                ->connectTimeout(3)
                ->timeout(10)
                ->post(self::API_BASE."/{$accountSid}/Messages.json", $payload);
        } catch (ConnectionException $exception) {
            Log::warning('Twilio WhatsApp request outcome is uncertain.', [
                'order_id' => $order->id,
                'code' => 'connection_error',
            ]);

            throw new NotificationException(
                'Twilio could not be reached.',
                'connection_error',
                true,
                $exception,
            );
        }

        $messageSid = $response->json('sid');
        if (! $response->successful() || ! is_string($messageSid) || $messageSid === '') {
            Log::warning('Twilio WhatsApp API request failed.', [
                'order_id' => $order->id,
                'status' => $response->status(),
                'code' => (string) ($response->json('code') ?? 'api_error'),
                'message' => Str::limit((string) ($response->json('message') ?? 'Twilio rejected the request.'), 250),
            ]);

            throw new NotificationException(
                'Twilio rejected the WhatsApp notification.',
                (string) ($response->json('code') ?? 'api_error'),
            );
        }

        return $messageSid;
    }

    private function messageBody(Order $order, bool $pendingMyFatoorahReview = false): string
    {
        $locale = in_array($order->locale, ['ar', 'en', 'fr'], true) ? $order->locale : config('app.fallback_locale', 'en');
        $payment = Lang::get("store.payment_methods.{$order->payment_method}.name", [], $locale);
        $items = $this->productList($order, "\n", '- ');

        return implode("\n", array_filter([
            Lang::get('admin.twilio_message_title', ['number' => $order->number], $locale),
            $pendingMyFatoorahReview
                ? 'Payment: '.self::MYFATOORAH_PENDING_PAYMENT
                : Lang::get('admin.twilio_message_payment', ['payment' => $payment], $locale),
            Lang::get('admin.twilio_message_total', ['total' => number_format((float) $order->total, 2).' '.$order->currency], $locale),
            Lang::get('admin.twilio_message_customer', ['name' => $order->customer_name, 'phone' => $order->phone], $locale),
            Lang::get('admin.twilio_message_delivery', ['city' => $order->city, 'address' => Str::limit($order->address, 150)], $locale),
            $items,
            route('admin.orders.show', $order),
        ]));
    }

    private function confirmationContentVariables(Order $order, bool $pendingMyFatoorahReview = false): string
    {
        $locale = in_array($order->locale, ['ar', 'en', 'fr'], true) ? $order->locale : config('app.fallback_locale', 'en');
        $payment = $pendingMyFatoorahReview
            ? self::MYFATOORAH_PENDING_PAYMENT
            : Lang::get("store.payment_methods.{$order->payment_method}.name", [], $locale);
        $total = number_format((float) $order->total, 2).' '.$order->currency;
        [$deliveryAddress, $deliveryLocation] = $this->deliveryDetails($order);

        try {
            return json_encode([
                '1' => $order->number,
                '2' => Str::squish($payment),
                '3' => $total,
                '4' => Str::squish((string) $order->customer_name),
                '5' => Str::squish((string) $order->phone),
                '6' => $deliveryAddress,
                '7' => $deliveryLocation,
                '8' => $this->productList($order, '، '),
                '9' => route('admin.orders.show', $order),
            ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        } catch (JsonException $exception) {
            throw new NotificationException('Order data could not be encoded.', 'encoding_error', false, $exception);
        }
    }

    private function paymentFailureContentVariables(Order $order): string
    {
        $total = number_format((float) $order->total, 2).' '.$order->currency;
        [$deliveryAddress, $deliveryLocation] = $this->deliveryDetails($order);

        try {
            return json_encode([
                '1' => $order->number,
                '2' => $total,
                '3' => Str::squish((string) $order->customer_name),
                '4' => Str::squish((string) $order->phone),
                '5' => $deliveryAddress,
                '6' => $deliveryLocation,
                '7' => $this->productList($order, '، '),
                '8' => route('admin.orders.show', $order),
            ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        } catch (JsonException $exception) {
            throw new NotificationException('Order data could not be encoded.', 'encoding_error', false, $exception);
        }
    }

    /** @return array{0: string, 1: string} */
    private function deliveryDetails(Order $order): array
    {
        $rawAddress = (string) $order->address;
        preg_match('~https://www\.google\.com/maps\?q=[^\s]+~iu', $rawAddress, $matches);
        $location = $matches[0] ?? '-';
        $addressLines = preg_split('/\R/u', $rawAddress) ?: [];
        $address = collect($addressLines)
            ->reject(fn ($line) => str_contains((string) $line, 'google.com/maps?q='))
            ->map(fn ($line) => Str::squish((string) $line))
            ->filter()
            ->implode('، ');
        $address = collect([$order->city, $address])
            ->map(fn ($value) => Str::squish((string) $value))
            ->filter()
            ->unique()
            ->implode('، ');

        return [$address !== '' ? $address : '-', $location];
    }

    private function productList(Order $order, string $separator, string $prefix = ''): string
    {
        $items = $order->items->map(
            fn ($item) => $prefix.$item->quantity.' × '.Str::limit(Str::squish((string) $item->product_name), 55),
        )->implode($separator);

        return $items !== '' ? $items : '-';
    }

    private function whatsAppAddress(string $value): string
    {
        return str_starts_with($value, 'whatsapp:') ? $value : 'whatsapp:'.$value;
    }

    private function validAddress(mixed $value): bool
    {
        return is_string($value) && preg_match('/^(?:whatsapp:)?\+[1-9][0-9]{7,14}$/', $value) === 1;
    }

    private function validSid(mixed $value, string $prefix): bool
    {
        return is_string($value) && preg_match('/^'.preg_quote($prefix, '/').'[a-fA-F0-9]{32}$/', $value) === 1;
    }
}
