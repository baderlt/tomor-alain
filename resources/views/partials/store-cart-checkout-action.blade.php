@if($canCheckout)
    <a class="btn btn-wide" href="{{ \App\Support\MarketLinks::route('checkout.create') }}">{{ __('store.checkout') }} <x-store-icon name="arrow" size="18"/></a>
@else
    <p class="{{ $drawer ? 'drawer-delivery-timing' : 'summary-security' }}" role="status">{{ $needsReview ? __('store-cart-market.partial') : __('store-cart-market.read_only') }}</p>
    <button class="btn btn-wide" type="button" disabled aria-disabled="true">{{ __('store.checkout') }} <x-store-icon name="arrow" size="18"/></button>
@endif
