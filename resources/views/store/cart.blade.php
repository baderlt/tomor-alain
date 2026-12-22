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
        @if($marketCartPreview ?? false)
            @include('partials.market-cart-content', ['surface' => 'page'])
        @elseif($items->isEmpty())
            <div class="modern-empty-state">
                <span><x-store-icon name="cart" size="34"/></span>
                <h2>{{ __('store.empty_cart') }}</h2>
                <p>{{ __('store.empty_cart_hint') }}</p>
                <a class="btn" href="{{ \App\Support\MarketLinks::route('products.index') }}">{{ __('store.continue_shopping') }}</a>
            </div>
        @else
            <div class="modern-cart-layout">
                <div class="modern-cart-list">
                    <div class="cart-list-heading"><h2>{{ __('store.your_selection') }}</h2><span>{{ __('store.product_count', ['count' => $items->count()]) }}</span></div>
                    @foreach($items as $item)
                        <article class="modern-cart-item">
                            <a class="modern-cart-image" href="{{ \App\Support\MarketLinks::route('products.show', $item['product']) }}">
                                @if($item['product']->primaryImage)<x-responsive-image :path="$item['product']->primaryImage->path" :alt="$item['product']->localized('name')" :width="130" :height="130" :widths="[160]" sizes="130px" data-product-image-fallback />@else<span>M</span>@endif
                            </a>
                            <div class="modern-cart-copy">
                                <a class="modern-cart-title" href="{{ \App\Support\MarketLinks::route('products.show', $item['product']) }}">{{ $item['product']->localized('name') }}</a>
                                @if($item['variant'])<small>{{ __('store.variant') }}: {{ $item['variant']->localized('name') }}</small>@endif
                                <strong>{{ number_format($item['price'], 2) }} {{ $storeSettings['currency'] ?? 'MAD' }}</strong>
                            </div>
                            <div class="cart-quantity">
                                <form method="POST" action="{{ $item['quantity'] > 1 ? \App\Support\MarketLinks::route('cart.update', $item['key']) : \App\Support\MarketLinks::route('cart.destroy', $item['key']) }}">
                                    @csrf @if(($marketPreview ?? false) && ($marketCanBuy ?? false))<input type="hidden" name="storefront_market" value="AE">@endif
                                    @if($item['quantity'] > 1) @method('PATCH') <input type="hidden" name="quantity" value="{{ $item['quantity'] - 1 }}"> @else @method('DELETE') @endif
                                    <button type="submit" aria-label="{{ __('store.decrease_quantity') }}"><x-store-icon name="minus" size="16"/></button>
                                </form>
                                <span>{{ $item['quantity'] }}</span>
                                <form method="POST" action="{{ \App\Support\MarketLinks::route('cart.update', $item['key']) }}">
                                    @csrf @if(($marketPreview ?? false) && ($marketCanBuy ?? false))<input type="hidden" name="storefront_market" value="AE">@endif @method('PATCH')
                                    <input type="hidden" name="quantity" value="{{ $item['quantity'] + 1 }}">
                                    <button type="submit" aria-label="{{ __('store.increase_quantity') }}"><x-store-icon name="plus" size="16"/></button>
                                </form>
                            </div>
                            <strong class="modern-cart-total">{{ number_format($item['total'], 2) }} {{ $storeSettings['currency'] ?? 'MAD' }}</strong>
                            <form class="modern-cart-remove" method="POST" action="{{ \App\Support\MarketLinks::route('cart.destroy', $item['key']) }}">
                                @csrf @if(($marketPreview ?? false) && ($marketCanBuy ?? false))<input type="hidden" name="storefront_market" value="AE">@endif @method('DELETE')
                                <button type="submit" aria-label="{{ __('store.remove') }}"><x-store-icon name="trash" size="19"/></button>
                            </form>
                        </article>
                    @endforeach
                    <a class="continue-link" href="{{ \App\Support\MarketLinks::route('products.index') }}"><x-store-icon name="chevron-left" size="18"/> {{ __('store.continue_shopping') }}</a>
                </div>

                <aside class="modern-order-summary">
                    <h2>{{ __('store.order_summary') }}</h2>
                    <div class="summary-row"><span>{{ __('store.subtotal') }}</span><strong>{{ number_format($subtotal, 2) }} {{ $storeSettings['currency'] ?? 'MAD' }}</strong></div>
                    <div class="summary-row"><span>{{ __('store.shipping') }}</span><strong>{{ $shipping['is_free'] ? __('store.free_shipping') : number_format($shipping['fee'], 2).' '.($storeSettings['currency'] ?? 'MAD') }}</strong></div>
                    <div class="summary-delivery"><x-store-icon name="truck" size="20"/><p>
                        @if($shipping['is_free']) {{ __('store.free_shipping_threshold_reached') }}
                        @elseif($shipping['remaining'] > 0) {{ __('store.free_shipping_remaining', ['amount' => number_format($shipping['remaining'], 2).' '.($storeSettings['currency'] ?? 'MAD')]) }}
                        @else {{ __('store.shipping_checkout_note') }}
                        @endif
                    </p></div>
                    <div class="summary-total"><span>{{ __('store.total') }}</span><strong>{{ number_format($subtotal + $shipping['fee'], 2) }} {{ $storeSettings['currency'] ?? 'MAD' }}</strong></div>
                    @if($tabbySnippet)
                        <div id="tabby-cart-promo" class="tabby-snippet" data-tabby-snippet="promo" data-source="cart"
                            data-price="{{ number_format($subtotal + $shipping['fee'], 2, '.', '') }}" data-currency="AED"
                            data-lang="{{ app()->getLocale() === 'ar' ? 'ar' : 'en' }}" data-public-key="{{ $tabbySnippet['public_key'] }}"
                            data-merchant-code="{{ $tabbySnippet['merchant_code'] }}"></div>
                    @endif
                    <a class="btn btn-wide" href="{{ \App\Support\MarketLinks::route('checkout.create') }}">{{ __('store.checkout') }} <x-store-icon name="arrow" size="18"/></a>
                    <p class="summary-security"><x-store-icon name="shield" size="17"/> {{ __('store.pay_on_delivery_note') }}</p>
                </aside>
            </div>
        @endif
    </div>
</section>
@endsection
