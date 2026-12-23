<?php

namespace App\Services\Payments;

use DomainException;
use Illuminate\Support\Facades\Http;

final class HostedMarketTransport
{
    private const API = 'https://apitest.myfatoorah.com/v3/payments';

    private function http(#[\SensitiveParameter] array $profile): \Illuminate\Http\Client\PendingRequest
    {
        if (!HostedMarketMerchant::enabled()) {throw new DomainException('Sandbox disabled.');}
        if (app()->environment('testing')) {Http::preventStrayRequests();}
        return Http::acceptJson()->withToken($profile['api_key'])->connectTimeout(3)->timeout(8)
            ->withOptions(['allow_redirects'=>false,'verify'=>true]);
    }

    public function create(#[\SensitiveParameter] array $profile, array $order): array
    {
        $callback = HostedMarketMerchant::origin().'/payments/market/myfatoorah/return/'.$order['attempt_id'];
        $payload = MarketMyFatoorahV3Wire::paymentJson($order,$callback);
        $resp = $this->http($profile)->withBody($payload,'application/json')->post(self::API);
        return MarketMyFatoorahV3Wire::checkedCreated('demo.myfatoorah.com', $resp->status(), (array)$resp->json());
    }

    public function inquiry(#[\SensitiveParameter] array $profile, array $order, string $invoice, string $payment): array
    {
        if (!self::id($payment) || !self::id($invoice)) {throw new DomainException('Invalid gateway identifier.');}
        $resp = $this->http($profile)->get(self::API.'/'.$payment);
        if ($resp->status()!==200) {throw new DomainException('Inquiry unavailable.');}
        $scope = array_intersect_key($profile,array_flip(['country','currency','region','environment','account_fingerprint']));
        return MarketMyFatoorahV3Wire::checkedInquiry($scope,$order,$invoice,$payment,(array)$resp->json());
    }

    public static function id(mixed $value): bool
    {
        return is_string($value) && preg_match('/^[0-9]{1,64}$/D',$value)===1 && trim($value,'0')!=='';
    }
}
