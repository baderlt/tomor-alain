@extends('layouts.store')

@php
    $title = $product->localized('seo_title') ?: $product->localized('name');
    $description = $product->localized('seo_description') ?: \Illuminate\Support\Str::limit(strip_tags($product->localized('description') ?? ''), 155);
    $ogType = 'product';
    $ogImage = $product->images->first() ? asset('storage/'.$product->images->first()->path) : null;
    $variantGroups = $product->variant_groups ?? [];
    $initialVariant = $product->has_variants
        ? ($product->activeVariants->firstWhere('stock', '>', 0) ?? $product->activeVariants->first())
        : null;
    $initialPrice = $initialVariant?->current_price ?? $product->current_price;
    $initialOriginalPrice = $initialVariant?->price ?? $product->price;
    $initialHasPromo = $initialVariant
        ? filled($initialVariant->promo_price) && (float) $initialVariant->promo_price < (float) $initialVariant->price
        : ($product->promo_price && $product->promo_price < $product->price);
    $initialSku = $initialVariant?->sku ?? $product->sku;
    $initialImagePath = $initialVariant?->image ?: $product->images->first()?->path;
    $initialImage = $initialImagePath ? app(\App\Services\ImageService::class)->url($initialImagePath, 800) : null;
    $variantMatrix = $product->activeVariants->map(fn ($variant) => [
        'id' => $variant->id,
        'options' => $variant->option_values ?? [],
        'price' => number_format((float) $variant->current_price, 2).' '.($storeSettings['currency'] ?? 'MAD'),
        'numeric_price' => number_format((float) $variant->current_price, 2, '.', ''),
        'original_price' => number_format((float) $variant->price, 2).' '.($storeSettings['currency'] ?? 'MAD'),
        'has_promo' => filled($variant->promo_price) && (float) $variant->promo_price < (float) $variant->price,
        'sku' => $variant->sku,
        'image' => $variant->image ? app(\App\Services\ImageService::class)->url($variant->image, 800) : '',
        'stock' => $variant->stock,
    ])->values();
    $currencyCode = \App\Models\Setting::currencyCode();
    $schemaOffers = $product->has_variants && $product->activeVariants->isNotEmpty()
        ? $product->activeVariants->map(fn ($variant) => [
            '@'.'type' => 'Offer',
            'sku' => $variant->sku,
            'priceCurrency' => $currencyCode,
            'price' => (float) $variant->current_price,
            'availability' => $variant->stock > 0 ? 'https://schema.org/InStock' : 'https://schema.org/OutOfStock',
            'url' => route('products.show', $product),
        ])->values()->all()
        : [
            '@'.'type' => 'Offer',
            'priceCurrency' => $currencyCode,
            'price' => (float) $product->current_price,
            'availability' => $product->in_stock ? 'https://schema.org/InStock' : 'https://schema.org/OutOfStock',
            'url' => route('products.show', $product),
        ];
    $productStructuredData = [
        '@'.'context' => 'https://schema.org',
        '@'.'graph' => [
            array_filter([
                '@'.'type' => 'Product',
                'name' => $product->localized('name'),
                'description' => $description ?: null,
                'sku' => $product->sku,
                'image' => $product->images->map(fn ($image) => asset('storage/'.$image->path))->values()->all(),
                'offers' => $schemaOffers,
            ], fn ($value) => $value !== null && $value !== ''),
            [
                '@'.'type' => 'BreadcrumbList',
                'itemListElement' => [
                    ['@'.'type' => 'ListItem', 'position' => 1, 'name' => __('store.home'), 'item' => route('home')],
                    ['@'.'type' => 'ListItem', 'position' => 2, 'name' => $product->category->localized('name'), 'item' => route('categories.show', $product->category)],
                    ['@'.'type' => 'ListItem', 'position' => 3, 'name' => $product->localized('name'), 'item' => route('products.show', $product)],
                ],
            ],
        ],
    ];
@endphp

@push('head')
<script type="application/ld+json">{!! json_encode($productStructuredData, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) !!}</script>
@endpush

@section('content')
<div class="container modern-breadcrumbs product-breadcrumbs">
    <a href="{{ route('home') }}">{{ __('store.home') }}</a><span>/</span>
    <a href="{{ route('categories.show', $product->category) }}">{{ $product->category->localized('name') }}</a><span>/</span>
    <span>{{ $product->localized('name') }}</span>
</div>

