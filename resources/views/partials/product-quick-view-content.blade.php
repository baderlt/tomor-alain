@php
    $currency = $currency ?? \App\Models\Setting::valueOf('currency', 'MAD');
    $variantGroups = $product->variant_groups ?? [];
    $initialVariant = $product->has_variants
        ? ($product->activeVariants->firstWhere('stock', '>', 0) ?? $product->activeVariants->first())
        : null;
    $initialPrice = $initialVariant?->current_price ?? $product->current_price;
    $initialOriginalPrice = $initialVariant?->price ?? $product->price;
    $initialHasPromo = $initialVariant
        ? filled($initialVariant->promo_price) && (float) $initialVariant->promo_price < (float) $initialVariant->price
        : filled($product->promo_price) && (float) $product->promo_price < (float) $product->price;
    $initialImagePath = $initialVariant?->image ?: $product->images->first()?->path;
    $variantMatrix = $product->activeVariants->map(fn ($variant) => [
        'id' => $variant->id,
        'options' => $variant->option_values ?? [],
        'price' => number_format((float) $variant->current_price, 2).' '.$currency,
        'original_price' => number_format((float) $variant->price, 2).' '.$currency,
        'has_promo' => filled($variant->promo_price) && (float) $variant->promo_price < (float) $variant->price,
        'sku' => $variant->sku,
        'image' => $variant->image ? app(\App\Services\ImageService::class)->url($variant->image, 800) : '',
        'stock' => $variant->stock,
    ])->values();
@endphp

<div class="quick-view-product" data-product-interactions>
    <div class="quick-view-gallery">
        <div class="quick-view-main-media">
            @if($initialImagePath)
                <x-responsive-image :path="$initialImagePath" :alt="$product->localized('name')" :width="800" :height="800" :widths="[480, 800, 1200]" sizes="(max-width: 820px) 100vw, 46vw" :loading="null" data-main-image data-product-image-fallback />
            @else
                <span class="product-placeholder">M</span>
            @endif
        </div>

        @if($product->images->count() > 1)
            <div class="quick-view-thumbnails" aria-label="{{ __('store.product_images') }}">
                @foreach($product->images as $image)
                    <button class="{{ $loop->first ? 'active' : '' }}" type="button" data-gallery-image="{{ app(\App\Services\ImageService::class)->url($image->path, 800) }}" aria-label="{{ $product->localized('name') }} {{ $loop->iteration }}">
                        <x-responsive-image :path="$image->path" :alt="$image->localized('alt') ?: ''" :width="76" :height="76" :widths="[160]" sizes="76px" data-product-image-fallback />
                    </button>
                @endforeach
            </div>
        @endif
    </div>

    <div class="quick-view-info">
        <div class="quick-view-heading">
            <a class="product-category-label" href="{{ route('categories.show', $product->category) }}">{{ $product->category->localized('name') }}</a>
            <h2 id="product-quick-view-title">{{ $product->localized('name') }}</h2>
            <div class="quick-view-price">
                <del data-original-price @if(! $initialHasPromo) hidden @endif>{{ number_format((float) $initialOriginalPrice, 2) }} {{ $currency }}</del>
                <strong data-price>{{ number_format((float) $initialPrice, 2) }} {{ $currency }}</strong>
            </div>
        </div>

        @if($product->localized('description'))
            <p class="quick-view-description">{{ \Illuminate\Support\Str::limit(strip_tags($product->localized('description')), 420) }}</p>
        @endif

        <form method="POST" action="{{ route('cart.store', $product) }}" class="quick-view-form" data-cart-add>
            @csrf
            @if($product->has_variants)
                @if($variantGroups !== [])
                    <div class="grouped-variant-picker quick-view-options" data-grouped-variant-picker data-variants='@json($variantMatrix)' data-select-text="{{ __('store.select_variant') }}" data-unavailable-text="{{ __('store.combination_unavailable') }}">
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
                    <fieldset class="quick-view-options">
                        <legend>{{ __('store.variant') }}</legend>
                        <div class="variant-options">
                            @foreach($product->activeVariants as $variant)
                                <label class="variant-chip {{ $variant->stock < 1 ? 'disabled' : '' }}">
                                    <input type="radio" name="variant_id" value="{{ $variant->id }}" required @checked($initialVariant?->is($variant)) @disabled($variant->stock < 1) data-price="{{ number_format((float) $variant->current_price, 2) }} {{ $currency }}" data-original-price="{{ number_format((float) $variant->price, 2) }} {{ $currency }}" data-has-promo="{{ filled($variant->promo_price) && (float) $variant->promo_price < (float) $variant->price ? '1' : '0' }}" data-sku="{{ $variant->sku }}" data-image="{{ $variant->image ? app(\App\Services\ImageService::class)->url($variant->image, 800) : '' }}">
                                    <span>{{ $variant->localized('name') }}</span>
                                </label>
                            @endforeach
                        </div>
                    </fieldset>
                @endif
            @endif

            <div class="quick-view-stock {{ $product->in_stock ? 'available' : '' }}">
                <span aria-hidden="true"></span>{{ $product->in_stock ? __('store.in_stock') : __('store.out_of_stock') }}
            </div>

            <div class="quick-view-buy-row">
                <div class="quick-view-quantity" aria-label="{{ __('store.quantity') }}">
                    <button type="button" data-quantity-decrease aria-label="{{ __('store.decrease_quantity') }}"><x-store-icon name="minus" size="18" /></button>
                    <label><span class="sr-only">{{ __('store.quantity') }}</span><input type="number" name="quantity" value="1" min="1" max="100" inputmode="numeric"></label>
                    <button type="button" data-quantity-increase aria-label="{{ __('store.increase_quantity') }}"><x-store-icon name="plus" size="18" /></button>
                </div>
                <button class="btn quick-view-add" type="submit" data-purchase-button @disabled(! $product->in_stock || ($product->has_variants && ! $initialVariant))>
                    <x-store-icon name="cart" size="19" />
                    <span>{{ __('store.add_to_cart') }}</span>
                </button>
            </div>
        </form>

        @if($storefrontPaymentMethods->isNotEmpty())
            <details class="quick-view-payment-details" data-quick-view-payment-details>
                <summary class="quick-view-payment-toggle">
                    <span><x-store-icon name="credit-card" size="19" />{{ __('store.available_payment_methods') }}</span>
                    <x-store-icon name="chevron-right" size="18" />
                </summary>
                @include('partials.payment-methods-strip', ['methods' => $storefrontPaymentMethods, 'context' => 'quick-popup'])
            </details>
        @endif

        <a class="quick-view-full-link" href="{{ route('products.show', $product) }}">{{ __('store.view_full_details') }} <x-store-icon name="arrow" size="16" /></a>
    </div>
</div>
@if(app(\App\Services\MetaTracking::class)->enabled())
    <span hidden data-meta-view-url="{{ route('meta.product-view', $product) }}"></span>
@endif
