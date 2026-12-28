<?php

namespace App\Services\Storefront;

use App\Models\Country;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Setting;
use App\Services\CountryPriceResolver;
use Brick\Math\BigDecimal;
use Brick\Math\Exception\MathException;
use Brick\Math\RoundingMode;
use Illuminate\Support\Str;

/**
 * Non-mutating cart estimate. The session supplies identity and quantity only;
 * money, variant ownership, active state, stock and shipping are server data.
 * This estimate is not an order or a reservation of stock.
 */
final class MarketCartQuote
{
    private const MONEY = ['AE' => ['AED', 2], 'QA' => ['QAR', 2], 'OM' => ['OMR', 3]];

    public function __construct(private readonly CountryPriceResolver $prices) {}

    public function quote(array $raw, Country $country, ?string $city = null, ?string $cityCountryCode = null, ?array $lockedSettings = null): array
    {
        [$currency, $scale] = self::MONEY[$country->code ?? ''] ?? [null, 2];
        $validMarket = $currency !== null && $currency === $country->currency && $country->is_active
            && ($lockedSettings === null ? Setting::currencyCode() : Setting::currencyCodeFrom($lockedSettings)) === 'AED';
        $ids = $variantIds = $lines = [];
        foreach ($raw as $key => $input) {
            $line = is_array($input) ? $input : [];
            $id = $this->positiveInt($line['product_id'] ?? null);
            $variantId = $this->positiveInt($line['variant_id'] ?? null);
            $quantity = $this->positiveInt($line['quantity'] ?? null, 4294967295);
            $valid = $id !== null && $quantity !== null
                && array_key_exists('variant_id', $line)
                && ($line['variant_id'] === null || $variantId !== null)
                && $key === $id.':'.($variantId ?? 'base');
            if ($valid) {
                $ids[$id] = $id;
                if ($variantId !== null) {
                    $variantIds[$variantId] = $variantId;
                }
            }
            $lines[$key] = ['key' => $key, 'product_id' => $id, 'variant_id' => $variantId, 'quantity' => $quantity,
                'product' => null, 'variant' => null, 'regular_price' => null, 'promo_price' => null, 'price_source' => null,
                'price' => null, 'total' => null, 'available' => false, 'reason' => $valid ? null : 'malformed'];
        }

        // One read per model type and (where applicable) one selected-market pivot read per type.
        $products = $ids ? Product::active()->availableIn($country->code)->whereIntegerInRaw('id', $ids)->with('primaryImage')
            ->get(['id', 'name_ar', 'name_fr', 'name_en', 'slug', 'sku', 'price', 'promo_price', 'is_active',
                'has_variants', 'stock'])->keyBy('id') : collect();
        $variants = $variantIds && $products->isNotEmpty() ? ProductVariant::query()
            ->whereIntegerInRaw('id', $variantIds)->whereIntegerInRaw('product_id', $products->keys()->all())
            ->where('is_active', true)->get(['id', 'product_id', 'name_ar', 'name_fr', 'name_en', 'sku', 'image',
                'option_values', 'stock', 'price', 'promo_price', 'is_active'])->keyBy('id') : collect();
        $owners = $products->reject(fn (Product $p) => $p->has_variants)->values()->toBase()->concat($variants);
        $offers = $validMarket ? $this->prices->resolveMany($owners, $country) : [];
        $zero = BigDecimal::zero()->toScale($scale);
        $subtotal = $zero;
        $linesValid = (bool) $validMarket;
        $count = 0;
        foreach ($lines as $key => $item) {
            $quantity = $item['quantity'];
            $count += $quantity ?? 0;
            $reason = $item['reason'];
            if ($reason === null) {
                $product = $products->get($item['product_id']);
                $variant = $variants->get($item['variant_id']);
                if (! $product?->has_variants || (int) $variant?->product_id !== $item['product_id']) {
                    $variant = null; // Do not show another owner's variant, even when it's already in this basket.
                }
                $lines[$key]['product'] = $product;
                $lines[$key]['variant'] = $variant;
                $offer = $variant ? ($offers['variants'][$variant->id] ?? null)
                    : ($offers['products'][$item['product_id']] ?? null);
                $reason = match (true) {
                    ! $validMarket => 'market_unavailable',
                    ! $product => 'product_unavailable',
                    $product->has_variants && ! $variant, ! $product->has_variants && $item['variant_id'] !== null => 'variant_unavailable',
                    $quantity > ($variant?->stock ?? $product->stock) => 'insufficient_stock',
                    ! ($offer['available'] ?? false) || $offer['currency'] !== $currency => 'price_unavailable',
                    default => null,
                };
                if ($reason === null) {
                    $unit = $offer['promo_price'] ?? $offer['price'];
                    $lineTotal = BigDecimal::of($unit)->multipliedBy($quantity);
                    $lines[$key]['regular_price'] = $offer['price'];
                    $lines[$key]['price_source'] = $offer['source'];
                    if ($offer['source'] === 'converted') {
                        // The resolver validated this very country's raw rate exactly before conversion.
                        $lines[$key]['base_currency'] = 'AED';
                        $lines[$key]['exchange_rate'] = $country->exchange_rate; // decimal:8, destination units per AED.
                    }
                    $lines[$key]['promo_price'] = $offer['promo_price'];
                    $lines[$key]['price'] = $unit;
                    $lines[$key]['total'] = (string) $lineTotal;
                    $subtotal = $subtotal->plus($lineTotal);
                }
            }
            $lines[$key]['reason'] = $reason;
            $lines[$key]['available'] = $reason === null;
            $linesValid = $linesValid && $reason === null;
        }

        $shipping = $this->shipping($country, $linesValid ? $subtotal : null, $scale, $raw === [],
            $cityCountryCode === $country->code ? $city : null, $lockedSettings);
        $total = $shipping['fee'] === null ? null : (string) $subtotal->plus($shipping['fee']);

        return ['code' => $country->code, 'currency' => $currency, 'items' => collect($lines), 'count' => $count,
            'lines_available' => $linesValid, 'available' => $count > 0 && $linesValid && $total !== null,
            'subtotal' => $linesValid ? (string) $subtotal : null, 'shipping' => $shipping, 'total' => $total];
    }

