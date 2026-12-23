<!doctype html>
<html lang="{{ app()->getLocale() }}" dir="{{ app()->getLocale() === 'ar' ? 'rtl' : 'ltr' }}">
<head>
    <meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex,nofollow"><meta name="referrer" content="no-referrer">
    <title>{{ __('store-order-preview.stale') }}</title>
    @vite('resources/css/storefront.css')
</head>
<body class="storefront delivery-page">
<main class="delivery-wrap order-receipt-wrap" data-market-order-conflict aria-labelledby="conflict-title">
    <header class="delivery-heading"><span class="section-kicker">{{ __('store-order-preview.test') }}</span>
        <h1 id="conflict-title">{{ __('store-order-preview.stale') }}</h1>
        <p role="alert">{{ __('store-order-preview.stale_note') }}</p>
    </header>
    <nav class="stage-order-links"><a class="btn" href="{{ \App\Support\MarketLinks::route('checkout.create') }}">{{ __('store-order-preview.stale_link') }}</a>
        <a class="continue-link" href="{{ \App\Support\MarketLinks::route('cart.index') }}">{{ __('store-order-preview.cart_link') }}</a></nav>
</main></body></html>
