@extends('layouts.store')

@php
    $title = $product->localized('seo_title') ?: $product->localized('name');
    $description = $product->localized('seo_description') ?: \Illuminate\Support\Str::limit(strip_tags($product->localized('description') ?? ''), 155);
    $ogType = 'product';
    $ogImage = $product->images->first() ? asset('storage/'.$product->images->first()->path) : null;
    $variantGroups = $product->variant_groups ?? [];
    $marketPreview = $marketPreview ?? false;
    $offer = $marketOffers[$product->id] ?? [];
    $hasMarketPrice = (bool) ($offer['available'] ?? false);
    $canSubmit = ! $marketPreview || ((($marketCartPreview ?? false) ? ($marketCartCanEdit ?? false) : ($marketCanBuy ?? false)) && $hasMarketPrice && ($offer['in_stock'] ?? false));
    if ($marketPreview) {
        $currency = $offer['currency'] ?? null;
        $firstId = $offer['display_variant_id'] ?? $offer['variant_id'] ?? null;
        if ($firstId === null && $product->has_variants && $hasMarketPrice) {
            // Out-of-stock quoted variants can still be inspected, but not purchased.
            foreach (($offer['variants'] ?? []) as $id => $row) {
                if ($row['available'] && $row['current_price'] === $offer['current_price']) { $firstId = $id; break; }
            }
        }
        $initialVariant = $firstId === null ? null : $product->activeVariants->firstWhere('id', $firstId);
        $initialPrice = $hasMarketPrice ? $offer['current_price'] : null;
        $initialOriginalPrice = $hasMarketPrice ? $offer['price'] : null;
        $initialHasPromo = $hasMarketPrice && $offer['promo_price'] !== null;
        $initialSku = $initialVariant?->sku ?? $product->sku;
        $initialImagePath = $initialVariant?->image ?: $product->images->first()?->path;
        $initialImage = $initialImagePath ? app(\App\Services\ImageService::class)->url($initialImagePath, 800) : null;
        $initialText = $hasMarketPrice ? $initialPrice.' '.$currency : __('store-market.unavailable');
        $originalText = $initialHasPromo ? $initialOriginalPrice.' '.$currency : '';
        $stockText = ! $hasMarketPrice ? __('store-market.unavailable') : (($offer['in_stock'] ?? false) ? __('store.in_stock') : __('store.out_of_stock'));
        $variantMatrix = $product->activeVariants->map(function ($v) use ($offer) {
            $choice = $offer['variants'][$v->id] ?? [];
            $priced = (bool) ($choice['available'] ?? false);
            return [
                'id' => $v->id, 'options' => $v->option_values ?? [], 'available' => $priced,
                'price' => $priced ? $choice['current_price'].' '.$choice['currency'] : __('store-market.unavailable'),
                'numeric_price' => $priced ? $choice['current_price'] : null,
                'original_price' => $priced ? $choice['price'].' '.$choice['currency'] : '',
                'has_promo' => $priced && $choice['promo_price'] !== null,
                'sku' => $v->sku, 'image' => $v->image ? app(\App\Services\ImageService::class)->url($v->image, 800) : '',
                'stock' => (int) $v->stock,
            ];
        })->values();
        $byVariant = $variantMatrix->keyBy('id');
        $makeSchema = fn ($quote, $sku, $stock) => [
            '@'.'type' => 'Offer', 'sku' => $sku, 'priceCurrency' => $quote['currency'],
            'price' => $quote['current_price'], 'availability' => $stock > 0 ? 'https://schema.org/InStock' : 'https://schema.org/OutOfStock',
            'url' => \App\Support\MarketLinks::route('products.show', $product),
        ];
        $schemaOffers = $product->has_variants
            ? $product->activeVariants->filter(fn ($v) => $offer['variants'][$v->id]['available'] ?? false)
                ->map(fn ($v) => $makeSchema($offer['variants'][$v->id], $v->sku, $v->stock))->values()->all()
            : ($hasMarketPrice ? $makeSchema($offer, $product->sku, $product->stock) : null);
        if ($schemaOffers === []) { $schemaOffers = null; }
    } else {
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
                'url' => \App\Support\MarketLinks::route('products.show', $product),
            ])->values()->all()
            : [
                '@'.'type' => 'Offer',
                'priceCurrency' => $currencyCode,
                'price' => (float) $product->current_price,
                'availability' => $product->in_stock ? 'https://schema.org/InStock' : 'https://schema.org/OutOfStock',
                'url' => \App\Support\MarketLinks::route('products.show', $product),
            ];
    }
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
                    ['@'.'type' => 'ListItem', 'position' => 1, 'name' => __('store.home'), 'item' => \App\Support\MarketLinks::route('home')],
                    ['@'.'type' => 'ListItem', 'position' => 2, 'name' => $product->category->localized('name'), 'item' => \App\Support\MarketLinks::route('categories.show', $product->category)],
                    ['@'.'type' => 'ListItem', 'position' => 3, 'name' => $product->localized('name'), 'item' => \App\Support\MarketLinks::route('products.show', $product)],
                ],
            ],
        ],
    ];