    private function shipping(Country $country, ?BigDecimal $subtotal, int $scale, bool $empty, ?string $city, ?array $lockedSettings): array
    {
        $unknown = ['fee' => null, 'free' => false, 'is_free' => false, 'reason' => 'unavailable',
            'threshold' => null, 'remaining' => null, 'city_free' => false];
        if ($subtotal === null) {
            return $unknown;
        }
        $zero = BigDecimal::zero()->toScale($scale);

        $attrs = $country->getAttributes();
        // Admin uses the legacy UAE settings until the first country settings save. Never load/decrypt credentials.
        $legacy = $country->code === 'AE' && (array_key_exists('has_country_settings', $attrs)
            ? (int) $attrs['has_country_settings'] === 0
            : array_key_exists('checkout_settings', $attrs) && $attrs['checkout_settings'] === null);
        if ($legacy && $lockedSettings !== null) {
            $feeInput = $lockedSettings['shipping_fee'] ?? '0';
            $thresholdInput = $lockedSettings['free_shipping_threshold'] ?? null;
            $list = preg_split('/[\r\n,;\x{060C}]+/u', (string)($lockedSettings['free_shipping_cities'] ?? '')) ?: [];
        } elseif ($legacy) {
            $feeInput = Setting::valueOf('shipping_fee', '0'); // The existing AED shop explicitly defaults to free.
            $thresholdInput = Setting::valueOf('free_shipping_threshold');
            $list = preg_split('/[\r\n,;\x{060C}]+/u', (string) Setting::valueOf('free_shipping_cities', '')) ?: [];
        } else {
            $feeInput = $attrs['shipping_fee'] ?? null;
            $thresholdInput = $attrs['free_shipping_threshold'] ?? null;
            $list = $country->free_shipping_cities ?? [];
        }
        $fee = $this->shippingAmount($feeInput, $scale);
        $threshold = $this->shippingAmount($thresholdInput, $scale);
        if ($fee === null || ($thresholdInput !== null && $thresholdInput !== '' && $threshold === null)) {
            return $unknown;
        }
        if ($threshold?->isZero()) {
            $threshold = null; // Zero disables the threshold; it does not make every delivery free.
        }
        $list = is_array($list) ? array_values(array_filter($list, 'is_string')) : [];
        $policy = ['standard_fee' => (string) $fee, 'free_cities' => $list];
        $list = $this->cityNames($country->code, $list);
        $policy['city_names'] = $list;
        if ($empty) {
            return $policy + array_replace($unknown, ['fee' => (string) $zero, 'reason' => 'empty', 'threshold' => $threshold === null ? null : (string) $threshold]);
        }
        $needle = $this->cityKey($city);
        $cityFree = false;
        foreach ($needle !== null ? $list : [] as $candidate) {
            if (is_string($candidate) && $this->cityKey($candidate) === $needle) {
                $cityFree = true;
                break;
            }
        }
        $reached = $threshold !== null && $subtotal->isGreaterThanOrEqualTo($threshold);
        $free = $cityFree || $reached || $fee->isZero();
        return $policy + ['fee' => (string) ($free ? $zero : $fee), 'free' => $free, 'is_free' => $free, 'city_free' => $cityFree,
            'reason' => $cityFree ? 'city' : ($reached ? 'threshold' : ($fee->isZero() ? 'always' : 'standard')),
            'threshold' => $threshold === null ? null : (string) $threshold,
            'remaining' => $threshold === null ? null : (string) ($free ? $zero : $threshold->minus($subtotal))];
    }

