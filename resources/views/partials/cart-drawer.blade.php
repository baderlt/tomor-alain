<div class="cart-overlay" data-cart-overlay hidden></div>
<aside class="cart-drawer" id="cart-drawer" data-cart-drawer aria-hidden="true" aria-labelledby="cart-drawer-title">
    <header class="cart-drawer-header">
        <div>
            <span>{{ __('store.your_selection') }}</span>
            <h2 id="cart-drawer-title">{{ __('store.cart') }} <small data-cart-count-text>({{ $cartCount }})</small></h2>
        </div>
        <button type="button" data-cart-close aria-label="{{ __('store.close') }}"><x-store-icon name="close"/></button>
    </header>
    <div class="cart-drawer-content" data-cart-drawer-content>
        @include('partials.cart-drawer-content', ['items' => $cartItems, 'subtotal' => $cartSubtotal])
    </div>
</aside>
