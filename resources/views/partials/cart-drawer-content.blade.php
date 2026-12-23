@php
    $quoted = $marketCartPreview ?? false;
    $currency = $quoted ? ($marketCartQuote['currency'] ?? null) : ($storeSettings['currency'] ?? 'MAD');
    $money = static fn ($amount) => $amount === null || !$currency ? __('store-cart-market.unknown_total') : ($quoted ? $amount : number_format($amount, 2)).' '.$currency;
    $editable = !$quoted || ($marketCartCanEdit ?? false);
    $needsReview = $quoted && (!($marketCartQuote['lines_available'] ?? false) || !isset($marketCartQuote['total']));
    $canCheckout = !$quoted || (!$needsReview && $editable && (($marketCheckoutPreview ?? false) || ($marketCanBuy ?? false)));
    $shipping = $quoted ? $marketCartQuote['shipping'] : ($shipping ?? app(\App\Services\ShippingService::class)->quote($subtotal));
@endphp

@if($items->isEmpty())
    <div class="drawer-empty">
        <span class="drawer-empty-icon"><x-store-icon name="cart" size="32"/></span>
        <h3>{{ __('store.empty_cart') }}</h3>
        <p>{{ __('store.empty_cart_hint') }}</p>
        <a class="btn btn-wide" href="{{ \App\Support\MarketLinks::route('products.index') }}">{{ __('store.continue_shopping') }}</a>
    </div>
@else
    <div class="drawer-items" @if($quoted)data-store-market-cart="drawer"@endif>
        @foreach($items as $lineKey => $item)
            @include('partials.store-cart-line', ['drawer' => true])
        @endforeach
    </div>

    <div class="drawer-summary">
        <div><span>{{ __('store.subtotal') }}</span><strong>{{ $money($subtotal) }}</strong></div>
        <div><span>{{ __('store.shipping') }}</span><strong>{{ $shipping['is_free'] ? __('store.free_shipping') : $money($shipping['fee']) }}</strong></div>
        @if($tabbySnippet && !$needsReview)
            <div id="tabby-drawer-promo" class="tabby-snippet" data-tabby-snippet="promo" data-source="cart"
                data-price="{{ number_format($subtotal + $shipping['fee'], 2, '.', '') }}" data-currency="AED"
                data-lang="{{ app()->getLocale() === 'ar' ? 'ar' : 'en' }}" data-public-key="{{ $tabbySnippet['public_key'] }}"
                data-merchant-code="{{ $tabbySnippet['merchant_code'] }}"></div>
        @endif
        <p class="drawer-delivery-timing">{{ ! $quoted || $marketCode === 'AE' ? __('store.delivery_timing') : __('store.shipping_checkout_note') }}</p>
        @include('partials.store-cart-checkout-action', ['drawer' => true])
        <a class="drawer-view-cart" href="{{ \App\Support\MarketLinks::route('cart.index') }}">{{ __('store.view_cart') }}</a>
    </div>
@endif
