@php($estimateCity = ($marketCartQuote['city_country'] ?? null) === $marketCode ? ($marketCartQuote['city'] ?? '') : '')
<details class="market-cart-estimator" @if($estimateCity !== '')open @endif>
    <summary>{{ __('store-cart-market.estimate') }}</summary>
    <form method="post" action="{{ route('cart.estimate') }}">
        @csrf @include('partials.market-cart-marker')
        <input type="hidden" name="city_country" value="{{ $marketCode }}">
        <label>{{ __('store-cart-market.city') }}<input name="city" maxlength="100" value="{{ $estimateCity }}"></label>
        <button type="submit">{{ __('store-cart-market.estimate_action') }}</button>
    </form>
</details>
