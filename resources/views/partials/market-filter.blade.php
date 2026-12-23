@php
    $sortChoice = in_array(request('sort'), ['price_asc','price_desc','newest'], true) ? request('sort') : 'newest';
    $boundsStep = $marketCurrency === 'OMR' ? '0.001' : '0.01';
    $filterCategory = $category?->slug ?? request('category');
@endphp
<details class="market-filter" @if(request()->filled('price_min') || request()->filled('price_max') || request()->filled('sort')) open @endif>
    <summary>{{ __('store-market.filters') }} · <bdi>{{ $marketCurrency }}</bdi></summary>
    <form method="get" action="{{ route('search.index') }}">
        @include('partials.market-query')
        @if(is_string(request('q')) && request('q') !== '')<input type="hidden" name="q" value="{{ request('q') }}">@endif
        @if(is_string($filterCategory) && $filterCategory !== '')<input type="hidden" name="category" value="{{ $filterCategory }}">@endif
        <label>{{ __('store-market.sort') }}<select name="sort">@foreach(['newest','price_asc','price_desc'] as $mode)<option value="{{ $mode }}" @selected($sortChoice === $mode)>{{ __('store-market.'.$mode) }}</option>@endforeach</select></label>
        @foreach(['price_min','price_max'] as $bound)
            <label>{{ __('store-market.'.$bound) }} <bdi>{{ $marketCurrency }}</bdi><input type="number" inputmode="decimal" name="{{ $bound }}" min="0" step="{{ $boundsStep }}" value="{{ is_scalar(request($bound)) ? request($bound) : '' }}"></label>
        @endforeach
        <button type="submit">{{ __('store-market.apply') }}</button>
    </form>
</details>
