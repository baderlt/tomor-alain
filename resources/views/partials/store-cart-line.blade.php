@php
    $product = $item['product'] ?? null;
    $variant = $item['variant'] ?? null;
    $key = $item['key'] ?? $lineKey;
    $quantity = $item['quantity'] ?? null;
    $name = $product?->localized('name') ?: __('store-cart-market.missing_product', ['id' => $item['product_id'] ?? '–']);
    $href = $product && $product->is_active ? \App\Support\MarketLinks::route('products.show', $product) : null;
    $available = !$quoted || ($item['available'] ?? false);
    $reason = $item['reason'] ?? null;
    $stockIssue = in_array($reason, ['insufficient_stock', 'out_of_stock', 'stock'], true);
    $warning = $stockIssue ? 'stock' : (in_array($reason, ['price_unavailable', 'market_unavailable', 'unpriced', 'unavailable_price', 'missing_price', 'no_price'], true) ? 'unpriced' : 'missing');
    $limit = min(100, (int) ($variant?->stock ?? $product?->stock ?? 0));
    $canRepair = $editable && !$available && $stockIssue && $limit > 0;
    $picture = $product?->primaryImage?->path;
    $imageSize = $drawer ? 88 : 130;
@endphp
<article class="{{ $drawer ? 'drawer-item' : 'modern-cart-item' }}" @if($quoted)data-market-cart-key="{{ $key }}"@endif>
    <a class="{{ $drawer ? 'drawer-item-image' : 'modern-cart-image' }}" @if($href)href="{{ $href }}"@endif>
        @if($picture)<x-responsive-image :path="$picture" :alt="$name" :width="$imageSize" :height="$imageSize" :widths="[160]" :sizes="$imageSize.'px'" data-product-image-fallback />
        @else<span aria-hidden="true">{{ $drawer ? '✦' : 'M' }}</span>@endif
    </a>
    <div class="{{ $drawer ? 'drawer-item-copy' : 'modern-cart-copy' }}">
        <a class="{{ $drawer ? 'drawer-item-title' : 'modern-cart-title' }}" @if($href)href="{{ $href }}"@endif>{{ $name }}</a>
        @if($variant || ($item['variant_id'] ?? null))<small>@unless($drawer){{ __('store.variant') }}: @endunless{{ $variant?->localized('name') ?: __('store-cart-market.missing_variant', ['id' => $item['variant_id']]) }}</small>@endif
        @if(!$available)<small class="cart-line-availability" role="status"><span class="market-cart-line-error">{{ __('store-cart-market.'.$warning) }}</span></small>@endif
        @if($canRepair)
            <div class="market-cart-quantity">
        <form method="POST" class="market-cart-repair" action="{{ \App\Support\MarketLinks::route('cart.update', $key) }}" @if($drawer)data-cart-mutation @endif>
            @csrf @include('partials.market-cart-marker') @method('PATCH')
            <input type="number" name="quantity" aria-label="{{ __('store.quantity') }}: {{ $name }}" min="1" max="{{ $limit }}" value="{{ $limit }}" required>
            <button type="submit">{{ __('store-cart-market.adjust') }}</button>
        </form>
            </div>
        @endif
        @if(isset($item['price']))<strong>{{ $money($item['price']) }}</strong>@endif
        @if($drawer)
            @include('partials.store-cart-quantity')
        @endif
    </div>
    @unless($drawer)
        @include('partials.store-cart-quantity')
        <strong class="modern-cart-total">{{ $money($item['total'] ?? null) }}</strong>
    @endunless
    @if($editable)
        <form class="{{ $drawer ? 'drawer-remove' : 'modern-cart-remove' }}" method="POST" action="{{ \App\Support\MarketLinks::route('cart.destroy', $key) }}" @if($drawer)data-cart-mutation @endif>
            @csrf @include('partials.market-cart-marker') @method('DELETE')
            <button type="submit" aria-label="{{ __('store.remove') }}"><x-store-icon name="trash" :size="$drawer ? 18 : 19"/></button>
        </form>
    @endif
</article>