@endphp

@push('head')
<script type="application/ld+json">{!! json_encode($productStructuredData, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) !!}</script>
@endpush

@section('content')
<div class="container modern-breadcrumbs product-breadcrumbs">
    <a href="{{ \App\Support\MarketLinks::route('home') }}">{{ __('store.home') }}</a><span>/</span>
    <a href="{{ \App\Support\MarketLinks::route('categories.show', $product->category) }}">{{ $product->category->localized('name') }}</a><span>/</span>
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
            @if($marketPreview && ! $product->has_variants && $initialHasPromo && (float) $initialOriginalPrice > 0)
                <span class="detail-sale-badge">-{{ round((1 - (float) $initialPrice / (float) $initialOriginalPrice) * 100) }}%</span>
            @elseif(! $marketPreview && $product->promo_price && $product->price > 0)<span class="detail-sale-badge">-{{ round((1 - $product->promo_price / $product->price) * 100) }}%</span>@endif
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
        <a class="product-category-label" href="{{ \App\Support\MarketLinks::route('categories.show', $product->category) }}">{{ $product->category->localized('name') }}</a>
        <h1>{{ $product->localized('name') }}</h1>
        <p class="sku">{{ __('store.sku') }}: <span data-sku>{{ $initialSku }}</span></p>
        <div class="modern-detail-price">
            <del data-original-price @if(! $initialHasPromo) hidden @endif>@if($marketPreview)<bdi>{{ $originalText }}</bdi>@else{{ number_format((float) $initialOriginalPrice, 2) }} {{ $storeSettings['currency'] ?? 'MAD' }}@endif</del>
            <strong data-price data-promo-price>@if($marketPreview)<bdi>{{ $initialText }}</bdi>@else{{ number_format((float) $initialPrice, 2) }} {{ $storeSettings['currency'] ?? 'MAD' }}@endif</strong>
            @if(! $marketPreview && $tabbySnippet)
                <div id="tabby-product-promo" class="tabby-snippet" data-tabby-snippet="promo" data-source="product"
                    data-price="{{ number_format((float) $initialPrice, 2, '.', '') }}" data-unit-price="{{ number_format((float) $initialPrice, 2, '.', '') }}" data-currency="AED"
                    data-lang="{{ app()->getLocale() === 'ar' ? 'ar' : 'en' }}" data-public-key="{{ $tabbySnippet['public_key'] }}"
                    data-merchant-code="{{ $tabbySnippet['merchant_code'] }}"></div>
            @endif
        </div>
        @if($marketPreview)
        <p class="modern-stock {{ ($offer['in_stock'] ?? false) ? 'available' : '' }}">
            <span aria-hidden="true"></span><b data-market-stock-label data-in-stock="{{ __('store.in_stock') }}" data-out-of-stock="{{ __('store.out_of_stock') }}">{{ $stockText }}</b>
        </p>
        @else
        <p class="modern-stock {{ $product->in_stock ? 'available' : '' }}"><span></span>{{ $product->in_stock ? __('store.in_stock') : __('store.out_of_stock') }}</p>
        @endif

        @if($canSubmit)
        <form method="POST" action="{{ \App\Support\MarketLinks::route('cart.store', $product) }}" class="modern-add-form" data-cart-add>
            @csrf
            @include('partials.market-cart-marker')
        @else
        <div class="modern-add-form" data-market-browse-only>
        @endif
            @if($product->has_variants)
                @if($variantGroups !== [])
                    <div class="grouped-variant-picker modern-option-picker" data-grouped-variant-picker @if($marketPreview)data-market-unavailable="{{ __('store-market.unavailable') }}"@endif data-variants='@json($variantMatrix)' data-select-text="{{ __('store.select_variant') }}" data-unavailable-text="{{ __('store.combination_unavailable') }}">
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
                                @if($marketPreview)
                                    @php($row = $byVariant[$variant->id])
                                    <input type="radio" name="variant_id" value="{{ $variant->id }}" required @checked($initialVariant?->is($variant))
                                        data-market-available="{{ $row['available'] ? '1' : '0' }}" data-market-stock="{{ $variant->stock > 0 ? '1' : '0' }}"
                                        data-price="{{ $row['price'] }}" data-numeric-price="{{ $row['numeric_price'] }}" data-original-price="{{ $row['original_price'] }}"
                                        data-has-promo="{{ $row['has_promo'] ? '1' : '0' }}" data-sku="{{ $row['sku'] }}" data-image="{{ $row['image'] }}"
                                        @disabled(! $row['available'] || ($canSubmit && $variant->stock < 1))>
                                @else
                                <input type="radio" name="variant_id" value="{{ $variant->id }}" required @checked($initialVariant?->is($variant)) @disabled($variant->stock < 1) data-price="{{ number_format((float) $variant->current_price, 2) }} {{ $storeSettings['currency'] ?? 'MAD' }}" data-numeric-price="{{ number_format((float) $variant->current_price, 2, '.', '') }}" data-original-price="{{ number_format((float) $variant->price, 2) }} {{ $storeSettings['currency'] ?? 'MAD' }}" data-has-promo="{{ filled($variant->promo_price) && (float) $variant->promo_price < (float) $variant->price ? '1' : '0' }}" data-sku="{{ $variant->sku }}" data-image="{{ $variant->image ? asset('storage/'.$variant->image) : '' }}">
                                @endif
                                <span>{{ $variant->localized('name') }}@if($marketPreview && ! $row['available']) · {{ __('store-market.unavailable') }}@endif</span>
                            </label>
                        @endforeach
                    </div>
                @endif
            @endif

            @if($canSubmit)
            <div class="detail-buy-row">
                <label class="detail-quantity" for="quantity"><span>{{ __('store.quantity') }}</span><input id="quantity" type="number" name="quantity" value="1" min="1" max="100"></label>
                <div class="detail-purchase-actions">
                    <button class="btn btn-wide" data-add-cart-button data-purchase-button data-loading-label="{{ __('store.adding_to_cart') }}" @disabled(! ($marketPreview ? ($offer['in_stock'] ?? false) : $product->in_stock) || ($product->has_variants && ! $initialVariant))><x-store-icon name="cart" size="19"/> {{ __('store.add_to_cart') }}</button>
                    @if(!\App\Services\Storefront\MarketPreview::publicCatalogEnabled() && (!($marketCartPreview ?? false) || ($marketCheckoutPreview ?? false) || (($marketCanBuy ?? false) && ($marketCartQuote['available'] ?? false))))
                    <button class="btn btn-wide buy-now-button" name="buy_now" value="1" data-buy-now data-purchase-button data-loading-label="{{ __('store.opening_checkout') }}" data-checkout-url="{{ \App\Support\MarketLinks::route('checkout.create') }}" @disabled(! ($marketPreview ? ($offer['in_stock'] ?? false) : $product->in_stock) || ($product->has_variants && ! $initialVariant))>
                        <span class="buy-now-pulse" aria-hidden="true"></span>
                        <x-store-icon name="arrow" size="19"/> {{ __('store.buy_now') }}
                    </button>
                    @endif
                </div>
            </div>
            @else
                <small class="market-preview-note">{{ ($marketCartPreview ?? false) ? ((!($marketCartCanEdit ?? false)) ? __('store-cart-market.choose_before_add') : (($offer['available'] ?? false) ? __('store.out_of_stock') : __('store-market.unavailable'))) : __('store-market.preview_note') }}</small>
            @endif
        @if($canSubmit)</form>@else</div>@endif

        @if($storefrontPaymentMethods->isNotEmpty())
            @include('partials.payment-methods-strip', ['methods' => $storefrontPaymentMethods, 'context' => 'product'])
        @endif

        @if((($shippingQuote['threshold'] ?? 0) > 0 || ($shippingQuote['free_cities'] ?? []) !== []))
            <div class="product-shipping-benefits">
                @if(($shippingQuote['threshold'] ?? 0) > 0)
                    <div><x-store-icon name="truck" size="21"/><span>{{ __('store.free_shipping_from', ['amount' => $marketPreview ? $shippingQuote['threshold'].' '.$marketCurrency : number_format($shippingQuote['threshold'], 2).' '.($storeSettings['currency'] ?? 'MAD')]) }}</span></div>
                @endif
                @if(($shippingQuote['free_cities'] ?? []) !== [])
                    <div><x-store-icon name="check" size="21"/><span>{{ __('store.free_shipping_cities', ['cities' => implode(', ', $shippingQuote['free_cities'])]) }}</span></div>
                @endif
            </div>
        @endif

        @if(! $marketPreview || $canSubmit)
        <div class="detail-reassurance">
            <div><x-store-icon name="truck"/><span><strong>{{ __('store.fast_delivery') }}</strong><small>{{ __('store.fast_delivery_text') }}</small></span></div>
            <div><x-store-icon name="shield"/><span><strong>{{ __('store.secure_order') }}</strong><small>{{ __('store.secure_order_text') }}</small></span></div>
        </div>

        @endif
        <div class="modern-description"><h2>{{ __('store.details') }}</h2><p>{!! nl2br(e($product->localized('description'))) !!}</p></div>
    </div>
</section>

@if($related->isNotEmpty())
<section class="home-section related-section">
    <div class="container">
        <header class="modern-section-heading"><div><span class="section-kicker">{{ __('store.selected_for_you') }}</span><h2>{{ __('store.related_products') }}</h2></div></header>
        <div class="modern-product-grid">@foreach($related as $item)<x-product-card :product="$item" :cart-items="$cartItems" :market-preview="$marketPreview" :market-can-buy="$marketCanBuy ?? false" :market-cart-preview="$marketCartPreview ?? false" :market-cart-can-edit="$marketCartCanEdit ?? false" :market-code="$marketCode ?? null" :market-cart-quote="$marketCartQuote ?? []" :offer="$marketOffers[$item->id] ?? null"/>@endforeach</div>
    </div>
</section>
@endif
@endsection
