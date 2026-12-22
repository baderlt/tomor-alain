@if($marketCartPreview ?? false)
    @include('partials.market-cart-content', ['surface' => 'drawer'])
@else
@php($currency = $storeSettings['currency'] ?? \App\Models\Setting::valueOf('currency', 'MAD'))
@php($shipping = $shipping ?? app(\App\Services\ShippingService::class)->quote($subtotal))

@if($items->isEmpty())
    <div class="drawer-empty">
        <span class="drawer-empty-icon"><x-store-icon name="cart" size="32"/></span>
        <h3>{{ __('store.empty_cart') }}</h3>
        <p>{{ __('store.empty_cart_hint') }}</p>
        <a class="btn btn-wide" href="{{ \App\Support\MarketLinks::route('products.index') }}">{{ __('store.continue_shopping') }}</a>
    </div>
@else
    <div class="drawer-items">
        @foreach($items as $item)
            <article class="drawer-item">
                <a class="drawer-item-image" href="{{ \App\Support\MarketLinks::route('products.show', $item['product']) }}">
                    @if($item['product']->primaryImage)
                        <x-responsive-image :path="$item['product']->primaryImage->path" :alt="$item['product']->localized('name')" :width="88" :height="88" :widths="[160]" sizes="88px" data-product-image-fallback />
                    @else
                        <span aria-hidden="true">✦</span>
                    @endif
                </a>
                <div class="drawer-item-copy">
                    <a class="drawer-item-title" href="{{ \App\Support\MarketLinks::route('products.show', $item['product']) }}">{{ $item['product']->localized('name') }}</a>
                    @if($item['variant'])<small>{{ $item['variant']->localized('name') }}</small>@endif
                    <strong>{{ number_format($item['price'], 2) }} {{ $currency }}</strong>
                    <div class="drawer-item-controls">
                        <form method="POST" action="{{ $item['quantity'] > 1 ? \App\Support\MarketLinks::route('cart.update', $item['key']) : \App\Support\MarketLinks::route('cart.destroy', $item['key']) }}" data-cart-mutation>
                            @csrf @if(($marketPreview ?? false) && ($marketCanBuy ?? false))<input type="hidden" name="storefront_market" value="AE">@endif
                            @if($item['quantity'] > 1)
                                @method('PATCH')
                                <input type="hidden" name="quantity" value="{{ $item['quantity'] - 1 }}">
                            @else
                                @method('DELETE')
                            @endif
                            <button type="submit" aria-label="{{ __('store.decrease_quantity') }}"><x-store-icon name="minus" size="16"/></button>
                        </form>
                        <span aria-label="{{ __('store.quantity') }}">{{ $item['quantity'] }}</span>
                        <form method="POST" action="{{ \App\Support\MarketLinks::route('cart.update', $item['key']) }}" data-cart-mutation>
                            @csrf @if(($marketPreview ?? false) && ($marketCanBuy ?? false))<input type="hidden" name="storefront_market" value="AE">@endif @method('PATCH')
                            <input type="hidden" name="quantity" value="{{ $item['quantity'] + 1 }}">
                            <button type="submit" aria-label="{{ __('store.increase_quantity') }}"><x-store-icon name="plus" size="16"/></button>
                        </form>
                    </div>
                </div>
                <form class="drawer-remove" method="POST" action="{{ \App\Support\MarketLinks::route('cart.destroy', $item['key']) }}" data-cart-mutation>
                    @csrf @if(($marketPreview ?? false) && ($marketCanBuy ?? false))<input type="hidden" name="storefront_market" value="AE">@endif @method('DELETE')
                    <button type="submit" aria-label="{{ __('store.remove') }}"><x-store-icon name="trash" size="18"/></button>
                </form>
            </article>
        @endforeach
    </div>

    <div class="drawer-summary">
        <div><span>{{ __('store.subtotal') }}</span><strong>{{ number_format($subtotal, 2) }} {{ $currency }}</strong></div>
        <div><span>{{ __('store.shipping') }}</span><strong>{{ $shipping['is_free'] ? __('store.free_shipping') : number_format($shipping['fee'], 2).' '.$currency }}</strong></div>
        @if($tabbySnippet)
            <div id="tabby-drawer-promo" class="tabby-snippet" data-tabby-snippet="promo" data-source="cart"
                data-price="{{ number_format($subtotal + $shipping['fee'], 2, '.', '') }}" data-currency="AED"
                data-lang="{{ app()->getLocale() === 'ar' ? 'ar' : 'en' }}" data-public-key="{{ $tabbySnippet['public_key'] }}"
                data-merchant-code="{{ $tabbySnippet['merchant_code'] }}"></div>
        @endif
        <p class="drawer-delivery-timing">{{ __('store.delivery_timing') }}</p>
        <a class="btn btn-wide" href="{{ \App\Support\MarketLinks::route('checkout.create') }}">{{ __('store.checkout') }} <x-store-icon name="arrow" size="18"/></a>
        <a class="drawer-view-cart" href="{{ \App\Support\MarketLinks::route('cart.index') }}">{{ __('store.view_cart') }}</a>
    </div>
@endif
@endif
