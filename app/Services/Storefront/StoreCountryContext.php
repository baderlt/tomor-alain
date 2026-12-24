<?php

namespace App\Services\Storefront;

use App\Models\Country;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Cookie;

final class StoreCountryContext
{
    public const SESSION_KEY = 'storefront.country_choice';

    public static function preferenceCookie(Request $request, string $code): Cookie
    {
        return cookie('store_market', $code, 60 * 24 * 365, '/', null, $request->isSecure(), true, false, 'lax');
    }

    public function __construct(
        private readonly TrustedCountryHint $ip,
        private readonly LocalGeoIpCountryHint $local,
    ) {}

    /** @return array{code:?string, source:string} */
    public function resolve(Request $request): array
    {
        $active = Country::query()->active()->whereIn('code', array_keys(Country::PAYMENT_REGIONS))
            ->pluck('code')->all();

        return $this->fromActive($request, $active);
    }

    /** @param list<string> $active @return array{code:?string, source:string} */
    public function fromActive(Request $request, array $active): array
    {
        $selected = $this->normalize($request->session()->get(self::SESSION_KEY));
        if ($selected !== null && in_array($selected, $active, true)) {
            return ['code' => $selected, 'source' => 'saved'];
        }
        if (MarketCheckout::enabled()) {
            $manual = $this->normalize($request->cookie('store_market'));
            if ($manual !== null && in_array($manual, $active, true)) {
                return ['code' => $manual, 'source' => 'cookie'];
            }
        }
        $network = $this->normalize($this->ip->fromRequest($request));
        if ($network !== null && in_array($network, $active, true)) {
            return ['code' => $network, 'source' => 'ip'];
        }
        // Neither detected country is a saved preference. Do not open an MMDB
        // for a visitor whose explicit choice or verified edge already resolved.
        $local = $this->normalize($this->local->detect($request));
        if ($local !== null && in_array($local, $active, true)) {
            return ['code' => $local, 'source' => 'geoip'];
        }
        $url = $this->normalize($request->query->all()['country'] ?? null);
        if (! MarketCheckout::enabled() && $url !== null && in_array($url, $active, true)) {
            return ['code' => $url, 'source' => 'url'];
        }
        if (in_array(Country::DEFAULT_CODE, $active, true)) {
            return ['code' => Country::DEFAULT_CODE, 'source' => 'default'];
        }

        // AE normally cannot be disabled. In a damaged/misconfigured catalog, never
        // silently select an inactive market or a different country with no signal.
        return ['code' => null, 'source' => 'unavailable'];
    }

    public function selectable(mixed $value): ?string
    {
        $code = $this->normalize($value);

        return $code !== null && Country::query()->active()->whereKey($code)->exists() ? $code : null;
    }

    private function normalize(mixed $value): ?string
    {
        if (! is_string($value) || strlen($value) !== 2) {
            return null;
        }
        $code = strtoupper($value);

        return array_key_exists($code, Country::PAYMENT_REGIONS) ? $code : null;
    }
}
