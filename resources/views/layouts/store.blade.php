<!DOCTYPE html>
<html lang="{{ app()->getLocale() }}" dir="{{ app()->getLocale() === 'ar' ? 'rtl' : 'ltr' }}">
<head>
    @php
        $privateOrderResult = $privateOrderResult ?? false;
        $preview = $marketPreview ?? false;
        $showIntro = !$privateOrderResult && $preview && config('app.storefront_intro');
        $canBuy = !$preview || ($marketCanBuy ?? false);
        $showPicker = $preview && !empty($marketChoices);
        $cartMarket = $marketCartPreview ?? false;
        $showCart = !$privateOrderResult && ($canBuy || $cartMarket);
        $marketHeaderSubtotal = isset($marketCartQuote['subtotal'], $marketCartQuote['currency']) ? $marketCartQuote['subtotal'].' '.$marketCartQuote['currency'] : __('store-cart-market.unknown_total');
        $siteName = $storeSettings['store_name'] ?? config('app.name');
        $metaTitle = trim(($title ?? $storeSettings['default_meta_title'] ?? $siteName).'');
        $metaDescription = $description ?? $storeSettings['default_meta_description'] ?? '';
        $canonical = $privateOrderResult ? route('products.index') : ($canonical ?? url()->current());
        $ogImage = $ogImage ?? (! empty($storeSettings['logo']) ? asset('storage/'.$storeSettings['logo']) : null);
    @endphp
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <meta name="theme-color" content="{{ $storeSettings['primary_color'] ?? '#d99a16' }}">
    <title>{{ $metaTitle }}</title>
    <meta name="description" content="{{ $metaDescription }}">
    @if($privateOrderResult || !config('app.allow_indexing'))<meta name="robots" content="noindex, nofollow">@endif
    @if($privateOrderResult)<meta name="referrer" content="no-referrer">@endif
    <link rel="canonical" href="{{ $canonical }}">
    <meta property="og:type" content="{{ $ogType ?? 'website' }}">
    <meta property="og:title" content="{{ $metaTitle }}">
    <meta property="og:description" content="{{ $metaDescription }}">
    <meta property="og:url" content="{{ $canonical }}">
    @if($ogImage)<meta property="og:image" content="{{ $ogImage }}">@endif
    @if(! empty($storeSettings['favicon']))<link rel="icon" href="{{ asset('storage/'.$storeSettings['favicon']) }}">@endif
    {{-- Critical foundation stays inline so a stale CDN asset cannot expose an unstyled page during deployment. --}}
    @if($showIntro)
        @include('partials.storefront-intro', ['introSection' => 'head'])
    @endif
    <style>
        :root{--primary:{{ $storeSettings['primary_color'] ?? '#d99a16' }};--secondary:{{ $storeSettings['secondary_color'] ?? '#ffbf2f' }};--font:"{{ $storeSettings['font_family'] ?? 'Tajawal' }}","Segoe UI",Arial,sans-serif;--ink:#171510;--muted:#746f65;--line:#e9e3d8;--paper:#fff;--warm:#faf7f0;--danger:#bb2c2c;--radius:18px;--shadow:0 18px 50px rgba(43,33,14,.09)}
        *{box-sizing:border-box}html{scroll-behavior:smooth}body{margin:0;color:var(--ink);font-family:var(--font);background:#fff;line-height:1.6}a{color:inherit;text-decoration:none}img{max-width:100%;display:block}button,input,select,textarea{font:inherit}button{cursor:pointer}.container{width:min(1180px,calc(100% - 32px));margin-inline:auto}h1,h2,h3,p{margin-top:0}h1,h2,h3{line-height:1.2}.btn{display:inline-flex;align-items:center;justify-content:center;gap:8px;border:0;background:linear-gradient(120deg,var(--primary),var(--secondary));font-weight:800}.flash{margin-top:18px;border-radius:12px;padding:13px 18px}.flash.success{background:#e8f7ec;color:#1d6a31}.flash.error{background:#fff0ef;color:#9f2020}.flash ul{margin:0;padding-inline-start:20px}
        @if(request()->routeIs('home'))
        body.storefront{overflow-x:hidden;color:#17140f}.storefront .container{width:min(1240px,calc(100% - 40px))}.announcement-bar{position:relative;z-index:62;background:#1b1710;color:#fff;font-size:.78rem}.announcement-inner{min-height:34px;display:flex;align-items:center;justify-content:space-between;gap:20px}.announcement-inner p,.announcement-inner div{margin:0;display:flex;align-items:center;gap:8px}.store-header{position:sticky;z-index:60;top:0;background:rgba(255,255,255,.96);border-bottom:1px solid #e8e2d8}.header-main{min-height:86px;display:grid;grid-template-columns:auto minmax(280px,1fr) auto;align-items:center;gap:clamp(18px,3vw,42px)}.store-brand{min-width:max-content;display:inline-flex;align-items:center;gap:11px}.store-brand img{width:120px;height:48px;border-radius:10px;object-fit:contain}.store-brand-mark{width:48px;height:48px;border-radius:15px;display:grid;place-items:center;background:linear-gradient(145deg,var(--primary),var(--secondary));color:#fff;font-size:1.35rem;font-weight:800}.store-brand>span:last-child{display:grid;line-height:1.1}.store-brand small{margin-top:5px;color:#716b61;font-size:.66rem}.header-search{height:48px;display:flex;align-items:center;gap:10px;padding-inline-start:16px;border:1px solid #e8e2d8;border-radius:999px;background:#f7f4ee}.header-search input{min-width:0;flex:1;height:100%;border:0;padding:0;background:transparent}.header-search button{align-self:stretch;border:0;border-radius:999px;padding:0 23px;background:#1b1710;color:#fff}.header-actions,.language-switcher{display:flex;align-items:center}.header-actions{gap:18px}.language-switcher{gap:3px;padding:3px;border:1px solid #e8e2d8;border-radius:999px}.language-switcher a{min-width:30px;height:28px;display:grid;place-items:center;border-radius:999px;font-size:.7rem}.language-switcher a.active{background:#1b1710;color:#fff}.header-cart-button{display:flex;align-items:center;gap:11px;border:0;padding:0;background:transparent}.header-cart-icon{position:relative;width:44px;height:44px;display:grid;place-items:center;border-radius:14px;background:linear-gradient(145deg,#fff5d9,#ffe4a3)}.header-cart-icon b{position:absolute;top:-6px;inset-inline-end:-6px;min-width:20px;height:20px;display:grid;place-items:center;padding:0 5px;border:2px solid #fff;border-radius:999px;background:#1b1710;color:#fff;font-size:.65rem}.header-cart-copy{display:grid;text-align:start}.desktop-navigation{border-top:1px solid #f0ece5}.desktop-navigation .container{min-height:49px;display:flex;align-items:center;justify-content:center;gap:clamp(18px,3vw,38px)}.desktop-navigation a{padding:14px 0 12px;font-size:.85rem;font-weight:700}.mobile-menu-button,.mobile-search-toggle,.mobile-search-panel,.mobile-navigation{display:none}.header-icon{width:42px;height:42px;place-items:center;border:1px solid #e8e2d8;border-radius:12px;background:#fff}.premium-hero{position:relative;background:#1b1710}.premium-slider,.premium-slides{position:relative;min-height:clamp(520px,69vw,680px)}.premium-slide{position:absolute;inset:0;overflow:hidden;opacity:0;pointer-events:none}.premium-slide.active{z-index:1;opacity:1;pointer-events:auto}.premium-slide picture{position:absolute;inset:0;width:100%;height:100%}.premium-slide picture img{width:100%;height:100%;object-fit:cover}.premium-slide-shade{position:absolute;inset:0;background:linear-gradient(90deg,rgba(18,13,6,.82),rgba(18,13,6,.12))}[dir=rtl] .premium-slide-shade{background:linear-gradient(-90deg,rgba(18,13,6,.82),rgba(18,13,6,.12))}.premium-slide-content{position:relative;z-index:2;min-height:clamp(520px,69vw,680px);display:flex;flex-direction:column;align-items:flex-start;justify-content:center;color:#fff}.premium-slide-title{max-width:760px;margin:3px 0 18px;font-size:clamp(2.7rem,6vw,5.7rem);line-height:.98}.premium-slide-content p{max-width:620px;margin-bottom:30px;color:#e6ded2;font-size:clamp(1rem,1.7vw,1.25rem)}.hero-actions{display:flex;align-items:center;gap:22px;flex-wrap:wrap}.storefront .btn{min-height:48px;border-radius:13px;padding:12px 22px}.hero-secondary-link{padding:9px 0;border-bottom:1px solid rgba(255,255,255,.6);color:#fff;font-weight:700}.slider-controls{position:absolute;z-index:4;inset-inline:0;bottom:28px;display:flex;align-items:center;justify-content:space-between}.slider-dots{display:flex;gap:7px}.slider-dots button{width:24px;height:4px;border:0;border-radius:5px;background:rgba(255,255,255,.4)}.slider-dots button.active{width:50px;background:#fff}.slider-arrows{display:flex;gap:8px}.slider-arrows button{width:44px;height:44px;display:grid;place-items:center;border:1px solid rgba(255,255,255,.35);border-radius:50%;background:rgba(20,15,8,.25);color:#fff}
        @media(max-width:820px){.storefront .container{width:min(100% - 30px,1240px)}.announcement-inner{justify-content:center;min-height:32px}.announcement-inner>div{display:none}.header-main{min-height:70px;grid-template-columns:minmax(90px,1fr) auto minmax(90px,1fr);gap:8px}.mobile-menu-button,.mobile-search-toggle{display:grid}.mobile-menu-button{justify-self:start}.store-brand{justify-self:center}.store-brand img{width:clamp(84px,24vw,116px);height:46px;border-radius:8px}.store-brand-mark{width:42px;height:42px;border-radius:13px}.store-brand>span:last-child,.header-search,.language-switcher,.desktop-navigation{display:none}.header-actions{justify-self:end;gap:6px}.header-cart-copy{display:none}.header-cart-icon{width:42px;height:42px}.premium-slider,.premium-slides,.premium-slide-content{min-height:570px}.premium-slide-shade,[dir=rtl] .premium-slide-shade{background:linear-gradient(0deg,rgba(18,13,6,.86),rgba(18,13,6,.15) 80%)}.premium-slide-content{justify-content:flex-end;padding-bottom:100px}.premium-slide-title{font-size:clamp(2.5rem,10vw,4.2rem)}}
        @media(max-width:560px){.storefront .container{width:min(100% - 22px,1240px)}.announcement-inner{font-size:.68rem}.premium-slider,.premium-slides,.premium-slide-content{min-height:520px}.premium-slide-content{padding-bottom:86px}.premium-slide-title{font-size:clamp(2.25rem,12vw,3.35rem)}.premium-slide-content p{font-size:.95rem}.slider-arrows{display:none}.hero-actions{gap:14px}.hero-secondary-link{font-size:.82rem}}
        @endif
        @if($showPicker)
        .market-picker{position:relative}.market-picker:not([open])>.market-options{display:none}
        @media(min-width:821px){.header-main>.market-menu-rail{grid-column:3;grid-row:1}.header-main:has(.market-menu-rail){grid-template-columns:auto minmax(0,1fr) auto auto}}
        @media(max-width:820px){.header-main>.market-menu-rail{display:flex;align-items:center;gap:2px}}
        @endif
        @media(prefers-reduced-motion:reduce){html{scroll-behavior:auto}*,*::before,*::after{scroll-behavior:auto!important;animation-duration:.01ms!important;animation-iteration-count:1!important;transition-duration:.01ms!important}}
    </style>
    @stack('preload')
    @if(request()->routeIs('home') && $showIntro)
        <link rel="stylesheet" href="{{ Vite::asset('resources/css/storefront.css') }}" media="print" blocking="render" onload="this.media='all';this.onload=null" data-intro-stylesheet>
        <script>
            (() => {
                const styles = document.querySelector('[data-intro-stylesheet]');
                let returningVisitor = true;
                try {
                    returningVisitor = Boolean(localStorage.getItem('tomor-alain:storefront-visited'));
                } catch {}
                // Without the intro covering the page, wait for screen styles before the first paint.
                if (returningVisitor) styles.media = 'all';
            })();
        </script>
        <noscript><link rel="stylesheet" href="{{ Vite::asset('resources/css/storefront.css') }}"></noscript>
    @elseif(request()->routeIs('home') && !$preview)
        <link rel="stylesheet" href="{{ Vite::asset('resources/css/storefront.css') }}" media="print" fetchpriority="low" onload="this.media='all';this.onload=null">
        <noscript><link rel="stylesheet" href="{{ Vite::asset('resources/css/storefront.css') }}"></noscript>
    @else
        @vite('resources/css/storefront.css')
    @endif
    @vite('resources/js/storefront.js')
    @stack('head')
    @if(!$privateOrderResult && !$preview) @include('partials.meta-pixel') @endif
</head>
<body class="storefront @yield('body_class')" @if($cartMarket) data-cart-market data-cart-review-url="{{ route('cart.index') }}" data-cart-stale-text="{{ __('store-cart-market.stale') }}" data-cart-review-text="{{ __('store-cart-market.review_cart') }}" @endif @if($preview) data-market-code="{{ $marketCode }}" @endif data-product-fallback-image="{{ asset('images/product-fallback.svg') }}" data-cart-error="{{ __('store.cart_request_failed') }}" data-loading-label="{{ __('store.working') }}" data-search-loading="{{ __('store.loading_search') }}">
    @if($showIntro)
        @include('partials.storefront-intro', ['introSection' => 'body'])
    @endif
    @include('partials.storefront-activity')
    <a class="skip-link" href="#main-content">{{ __('store.skip_to_content') }}</a>
    @if(!$privateOrderResult && !$preview && app(\App\Services\MetaTracking::class)->enabled())
        <noscript><img height="1" width="1" style="display:none" alt="" src="https://www.facebook.com/tr?id={{ config('meta.pixel_id') }}&amp;ev=PageView&amp;noscript=1"></noscript>
    @endif

    <div class="announcement-bar">
        <div class="container announcement-inner">
            <p><x-store-icon name="truck" size="17"/> {{ ($cartMarket && $marketCode && $marketCode !== 'AE') ? __('store.fast_delivery') : $announcementText }}</p>
            <div>
                @if(! empty($storeSettings['phone']))<a class="store-phone-link" dir="ltr" href="tel:{{ $storeSettings['phone'] }}"><bdi dir="ltr">{{ $storeSettings['phone'] }}</bdi></a>@endif
                <span aria-hidden="true">•</span>
                <a href="{{ \App\Support\MarketLinks::route('contact.create') }}">{{ __('store.help') }}</a>
            </div>
        </div>
    </div>

    <header class="store-header" data-store-header>
        <div class="container header-main">
            @if($showPicker)<div class="market-menu-rail">@endif
        <button class="header-icon mobile-menu-button" type="button" data-menu-toggle aria-expanded="false" aria-controls="mobile-navigation" aria-label="{{ __('store.menu') }}">
                <x-store-icon name="menu"/>
        </button>
        @if($showPicker) @include('partials.market-picker') </div>@endif

            <a class="store-brand" href="{{ \App\Support\MarketLinks::route('home') }}" aria-label="{{ $siteName }}">
                @if(! empty($storeSettings['logo']))
                    <img src="{{ app(\App\Services\ImageService::class)->url($storeSettings['logo'], 160) }}" alt="" width="120" height="48" loading="eager" decoding="async">
                @else
                    <span class="store-brand-mark" aria-hidden="true">M</span>
                @endif
                <span><strong>{{ $siteName }}</strong><small>{{ __('store.premium_store') }}</small></span>
            </a>

            <form class="header-search live-search" method="GET" action="{{ \App\Support\MarketLinks::route('search.index') }}" role="search" data-live-search data-suggestions-url="{{ \App\Support\MarketLinks::route('search.suggestions') }}" data-empty-text="{{ __('store.no_products') }}">
                <x-store-icon name="search" size="20"/>
                @include('partials.market-query')
                <label class="sr-only" for="header-search">{{ __('store.search') }}</label>
                <input id="header-search" name="q" value="{{ request('q') }}" placeholder="{{ __('store.search') }}" autocomplete="off">
                <button type="submit">{{ __('store.search_button') }}</button>
            </form>

            <div class="header-actions">
                <div class="language-switcher" aria-label="{{ __('store.language') }}">
                    @foreach(['ar' => 'ع', 'fr' => 'FR', 'en' => 'EN'] as $code => $label)
                        <a class="{{ app()->getLocale() === $code ? 'active' : '' }}" href="{{ route('locale', $code) }}" lang="{{ $code }}">{{ $label }}</a>
                    @endforeach
                </div>
                <button class="header-icon mobile-search-toggle" type="button" data-mobile-search-toggle aria-expanded="false" aria-controls="mobile-header-search" aria-label="{{ __('store.search') }}">
                    <x-store-icon name="search" size="20"/>
                </button>
                @if($showCart)
            <button class="header-cart-button" type="button" data-cart-open aria-controls="cart-drawer" aria-expanded="false">
                    <span class="header-cart-icon"><x-store-icon name="cart"/><b data-cart-count>{{ $cartCount }}</b></span>
                    <span class="header-cart-copy"><small>{{ __('store.your_cart') }}</small><strong>@if($cartMarket)<bdi>{{ $marketHeaderSubtotal }}</bdi>@else{{ number_format($cartSubtotal, 2) }} {{ $storeSettings['currency'] ?? 'MAD' }}@endif</strong></span>
                </button>
            @endif
        </div>
    </div>

    <div class="mobile-search-panel" id="mobile-header-search" data-mobile-search-panel hidden>
            <div class="container">
                <form class="mobile-header-search live-search" method="GET" action="{{ \App\Support\MarketLinks::route('search.index') }}" role="search" data-live-search data-suggestions-url="{{ \App\Support\MarketLinks::route('search.suggestions') }}" data-empty-text="{{ __('store.no_products') }}">
                    @include('partials.market-query')
                <x-store-icon name="search" size="19"/>
                    <label class="sr-only" for="mobile-header-search-input">{{ __('store.search') }}</label>
                    <input id="mobile-header-search-input" name="q" value="{{ request('q') }}" placeholder="{{ __('store.search') }}" autocomplete="off">
                    <button type="submit" aria-label="{{ __('store.search_button') }}"><x-store-icon name="arrow" size="18"/></button>
                </form>
            </div>
        </div>

        <nav class="desktop-navigation" aria-label="{{ __('store.main_navigation') }}">
            <div class="container">
            <a class="{{ request()->routeIs('home') ? 'active' : '' }}" href="{{ \App\Support\MarketLinks::route('home') }}">{{ __('store.home') }}</a>
                <a class="{{ request()->routeIs('products.*') ? 'active' : '' }}" href="{{ \App\Support\MarketLinks::route('products.index') }}">{{ __('store.products') }}</a>
                @foreach($navCategories as $navCategory)
                    <a class="desktop-category-link" href="{{ \App\Support\MarketLinks::route('products.index') }}#category-{{ $navCategory->slug }}" data-header-category-target="category-{{ $navCategory->slug }}" aria-label="{{ __('store.products') }}: {{ $navCategory->localized('name') }}">{{ $navCategory->localized('name') }}</a>
                @endforeach
                <a class="{{ request()->routeIs('contact.*') ? 'active' : '' }}" href="{{ \App\Support\MarketLinks::route('contact.create') }}">{{ __('store.contact') }}</a>
            </div>
        </nav>

        <div class="mobile-navigation" id="mobile-navigation" data-menu hidden>
            <form class="live-search" method="GET" action="{{ \App\Support\MarketLinks::route('search.index') }}" role="search" data-live-search data-suggestions-url="{{ \App\Support\MarketLinks::route('search.suggestions') }}" data-empty-text="{{ __('store.no_products') }}">
                @include('partials.market-query')
                <x-store-icon name="search" size="19"/>
                <input name="q" value="{{ request('q') }}" placeholder="{{ __('store.search') }}" autocomplete="off">
            </form>
            <div class="mobile-language-switcher" aria-label="{{ __('store.language') }}">
                @foreach(['ar' => 'ع', 'fr' => 'FR', 'en' => 'EN'] as $code => $label)
                    <a class="{{ app()->getLocale() === $code ? 'active' : '' }}" href="{{ route('locale', $code) }}" lang="{{ $code }}">{{ $label }}</a>
                @endforeach
            </div>
            <nav>
                <a href="{{ \App\Support\MarketLinks::route('home') }}">{{ __('store.home') }}</a>
                <a href="{{ \App\Support\MarketLinks::route('products.index') }}">{{ __('store.products') }}</a>
                @foreach($navCategories as $navCategory)<a href="{{ \App\Support\MarketLinks::route('products.index') }}#category-{{ $navCategory->slug }}" data-header-category-target="category-{{ $navCategory->slug }}" aria-label="{{ __('store.products') }}: {{ $navCategory->localized('name') }}">{{ $navCategory->localized('name') }}</a>@endforeach
                <a href="{{ \App\Support\MarketLinks::route('contact.create') }}">{{ __('store.contact') }}</a>
            </nav>
        </div>
    </header>

    @if(session('success'))<div class="store-toast success container" role="status"><x-store-icon name="check" size="18"/> {{ session('success') }}</div>@endif
    @if($errors->any())<div class="store-toast error container" role="alert"><ul>@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div>@endif

    @if($cartMarket && !($marketCheckoutPreview ?? false) && !empty($marketCartNotice))<p class="market-preview-notice" data-market-cart-notice role="status">{{ $marketCartNotice }}</p>@endif
    @if($cartMarket && !($marketCartCanEdit ?? false))
        <p class="market-preview-notice" role="note">{{ __('store-cart-market.choose_before_add') }}</p>
    @elseif(!$cartMarket && $preview && !$canBuy)
<div class="market-preview-notice" role="note">{{ __('store-market.preview_note') }}</div>
@endif
<main id="main-content">@yield('content')</main>

    @if($privateOrderResult || !request()->routeIs('checkout.*'))
        <section class="trust-strip" aria-label="{{ __('store.store_benefits') }}">
            <div class="container trust-grid">
                <article><span><x-store-icon name="truck"/></span><div><strong>{{ __('store.fast_delivery') }}</strong><small>{{ __('store.fast_delivery_text') }}</small></div></article>
                <article><span><x-store-icon name="shield"/></span><div><strong>{{ __('store.secure_order') }}</strong><small>{{ __('store.secure_order_text') }}</small></div></article>
                <article><span><x-store-icon name="star"/></span><div><strong>{{ __('store.quality_products') }}</strong><small>{{ __('store.quality_products_text') }}</small></div></article>
                <article><span><x-store-icon name="headset"/></span><div><strong>{{ __('store.customer_support') }}</strong><small>{{ __('store.customer_support_text') }}</small></div></article>
            </div>
        </section>
    @endif

    <footer class="store-footer">
        <div class="container footer-main">
            <div class="footer-about">
                <a class="store-brand footer-brand" href="{{ \App\Support\MarketLinks::route('home') }}">
                    @if(! empty($storeSettings['logo']))
                        <img src="{{ app(\App\Services\ImageService::class)->url($storeSettings['logo'], 160) }}" alt="" width="120" height="48" loading="lazy" decoding="async">
                    @else
                        <span class="store-brand-mark" aria-hidden="true">M</span>
                    @endif
                    <strong>{{ $siteName }}</strong>
                </a>
                <p>{{ $storeSettings['footer_text'] ?? __('store.footer_default') }}</p>
                <div class="footer-socials">
                    @foreach(['facebook', 'instagram', 'tiktok'] as $social)
                        @if(! empty($storeSettings[$social]))<a href="{{ $storeSettings[$social] }}" rel="noopener nofollow" target="_blank">{{ ucfirst($social) }}</a>@endif
                    @endforeach
                </div>
            </div>
            <div><h2>{{ __('store.shop') }}</h2><a href="{{ \App\Support\MarketLinks::route('products.index') }}">{{ __('store.products') }}</a>@foreach($navCategories->take(4) as $navCategory)<a href="{{ \App\Support\MarketLinks::route('categories.show', $navCategory) }}">{{ $navCategory->localized('name') }}</a>@endforeach</div>
            <div><h2>{{ __('store.information') }}</h2><a href="{{ \App\Support\MarketLinks::route('pages.show', 'about') }}">{{ __('store.about') }}</a><a href="{{ \App\Support\MarketLinks::route('pages.show', 'privacy-policy') }}">{{ __('store.privacy') }}</a><a href="{{ \App\Support\MarketLinks::route('pages.show', 'terms') }}">{{ __('store.terms') }}</a><a href="{{ \App\Support\MarketLinks::route('contact.create') }}">{{ __('store.contact') }}</a><button class="footer-feedback-button" type="button" data-feedback-open><x-store-icon name="message" size="17"/> {{ __('store.complaints_suggestions') }}</button></div>
            <div><h2>{{ __('store.contact') }}</h2>@if(! empty($storeSettings['phone']))<a class="store-phone-link" dir="ltr" href="tel:{{ $storeSettings['phone'] }}"><bdi dir="ltr">{{ $storeSettings['phone'] }}</bdi></a>@endif @if(! empty($storeSettings['email']))<a href="mailto:{{ $storeSettings['email'] }}">{{ $storeSettings['email'] }}</a>@endif <p>{{ $storeSettings['address'] ?? '' }}</p></div>
        </div>
        @if($storefrontPaymentMethods->isNotEmpty())<div class="container store-payment-footer-section">@include('partials.payment-methods-strip', ['methods' => $storefrontPaymentMethods, 'context' => 'footer'])</div>@endif
        <div class="container footer-bottom"><span>© {{ date('Y') }} {{ $siteName }}. {{ __('store.rights_reserved') }}</span><span><x-store-icon name="shield" size="16"/> {{ __('store.secure_order') }}</span></div>
    </footer>

    <div class="feedback-modal" data-feedback-modal data-open-on-load="{{ old('feedback_modal') ? '1' : '0' }}" hidden>
        <button class="feedback-modal-overlay" type="button" data-feedback-close aria-label="{{ __('store.close') }}"></button>
        <section class="feedback-modal-dialog" role="dialog" aria-modal="true" aria-labelledby="feedback-modal-title" tabindex="-1">
            <button class="feedback-modal-close" type="button" data-feedback-close aria-label="{{ __('store.close') }}"><x-store-icon name="close" size="21"/></button>
            <span class="section-kicker">{{ __('store.customer_support') }}</span>
            <h2 id="feedback-modal-title">{{ __('store.complaints_suggestions') }}</h2>
            <p>{{ __('store.feedback_modal_hint') }}</p>
            <form method="POST" action="{{ route('contact.store') }}" data-safe-submit>
                @csrf
                <input type="hidden" name="feedback_modal" value="1">
                @if(old('feedback_modal') && $errors->any())<div class="feedback-modal-errors" role="alert"><ul>@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div>@endif
                <label><span>{{ __('store.customer_name') }} *</span><input name="name" value="{{ old('feedback_modal') ? old('name') : '' }}" autocomplete="name" maxlength="120" required></label>
                <div class="feedback-contact-grid">
                    <label><span>{{ __('store.phone') }}</span><input name="phone" value="{{ old('feedback_modal') ? old('phone') : '' }}" autocomplete="tel" maxlength="40"></label>
                    <label><span>{{ __('store.email') }}</span><input type="email" name="email" value="{{ old('feedback_modal') ? old('email') : '' }}" autocomplete="email" maxlength="190"></label>
                </div>
                <label><span>{{ __('store.feedback_type') }}</span><select name="subject"><option value="{{ __('store.complaint') }}" @selected(old('feedback_modal') && old('subject') === __('store.complaint'))>{{ __('store.complaint') }}</option><option value="{{ __('store.suggestion') }}" @selected(old('feedback_modal') && old('subject') === __('store.suggestion'))>{{ __('store.suggestion') }}</option></select></label>
                <label><span>{{ __('store.message') }} *</span><textarea name="message" maxlength="3000" required>{{ old('feedback_modal') ? old('message') : '' }}</textarea></label>
                <button class="btn" type="submit" data-loading-label="{{ __('store.sending') }}">{{ __('store.send') }} <x-store-icon name="arrow" size="18"/></button>
            </form>
        </section>
    </div>

    <div class="product-quick-view" data-product-quick-view-modal data-error-text="{{ __('store.unable_load_product') }}" data-view-text="{{ __('store.view_full_details') }}" hidden>
        <button class="product-quick-view-overlay" type="button" data-quick-view-close aria-label="{{ __('store.close') }}"></button>
        <section class="product-quick-view-dialog" role="dialog" aria-modal="true" aria-labelledby="product-quick-view-title" tabindex="-1">
            <span class="product-quick-view-handle" aria-hidden="true"></span>
            <button class="product-quick-view-close" type="button" data-quick-view-close aria-label="{{ __('store.close') }}"><x-store-icon name="close" size="22" /></button>
            <div class="product-quick-view-loader" data-quick-view-loader data-loading-text="{{ __('store.loading_product') }}" role="status">{{ __('store.loading_product') }}</div>
            <div class="product-quick-view-content" data-quick-view-content></div>
        </section>
    </div>

    @if(!$preview || $storefrontPaymentMethods->isNotEmpty()) @include('partials.payment-method-info-modal') @endif

    @if($showCart)
    @include('partials.cart-drawer')
@endif

    @if($showCart && (!$preview || $cartMarket) && !request()->routeIs('checkout.*'))
    <button class="mobile-cart-bar" type="button" data-cart-open data-mobile-cart data-default-label="{{ __('store.view_cart') }}" @if($cartCount < 1) hidden @endif>
            <span><x-store-icon name="cart"/><b data-cart-count>{{ $cartCount }}</b></span>
            <strong data-mobile-cart-label role="status" aria-live="polite">{{ __('store.view_cart') }}</strong>
            <span data-cart-subtotal>@if($cartMarket)<bdi>{{ $marketHeaderSubtotal }}</bdi>@else{{ number_format($cartSubtotal, 2) }} {{ $storeSettings['currency'] ?? 'MAD' }}@endif</span>
        </button>
@endif

@if(! empty($storeSettings['whatsapp']))
        <a class="whatsapp-button" href="https://wa.me/{{ preg_replace('/\D+/', '', $storeSettings['whatsapp']) }}" target="_blank" rel="noopener" aria-label="{{ __('store.whatsapp') }}"><x-whatsapp-icon/></a>
    @endif
</body>
</html>
