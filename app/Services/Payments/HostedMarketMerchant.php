<?php

namespace App\Services\Payments;

use App\Models\Country;
use App\Services\Storefront\MarketPayments;
use DomainException;

final class HostedMarketMerchant
{
    public static function enabled(): bool
    {
        return app()->environment(['staging','testing']) && config('market_hosted.enabled') === true
            && (app()->environment('testing') || config('market_hosted.private_ingress_confirmed')===true)
            && MarketPayments::enabled();
    }

    public static function origin(): string
    {
        $origin = config('market_hosted.origin');
        if (!is_string($origin) || !preg_match('~^https://[a-z0-9](?:[a-z0-9.-]*[a-z0-9])?$~D',$origin)
            || !filter_var(parse_url($origin, PHP_URL_HOST), FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)) {
            throw new DomainException('Invalid sandbox return origin.');
        }
        return $origin;
    }

    public static function profile(string $country): array
    {
        if (!self::enabled() || !isset(Country::PAYMENT_REGIONS[$country])) { throw new DomainException('Sandbox unavailable.'); }
        self::origin();
        $all = config('market_hosted.accounts', []);
        $account = $all[$country] ?? [];
        $key = $account['api_key'] ?? null;
        $secret = $account['webhook_secret'] ?? null;
        foreach ([$key,$secret] as $v) {
            if (!is_string($v) || strlen($v)<16 || strlen($v)>8192 || preg_match('/[\x00-\x20\x7f]/',$v)
                || str_starts_with($v,'stage-fixture-')) { throw new DomainException('Sandbox account unavailable.'); }
        }
        if ($secret === $key) { throw new DomainException('Sandbox credentials must be separate.'); }
        foreach (['AE','QA','OM'] as $cc) {
            if ($cc!==$country && array_intersect([$key,$secret],array_filter([$all[$cc]['api_key']??null,$all[$cc]['webhook_secret']??null]))) {
                throw new DomainException('Each market needs its own sandbox credentials.');
            }
        }
        return ['country'=>$country,'currency'=>['AE'=>'AED','QA'=>'QAR','OM'=>'OMR'][$country],
            'region'=>Country::PAYMENT_REGIONS[$country], 'environment'=>'test', 'transport'=>'hosted',
            'account_fingerprint'=>hash('sha256',"myfatoorah-hosted-sandbox-v1\0".$country."\0".$key),
            'api_key'=>$key,'webhook_secret'=>$secret];
    }
}
