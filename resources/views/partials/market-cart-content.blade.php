@php
    $quote = $marketCartQuote ?? [];
    $lines = collect($quote['items'] ?? []);
    $unit = $quote['currency'] ?? null;
    $isDrawer = $surface === 'drawer';
    $isPage = $surface === 'page';
    $mutable = $surface !== 'summary' && ($marketCartCanEdit ?? false);
    $orderReady = ($marketCanBuy ?? false) && ($quote['available'] ?? false) && ($quote['total'] ?? null) !== null;
    $number = static fn ($v) => $v === null || ! $unit ? __('store-cart-market.unknown_total') : $v.' '.$unit;
    $where = ($marketCode ?? null) && in_array($marketCode, ['AE','QA','OM'], true) ? __('admin.countries.'.$marketCode) : null;
    $estimateCity = is_string($quote['city'] ?? null) && ($quote['city_country'] ?? null) === ($marketCode ?? null) ? $quote['city'] : '';
@endphp
<section class="market-cart market-cart-{{ $surface }}" data-store-market-cart="{{ $surface }}" aria-label="{{ __('store.cart') }}">
    @if($where && !($marketCheckoutPreview ?? false))<p class="market-cart-country">{{ __('store-cart-market.country_line', ['market' => $where]) }} · <bdi>{{ $unit }}</bdi></p>@endif
    @if($lines->isEmpty())
        <div class="{{ $isDrawer ? 'drawer-empty' : 'modern-empty-state' }}">
            <span><x-store-icon name="cart" size="30"/></span><h2>{{ __('store.empty_cart') }}</h2>
            <a class="btn" href="{{ \App\Support\MarketLinks::route('products.index') }}">{{ __('store.continue_shopping') }}</a>
        </div>
    @else
        @unless($quote['lines_available'] ?? false)<p class="market-cart-warning" role="status">{{ __('store-cart-market.partial') }}</p>@endunless
        <div class="market-cart-columns">
            <div class="market-cart-lines">
            @foreach($lines as $lineKey => $line)
                @php
                    $key = $line['key'] ?? $lineKey;
                    $product = $line['product'] ?? null;
                    $variant = $line['variant'] ?? null;
                    $name = $product?->localized('name') ?: __('store-cart-market.missing_product', ['id' => $line['product_id'] ?? '–']);
                    $quantity = $line['quantity'] ?? null;
                    $status = match ($line['reason'] ?? '') {
                        'insufficient_stock','out_of_stock','stock' => 'stock',
                        'price_unavailable','market_unavailable','no_price','unpriced','missing_price','unavailable_price' => 'unpriced',
                        default => 'missing',
                    };
                    $image = $variant?->image ?: $product?->primaryImage?->path;
                @endphp
                <article class="market-cart-line" data-market-cart-key="{{ $key }}">
                    <div class="market-cart-line-media" aria-hidden="true">@if($image)<x-responsive-image :path="$image" alt="" :width="72" :height="72" :widths="[160]" sizes="72px" data-product-image-fallback/>@else<x-store-icon name="cart" size="23"/>@endif</div>
                    <div class="market-cart-line-copy">
                        @if($product && $product->is_active)<a href="{{ \App\Support\MarketLinks::route('products.show', $product) }}">{{ $name }}</a>@else<strong>{{ $name }}</strong>@endif
                        @if($variant || ($line['variant_id'] ?? null))<small>{{ $variant?->localized('name') ?: __('store-cart-market.missing_variant',['id'=>$line['variant_id']]) }}</small>@endif
                        @unless($line['available'] ?? false)<small class="market-cart-line-error">{{ __('store-cart-market.'.$status) }}</small>@endunless
                        <small>{{ __('store-cart-market.unit') }}: @if(($line['promo_price'] ?? null) !== null && ($line['regular_price'] ?? null) !== null && ($line['price'] ?? null) !== null && $line['regular_price'] !== $line['price'])<del><bdi>{{ $number($line['regular_price']) }}</bdi></del> @endif<bdi>{{ $number($line['price'] ?? null) }}</bdi></small>
                        <strong class="market-cart-line-total">{{ __('store-cart-market.line') }}: <bdi>{{ $number($line['total'] ?? null) }}</bdi></strong>
                        <div class="market-cart-quantity">
                        @if($mutable && $status === 'stock' && !($line['available'] ?? false) && ($limit = min(100, (int) ($variant?->stock ?? $product?->stock ?? 0))) >= 1)
                            <form class="market-cart-repair" method="post" action="{{ \App\Support\MarketLinks::route('cart.update', $key) }}" @if($isDrawer)data-cart-mutation @endif>@csrf @method('PATCH') @include('partials.market-cart-marker')
                                <label>{{ __('store.quantity') }} <input type="number" name="quantity" aria-label="{{ __('store.quantity') }}: {{ $name }}" min="1" max="{{ $limit }}" value="{{ $limit }}" required></label>
                                <button type="submit">{{ __('store-cart-market.adjust') }}</button>
                            </form>
                        @elseif($mutable && $quantity > 1)
                            <form method="post" action="{{ \App\Support\MarketLinks::route('cart.update', $key) }}" @if($isDrawer)data-cart-mutation @endif>@csrf @method('PATCH') @include('partials.market-cart-marker')
                                <input type="hidden" name="quantity" value="{{ $quantity - 1 }}"><button type="submit" aria-label="{{ __('store.decrease_quantity') }}: {{ $name }}"><x-store-icon name="minus" size="15"/></button></form>
                        @endif
                            <span>{{ __('store.quantity') }}: <bdi>{{ $quantity ?? '–' }}</bdi></span>
                        @if($mutable)
                            @if(($line['available'] ?? false) && $quantity < 100)<form method="post" action="{{ \App\Support\MarketLinks::route('cart.update', $key) }}" @if($isDrawer)data-cart-mutation @endif>@csrf @method('PATCH') @include('partials.market-cart-marker')
                                <input type="hidden" name="quantity" value="{{ $quantity + 1 }}"><button type="submit" aria-label="{{ __('store.increase_quantity') }}: {{ $name }}"><x-store-icon name="plus" size="15"/></button></form>@endif
                            <form method="post" action="{{ \App\Support\MarketLinks::route('cart.destroy', $key) }}" @if($isDrawer)data-cart-mutation @endif>@csrf @method('DELETE') @include('partials.market-cart-marker')
                                <button type="submit" aria-label="{{ __('store.remove') }}: {{ $name }}"><x-store-icon name="trash" size="16"/></button></form>
                        @endif
                        </div>
                    </div>
                </article>
            @endforeach
            </div>
            <aside class="market-cart-summary">
                <h2>{{ __('store.order_summary') }}</h2>
                @include('partials.market-cart-totals')
                @if($isPage && $unit && $marketCode && $mutable)
                    <details class="market-cart-estimator" @if($estimateCity !== '')open @endif>
                        <summary>{{ __('store-cart-market.estimate') }}</summary>
                        <form method="post" action="{{ route('cart.estimate') }}">
                            @csrf @include('partials.market-cart-marker')
                            <input type="hidden" name="city_country" value="{{ $marketCode }}">
                            <label>{{ __('store-cart-market.city') }}<input name="city" maxlength="100" value="{{ $estimateCity }}"></label>
                            <button type="submit">{{ __('store-cart-market.estimate_action') }}</button>
                        </form>
                    </details>
                @endif
                @if(\App\Services\Storefront\MarketPreview::publicCatalogEnabled())
                    <p class="market-cart-info" role="status">{{ __('store-market.ordering_unavailable') }}</p>
                @elseif($surface !== 'summary' && ($marketCheckoutPreview ?? false))
                    <a class="btn btn-wide" href="{{ \App\Support\MarketLinks::route('checkout.create') }}">{{ __('store-delivery.next') }}</a>
                @elseif($surface !== 'summary' && $orderReady)
                    <a class="btn btn-wide" href="{{ \App\Support\MarketLinks::route('checkout.create') }}">{{ __('store.checkout') }}</a>
                @elseif($surface === 'summary' || !($marketCanBuy ?? false))
                    <p class="market-cart-info">{{ ($marketCanBuy ?? false) ? __('store-cart-market.requires_review') : __('store-cart-market.read_only') }}</p>
                    @if($surface === 'page')<a class="continue-link" href="{{ \App\Support\MarketLinks::route('checkout.create') }}">{{ __('store-cart-market.review_summary') }}</a>@endif
                @endif
                @if($isDrawer || $surface === 'summary')<a class="drawer-view-cart" href="{{ \App\Support\MarketLinks::route('cart.index') }}">{{ __('store.view_cart') }}</a>@endif
            </aside>
        </div>
    @endif
</section>