<section class="container modern-product-detail">
    <div class="modern-gallery">
        <div class="modern-gallery-main">
            @if($initialImage || $product->images->first())
                <x-responsive-image :path="$initialImagePath" :alt="$product->localized('name')" :width="800" :height="800" :widths="[480, 800, 1200]" sizes="(max-width: 800px) 100vw, 50vw" loading="eager" fetchpriority="high" data-main-image data-product-image-fallback />
            @else
                <span class="product-placeholder">M</span>
            @endif
            @if($product->promo_price && $product->price > 0)<span class="detail-sale-badge">-{{ round((1 - $product->promo_price / $product->price) * 100) }}%</span>@endif
        </div>
        <div class="modern-thumbnails">
            @foreach($product->images as $image)
                <button class="{{ $loop->first ? 'active' : '' }}" type="button" data-gallery-image="{{ app(\App\Services\ImageService::class)->url($image->path, 800) }}" aria-label="{{ $product->localized('name') }} {{ $loop->iteration }}">
                    <x-responsive-image :path="$image->path" :alt="$image->localized('alt') ?: ''" :width="92" :height="92" :widths="[160]" sizes="92px" data-product-image-fallback />
                </button>
            @endforeach
        </div>
    </div>

    <div class="modern-product-info">
        <a class="product-category-label" href="{{ route('categories.show', $product->category) }}">{{ $product->category->localized('name') }}</a>
        <h1>{{ $product->localized('name') }}</h1>
        <p class="sku">{{ __('store.sku') }}: <span data-sku>{{ $initialSku }}</span></p>
        <div class="modern-detail-price">
            <del data-original-price @if(! $initialHasPromo) hidden @endif>{{ number_format((float) $initialOriginalPrice, 2) }} {{ $storeSettings['currency'] ?? 'MAD' }}</del>
            <strong data-price data-promo-price>{{ number_format((float) $initialPrice, 2) }} {{ $storeSettings['currency'] ?? 'MAD' }}</strong>
            @if($tabbySnippet)
                <div id="tabby-product-promo" class="tabby-snippet" data-tabby-snippet="promo" data-source="product"
                    data-price="{{ number_format((float) $initialPrice, 2, '.', '') }}" data-unit-price="{{ number_format((float) $initialPrice, 2, '.', '') }}" data-currency="AED"
                    data-lang="{{ app()->getLocale() === 'ar' ? 'ar' : 'en' }}" data-public-key="{{ $tabbySnippet['public_key'] }}"
                    data-merchant-code="{{ $tabbySnippet['merchant_code'] }}"></div>
            @endif
        </div>
        <p class="modern-stock {{ $product->in_stock ? 'available' : '' }}"><span></span>{{ $product->in_stock ? __('store.in_stock') : __('store.out_of_stock') }}</p>

        <form method="POST" action="{{ route('cart.store', $product) }}" class="modern-add-form" data-cart-add>
            @csrf
            @if($product->has_variants)
                @if($variantGroups !== [])
                    <div class="grouped-variant-picker modern-option-picker" data-grouped-variant-picker data-variants='@json($variantMatrix)' data-select-text="{{ __('store.select_variant') }}" data-unavailable-text="{{ __('store.combination_unavailable') }}">
                        <input type="hidden" name="variant_id" value="{{ $initialVariant?->id }}" data-selected-variant>
                        @foreach($variantGroups as $group)
                            @php
                                $groupKey = $group['key'] ?? '';
                                $groupName = $group['name_'.app()->getLocale()] ?? $group['name_ar'] ?? $group['name_en'] ?? $group['name_fr'] ?? $groupKey;
                            @endphp
                            <fieldset class="variant-option-group" data-product-option="{{ $groupKey }}">
                                <legend>{{ $groupName }}</legend>
                                <div class="variant-option-buttons">
                                    @foreach($group['values'] ?? [] as $value)
                                        @php
                                            $valueKey = $value['key'] ?? '';
                                            $selected = data_get($initialVariant?->option_values, $groupKey) === $valueKey;
                                        @endphp
                                        <button class="{{ $selected ? 'active' : '' }}" type="button" data-product-option-value="{{ $valueKey }}" aria-pressed="{{ $selected ? 'true' : 'false' }}">{{ $value['label_'.app()->getLocale()] ?? $value['label_ar'] ?? $value['label_en'] ?? $value['label_fr'] ?? $valueKey }}</button>
                                    @endforeach
                                </div>
                            </fieldset>
                        @endforeach
                        <small data-variant-message>{{ $initialVariant && $initialVariant->stock > 0 ? '' : __('store.select_variant') }}</small>
                    </div>
                @else
                    <div class="variant-picker-label">{{ __('store.variant') }}</div>
                    <div class="variant-options">
                        @foreach($product->activeVariants as $variant)
                            <label class="variant-chip {{ $variant->stock < 1 ? 'disabled' : '' }}">
                                <input type="radio" name="variant_id" value="{{ $variant->id }}" required @checked($initialVariant?->is($variant)) @disabled($variant->stock < 1) data-price="{{ number_format((float) $variant->current_price, 2) }} {{ $storeSettings['currency'] ?? 'MAD' }}" data-numeric-price="{{ number_format((float) $variant->current_price, 2, '.', '') }}" data-original-price="{{ number_format((float) $variant->price, 2) }} {{ $storeSettings['currency'] ?? 'MAD' }}" data-has-promo="{{ filled($variant->promo_price) && (float) $variant->promo_price < (float) $variant->price ? '1' : '0' }}" data-sku="{{ $variant->sku }}" data-image="{{ $variant->image ? asset('storage/'.$variant->image) : '' }}">
                                <span>{{ $variant->localized('name') }}</span>
                            </label>
                        @endforeach
                    </div>
                @endif
            @endif

            <div class="detail-buy-row">
                <label class="detail-quantity" for="quantity"><span>{{ __('store.quantity') }}</span><input id="quantity" type="number" name="quantity" value="1" min="1" max="100"></label>
                <div class="detail-purchase-actions">
                    <button class="btn btn-wide" data-add-cart-button data-purchase-button data-loading-label="{{ __('store.adding_to_cart') }}" @disabled(! $product->in_stock || ($product->has_variants && ! $initialVariant))><x-store-icon name="cart" size="19"/> {{ __('store.add_to_cart') }}</button>
                    <button class="btn btn-wide buy-now-button" name="buy_now" value="1" data-buy-now data-purchase-button data-loading-label="{{ __('store.opening_checkout') }}" data-checkout-url="{{ route('checkout.create') }}" @disabled(! $product->in_stock || ($product->has_variants && ! $initialVariant))>
                        <span class="buy-now-pulse" aria-hidden="true"></span>
                        <x-store-icon name="arrow" size="19"/> {{ __('store.buy_now') }}
                    </button>
                </div>
            </div>
        </form>

        @include('partials.payment-methods-strip', ['methods' => $storefrontPaymentMethods, 'context' => 'product'])

        @if(($shippingQuote['threshold'] ?? 0) > 0 || ($shippingQuote['free_cities'] ?? []) !== [])
            <div class="product-shipping-benefits">
                @if(($shippingQuote['threshold'] ?? 0) > 0)
                    <div><x-store-icon name="truck" size="21"/><span>{{ __('store.free_shipping_from', ['amount' => number_format($shippingQuote['threshold'], 2).' '.($storeSettings['currency'] ?? 'MAD')]) }}</span></div>
                @endif
                @if(($shippingQuote['free_cities'] ?? []) !== [])
                    <div><x-store-icon name="check" size="21"/><span>{{ __('store.free_shipping_cities', ['cities' => implode(', ', $shippingQuote['free_cities'])]) }}</span></div>
                @endif
            </div>
        @endif

        <div class="detail-reassurance">
            <div><x-store-icon name="truck"/><span><strong>{{ __('store.fast_delivery') }}</strong><small>{{ __('store.fast_delivery_text') }}</small></span></div>
            <div><x-store-icon name="shield"/><span><strong>{{ __('store.secure_order') }}</strong><small>{{ __('store.secure_order_text') }}</small></span></div>
        </div>

        <div class="modern-description"><h2>{{ __('store.details') }}</h2><p>{!! nl2br(e($product->localized('description'))) !!}</p></div>
    </div>
</section>

@if($related->isNotEmpty())
<section class="home-section related-section">
    <div class="container">
        <header class="modern-section-heading"><div><span class="section-kicker">{{ __('store.selected_for_you') }}</span><h2>{{ __('store.related_products') }}</h2></div></header>
        <div class="modern-product-grid">@foreach($related as $item)<x-product-card :product="$item" :cart-items="$cartItems"/>@endforeach</div>
    </div>
</section>
@endif
@endsection
