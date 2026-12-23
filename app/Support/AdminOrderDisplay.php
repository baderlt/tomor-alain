<?php

namespace App\Support;

use App\Models\Country;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;

final class AdminOrderDisplay
{
    public static function amount(string|int|float $amount, ?string $currency): string
    {
        $scale = self::scale($currency, $amount);
        $decimal = BigDecimal::of((string) $amount)->toScale($scale, RoundingMode::HalfUp);
        [$whole, $fraction] = explode('.', (string) $decimal);

        return preg_replace('/\B(?=(\d{3})+(?!\d))/', ',', $whole).'.'.$fraction;
    }

    /** Country-configured money uses its own scale; unknown historic codes keep recorded thousandths. */
    public static function scale(?string $currency, string|float|int $amount): int
    {
        return match ($currency) {
            'OMR' => 3,
            'AED', 'QAR', 'MAD' => 2,
            default => max(2, min(3, BigDecimal::of((string) $amount)->strippedOfTrailingZeros()->getScale())),
        };
    }

    public static function country(?string $code): string
    {
        if ($code === null) {
            return __('admin.country_unrecorded');
        }

        return isset(Country::PAYMENT_REGIONS[$code]) ? __('admin.countries.'.$code) : $code;
    }
}
