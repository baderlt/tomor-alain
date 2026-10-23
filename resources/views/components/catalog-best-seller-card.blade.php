@props(['product', 'eager' => false, 'cartItems' => []])
@php
    $currency = $storeSettings['currency'] ?? \App\Models\Setting::valueOf('currency', 'MAD');
    $hasDiscount = $product->promo_price && (float) $product->promo_price > 0 && (float) $product->promo_price < (float) $product->price;
    $cartQuantity = (int) collect($cartItems)->sum(
        fn (array $item) => $item['product']->is($product) ? $item['quantity'] : 0
    );
@endphp

<article class="catalog-best-card">
    <a class="catalog-best-media" href="{{ route('products.show', $product) }}" data-product-quick-view data-quick-view-url="{{ route('products.quick-view', $product) }}" aria-haspopup="dialog" aria-label="{{ __('store.quick_view') }}: {{ $product->localized('name') }}">
        @if($product->primaryImage)
            <x-responsive-image
                :path="$product->primaryImage->path"
                :alt="$product->primaryImage->localized('alt') ?: $product->localized('name')"
                :width="480"
                :height="480"
                :widths="[160, 480, 800]"
                sizes="(max-width: 560px) 50vw, (max-width: 900px) 33vw, 25vw"
                :loading="$eager ? 'eager' : 'lazy'"
                :fetchpriority="$eager ? 'high' : null"
                data-product-image-fallback
            />
        @else
            <span class="product-placeholder" aria-hidden="true">M</span>
        @endif
        @if($hasDiscount)
            <span class="product-sale-badge">-{{ round((1 - $product->promo_price / $product->price) * 100) }}%</span>
        @endif
        @unless($product->in_stock)
            <span class="catalog-stock-badge">{{ __('store.out_of_stock') }}</span>
        @endunless
    </a>
    <div class="catalog-best-copy">
        <h3><a href="{{ route('products.show', $product) }}" data-product-quick-view data-quick-view-url="{{ route('products.quick-view', $product) }}" aria-haspopup="dialog">{{ $product->localized('name') }}</a></h3>
        <div class="catalog-price">
            @if($hasDiscount)<del>{{ number_format((float) $product->price, 2) }} {{ $currency }}</del>@endif
            <strong>{{ number_format((float) $product->current_price, 2) }} {{ $currency }}</strong>
        </div>
        @if($product->in_stock)
            @if($product->has_variants)
                <a class="catalog-compact-action secondary" href="{{ route('products.show', $product) }}" data-product-quick-view data-quick-view-url="{{ route('products.quick-view', $product) }}" aria-haspopup="dialog">
                    {{ __('store.choose_options') }}
                    <span class="catalog-row-action-count" data-cart-product-count="{{ $product->id }}" @if($cartQuantity < 1) hidden @endif>{{ $cartQuantity }}</span>
                </a>
            @else
                <form method="POST" action="{{ route('cart.store', $product) }}" data-cart-add>
                    @csrf
                    <input type="hidden" name="quantity" value="1">
                    <button class="catalog-compact-action" type="submit" data-loading-label="{{ __('store.adding_to_cart') }}">
                        <x-store-icon name="cart" size="16"/> <span>{{ __('store.add_to_cart') }}</span>
                        <span class="catalog-row-action-count" data-cart-product-count="{{ $product->id }}" @if($cartQuantity < 1) hidden @endif>{{ $cartQuantity }}</span>
                    </button>
                </form>
            @endif
        @else
            <span class="catalog-compact-action disabled">{{ __('store.out_of_stock') }}</span>
        @endif
    </div>
</article>
