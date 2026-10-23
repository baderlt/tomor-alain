@props(['product', 'cartItems' => []])
@php
    $currency = $storeSettings['currency'] ?? \App\Models\Setting::valueOf('currency', 'MAD');
    $hasDiscount = $product->promo_price && (float) $product->promo_price > 0 && (float) $product->promo_price < (float) $product->price;
    $quickAddVariant = $product->has_variants ? $product->quickAddVariant : null;
    $cartQuantity = (int) collect($cartItems)->sum(
        fn (array $item) => $item['product']->is($product) ? $item['quantity'] : 0
    );
@endphp

<article class="catalog-product-row">
    <a class="catalog-row-media" href="{{ route('products.show', $product) }}" data-product-quick-view data-quick-view-url="{{ route('products.quick-view', $product) }}" aria-haspopup="dialog" aria-label="{{ __('store.quick_view') }}: {{ $product->localized('name') }}">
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
        @if($hasDiscount)<span class="product-sale-badge">-{{ round((1 - $product->promo_price / $product->price) * 100) }}%</span>@endif
    </a>

    <div class="catalog-row-copy" data-product-quick-view data-quick-view-url="{{ route('products.quick-view', $product) }}" data-product-url="{{ route('products.show', $product) }}">
        <a class="product-category-label" href="{{ $product->category ? route('categories.show', $product->category) : route('products.index') }}">{{ $product->category?->localized('name') }}</a>
        <h3><a href="{{ route('products.show', $product) }}" data-product-quick-view data-quick-view-url="{{ route('products.quick-view', $product) }}" aria-haspopup="dialog">{{ $product->localized('name') }}</a></h3>
        @if($product->localized('description'))
            <p>{{ $product->localized('description') }}</p>
        @endif
        <div class="catalog-row-footer">
            <div class="catalog-price">
                @if($hasDiscount)<del>{{ number_format((float) $product->price, 2) }} {{ $currency }}</del>@endif
                <strong>{{ number_format((float) $product->current_price, 2) }} {{ $currency }}</strong>
            </div>
            @if($product->in_stock)
                <form method="POST" action="{{ route('cart.store', $product) }}" data-cart-add>
                    @csrf
                    <input type="hidden" name="quantity" value="1">
                    @if($quickAddVariant)<input type="hidden" name="variant_id" value="{{ $quickAddVariant->id }}">@endif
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
