@extends('layouts.store')

@php
    $locale = app()->getLocale();
    $heroTitle = $storeSettings["hero_title_{$locale}"] ?? __('store.shop_now');
    $heroSubtitle = $storeSettings["hero_subtitle_{$locale}"] ?? '';
@endphp

@if($banners->isNotEmpty())
    @push('preload')
        <link rel="preload" as="image" href="{{ app(\App\Services\ImageService::class)->url($banners->first()->mobile_image ?: $banners->first()->desktop_image, 640) }}" imagesrcset="{{ app(\App\Services\ImageService::class)->srcset($banners->first()->mobile_image ?: $banners->first()->desktop_image, [640]) }}" imagesizes="100vw" media="(max-width: 700px)" fetchpriority="high">
        <link rel="preload" as="image" href="{{ app(\App\Services\ImageService::class)->url($banners->first()->desktop_image, 1920) }}" imagesrcset="{{ app(\App\Services\ImageService::class)->srcset($banners->first()->desktop_image, [640, 1200, 1920]) }}" imagesizes="100vw" media="(min-width: 701px)" fetchpriority="high">
    @endpush
@endif

@section('content')
<section class="premium-hero" aria-label="{{ __('store.new_collection') }}">
    @if($banners->isNotEmpty())
        <div class="premium-slider" data-slider>
            <div class="premium-slides">
                @foreach($banners as $banner)
                    <article class="premium-slide {{ $loop->first ? 'active' : '' }}" data-slide aria-hidden="{{ $loop->first ? 'false' : 'true' }}" @if(! $loop->first) inert @endif>
                        <picture>
                            <source media="(max-width: 700px)" @if($loop->first) srcset="{{ app(\App\Services\ImageService::class)->srcset($banner->mobile_image ?: $banner->desktop_image, [640]) }}" @else data-srcset="{{ app(\App\Services\ImageService::class)->srcset($banner->mobile_image ?: $banner->desktop_image, [640]) }}" @endif sizes="100vw">
                            @if($loop->first)
                                <img src="{{ app(\App\Services\ImageService::class)->url($banner->desktop_image, 1920) }}" srcset="{{ app(\App\Services\ImageService::class)->srcset($banner->desktop_image, [640, 1200, 1920]) }}" sizes="100vw" alt="{{ $banner->localized('title') ?: $siteName ?? '' }}" width="1600" height="700" decoding="async" loading="eager" fetchpriority="high">
                            @else
                                <img src="data:image/gif;base64,R0lGODlhAQABAAD/ACwAAAAAAQABAAACADs=" data-src="{{ app(\App\Services\ImageService::class)->url($banner->desktop_image, 1920) }}" data-srcset="{{ app(\App\Services\ImageService::class)->srcset($banner->desktop_image, [640, 1200, 1920]) }}" sizes="100vw" alt="{{ $banner->localized('title') ?: $siteName ?? '' }}" width="1600" height="700" decoding="async" loading="lazy" fetchpriority="low">
                            @endif
                        </picture>
                        <div class="premium-slide-shade"></div>
                        <div class="container premium-slide-content">
                            <span class="section-kicker">{{ __('store.new_collection') }}</span>
                            @if($loop->first)
                                <h1 class="premium-slide-title">{{ $banner->localized('title') ?: $heroTitle }}</h1>
                            @else
                                <h2 class="premium-slide-title">{{ $banner->localized('title') ?: $heroTitle }}</h2>
                            @endif
                            <p>{{ $banner->localized('subtitle') ?: $heroSubtitle }}</p>
                            <div class="hero-actions">
                                <a class="btn" href="{{ $banner->button_link ?: \App\Support\MarketLinks::route('products.index') }}">{{ $banner->localized('button_text') ?: __('store.discover_collection') }} <x-store-icon name="arrow" size="18"/></a>
                                <a class="hero-secondary-link" href="{{ \App\Support\MarketLinks::route('products.index') }}">{{ __('store.products') }}</a>
                            </div>
                        </div>
                    </article>
                @endforeach
            </div>
            @if($banners->count() > 1)
                <div class="container slider-controls">
                    <div class="slider-dots">
                        @foreach($banners as $banner)<button type="button" class="{{ $loop->first ? 'active' : '' }}" data-slide-dot="{{ $loop->index }}" aria-label="Slide {{ $loop->iteration }}" aria-pressed="{{ $loop->first ? 'true' : 'false' }}"></button>@endforeach
                    </div>
                    <div class="slider-arrows">
                        <button type="button" data-slider-prev aria-label="Previous slide"><x-store-icon name="chevron-left"/></button>
                        <button type="button" data-slider-next aria-label="Next slide"><x-store-icon name="chevron-right"/></button>
                    </div>
                </div>
            @endif
        </div>
    @else
        <div class="hero-fallback-modern">
            <div class="hero-orb one"></div><div class="hero-orb two"></div>
            <div class="container">
                <div class="hero-fallback-content">
                    <span class="section-kicker">{{ __('store.new_collection') }}</span>
                    <h1>{{ $heroTitle }}</h1>
                    <p>{{ $heroSubtitle }}</p>
                    <a class="btn" href="{{ \App\Support\MarketLinks::route('products.index') }}">{{ __('store.shop_now') }} <x-store-icon name="arrow" size="18"/></a>
                </div>
            </div>
        </div>
    @endif
