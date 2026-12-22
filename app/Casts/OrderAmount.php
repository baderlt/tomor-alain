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
        $scale = ($attributes['currency'] ?? null) === 'OMR'
            || $amount->strippedOfTrailingZeros()->getScale() >= 3 ? 3 : 2;

        return (string) $amount->toScale($scale, RoundingMode::HalfUp);
    }

    public function set(Model $model, string $key, mixed $value, array $attributes): mixed
    {
        return $value;
    }
}
