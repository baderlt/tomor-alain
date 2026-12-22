@php
    // This view must not read current products, country rates, stock, cart or payment providers.
    $currency = $receipt['currency'];
    $money = static fn ($value) => $value !== null ? $value.' '.$currency : __('store-order-preview.no_amount');
    $country = $receipt['country'];
@endphp
<!doctype html>
<html lang="{{ app()->getLocale() }}" dir="{{ app()->getLocale() === 'ar' ? 'rtl' : 'ltr' }}">
<head>
    <meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex,nofollow"><meta name="referrer" content="no-referrer">
    <title>{{ __('store-order-preview.receipt') }}</title>
    @vite('resources/css/storefront.css')
</head>
<body class="storefront delivery-page">
<main class="delivery-wrap order-receipt-wrap" data-market-order-receipt aria-labelledby="receipt-title">
    <header class="delivery-heading"><span class="section-kicker">{{ __('store-order-preview.test') }}</span>
        <h1 id="receipt-title">{{ __('store-order-preview.receipt') }}</h1>
        <p>{{ __('store-order-preview.recorded_note') }}</p>
    </header>
    <div class="delivery-columns">
    <section class="delivery-box" aria-labelledby="recorded-items"><h2 id="recorded-items">{{ __('store-order-preview.items') }}</h2>
        <ul class="stage-order-items">@foreach($receipt['items'] as $item)<li data-order-line>
            <div><strong>{{ $item['name'] }}</strong>@if(!empty($item['variant_name']))<span> · {{ $item['variant_name'] }}</span>@endif
            @if(!empty($item['sku']))<small><bdi>{{ $item['sku'] }}</bdi></small>@endif</div>
            <dl class="stage-order-facts">
                <div><dt>{{ __('store-order-preview.qty') }}</dt><dd><bdi>{{ $item['quantity'] }}</bdi></dd></div>
                <div><dt>{{ __('store-order-preview.unit') }}</dt><dd>
                    @if(isset($item['regular_price']) && $item['regular_price'] !== $item['unit_price'])<del><bdi>{{ $money($item['regular_price']) }}</bdi></del> @endif
                    <bdi>{{ $money($item['unit_price']) }}</bdi></dd></div>
                <div><dt>{{ __('store-order-preview.discount') }}</dt><dd><bdi>{{ $money($item['line_discount']) }}</bdi></dd></div>
                <div><dt>{{ __('store-order-preview.line') }}</dt><dd><strong><bdi>{{ $money($item['line_total']) }}</bdi></strong></dd></div>
            </dl>
        </li>@endforeach</ul>
    </section>
    <div class="delivery-stack">
        <section class="delivery-box" aria-labelledby="receipt-details"><h2 id="receipt-details">{{ __('store-order-preview.reviewed_delivery') }}</h2>
        <dl class="stage-order-facts">
            <div><dt>{{ __('store-order-preview.reference') }}</dt><dd><bdi data-order-number>{{ $receipt['number'] }}</bdi></dd></div>
            <div><dt>{{ __('store-order-preview.destination') }}</dt><dd>{{ __('admin.countries.'.$country) }} · <bdi>{{ $currency }}</bdi></dd></div>
            <div><dt>{{ __('store-order-preview.method') }}</dt><dd>{{ __('store-order-preview.cod') }}</dd></div>
        </dl></section>
        <section class="delivery-box" aria-labelledby="receipt-amounts"><h2 id="receipt-amounts">{{ __('store-order-preview.summary') }}</h2>
        @include('partials.market-order-amounts',['amounts'=>$receipt])<small>{{ __('store-order-preview.snapshot') }}</small></section>
    </div></div>
    <nav class="stage-order-links"><a class="btn" href="{{ \App\Support\MarketLinks::route('products.index') }}">{{ __('store-order-preview.back') }}</a></nav>
</main></body></html>
