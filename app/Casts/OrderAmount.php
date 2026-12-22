<?php

namespace App\Casts;

use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Database\Eloquent\Model;

class OrderAmount implements CastsAttributes
{
    public function get(Model $model, string $key, mixed $value, array $attributes): ?string
    {
        if ($value === null) {
            return null;
        }

        $amount = BigDecimal::of((string) $value);
        // Lines and partial selects can lack currency. Preserve significant thousandths
        // without querying the parent order or changing legacy two-decimal payloads.
        $currency = $attributes['currency'] ?? null;
        if ($currency === null && is_string($attributes['market_price_snapshot'] ?? null)) {
            // A new line carries currency in its own immutable snapshot. No parent
            // lookup for amounts such as 1.230 OMR; historical lines stay unchanged.
            $snapshot = json_decode($attributes['market_price_snapshot'], true, 64);
            $currency = is_array($snapshot) ? ($snapshot['currency'] ?? null) : null;
        }
        $scale = $currency === 'OMR'
            || $amount->strippedOfTrailingZeros()->getScale() >= 3 ? 3 : 2;

        return (string) $amount->toScale($scale, RoundingMode::HalfUp);
    }

    public function set(Model $model, string $key, mixed $value, array $attributes): mixed
    {
        return $value;
    }
}
