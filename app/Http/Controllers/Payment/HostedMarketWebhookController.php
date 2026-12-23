<?php

namespace App\Http\Controllers\Payment;

use App\Models\Country;
use App\Services\Payments\HostedMarketGateway;
use App\Services\Payments\HostedMarketMerchant;
use DomainException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpFoundation\Response;

final class HostedMarketWebhookController
{
    private const MAX_BODY = 131072;

    public function __invoke(Request $request, string $country): Response
    {
        if (! HostedMarketMerchant::enabled()) {
            return $this->reply(404);
        }
        if (! $request->isJson()) {
            return $this->reply(415);
        }
        $raw = $request->getContent();
        if (strlen($raw) > self::MAX_BODY) {
            return $this->reply(413);
        }
        $signatures = $request->headers->all('MyFatoorah-Signature');
        if (count($signatures) !== 1 || ! preg_match('~^[A-Za-z0-9+/]{43}=$~D', $signatures[0])) {
            return $this->reply(401);
        }
        try {
            $body = json_decode($raw, true, 24, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
        } catch (\JsonException) {
            return $this->reply(400);
        }
        $region = Country::PAYMENT_REGIONS[$country] ?? '';
        if (! is_array($body) || ! in_array(data_get($body, 'Event.Code'), [1, '1'], true)
            || data_get($body, 'Event.Name') !== 'PAYMENT_STATUS_CHANGED'
            || data_get($body, 'Event.CountryIsoCode') !== $region) {
            return $this->reply(400);
        }
        $fields = [];
        // Documented V2 payment-status field ordering. Only these fields feed inquiry, never client amounts/states.
        foreach (['Invoice.Id', 'Invoice.Status', 'Transaction.Status', 'Transaction.PaymentId', 'Invoice.ExternalIdentifier'] as $name) {
            $value = data_get($body, 'Data.'.$name);
            if ($value !== null && ! is_string($value) && ! is_int($value)) {
                return $this->reply(400);
            }
            $fields[$name] = (string) $value;
        }
        $invoiceId = $fields['Invoice.Id'];
        $paymentId = $fields['Transaction.PaymentId'];
        $reference = $fields['Invoice.ExternalIdentifier'];
        if (! $this->id($invoiceId) || ! $this->id($paymentId)
            || ! preg_match('/^[A-Za-z0-9_.:-]{1,128}$/D', $reference)
            || ! preg_match('/^[A-Z][A-Z_]{0,39}$/D', $fields['Invoice.Status'])
            || ! preg_match('/^[A-Z][A-Z_]{0,39}$/D', $fields['Transaction.Status'])) {
            return $this->reply(400);
        }
        try {
            $profile = HostedMarketMerchant::profile($country);
        } catch (DomainException) {
            return $this->reply(503);
        }
        if (($profile['country'] ?? null) !== $country || ($profile['region'] ?? null) !== $region
            || empty($profile['account_fingerprint']) || empty($profile['webhook_secret'])) {
            return $this->reply(503);
        }
        $canonical = implode(',', array_map(fn ($key, $value) => $key.'='.$value, array_keys($fields), $fields));
        $expected = base64_encode(hash_hmac('sha256', $canonical, $profile['webhook_secret'], true));
        if (! hash_equals($expected, $signatures[0])) {
            return $this->reply(401);
        }

        // Authenticated deliveries only. Cache is a request-coalescing optimization;
        // the gateway's durable attempt + settlement transaction remain authoritative after expiry.
        $key = 'market:hosted:hook:'.hash('sha256', $country.':'.$profile['account_fingerprint'].':'.$canonical);
        if (Cache::has($key)) {
            return $this->reply(200);
        }
        $lock = Cache::lock($key.':processing', 30);
        if (! $lock->get()) {
            return $this->reply(503);
        }
        try {
            if (! Cache::has($key)) {
                app(HostedMarketGateway::class)->signal($country, $invoiceId, $paymentId, $reference, $fields['Transaction.Status']);
                Cache::put($key, true, now()->addDay());
            }
            return $this->reply(200);
        } catch (DomainException) {
            // May arrive before the hosted invoice binding. Do not acknowledge/cache a failed inquiry.
            return $this->reply(503);
        } finally {
            $lock->release();
        }
    }

    private function id(string $id): bool
    {
        return preg_match('/^[0-9]{1,64}$/D', $id) === 1 && trim($id, '0') !== '';
    }

    private function reply(int $status): Response
    {
        $headers = ['Cache-Control' => 'private, no-store'];
        if ($status === 503) {
            $headers['Retry-After'] = '30';
        }
        return response('', $status, $headers);
    }
}
