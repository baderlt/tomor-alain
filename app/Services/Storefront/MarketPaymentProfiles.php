<?php

namespace App\Services\Storefront;

use App\Models\Country;
use App\Models\Order;
use App\Models\MarketPaymentAttempt;
use App\Services\Payments\MarketMyFatoorahProvider;
use DomainException;
use Illuminate\Contracts\Encryption\DecryptException;

final class MarketPaymentProfiles
{
    /** No legacy/global fallback: independent country, settlement currency, region, and synthetic merchant key. */
    public static function profile(Country $c, bool $new=true): array
    {
        if (!MarketPayments::enabled() || !isset(Country::PAYMENT_REGIONS[$c->code]) ||
            (['AE'=>'AED','QA'=>'QAR','OM'=>'OMR'][$c->code] ?? null)!==$c->currency || ($new && !$c->is_active)) {
            throw new DomainException('Market payments unavailable.');
        }
        try { $s=$c->checkout_settings; } catch (DecryptException) { throw new DomainException('Market payments unavailable.'); }
        if (!is_array($s) || ($s['myfatoorah_environment']??null)!=='test' ||
            ($new && ($s['myfatoorah_enabled']??false)!==true)) { throw new DomainException('Market payments unavailable.'); }
        if (\App\Services\Payments\HostedMarketMerchant::enabled()) {
            return \App\Services\Payments\HostedMarketMerchant::profile($c->code);
        }
        $api=$s['credentials']['test_api_key']??null;
        $secret=$s['credentials']['test_webhook_secret']??null;
        foreach ([$api,$secret] as $v) {
            if (!is_string($v) || preg_match('/^stage-fixture-[A-Za-z0-9_.:-]{1,128}$/D',$v)!==1) {
                throw new DomainException('Synthetic merchant configuration required.');
            }
        }
        if ($api === $secret) { throw new DomainException('Separate synthetic keys required.'); }
        $region=Country::PAYMENT_REGIONS[$c->code];
        return ['country'=>$c->code,'currency'=>$c->currency,'region'=>$region,'environment'=>'test','api_key'=>$api,
            'webhook_secret'=>$secret,'account_fingerprint'=>MarketMyFatoorahProvider::fingerprint($c->code,$c->currency,$region,'test',$api)];
    }

    public static function forOrder(Order $o,bool $new=false): array
    {
        $s=$o->market_order_snapshot;
        if (!is_array($s) || ($s['phase']??null)!==9 || ($s['scope']??null)!=='staging_payment'
            || ($s['gateway']['method']??null)!=='myfatoorah' || $o->payment_method!=='myfatoorah') {
            throw new DomainException('Staged payment unavailable.');
        }
        $country=Country::whereKey($o->delivery_country_code);
        $c=($new ? $country->sharedLock() : $country)->first(['code','currency','is_active','checkout_settings']);
        if (!$c) { throw new DomainException('Market unavailable.'); }
        $p=self::profile($c,$new);
        foreach (['region','environment','account_fingerprint'] as $k) {
            if (($s['gateway'][$k]??null)!==$p[$k]) { throw new DomainException('Merchant configuration changed.'); }
        }
        if ($p['currency']!==$o->currency) { throw new DomainException('Currency unavailable.'); }
        return $p;
    }

    public static function economic(Order $o,MarketPaymentAttempt $a): array
    {
        return ['attempt_id'=>(string)$a->public_id,'merchant_reference'=>(string)$o->number,'amount'=>(string)$o->total,
            'currency'=>$o->currency,'country'=>$o->delivery_country_code,'region'=>$a->region,
            'environment'=>$a->mode,'account_fingerprint'=>$a->account_id];
    }
}
