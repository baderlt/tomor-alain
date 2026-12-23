@extends('layouts.store')

@section('body_class', 'catalog-page')

@php
    $isSearchPage = $isSearchPage ?? false;
    $pageTitle = $isSearchPage
        ? __('store.search_results')
        : ($category?->localized('seo_title') ?: $category?->localized('name') ?: __('store.products'));
    $title = $pageTitle;
    $description = $isSearchPage
        ? __('store.search_results_description')
        : ($category?->localized('seo_description') ?: $category?->localized('description'));
@endphp

@section('content')
<section class="catalog-section compact-catalog">
    <div class="catalog-category-shell" data-category-swiper>
        <div class="container">
            <nav class="catalog-category-nav" aria-label="{{ __('store.product_categories') }}">
                <div class="catalog-category-track" data-category-track tabindex="0">
                    @if($bestSellers->isNotEmpty())
                        <a class="catalog-category-item {{ !$category && !$isSearchPage ? 'active' : '' }}" href="{{ \App\Support\MarketLinks::route('products.index') }}#best-sellers" @if(!$category && !$isSearchPage) aria-current="location" @endif data-category-item data-category-target="best-sellers">
                            {{ __('store.best_sellers_nav') }}
                        </a>
                    @endif
                    @foreach($categories as $item)
                        @php($isActiveCategory = $category?->is($item))
                        <a class="catalog-category-item {{ $isActiveCategory ? 'active' : '' }}" href="{{ \App\Support\MarketLinks::route('products.index') }}#category-{{ $item->slug }}" @if($isActiveCategory) aria-current="location" @endif data-category-item data-category-target="category-{{ $item->slug }}">
                            {{ $item->localized('name') }}
                        </a>
                    @endforeach
                </div>
            </nav>
        </div>
    </div>

    <div class="container catalog-content">
        <h1 class="sr-only">{{ $pageTitle }}</h1>
        @if(($marketPreview ?? false) && $marketCurrency && ($isSearchPage || request()->hasAny(['price_min','price_max','sort']))) @include('partials.market-filter') @endif

        @if(!$isSearchPage && $bestSellers->isNotEmpty())
            <section class="catalog-best-sellers" id="best-sellers" aria-labelledby="best-sellers-title" data-catalog-section data-category-key="best-sellers">
                <header class="catalog-section-heading">
                    <span class="section-kicker">{{ __('store.customer_favorites') }}</span>
                    <h2 id="best-sellers-title">{{ __('store.best_sellers') }}</h2>
                    <p>{{ __('store.best_sellers_subtitle') }}</p>
                </header>
                <div class="catalog-best-grid">
                    @foreach($bestSellers as $bestSeller)
                        <x-catalog-best-seller-card :market-preview="$marketPreview ?? false" :market-can-buy="$marketCanBuy ?? false" :market-cart-preview="$marketCartPreview ?? false" :market-cart-can-edit="$marketCartCanEdit ?? false" :market-code="$marketCode ?? null" :market-cart-quote="$marketCartQuote ?? []" :offer="$marketOffers[$bestSeller->id] ?? null" :product="$bestSeller" :eager="$loop->first" :cart-items="$cartItems"/>
                    @endforeach
                </div>
            </section>
        @endif

        @if(!$category && !$isSearchPage)
        <section class="catalog-products" aria-label="{{ __('store.product_categories') }}">
            @forelse($categorySections as $section)
                <section class="catalog-category-section" id="category-{{ $section['category']->slug }}" aria-labelledby="category-title-{{ $section['category']->id }}" data-catalog-section data-category-key="category-{{ $section['category']->slug }}">
                    <header class="catalog-category-heading">
                        <div>
                            <span class="section-kicker">{{ __('store.product_category') }}</span>
                            <h2 id="category-title-{{ $section['category']->id }}">{{ $section['category']->localized('name') }}</h2>
                            @if($section['category']->localized('description'))<p>{{ $section['category']->localized('description') }}</p>@endif
                        </div>
                        <span>{{ __('store.product_count', ['count' => $section['products']->count()]) }}</span>
                    </header>
                    <div class="catalog-product-list">@foreach($section['products'] as $product)<x-catalog-product-row :market-preview="$marketPreview ?? false" :market-can-buy="$marketCanBuy ?? false" :market-cart-preview="$marketCartPreview ?? false" :market-cart-can-edit="$marketCartCanEdit ?? false" :market-code="$marketCode ?? null" :market-cart-quote="$marketCartQuote ?? []" :offer="$marketOffers[$product->id] ?? null" :product="$product" :cart-items="$cartItems"/>@endforeach</div>
                </section>
            @empty
                <div class="modern-empty-state"><span><x-store-icon name="search" size="30"/></span><h2>{{ __('store.no_products') }}</h2></div>
            @endforelse
        </section>
        @else
        <section class="catalog-products" aria-labelledby="catalog-products-title">
            <header class="catalog-list-heading">
                <div>
                    <span class="section-kicker">{{ $category ? __('store.selected_category') : __('store.search_results') }}</span>
                    <h2 id="catalog-products-title">{{ $pageTitle }}</h2>
                    @if($category?->localized('description'))<p>{{ $category->localized('description') }}</p>@endif
                </div>
                <span>{{ __('store.product_count', ['count' => $products->total()]) }}</span>
            </header>

        @if($products->isEmpty())
            <div class="modern-empty-state"><span><x-store-icon name="search" size="30"/></span><h2>{{ __('store.no_products') }}</h2><a class="btn" href="{{ \App\Support\MarketLinks::route('products.index') }}">{{ __('store.all_categories') }}</a></div>
        @else
            <div class="catalog-product-list">@foreach($products as $product)<x-catalog-product-row :market-preview="$marketPreview ?? false" :market-can-buy="$marketCanBuy ?? false" :market-cart-preview="$marketCartPreview ?? false" :market-cart-can-edit="$marketCartCanEdit ?? false" :market-code="$marketCode ?? null" :market-cart-quote="$marketCartQuote ?? []" :offer="$marketOffers[$product->id] ?? null" :product="$product" :cart-items="$cartItems"/>@endforeach</div>
            <div class="modern-pagination">{{ $products->links() }}</div>
        @endif
        </section>
        @endif
    </div>
</section>
@endsection
