@php
    $currency = ($marketPreview ?? false) ? ($marketCurrency ?? null) : ($currency ?? \App\Models\Setting::valueOf('currency', 'MAD'));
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
    } else {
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
    }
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
            <a class="product-category-label" href="{{ \App\Support\MarketLinks::route('categories.show', $product->category) }}">{{ $product->category->localized('name') }}</a>
            <h2 id="product-quick-view-title">{{ $product->localized('name') }}</h2>
            <div class="quick-view-price">
                <del data-original-price @if(! $initialHasPromo) hidden @endif>@if($marketPreview)<bdi>{{ $originalText }}</bdi>@else{{ number_format((float) $initialOriginalPrice, 2) }} {{ $currency }}@endif</del>
                <strong data-price>@if($marketPreview)<bdi>{{ $initialText }}</bdi>@else{{ number_format((float) $initialPrice, 2) }} {{ $currency }}@endif</strong>
            </div>
        </div>

        @if($product->localized('description'))
            <p class="quick-view-description">{{ \Illuminate\Support\Str::limit(strip_tags($product->localized('description')), 420) }}</p>
        @endif

        @if($canSubmit)
        <form method="POST" action="{{ \App\Support\MarketLinks::route('cart.store', $product) }}" class="quick-view-form" data-cart-add>
            @csrf
            @include('partials.market-cart-marker')
        @else
        <div class="quick-view-form" data-market-browse-only>
        @endif
            @if($product->has_variants)
                @if($variantGroups !== [])
                    <div class="grouped-variant-picker quick-view-options" data-grouped-variant-picker @if($marketPreview)data-market-unavailable="{{ __('store-market.unavailable') }}"@endif data-variants='@json($variantMatrix)' data-select-text="{{ __('store.select_variant') }}" data-unavailable-text="{{ __('store.combination_unavailable') }}">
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
                                    @if($marketPreview)
                                        @php($row = $byVariant[$variant->id])
                                        <input type="radio" name="variant_id" value="{{ $variant->id }}" required @checked($initialVariant?->is($variant))
                                            data-market-available="{{ $row['available'] ? '1' : '0' }}" data-market-stock="{{ $variant->stock > 0 ? '1' : '0' }}"
                                            data-price="{{ $row['price'] }}" data-numeric-price="{{ $row['numeric_price'] }}" data-original-price="{{ $row['original_price'] }}"
                                            data-has-promo="{{ $row['has_promo'] ? '1' : '0' }}" data-sku="{{ $row['sku'] }}" data-image="{{ $row['image'] }}"
                                            @disabled(! $row['available'] || ($canSubmit && $variant->stock < 1))>
                                    @else
                                    <input type="radio" name="variant_id" value="{{ $variant->id }}" required @checked($initialVariant?->is($variant)) @disabled($variant->stock < 1) data-price="{{ number_format((float) $variant->current_price, 2) }} {{ $currency }}" data-original-price="{{ number_format((float) $variant->price, 2) }} {{ $currency }}" data-has-promo="{{ filled($variant->promo_price) && (float) $variant->promo_price < (float) $variant->price ? '1' : '0' }}" data-sku="{{ $variant->sku }}" data-image="{{ $variant->image ? app(\App\Services\ImageService::class)->url($variant->image, 800) : '' }}">
                                    @endif
                                    <span>{{ $variant->localized('name') }}@if($marketPreview && ! $row['available']) · {{ __('store-market.unavailable') }}@endif</span>
                                </label>
                            @endforeach
                        </div>
                    </fieldset>
                @endif
            @endif

        @if($marketPreview)
        <div class="quick-view-stock {{ ($offer['in_stock'] ?? false) ? 'available' : '' }}">
            <span aria-hidden="true"></span><b data-market-stock-label data-in-stock="{{ __('store.in_stock') }}" data-out-of-stock="{{ __('store.out_of_stock') }}">{{ $stockText }}</b>
        </div>
        @else
            <div class="quick-view-stock {{ $product->in_stock ? 'available' : '' }}">
                <span aria-hidden="true"></span>{{ $product->in_stock ? __('store.in_stock') : __('store.out_of_stock') }}
            </div>
        @endif

            @if($canSubmit)
            <div class="quick-view-buy-row">
                <div class="quick-view-quantity" aria-label="{{ __('store.quantity') }}">
                    <button type="button" data-quantity-decrease aria-label="{{ __('store.decrease_quantity') }}"><x-store-icon name="minus" size="18" /></button>
                    <label><span class="sr-only">{{ __('store.quantity') }}</span><input type="number" name="quantity" value="1" min="1" max="100" inputmode="numeric"></label>
                    <button type="button" data-quantity-increase aria-label="{{ __('store.increase_quantity') }}"><x-store-icon name="plus" size="18" /></button>
                </div>
                <button class="btn quick-view-add" type="submit" data-purchase-button @disabled(! ($marketPreview ? ($offer['in_stock'] ?? false) : $product->in_stock) || ($product->has_variants && ! $initialVariant))>
                    <x-store-icon name="cart" size="19" />
                    <span>{{ __('store.add_to_cart') }}</span>
                </button>
            </div>
            @else
                <small class="market-preview-note">{{ ($marketCartPreview ?? false) ? ((!($marketCartCanEdit ?? false)) ? __('store-cart-market.choose_before_add') : (($offer['available'] ?? false) ? __('store.out_of_stock') : __('store-market.unavailable'))) : __('store-market.preview_note') }}</small>
            @endif
        @if($canSubmit)</form>@else</div>@endif

        @if(! $marketPreview && $storefrontPaymentMethods->isNotEmpty())
            <details class="quick-view-payment-details" data-quick-view-payment-details>
                <summary class="quick-view-payment-toggle">
                    <span><x-store-icon name="credit-card" size="19" />{{ __('store.available_payment_methods') }}</span>
                    <x-store-icon name="chevron-right" size="18" />
                </summary>
                @include('partials.payment-methods-strip', ['methods' => $storefrontPaymentMethods, 'context' => 'quick-popup'])
            </details>
        @endif

        <a class="quick-view-full-link" href="{{ \App\Support\MarketLinks::route('products.show', $product) }}">{{ __('store.view_full_details') }} <x-store-icon name="arrow" size="16" /></a>
    </div>
</div>
@if(! $marketPreview && app(\App\Services\MetaTracking::class)->enabled())
    <span hidden data-meta-view-url="{{ \App\Support\MarketLinks::route('meta.product-view', $product) }}"></span>
@endif
