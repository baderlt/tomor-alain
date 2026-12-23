@php
    $shippingQuote = $quote['shipping'] ?? [];
    $threshold = $shippingQuote['threshold'] ?? null;
    $remaining = $shippingQuote['remaining'] ?? null;
    $fee = $shippingQuote['fee'] ?? null;
    $unit = $quote['currency'] ?? null;
    $format = static fn ($v) => $v === null || ! $unit ? __('store-cart-market.unknown_total') : $v.' '.$unit;
@endphp
<div class="market-cart-totals" data-market-cart-totals>
    <div class="summary-row"><span>{{ __('store.subtotal') }}</span><strong data-quote-subtotal><bdi>{{ $format($quote['subtotal'] ?? null) }}</bdi></strong></div>
    <div class="summary-row"><span>{{ __('store.shipping') }}</span><strong data-quote-shipping>@if($fee !== null && ($shippingQuote['free'] ?? false)){{ __('store.free_shipping') }} · @endif<bdi>{{ $format($fee) }}</bdi></strong></div>
    @if($threshold !== null)
        <small>{{ __('store-cart-market.threshold', ['amount' => $format($threshold)]) }}</small>
    @endif
    @if($shippingQuote['city_free'] ?? false)
        <small>{{ __('store-cart-market.city_free') }}</small>
    @elseif($fee !== null && ($shippingQuote['free'] ?? false) && $threshold !== null && $remaining !== null && trim($remaining, '0.') === '')
        <small>{{ __('store-cart-market.threshold_reached') }}</small>
    @elseif($remaining !== null && trim($remaining, '0.') !== '')
        <small>{{ __('store.free_shipping_remaining', ['amount' => $format($remaining)]) }}</small>
    @endif
    <div class="summary-total"><span>{{ __('store-cart-market.estimated_total') }}</span><strong data-quote-total><bdi>{{ $format($quote['total'] ?? null) }}</bdi></strong></div>
</div>
