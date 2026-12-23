<!doctype html>
<html lang="{{ app()->getLocale() }}" dir="{{ app()->getLocale() === 'ar' ? 'rtl' : 'ltr' }}">
<head>
    <meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
    <meta name="robots" content="noindex,nofollow">
    <title>{{ __('store.order_summary') }}</title>
    @vite('resources/css/storefront.css')
</head>
<body class="storefront"><main class="section container" aria-labelledby="market-summary-title">
    <a class="continue-link" href="{{ \App\Support\MarketLinks::route('cart.index') }}">{{ __('store.view_cart') }}</a>
    <h1 id="market-summary-title">{{ __('store.order_summary') }}</h1>
    @if(!empty($marketCartNotice))<p role="status" class="market-cart-warning">{{ $marketCartNotice }}</p>@endif
    @include('partials.market-cart-content', ['surface' => 'summary'])
</main></body></html>
