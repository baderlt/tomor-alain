<?php

namespace App\Services;

use App\Models\Setting;
use Illuminate\Support\Str;

class ShippingService
{
    private ?array $resolvedFreeCities = null;

    public function quote(float $subtotal, ?string $city = null): array
    {
        $standardFee = max(0, (float) Setting::valueOf('shipping_fee', 0));
        $threshold = max(0, (float) Setting::valueOf('free_shipping_threshold', 0));
        $cityIsFree = $city !== null
            && $city !== ''
            && in_array($this->normalizeCity($city), $this->normalizedFreeCities(), true);
        $thresholdReached = $threshold > 0 && $subtotal >= $threshold;
        $isFree = $cityIsFree || $thresholdReached || $standardFee <= 0;

        return [
            'fee' => $isFree ? 0.0 : $standardFee,
            'is_free' => $isFree,
            'reason' => $cityIsFree ? 'city' : ($thresholdReached ? 'threshold' : ($standardFee <= 0 ? 'always' : 'standard')),
            'threshold' => $threshold,
            'remaining' => $threshold > 0 ? max(0, $threshold - $subtotal) : 0.0,
            'free_cities' => $this->freeCities(),
        ];
    }

    public function freeCities(): array
    {
        if ($this->resolvedFreeCities !== null) {
            return $this->resolvedFreeCities;
        }

        $value = (string) Setting::valueOf('free_shipping_cities', '');

        return $this->resolvedFreeCities = collect(preg_split('/[\r\n,;]+/u', $value) ?: [])
            ->map(fn (string $city) => trim($city))
            ->filter()
            ->unique(fn (string $city) => $this->normalizeCity($city))
            ->values()
            ->all();
    }

    private function normalizedFreeCities(): array
    {
        return array_map(fn (string $city) => $this->normalizeCity($city), $this->freeCities());
    }

    private function normalizeCity(string $city): string
    {
        return (string) Str::of(Str::ascii($city))
            ->lower()
            ->replaceMatches('/[^a-z0-9]+/', ' ')
            ->squish();
    }
}
