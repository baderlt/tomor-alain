<?php

namespace App\Services;

use App\Models\Country;
use App\Models\Product;
use App\Models\ProductVariant;
use Brick\Math\BigDecimal;
use Brick\Math\Exception\MathException;
use Brick\Math\RoundingMode;

/**
 * Resolves money only, independently of stock, publication, or the rollout flag.
 * Callers can quote draft countries in admin; selling still requires their own eligibility checks.
 */
final class CountryPriceResolver
{
    private const MARKET = ['AE' => ['AED', 2], 'QA' => ['QAR', 2], 'OM' => ['OMR', 3]];

    /** @return array{available: bool, currency: ?string, price: ?string, promo_price: ?string, source: string} */
    public function resolve(Product|ProductVariant $item, Country $country): array
    {
        $local = null;
        if ($country->code !== Country::DEFAULT_CODE && isset(self::MARKET[$country->code])
            && self::MARKET[$country->code][0] === $country->currency) {
            $row = $item->relationLoaded('countryPrices')
                ? $item->getRelation('countryPrices')->firstWhere('code', $country->code) : null;
            if ($row === null && $item->exists) {
                // A partial eager load cannot establish the absence of a real country override.
                $row = $item->countryPrices()->wherePivot('country_code', $country->code)->first();
            }
            $local = $row === null ? null : ($row->getRelationValue('pivot')?->getAttributes() ?? []);
        }

        return $this->resolveKnown($item, $country, $local);
    }

    /** Proven hits AND misses for exactly these owners and this one market. Never hydrate country settings. */
    public function resolveMany(iterable $items, Country $country): array
    {
        $groups = ['products' => [], 'variants' => []];
        foreach ($items as $item) {
            $groups[$item instanceof ProductVariant ? 'variants' : 'products'][(int) $item->getKey()] = $item;
        }
        $result = ['products' => [], 'variants' => []];
        foreach ($groups as $type => $group) {
            if (! $group) {
                continue;
            }
            $local = array_fill_keys(array_keys($group), null);
            if ($country->code !== Country::DEFAULT_CODE && isset(self::MARKET[$country->code])
                && self::MARKET[$country->code][0] === $country->currency) {
                [$table, $owner] = $type === 'products'
                    ? ['product_country_prices', 'product_id'] : ['product_variant_country_prices', 'product_variant_id'];
                $rows = reset($group)->getConnection()->table($table)->where('country_code', $country->code)
                    ->whereIntegerInRaw($owner, array_keys($group))->get([$owner, 'price', 'promo_price']);
                foreach ($rows as $row) {
                    $local[(int) $row->{$owner}] = ['price' => $row->price, 'promo_price' => $row->promo_price];
                }
            }
            foreach ($group as $id => $item) {
                $result[$type][$id] = $this->resolveKnown($item, $country, $local[$id]);
            }
        }

        return $result;
    }

    private function resolveKnown(Product|ProductVariant $item, Country $country, ?array $local): array
    {
        [$currency, $scale] = self::MARKET[$country->code ?? ''] ?? [null, null];
        $missing = ['available' => false, 'currency' => $currency, 'price' => null, 'promo_price' => null, 'source' => 'unavailable'];
        if ($currency === null || $currency !== $country->currency) {
            return $missing;
        }

        $raw = $item->getAttributes();
        $source = 'base';
        $rate = null;
        if ($country->code !== Country::DEFAULT_CODE) {
            if ($local !== null) {
                $raw = $local;
                $source = 'local';
            } else {
                $rate = $this->storedAmount($country->getAttributes()['exchange_rate'] ?? null, 8, 8);
                if ($rate === null || $rate->isZero()) {
                    return $missing;
                }
                $source = 'converted';
            }
        }

        // Read raw stored numbers: a model cast must not silently round a malformed offer into a sale.
        $inputScale = $source === 'local' ? $scale : 2;
        $price = $this->storedAmount($raw['price'] ?? null, $inputScale);
        $promoValue = $raw['promo_price'] ?? null;
        $promo = $this->storedAmount($promoValue, $inputScale);
        if ($price === null || ($promoValue !== null && ($promo === null || ! $promo->isLessThan($price)))) {
            return $missing;
        }

        if ($rate !== null) {
            $price = $this->convert($price, $rate, $scale);
            $promo = $promo === null ? null : $this->convert($promo, $rate, $scale);
            if ($price === null || ($promoValue !== null && $promo === null)) {
                return $missing;
            }
            if ($promo !== null && $promo->isEqualTo($price)) {
                $promo = null; // No discount remains at the destination currency's precision.
            }
        }

        return ['available' => true, 'currency' => $currency, 'price' => (string) $price,
            'promo_price' => $promo === null ? null : (string) $promo, 'source' => $source];
    }

    private function storedAmount(mixed $value, int $scale, int $integerDigits = 10): ?BigDecimal
    {
        // SQLite may supply native numeric values; MySQL supplies exact decimal strings.
        if (is_float($value) && is_finite($value)) {
            $value = json_encode($value, JSON_PRESERVE_ZERO_FRACTION);
        }
        if (! is_string($value) && ! is_int($value)) {
            return null;
        }
        $value = (string) $value;
        if (strlen($value) > 40 || ! preg_match('/^\d+(?:\.\d+)?(?:[eE][+-]?\d{1,2})?$/D', $value)) {
            return null;
        }
        try {
            $amount = BigDecimal::of($value)->toScale($scale, RoundingMode::Unnecessary);
            return $amount->isLessThan('1'.str_repeat('0', $integerDigits)) ? $amount : null;
        } catch (MathException) {
            return null;
        }
    }

    private function convert(BigDecimal $amount, BigDecimal $rate, int $scale): ?BigDecimal
    {
        $converted = $amount->multipliedBy($rate)->toScale($scale, RoundingMode::HalfUp);
        // Never sell a positive item for free, nor return a price that cannot fit the catalog.
        return ($converted->isZero() && ! $amount->isZero()) || ! $converted->isLessThan('10000000000')
            ? null : $converted;
    }
}