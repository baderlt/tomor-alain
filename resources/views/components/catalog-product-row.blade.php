@props(['product', 'cartItems' => [], 'marketPreview' => false, 'offer' => null, 'marketCanBuy' => false, 'marketCartPreview' => false, 'marketCartCanEdit' => false, 'marketCode' => null, 'marketCartQuote' => []])
@php
    $canBuy = !$marketPreview || (($marketCartPreview ? $marketCartCanEdit : $marketCanBuy) && ($offer['available'] ?? false));
    $currency = $marketPreview ? ($offer['currency'] ?? null) : $storeSettings['currency'] ?? \App\Models\Setting::valueOf('currency', 'MAD');
    $hasDiscount = !$marketPreview && $product->promo_price && (float) $product->promo_price > 0 && (float) $product->promo_price < (float) $product->price;
    $quickAddVariant = !$marketPreview && $product->has_variants ? $product->quickAddVariant : null;
    $marketSale = $marketPreview && ! $product->has_variants && ($offer['promo_price'] ?? null) !== null && ($offer['price'] ?? 0) > 0;
    $cartQuantity = (int) collect($cartItems)->sum(
        fn (array $item) => ($item['product'] ?? null)?->is($product) ? $item['quantity'] : 0
    );
@endphp

<article class="catalog-product-row">
    <a class="catalog-row-media" href="{{ \App\Support\MarketLinks::route('products.show', $product) }}" data-product-quick-view data-quick-view-url="{{ \App\Support\MarketLinks::route('products.quick-view', $product) }}" aria-haspopup="dialog" aria-label="{{ __('store.quick_view') }}: {{ $product->localized('name') }}">
        @if($product->primaryImage)
            <x-responsive-image
                :path="$product->primaryImage->path"
                :alt="$product->primaryImage->localized('alt') ?: $product->localized('name')"
                :width="480"
                :height="480"
                :widths="[160, 480, 800]"
                sizes="(max-width: 700px) 36vw, 260px"
                data-product-image-fallback
            />
        @else
            <span class="product-placeholder" aria-hidden="true">M</span>
        @endif
        @if($marketSale)<span class="product-sale-badge">-{{ round((1 - $offer['promo_price'] / $offer['price']) * 100) }}%</span>
        @elseif($hasDiscount)<span class="product-sale-badge">-{{ round((1 - $product->promo_price / $product->price) * 100) }}%</span>@endif
    </a>

    <div class="catalog-row-copy" data-product-quick-view data-quick-view-url="{{ \App\Support\MarketLinks::route('products.quick-view', $product) }}" data-product-url="{{ \App\Support\MarketLinks::route('products.show', $product) }}">
        <a class="product-category-label" href="{{ $product->category ? \App\Support\MarketLinks::route('categories.show', $product->category) : \App\Support\MarketLinks::route('products.index') }}">{{ $product->category?->localized('name') }}</a>
        <h3><a href="{{ \App\Support\MarketLinks::route('products.show', $product) }}" data-product-quick-view data-quick-view-url="{{ \App\Support\MarketLinks::route('products.quick-view', $product) }}" aria-haspopup="dialog">{{ $product->localized('name') }}</a></h3>
        @if($product->localized('description'))
            <p>{{ $product->localized('description') }}</p>
        @endif
        <div class="catalog-row-footer">
            <div class="catalog-price">
                @if($marketPreview)
                    @include('partials.market-card-price')
                @else
                @if($hasDiscount)<del>{{ number_format((float) $product->price, 2) }} {{ $currency }}</del>@endif
                <strong>{{ number_format((float) $product->current_price, 2) }} {{ $currency }}</strong>
                @endif
            </div>
            @if(!$canBuy)
                @if(($offer['available'] ?? false) && $product->has_variants)
                    <a class="text-button" href="{{ \App\Support\MarketLinks::route('products.show', $product) }}" data-product-quick-view data-quick-view-url="{{ \App\Support\MarketLinks::route('products.quick-view', $product) }}" aria-haspopup="dialog">{{ __('store.choose_options') }}</a>
                @endif
            @elseif($marketPreview ? ($offer['in_stock'] ?? false) : $product->in_stock)
                <form method="POST" action="{{ \App\Support\MarketLinks::route('cart.store', $product) }}" data-cart-add>
                    @csrf
                        @include('partials.market-cart-marker')
                    <input type="hidden" name="quantity" value="1">
                    @if($marketPreview && ($offer['variant_id'] ?? null))<input type="hidden" name="variant_id" value="{{ $offer['variant_id'] }}">@elseif($quickAddVariant)<input type="hidden" name="variant_id" value="{{ $quickAddVariant->id }}">@endif
                    <button class="catalog-row-action" type="submit" aria-label="{{ __('store.add_to_cart') }}: {{ $product->localized('name') }}">
                        <x-store-icon class="catalog-row-action-desktop-icon" name="cart" size="16"/>
                        <span class="catalog-row-action-label">{{ __('store.add_to_cart') }}</span>
                        <x-store-icon class="catalog-row-action-plus" name="plus" size="18"/>
                        <span class="catalog-row-action-count" data-cart-product-count="{{ $product->id }}" @if($cartQuantity < 1) hidden @endif>{{ $cartQuantity }}</span>
                    </button>
                </form>
            @else
                <span class="catalog-row-action disabled">{{ __('store.out_of_stock') }}</span>
            @endif
        </div>
    </div>
</article>
