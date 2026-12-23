<?php

namespace App\Services\Payments;

use DomainException;
use SensitiveParameter;

/**
 * Dormant v3 wire contract, NOT an HTTP client and never bound by the application. It cannot
 * initiate a payment. Its inert request descriptors are exercised only against an isolated HTTP fake.
 * A separately reviewed transport, merchant credentials and live acceptance are necessary before use.
 * Profiles, order and merchant origin are server-held, not visitor-supplied. No arbitrary API endpoint.
 * https://docs.myfatoorah.com/docs/api-key | /reference/create-payment | /docs/get-payment-details
 */
final class MarketMyFatoorahV3Wire
{
    private const MARKETS = [
        'AE'=>['AED','ARE',2,'api-ae.myfatoorah.com','ae.myfatoorah.com'],
        'QA'=>['QAR','QAT',2,'api-qa.myfatoorah.com','qa.myfatoorah.com'],
        'OM'=>['OMR','OMN',3,'api.myfatoorah.com','portal.myfatoorah.com'],
    ];

    private readonly array $scope;
    private readonly string $apiHost;
    private readonly string $hostedHost;
    private readonly int $scale;
    private readonly string $key;
    private readonly string $merchantOrigin;

    /** Both test and live HOST descriptors may be examined locally; genuine credentials are never accepted. */
    public function __construct(string $country,string $environment,#[SensitiveParameter] string $syntheticKey,string $merchantOrigin)
    {
        self::check(isset(self::MARKETS[$country]) && in_array($environment,['test','live'],true)
            && preg_match('/^stage-fixture-[A-Za-z0-9_.:-]{1,128}$/D',$syntheticKey) === 1);
        [$currency,$region,$this->scale,$liveApi,$livePortal]=self::MARKETS[$country];
        self::check(preg_match('~^https://[a-z0-9](?:[a-z0-9.-]*[a-z0-9])?$~D',$merchantOrigin) === 1
            && filter_var(parse_url($merchantOrigin, PHP_URL_HOST),FILTER_VALIDATE_DOMAIN,FILTER_FLAG_HOSTNAME) !== false);
        $this->merchantOrigin=$merchantOrigin;
        $this->apiHost=$environment==='test'?'apitest.myfatoorah.com':$liveApi;
        $this->hostedHost=$environment==='test'?'demo.myfatoorah.com':$livePortal;
        $this->key=$syntheticKey;
        $this->scope=['country'=>$country,'currency'=>$currency,'region'=>$region,'environment'=>$environment,
            'account_fingerprint'=>MarketMyFatoorahProvider::fingerprint($country,$currency,$region,$environment,$syntheticKey)];
    }

    public function scope(): array { return $this->scope; }

    public function createRequest(array $order): array
    {
        $this->checkOrder($order);
        $callback=$this->merchantOrigin.'/checkout/market/payment/return/'.$order['attempt_id'];
        return $this->request('POST','/v3/payments',self::paymentJson($order,$callback));
    }

    public function inquiryRequest(array $order,string $paymentId): array
    {
        $this->checkOrder($order);
        self::check(self::id($paymentId));
        return $this->request('GET','/v3/payments/'.$paymentId,null);
    }

    /** Only process trusted upstream replies matching the emitted descriptor, never a browser callback's body. */
    public function readCreated(int $httpStatus,array $response): array
    {
        return self::checkedCreated($this->hostedHost,$httpStatus,$response);
    }

    public static function checkedCreated(string $expectedHost,int $httpStatus,array $response): array
    {
        self::check($httpStatus === 201 || $httpStatus === 200);
        $data=self::data($response);
        $invoice=$data['InvoiceId'] ?? null;
        $pay=$data['PaymentId'] ?? null;
        $url=$data['PaymentURL'] ?? null;
        self::check(self::id($invoice) && ($pay === null || self::id($pay)) && ($data['PaymentCompleted'] ?? null) === false
            && is_string($url) && strlen($url)<=2048 && preg_match('/[\\\\\x00-\x20\x7f]/',$url) !== 1
            && preg_match('/%(?:0[0-9a-f]|1[0-9a-f]|7f|5c)/i',$url) !== 1 && filter_var($url,FILTER_VALIDATE_URL) !== false);
        $parts=parse_url($url);
        self::check(is_array($parts) && ($parts['scheme'] ?? null) === 'https'
            && strtolower($parts['host'] ?? '') === $expectedHost && !isset($parts['user']) && !isset($parts['pass'])
            && !isset($parts['port']) && !isset($parts['fragment']) && strlen($parts['path'] ?? '')>1);
        return ['invoice_id'=>$invoice,'payment_id'=>$pay,'redirect_url'=>$url];
    }

    public function readInquiry(array $order,string $invoiceId,string $paymentId,int $httpStatus,array $response): array
    {
        $this->checkOrder($order);
        self::check($httpStatus === 200 && self::id($invoiceId) && self::id($paymentId));
        return self::checkedInquiry($this->scope,$order,$invoiceId,$paymentId,$response);
    }

    /** @internal Shared protocol encoder. No customer contact details or floats. */
    public static function paymentJson(array $order,string $callback): string
    {
        $cc=$order['country'] ?? null;
        self::check(is_string($cc) && isset(self::MARKETS[$cc]));
        [$currency,,$scale]=self::MARKETS[$cc];
        $amount=$order['amount'] ?? null;
        self::check(is_string($amount) && self::providerAmount($amount,$scale) === $amount && trim($amount,'0.') !== ''
            && ($order['currency'] ?? null) === $currency && is_string($order['merchant_reference'] ?? null));
        return '{"Order":{"Amount":'.$amount.',"Currency":'.json_encode($currency,JSON_THROW_ON_ERROR)
            .',"ExternalIdentifier":'.json_encode($order['merchant_reference'],JSON_THROW_ON_ERROR)
            .'},"OperationType":"PAY","NotificationOption":"LINK","IntegrationUrls":{"Redirection":'
            .json_encode($callback,JSON_THROW_ON_ERROR).'}}';
    }

    /** @internal Shared by the private simulator and the unbound wire decoder. */
    public static function checkedInquiry(array $scope,array $order,string $invoiceId,string $paymentId,array $response): array
    {
        $scale=self::MARKETS[$scope['country']][2];
        $data = self::data($response);
        $invoice = $data['Invoice'] ?? null;
        $tx = $data['Transaction'] ?? null;
        $amount = $data['Amount'] ?? null;
        self::check(is_array($invoice) && is_array($tx) && is_array($amount)
            && ($invoice['Id'] ?? null) === $invoiceId && ($tx['PaymentId'] ?? null) === $paymentId
            && ($invoice['ExternalIdentifier'] ?? null) === $order['merchant_reference']
            && ($amount['BaseCurrency'] ?? null) === $scope['currency'] && ($amount['PayCurrency'] ?? null) === $scope['currency']
            && self::providerAmount($amount['ValueInBaseCurrency'] ?? null,$scale) === $order['amount']
            && self::providerAmount($amount['ValueInPayCurrency'] ?? null,$scale) === $order['amount']);
        $invoiceStatus = $invoice['Status'] ?? null;
        $txStatus = $tx['Status'] ?? null;
        // One invoice may have multiple transactions. A failed transaction is not proof that the invoice can never be paid.
        $observation = match (true) {
            $invoiceStatus === 'PAID' && $txStatus === 'SUCCESS' => 'paid',
            $invoiceStatus === 'PENDING' && $txStatus === 'FAILED' => 'failed',
            $invoiceStatus === 'PENDING' && $txStatus === 'CANCELED' => 'canceled',
            $invoiceStatus === 'PENDING' && in_array($txStatus, ['INPROGRESS','AUTHORIZE'],true) => 'pending',
            default => throw new DomainException('Unrecognized or inconsistent payment status.'),
        };
        return $scope + ['status'=>$observation === 'paid' ? 'paid' : 'pending', 'observation'=>$observation,
            'transaction_status'=>$txStatus, 'invoice_id'=>$invoiceId, 'payment_id'=>$paymentId,
            'merchant_reference'=>$order['merchant_reference'], 'amount'=>$order['amount']];
    }

    private function checkOrder(array $order): void
    {
        foreach ($this->scope as $k=>$v) { self::check(($order[$k] ?? null)===$v); }
        $id=$order['attempt_id'] ?? null;
        $ref=$order['merchant_reference'] ?? null;
        $amount=$order['amount'] ?? null;
        self::check(is_string($id) && preg_match('/^[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}$/D',$id) === 1
            && is_string($ref) && preg_match('/^[A-Za-z0-9][A-Za-z0-9_.:-]{0,99}$/D',$ref) === 1
            && is_string($amount) && self::providerAmount($amount,$this->scale) === $amount && trim($amount,'0.') !== '');
    }

    private function request(string $method,string $path,?string $body): array
    {
        return ['method'=>$method,'url'=>'https://'.$this->apiHost.$path,
            'headers'=>['Authorization'=>'Bearer '.$this->key,'Accept'=>'application/json','Content-Type'=>'application/json'],
            'options'=>['allow_redirects'=>false,'verify'=>true,'connect_timeout'=>3,'timeout'=>8], 'body'=>$body];
    }

    private static function data(array $response): array
    {
        self::check(($response['IsSuccess'] ?? null) === true && is_array($response['Data'] ?? null));
        return $response['Data'];
    }

    private static function id(mixed $id): bool
    {
        return is_string($id) && preg_match('/^[0-9]{1,64}$/D',$id) === 1 && trim($id,'0') !== '';
    }

    private static function providerAmount(mixed $value, int $scale): ?string
    {
        if (! is_string($value) || preg_match('/^(0|[1-9][0-9]{0,9})(?:\.([0-9]{1,'.$scale.'}))?$/D',$value,$parts) !== 1) {
            return null;
        }
        return $parts[1].'.'.str_pad($parts[2] ?? '',$scale,'0');
    }

    public function __debugInfo(): array { return $this->scope; }

    public function __serialize(): array { throw new \LogicException('Do not persist merchant profiles.'); }

    private static function check(bool $ok): void
    {
        if (!$ok) { throw new DomainException('Invalid payment protocol data.'); }
    }
}
