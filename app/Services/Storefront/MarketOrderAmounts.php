<?php

namespace App\Services\Storefront;

use Brick\Math\BigDecimal;
use Brick\Math\BigInteger;
use DomainException;

/**
 * Receives only a trusted server MarketCartQuote. The writer must obtain a fresh quote while
 * inventory, prices and shipping inputs are locked, compare it to the server-held accepted review,
 * then persist/decrement in the SAME transaction. This class never reads request data or writes.
 */
final class MarketOrderAmounts
{
    private const MARKETS = ['AE' => ['AED', 2], 'QA' => ['QAR', 2], 'OM' => ['OMR', 3]];

    public function calculate(array $quote, string $country, string $currency, string $paymentMethod = 'cod'): array
    {
        [$expected, $scale] = self::MARKETS[$country] ?? [null, null];
        $this->require($expected !== null && $currency === $expected
            && ($quote['code'] ?? null) === $country && ($quote['currency'] ?? null) === $currency
            && ($quote['available'] ?? false) === true && ($quote['lines_available'] ?? false) === true
            && ($paymentMethod === 'cod' || ($paymentMethod === 'myfatoorah' && MarketPayments::enabled())));

        $lines = [];
        $count = 0;
        $subtotal = $regular = $discount = BigInteger::zero();
        $items = $quote['items'] ?? null;
        $this->require(is_iterable($items));
        foreach ($items as $key => $item) {
            $this->require(is_array($item) && ($item['available'] ?? false) === true);
            $id = $item['product_id'] ?? null;
            $variant = $item['variant_id'] ?? null;
            $qty = $item['quantity'] ?? null;
            $source = $item['price_source'] ?? null;
            $this->require(is_int($id) && $id > 0 && array_key_exists('variant_id', $item)
                && ($variant === null || (is_int($variant) && $variant > 0))
                && $key === $id.':'.($variant ?? 'base') && ! isset($lines[$key])
                && is_int($qty) && $qty > 0 && $qty <= 4294967295
                && in_array($source, $country === 'AE' ? ['base'] : ['local', 'converted'], true));
            $count += $qty;
            $list = $this->minor($item['regular_price'] ?? null, $scale);
            $this->require(array_key_exists('promo_price', $item));
            $promo = $item['promo_price'] === null ? null : $this->minor($item['promo_price'], $scale);
            $this->require($promo === null || $promo->isLessThan($list));
            $unit = $promo ?? $list; // An explicit zero promotional price is valid.
            $unitDiscount = $list->minus($unit);
            $lineRegular = $list->multipliedBy($qty);
            $lineTotal = $unit->multipliedBy($qty);
            $lineDiscount = $unitDiscount->multipliedBy($qty);
            $this->require($unit->isEqualTo($this->minor($item['price'] ?? null, $scale))
                && $lineTotal->isEqualTo($this->minor($item['total'] ?? null, $scale)));
            $lines[$key] = ['product_id' => $id, 'variant_id' => $variant, 'quantity' => $qty, 'currency' => $currency,
                'stock_target' => $variant === null ? 'product' : 'variant', 'stock_target_id' => $variant ?? $id,
                'regular_price' => $this->amount($list, $scale), 'promo_price' => $promo === null ? null : $this->amount($promo, $scale),
                'unit_price' => $this->amount($unit, $scale), 'unit_discount' => $this->amount($unitDiscount, $scale),
                'line_discount' => $this->amount($lineDiscount, $scale), 'line_total' => $this->amount($lineTotal, $scale),
                'regular_line_total' => $this->amount($lineRegular, $scale), 'price_source' => $source,
                'minor_units' => ['regular_price' => $list->toInt(), 'promo_price' => $promo?->toInt(),
                    'unit_price' => $unit->toInt(), 'unit_discount' => $unitDiscount->toInt(),
                    'line_discount' => $lineDiscount->toInt(), 'line_total' => $lineTotal->toInt()]];
            if ($source === 'converted') {
                $rate = $item['exchange_rate'] ?? null;
                $this->require(($item['base_currency'] ?? null) === 'AED' && is_string($rate)
                    && preg_match('/^(?:0|[1-9][0-9]{0,7})\.[0-9]{8}$/D', $rate) === 1
                    && $rate !== '0.00000000');
                $lines[$key]['base_currency'] = 'AED';
                $lines[$key]['exchange_rate'] = $rate;
            }
            $regular = $regular->plus($lineRegular);
            $discount = $discount->plus($lineDiscount);
            $subtotal = $subtotal->plus($lineTotal);
        }
        $this->require($lines !== [] && ($quote['count'] ?? null) === $count
            && $subtotal->isEqualTo($this->minor($quote['subtotal'] ?? null, $scale))
            && $regular->minus($discount)->isEqualTo($subtotal));
        // No creation-order dependency, and no model, contact details or diagnostic data in this snapshot.
        ksort($lines, SORT_STRING);

        $shipping = $quote['shipping'] ?? null;
        $this->require(is_array($shipping));
        $fee = $this->minor($shipping['fee'] ?? null, $scale);
        $reason = $shipping['reason'] ?? null;
        $this->require(in_array($reason, ['standard', 'city', 'threshold', 'always'], true)
            && ($shipping['free'] ?? null) === $fee->isZero()
            && ($shipping['is_free'] ?? null) === $fee->isZero()
            && ($shipping['city_free'] ?? null) === ($reason === 'city')
            && ($reason === 'standard') === ! $fee->isZero());
        $threshold = ($shipping['threshold'] ?? null) === null ? null : $this->minor($shipping['threshold'], $scale);
        $remaining = ($shipping['remaining'] ?? null) === null ? null : $this->minor($shipping['remaining'], $scale);
        $reached = $threshold !== null && $subtotal->isGreaterThanOrEqualTo($threshold);
        $this->require(($threshold === null) === ($remaining === null) && ($threshold === null || ! $threshold->isZero())
            && ($reason !== 'threshold' || $reached) && (! $reached || in_array($reason, ['city', 'threshold'], true)));
        if ($remaining !== null) {
            $this->require($remaining->isEqualTo($fee->isZero() ? BigInteger::zero() : $threshold->minus($subtotal)));
        }
        $paymentFee = BigInteger::zero(); // Existing COD/MyFatoorah policy has no customer surcharge; never invent bank/BNPL fees.
        $total = $subtotal->plus($fee)->plus($paymentFee);
        $this->require($total->isEqualTo($this->minor($quote['total'] ?? null, $scale)));

        return ['version' => 1, 'country' => $country, 'currency' => $currency, 'currency_scale' => $scale,
            'payment_method' => $paymentMethod, 'regular_subtotal' => $this->amount($regular, $scale),
            'discount_total' => $this->amount($discount, $scale), 'subtotal' => $this->amount($subtotal, $scale),
            'shipping_total' => $this->amount($fee, $scale), 'payment_fee_amount' => $this->amount($paymentFee, $scale),
            'total' => $this->amount($total, $scale), 'shipping_reason' => $reason,
            'free_shipping_threshold' => $threshold === null ? null : $this->amount($threshold, $scale),
            'minor_units' => ['regular_subtotal' => $regular->toInt(), 'discount_total' => $discount->toInt(),
                'subtotal' => $subtotal->toInt(), 'shipping_total' => $fee->toInt(), 'payment_fee_amount' => 0,
                'total' => $total->toInt()], 'lines' => $lines];
    }

    /** This value is compared to the SERVER-HELD accepted review; not an authorization token. */
    public function fingerprint(array $amounts): string
    {
        return hash('sha256', json_encode($amounts, JSON_THROW_ON_ERROR));
    }

    private function minor(mixed $value, int $scale): BigInteger
    {
        // MarketCartQuote emits canonical fixed decimal strings. Reject floats, exponents, sign, excess precision and SQL overflow.
        $this->require(is_string($value) && preg_match('/^(?:0|[1-9][0-9]{0,9})\.[0-9]{'.$scale.'}$/D', $value) === 1);
        return BigDecimal::of($value)->getUnscaledValue();
    }

    private function amount(BigInteger $minor, int $scale): string
    {
        $this->require(! $minor->isNegative() && strlen((string) $minor) <= 10 + $scale);
        return (string) BigDecimal::ofUnscaledValue($minor, $scale);
    }

    private function require(bool $valid): void
    {
        if (! $valid) {
            throw new DomainException('The selected market order amounts are no longer available.');
        }
    }
}