</section>

@if($categories->isNotEmpty() && ($categorySection = $sections->firstWhere('key', 'categories')))
<section class="home-section category-section">
    <div class="container">
        <header class="modern-section-heading">
            <div><span class="section-kicker">{{ __('store.collection_label') }}</span><h2>{{ $categorySection->localized('title') ?: __('store.browse_categories') }}</h2></div>
            <a href="{{ \App\Support\MarketLinks::route('products.index') }}">{{ __('store.all_categories') }} <x-store-icon name="arrow" size="17"/></a>
        </header>
        <div class="modern-category-grid">
            @foreach($categories as $category)
                <a class="modern-category-card" href="{{ \App\Support\MarketLinks::route('products.index') }}#category-{{ $category->slug }}">
                    <div class="modern-category-media">
                        @if($category->image)
                            <x-responsive-image :path="$category->image" :alt="$category->localized('name')" :width="480" :height="388" :widths="[160, 480, 800]" sizes="(max-width: 560px) 46vw, (max-width: 1080px) 50vw, 300px" />
                        @else
                            <span aria-hidden="true">M</span>
                        @endif
                    </div>
                    <div class="modern-category-copy">
                        <div><h3>{{ $category->localized('name') }}</h3><small>{{ __('store.product_count', ['count' => $category->products_count]) }}</small></div>
                        <span><x-store-icon name="arrow" size="18"/></span>
                    </div>
                </a>
            @endforeach
        </div>
    </div>
</section>
@endif

@if($featuredProducts->isNotEmpty() && ($featuredSection = $sections->firstWhere('key', 'featured')))
<section class="home-section featured-section">
    <div class="container">
        <header class="modern-section-heading">
            <div><span class="section-kicker">{{ __('store.selected_for_you') }}</span><h2>{{ __('store.best_sellers') }}</h2></div>
            <a href="{{ \App\Support\MarketLinks::route('products.index') }}">{{ __('store.products') }} <x-store-icon name="arrow" size="17"/></a>
        </header>
        <div class="modern-product-grid">@foreach($featuredProducts as $product)<x-product-card :market-preview="$marketPreview ?? false" :market-can-buy="$marketCanBuy ?? false" :market-cart-preview="$marketCartPreview ?? false" :market-cart-can-edit="$marketCartCanEdit ?? false" :market-code="$marketCode ?? null" :market-cart-quote="$marketCartQuote ?? []" :offer="$marketOffers[$product->id] ?? null" :product="$product" :cart-items="$cartItems"/>@endforeach</div>
    </div>
