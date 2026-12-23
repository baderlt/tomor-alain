@props(['product', 'cartItems' => [], 'marketPreview' => false, 'offer' => null, 'marketCanBuy' => false, 'marketCartPreview' => false, 'marketCartCanEdit' => false, 'marketCode' => null, 'marketCartQuote' => []])
@php
    $canBuy = !$marketPreview || (($marketCartPreview ? $marketCartCanEdit : $marketCanBuy) && ($offer['available'] ?? false));
    $currency = $marketPreview ? ($offer['currency'] ?? null) : \App\Models\Setting::valueOf('currency', 'MAD');
    $marketSale = $marketPreview && ! $product->has_variants && ($offer['promo_price'] ?? null) !== null && ($offer['price'] ?? 0) > 0;
    $cartQuantity = (int) collect($cartItems)->sum(
        fn (array $item) => ($item['product'] ?? null)?->is($product) ? $item['quantity'] : 0
    );
@endphp

<article class="modern-product-card">
    <a class="modern-product-media" href="{{ \App\Support\MarketLinks::route('products.show', $product) }}" data-product-quick-view data-quick-view-url="{{ \App\Support\MarketLinks::route('products.quick-view', $product) }}" aria-haspopup="dialog" aria-label="{{ __('store.quick_view') }}: {{ $product->localized('name') }}">
        @if($product->primaryImage)
            <x-responsive-image :path="$product->primaryImage->path" :alt="$product->primaryImage->localized('alt') ?: $product->localized('name')" :width="480" :height="480" :widths="[160, 480, 800]" sizes="(max-width: 700px) 50vw, 280px" data-product-image-fallback />
        @else
            <span class="product-placeholder" aria-hidden="true">M</span>
        @endif
        @if($marketSale)<span class="product-sale-badge">-{{ round((1 - $offer['promo_price'] / $offer['price']) * 100) }}%</span>
        @elseif(!$marketPreview && $product->promo_price && $product->price > 0)<span class="product-sale-badge">-{{ round((1 - $product->promo_price / $product->price) * 100) }}%</span>@endif
        @if($product->is_featured)<span class="product-featured-badge"><x-store-icon name="star" size="13"/> {{ __('store.featured_badge') }}</span>@endif
    </a>
    <div class="modern-product-body">
        <a class="product-category-label" href="{{ $product->category ? \App\Support\MarketLinks::route('categories.show', $product->category) : \App\Support\MarketLinks::route('products.index') }}" aria-label="{{ __('store.categories') }}: {{ $product->category?->localized('name') }}">{{ $product->category?->localized('name') }}</a>
        <h3><a href="{{ \App\Support\MarketLinks::route('products.show', $product) }}" data-product-quick-view data-quick-view-url="{{ \App\Support\MarketLinks::route('products.quick-view', $product) }}" aria-haspopup="dialog">{{ $product->localized('name') }}</a></h3>
        <div class="modern-product-footer">
            <div class="modern-product-price">
                @if($marketPreview)
                    @include('partials.market-card-price')
                @else
                @if($product->promo_price)<del>{{ number_format($product->price, 2) }} {{ $currency }}</del>@endif
                <strong>{{ number_format((float) $product->current_price, 2) }} {{ $currency }}</strong>
                @endif
            </div>
            @if(!$canBuy)
                @if(($offer['available'] ?? false) && $product->has_variants)
                    <a class="text-button" href="{{ \App\Support\MarketLinks::route('products.show', $product) }}" data-product-quick-view data-quick-view-url="{{ \App\Support\MarketLinks::route('products.quick-view', $product) }}" aria-haspopup="dialog">{{ __('store.choose_options') }}</a>
                @endif
            @elseif($marketPreview ? ($offer['in_stock'] ?? false) : $product->in_stock)
                @if($product->has_variants)
                    <a class="product-action secondary" href="{{ \App\Support\MarketLinks::route('products.show', $product) }}" data-product-quick-view data-quick-view-url="{{ \App\Support\MarketLinks::route('products.quick-view', $product) }}" aria-haspopup="dialog">
                        {{ __('store.choose_options') }} <x-store-icon name="arrow" size="16"/>
                        <span class="catalog-row-action-count" data-cart-product-count="{{ $product->id }}" @if($cartQuantity < 1) hidden @endif>{{ $cartQuantity }}</span>
                    </a>
                @else
                    <form method="POST" action="{{ \App\Support\MarketLinks::route('cart.store', $product) }}" data-cart-add>
                        @csrf
                        @include('partials.market-cart-marker')
                        <input type="hidden" name="quantity" value="1">
                        <button class="product-action" type="submit" data-loading-label="{{ __('store.adding_to_cart') }}">
                            <x-store-icon name="cart" size="17"/> {{ __('store.add_to_cart') }}
                            <span class="catalog-row-action-count" data-cart-product-count="{{ $product->id }}" @if($cartQuantity < 1) hidden @endif>{{ $cartQuantity }}</span>
                        </button>
                    </form>
                @endif
            @else
                <span class="product-action disabled">{{ __('store.out_of_stock') }}</span>
            @endif
        </div>
    </div>
</article>
