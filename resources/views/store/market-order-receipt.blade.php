@php
    // This view must not read current products, country rates, stock, cart or payment providers.
    $currency = $receipt['currency'];
    $money = static fn ($value) => $value !== null ? $value.' '.$currency : __('store-order-preview.no_amount');
@endphp
<!doctype html>
<html lang="{{ app()->getLocale() }}" dir="{{ app()->getLocale() === 'ar' ? 'rtl' : 'ltr' }}">
<head>
    <meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
    <meta name="robots" content="noindex,nofollow"><meta name="referrer" content="no-referrer">
    <title>{{ __('store.order_success') }}</title>
    @vite('resources/css/storefront.css')
    @include('store.partials.transaction-page-styles')
</head>
<body class="storefront">
<main class="order-success-section" data-market-order-receipt>
    <div class="container">
        <div class="success-card">
            <div class="success-icon"><x-store-icon name="check" size="34"/></div>
            <span class="section-kicker">{{ __('store.order_number') }} <bdi data-order-number>{{ $receipt['number'] }}</bdi></span>
            <h1>{{ __('store.order_success') }}</h1>
            <div class="order-receipt">
                @foreach($receipt['items'] as $item)
                    <div class="receipt-item" data-order-line>
                        <span class="summary-item-image">{{ mb_substr($item['name'], 0, 1) }}</span>
                        <span class="summary-item-copy">{{ $item['name'] }} @if($item['variant_name']) — {{ $item['variant_name'] }} @endif × {{ $item['quantity'] }}</span>
                        <strong>{{ $money($item['line_total']) }}</strong>
                    </div>
                @endforeach
                <div><span>{{ __('store.shipping') }}</span><strong>{{ $money($receipt['shipping_total']) }}</strong></div>
                <div><span>{{ __('store.total') }}</span><strong data-order-amount="total">{{ $money($receipt['total']) }}</strong></div>
            </div>
            <a class="btn" href="{{ route('products.index') }}">{{ __('store.continue_shopping') }} <x-store-icon name="arrow" size="18"/></a>
        </div>
    </div>
</main>
</body>
</html>
