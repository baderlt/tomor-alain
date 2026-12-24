<!doctype html>
<html lang="{{ app()->getLocale() }}" dir="{{ app()->getLocale() === 'ar' ? 'rtl' : 'ltr' }}">
<head>
    <meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex,nofollow"><meta name="referrer" content="no-referrer">
    <title>@yield('title')</title>
    @vite(['resources/css/storefront.css','resources/js/market-payment.js'])
</head>
<body class="storefront delivery-page">
    @include('partials.storefront-activity')
    <main class="delivery-wrap stage-payment-wrap" data-payment-private>
    @yield('payment')
    <nav class="stage-order-links"><a class="continue-link" href="{{ route('products.index', [], false) }}">{{ __('store-payment-preview.return') }}</a></nav>
</main></body></html>
