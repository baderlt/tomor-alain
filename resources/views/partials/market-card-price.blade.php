@if($offer['available'] ?? false)
    @if(($offer['promo_price'] ?? null) !== null)<del><bdi>{{ $offer['price'] }} {{ $offer['currency'] }}</bdi></del>@endif
    <strong>@if($offer['from'] ?? false){{ __('store-market.from') }} @endif<bdi>{{ $offer['current_price'] }} {{ $offer['currency'] }}</bdi></strong>
@else
    <strong class="market-unavailable-price">{{ __('store-market.unavailable') }}</strong>
@endif
