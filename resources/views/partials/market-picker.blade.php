@php
    $flags = ['AE' => '🇦🇪', 'QA' => '🇶🇦', 'OM' => '🇴🇲'];
    $currencies = ['AE' => 'AED', 'QA' => 'QAR', 'OM' => 'OMR'];
@endphp
<details class="market-picker" data-market-picker>
    <summary aria-label="{{ __('store-market.choose') }}{{ isset($flags[$marketCode]) ? ': '.__('admin.countries.'.$marketCode).' ('.$marketCurrency.')' : '' }}">
        <span aria-hidden="true">{{ $flags[$marketCode] ?? '◎' }}</span>
        <span class="market-name">{{ $marketCode ? __('admin.countries.'.$marketCode) : __('store-market.country') }}</span><span class="market-compact-code"><bdi>{{ $marketCode ?? '–' }}</bdi></span><bdi class="market-current-currency">{{ $marketCurrency ?? '–' }}</bdi><span class="market-chevron" aria-hidden="true">⌄</span>
    </summary>
    <form method="POST" action="{{ ($marketCartPreview ?? false) ? \App\Support\MarketLinks::route('storefront.country.select') : route('storefront.country.select') }}" class="market-options" data-market-form data-error="{{ __('store-market.error') }}">
        @csrf
        @if(($marketCartPreview ?? false) && !empty($marketCartQuote['revision'])) @include('partials.market-cart-marker') @endif
        <strong>{{ __('store-market.choose') }}</strong>
        @foreach($marketChoices as $choice)
            @php($code = $choice['code'])
            @continue(!isset($flags[$code]))
            <button type="submit" name="country" value="{{ $code }}" @if($code === $marketCode) aria-current="true" @endif>
                <span aria-hidden="true">{{ $flags[$code] }}</span>
                <span>{{ __('admin.countries.'.$code) }}</span><bdi>{{ $currencies[$code] }}</bdi>
                @if($code === $marketCode)<span class="sr-only">{{ __('store-market.selected') }}</span>@endif
            </button>
        @endforeach
        <small data-market-error role="alert" hidden></small>
    </form>
</details>
