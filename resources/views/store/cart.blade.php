@extends('layouts.store')

@section('content')
<header class="modern-page-header compact">
    <div class="container">
        <nav class="modern-breadcrumbs" aria-label="Breadcrumb"><a href="{{ \App\Support\MarketLinks::route('home') }}">{{ __('store.home') }}</a><span>/</span><span>{{ __('store.cart') }}</span></nav>
        <h1>{{ __('store.cart') }}</h1>
    </div>
</header>

<section class="cart-page-section">
    <div class="container">
        @if($items->isEmpty())
            <div class="modern-empty-state">
                <span><x-store-icon name="cart" size="34"/></span>
                <h2>{{ __('store.empty_cart') }}</h2>
                <p>{{ __('store.empty_cart_hint') }}</p>
                <a class="btn" href="{{ \App\Support\MarketLinks::route('products.index') }}">{{ __('store.continue_shopping') }}</a>
            </div>
        @else
            @php
                $quoted = $marketCartPreview ?? false;
                $currency = $quoted ? ($marketCartQuote['currency'] ?? null) : ($storeSettings['currency'] ?? 'MAD');
                $money = static fn ($amount) => $amount === null || !$currency ? __('store-cart-market.unknown_total') : ($quoted ? $amount : number_format($amount, 2)).' '.$currency;
                $editable = !$quoted || ($marketCartCanEdit ?? false);
                $needsReview = $quoted && (!($marketCartQuote['lines_available'] ?? false) || !isset($marketCartQuote['total']));
                $canCheckout = !$quoted || (!$needsReview && $editable && (($marketCheckoutPreview ?? false) || ($marketCanBuy ?? false)));
            @endphp
            <div class="modern-cart-layout" @if($quoted) data-store-market-cart="page" @endif>
                <div class="modern-cart-list">
                    <div class="cart-list-heading"><h2>{{ __('store.your_selection') }}</h2><span>{{ __('store.product_count', ['count' => $items->count()]) }}</span></div>
                    @foreach($items as $lineKey => $item)
                        @include('partials.store-cart-line', ['drawer' => false])
                    @endforeach
                    <a class="continue-link" href="{{ \App\Support\MarketLinks::route('products.index') }}"><x-store-icon name="chevron-left" size="18"/> {{ __('store.continue_shopping') }}</a>
                </div>

                <aside class="modern-order-summary">
                    <h2>{{ __('store.order_summary') }}</h2>
                    <div class="summary-row"><span>{{ __('store.subtotal') }}</span><strong>{{ $money($subtotal) }}</strong></div>
                    <div class="summary-row"><span>{{ __('store.shipping') }}</span><strong>{{ $shipping['is_free'] ? __('store.free_shipping') : $money($shipping['fee']) }}</strong></div>
                    <div class="summary-delivery"><x-store-icon name="truck" size="20"/><p>
                        @if($shipping['is_free']) {{ __('store.free_shipping_threshold_reached') }}
                        @elseif($shipping['remaining'] > 0) {{ __('store.free_shipping_remaining', ['amount' => $money($shipping['remaining'])]) }}
                        @else {{ __('store.shipping_checkout_note') }}
                        @endif
                    </p></div>
                    <div class="summary-total"><span>{{ __('store.total') }}</span><strong>{{ $money($quoted ? $marketCartQuote['total'] : $subtotal + $shipping['fee']) }}</strong></div>
                    @if($quoted && !$needsReview && !($marketCheckoutPreview ?? false) && $editable && $marketCode && $currency)
                        @include('partials.store-cart-estimator')
                    @endif
                    @if($tabbySnippet && !$needsReview)
                        <div id="tabby-cart-promo" class="tabby-snippet" data-tabby-snippet="promo" data-source="cart"
                            data-price="{{ number_format($subtotal + $shipping['fee'], 2, '.', '') }}" data-currency="AED"
                            data-lang="{{ app()->getLocale() === 'ar' ? 'ar' : 'en' }}" data-public-key="{{ $tabbySnippet['public_key'] }}"
                            data-merchant-code="{{ $tabbySnippet['merchant_code'] }}"></div>
                    @endif
                    @include('partials.store-cart-checkout-action', ['drawer' => false])
                    <p class="summary-security"><x-store-icon name="shield" size="17"/> {{ ! $quoted || $storefrontPaymentMethods->contains('code', 'cod') ? __('store.pay_on_delivery_note') : __('store.secure_order_text') }}</p>
                </aside>
            </div>
        @endif
    </div>
</section>
@endsection