    private function positiveInt(mixed $n, int $max = PHP_INT_MAX): ?int
    {
        if (! is_int($n) && (! is_string($n) || strlen($n) > 19 || ! preg_match('/^[1-9]\d*$/D', $n))) {
            return null;
        }
        $i = filter_var($n, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => $max]]);
        return $i === false ? null : $i;
    }

    private function shippingAmount(mixed $input, int $scale): ?BigDecimal
    {
        if (is_float($input) && is_finite($input)) {
            $input = json_encode($input, JSON_PRESERVE_ZERO_FRACTION); // SQLite NUMERIC affinity; no float arithmetic.
        }
        if ((! is_int($input) && ! is_string($input)) || ! preg_match('/^\d{1,10}(?:\.\d{1,8})?$/D', (string) $input)) {
            return null;
        }
        try {
            return BigDecimal::of($input)->toScale($scale, RoundingMode::Unnecessary);
        } catch (MathException) {
            return null;
        }
    }

    /** The UAE selector submits Arabic keys. Other markets allow localized city names or free text. */
    private function cityNames(string $code, array $cities): array
    {
        $names = array_values(array_filter($cities, 'is_string'));
        if (! $names) {
            return [];
        }
        $keys = array_flip(array_filter(array_map($this->cityKey(...), $names)));
        $translations = [];
        foreach (['ar', 'en', 'fr'] as $locale) {
            $translations[] = trans('store-delivery.cities', [], $locale);
        }
        foreach (DeliveryDetails::countries()[$code]['regions'] ?? [] as $city) {
            $aliases = array_column($translations, $city);
            if (array_intersect_key($keys, array_flip(array_map($this->cityKey(...), $aliases)))) {
                array_push($names, ...$aliases);
            }
        }

        return array_values(array_unique($names));
    }

    private function cityKey(?string $s): ?string
    {
        if ($s === null || ! preg_match('/[\p{L}\p{N}]/u', $s)) {
            return null;
        }
        // Keep Arabic/other scripts distinct rather than comparing empty transliterations.
        return Str::lower(Str::squish($s));
    }
}
