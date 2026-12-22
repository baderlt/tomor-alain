<!doctype html>
<html lang="{{ app()->getLocale() }}" dir="{{ app()->getLocale() === 'ar' ? 'rtl' : 'ltr' }}">
<head>
    <meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title>{{ __('store-market.preview') }}</title>
    @vite('resources/css/storefront.css')
</head>
<body class="storefront market-gate">
    <main class="market-gate-card">
        <h1>{{ __('store-market.preview') }}</h1>
        <p>{{ __('store-market.preview_note') }}</p>
        <a class="btn" href="{{ \App\Support\MarketLinks::route('products.index') }}">{{ __('store-market.back') }}</a>
    </main>
</body>
</html>