</section>
@endif

<section class="editorial-banner" aria-label="{{ __('store.quality_products') }}">
    <div class="container editorial-banner-list">
        @forelse($middleBanners as $middleBanner)
            <article class="editorial-banner-inner editorial-banner-managed">
                <picture class="editorial-banner-media">
                    <source media="(max-width: 700px)" srcset="{{ app(\App\Services\ImageService::class)->srcset($middleBanner->mobile_image ?: $middleBanner->desktop_image, [640]) }}" sizes="100vw">
                    <img src="{{ app(\App\Services\ImageService::class)->url($middleBanner->desktop_image, 1920) }}" srcset="{{ app(\App\Services\ImageService::class)->srcset($middleBanner->desktop_image, [640, 1200, 1920]) }}" sizes="(max-width: 1180px) calc(100vw - 32px), 1180px" alt="{{ $middleBanner->localized('title') }}" width="1600" height="500" loading="lazy" decoding="async">
                </picture>
                <span class="editorial-banner-shade" aria-hidden="true"></span>
                <div class="editorial-banner-content">
                    <div>
                        @if($middleBanner->localized('title'))<h2>{{ $middleBanner->localized('title') }}</h2>@endif
                        @if($middleBanner->localized('subtitle'))<p>{{ $middleBanner->localized('subtitle') }}</p>@endif
                    </div>
                    @if($middleBanner->button_link || $middleBanner->localized('button_text'))
                        <a class="btn btn-light" href="{{ $middleBanner->button_link ?: \App\Support\MarketLinks::route('products.index') }}">{{ $middleBanner->localized('button_text') ?: __('store.discover_collection') }} <x-store-icon name="arrow" size="18"/></a>
                    @endif
                </div>
            </article>
        @empty
            <div class="editorial-banner-inner">
                <div><span class="section-kicker">{{ __('store.quality_products') }}</span><h2>{{ $heroTitle }}</h2><p>{{ $heroSubtitle ?: __('store.quality_products_text') }}</p></div>
                <a class="btn btn-light" href="{{ \App\Support\MarketLinks::route('products.index') }}">{{ __('store.discover_collection') }} <x-store-icon name="arrow" size="18"/></a>
            </div>
        @endforelse
    </div>
</section>

@if(!($marketPreview ?? false) && $storefrontHomePaymentMethods->isNotEmpty())
    <section class="container store-payment-home-section">
        @include('partials.payment-methods-strip', ['methods' => $storefrontHomePaymentMethods, 'context' => 'home'])
    </section>
@endif

{{-- Temporarily hidden: restore the latestProducts query in HomeController before enabling this section.
@if($latestSection = $sections->firstWhere('key', 'latest'))
<section class="home-section latest-section">
    <div class="container">
        <header class="modern-section-heading">
            <div><span class="section-kicker">{{ __('store.new_collection') }}</span><h2>{{ $latestSection->localized('title') ?: __('store.latest') }}</h2></div>
            <a href="{{ \App\Support\MarketLinks::route('products.index', ['sort' => 'newest']) }}">{{ __('store.products') }} <x-store-icon name="arrow" size="17"/></a>
        </header>
        <div class="modern-product-grid">@foreach($latestProducts as $product)<x-product-card :market-preview="$marketPreview ?? false" :market-can-buy="$marketCanBuy ?? false" :market-cart-preview="$marketCartPreview ?? false" :market-cart-can-edit="$marketCartCanEdit ?? false" :market-code="$marketCode ?? null" :market-cart-quote="$marketCartQuote ?? []" :offer="$marketOffers[$product->id] ?? null" :product="$product" :cart-items="$cartItems"/>@endforeach</div>
    </div>
</section>
@endif
--}}
@endsection
