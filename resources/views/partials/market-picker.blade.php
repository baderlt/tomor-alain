<details class="market-picker" data-market-picker>
    <summary aria-label="{{ __('store-market.choose') }}{{ $marketCode ? ': '.__('admin.countries.'.$marketCode).' ('.$marketCurrency.')' : '' }}">
        @if($marketCode) @include('partials.market-flag', ['flag' => $marketCode]) @endif
        <bdi class="market-current-currency">{{ $marketCurrency ?? '–' }}</bdi>
    </summary>
    <form method="POST" action="{{ ($marketCartPreview ?? false) ? \App\Support\MarketLinks::route('storefront.country.select') : route('storefront.country.select') }}" class="market-options" data-market-form data-confirm="{{ __('store.confirm_market_change') }}" data-error="{{ __('store-market.error') }}">
        @csrf
        @if(($marketCartPreview ?? false) && !empty($marketCartQuote['revision'])) @include('partials.market-cart-marker') @endif
        @foreach($marketChoices as $choice)
            @php($code = $choice['code'])
            <button type="submit" name="country" value="{{ $code }}" @if($code === $marketCode) aria-current="true" @endif>
                @include('partials.market-flag', ['flag' => $code])
                <span>{{ __('admin.countries.'.$code) }}</span><bdi>{{ $choice['currency'] }}</bdi>
                @if($code === $marketCode)<span class="sr-only">{{ __('store-market.selected') }}</span>@endif
            </button>
        @endforeach
        <small data-market-error role="alert" hidden></small>
    </form>
</details>
