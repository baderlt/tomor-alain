<?php

namespace App\Services\Payments;

use DomainException;
use SensitiveParameter;
use Throwable;

/**
 * Staging-only v3 protocol adapter. No outbound HTTP implementation or dependency on legacy gateway/config.
 * The merchant account's base currency is country-specific; Order.Currency controls DISPLAY only.
 * Paid requires both the actual account-base AND actual customer-paid amounts/currencies to agree.
 * ReceivableAmount is net of provider fees, NOT the order total nor proof of bank settlement.
 *
 * Official contract: https://docs.myfatoorah.com/reference/create-payment
 * https://docs.myfatoorah.com/docs/get-payment-details and https://docs.myfatoorah.com/docs/api-key
 * Live profiles documented by the provider (NOT called here): ARE api-ae.myfatoorah.com,
 * QAT api-qa.myfatoorah.com, OMN api.myfatoorah.com. Only the local simulator is implemented.
 */
final class MarketMyFatoorahProvider
{
    private const MARKETS = ['AE'=>['AED','ARE',2], 'QA'=>['QAR','QAT',2], 'OM'=>['OMR','OMN',3]];

    public function __construct(private readonly MarketMyFatoorahTransport $transport) {}

    /** Immutable local account scope. Synthetic token rotation requires explicit reconciliation of old attempts. */
    public static function fingerprint(string $country, string $currency, string $region, string $environment,
        #[SensitiveParameter] string $apiKey): string
    {
        return hash('sha256', json_encode(['market-myfatoorah-stage-v1',$country,$currency,$region,$environment,$apiKey], JSON_THROW_ON_ERROR));
    }

    public function create(#[SensitiveParameter] array $profile, array $order, string $callbackUrl): array
    {
        [$scope, $order] = $this->bind($profile, $order);
        $path = '/checkout/market/payment/'.$order['attempt_id'];
        $this->require($callbackUrl === $path);
        // Amount is the only injected JSON number: fixed-point unsigned digits validated by bind(), never a float.
        // Provider schema requires a NUMBER, not a quoted JSON string.
        $payload = MarketMyFatoorahV3Wire::paymentJson($order,$path);
        try {
            $response = $this->transport->create($scope,$order,$payload);
        } catch (Throwable) {
            throw new DomainException('Local payment initiation unavailable.');
        }
        $data = $this->data($response);
        $invoiceId = $data['InvoiceId'] ?? null;
        $paymentId = $data['PaymentId'] ?? null;
        $this->require($this->id($invoiceId) && ($paymentId === null || $this->id($paymentId))
            && ($data['PaymentCompleted'] ?? null) === false && ($data['PaymentURL'] ?? null) === $path);
        return ['invoice_id'=>$invoiceId, 'payment_id'=>$paymentId, 'redirect_url'=>$path];
    }

    public function verify(#[SensitiveParameter] array $profile, array $order, string $invoiceId, string $paymentId): array
    {
        [$scope,$order] = $this->bind($profile,$order);
        $this->require($this->id($invoiceId) && $this->id($paymentId));
        try {
            $response = $this->transport->inquire($scope,$order,$invoiceId,$paymentId);
        } catch (Throwable) {
            throw new DomainException('Local payment verification unavailable.');
        }
        return MarketMyFatoorahV3Wire::checkedInquiry($scope,$order,$invoiceId,$paymentId,$response);
    }

    private function bind(#[SensitiveParameter] array $profile, array $order): array
    {
        $cc = $profile['country'] ?? null;
        $this->require(is_string($cc) && isset(self::MARKETS[$cc]));
        [$currency,$region,$scale] = self::MARKETS[$cc];
        $mode = $profile['environment'] ?? null;
        $key = $profile['api_key'] ?? null;
        $this->require($mode === 'test' && ($profile['currency'] ?? null) === $currency && ($profile['region'] ?? null) === $region
            && is_string($key) && preg_match('/^stage-fixture-[A-Za-z0-9_.:-]{1,128}$/D',$key) === 1);
        $fingerprint = self::fingerprint($cc,$currency,$region,$mode,$key);
        $scope = ['country'=>$cc,'currency'=>$currency,'region'=>$region,'environment'=>$mode,'account_fingerprint'=>$fingerprint];
        foreach ($scope as $k=>$v) {
            $this->require(($order[$k] ?? null) === $v && ($profile[$k] ?? null) === $v);
        }
        $reference = $order['merchant_reference'] ?? null;
        $publicId = $order['attempt_id'] ?? null;
        $amount = $order['amount'] ?? null;
        $this->require(is_string($publicId) && preg_match('/^[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}$/D',$publicId) === 1
            && is_string($reference) && preg_match('/^[A-Za-z0-9][A-Za-z0-9_.:-]{0,99}$/D',$reference) === 1
            && is_string($amount) && preg_match('/^(?:0|[1-9][0-9]{0,9})\.[0-9]{'.$scale.'}$/D',$amount) === 1
            && trim($amount,'0.') !== '');
        return [$scope, $scope+['attempt_id'=>$publicId,'merchant_reference'=>$reference,'amount'=>$amount]];
    }

    private function data(array $response): array
    {
        $this->require(($response['IsSuccess'] ?? null) === true && is_array($response['Data'] ?? null));
        return $response['Data'];
    }

    private function id(mixed $v): bool
    {
        return is_string($v) && preg_match('/^[0-9]{1,64}$/D', $v) === 1 && trim($v,'0') !== '';
    }

    private function require(bool $ok): void
    {
        if (! $ok) {
            throw new DomainException('Invalid market payment binding or provider response.');
        }
    }
}
