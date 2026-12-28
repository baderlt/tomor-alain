@extends('layouts.admin')

@php
    $variantGroups = old('variant_groups', $product->variant_groups ?? []);
    $savedVariants = $product->exists ? $product->variants->keyBy('id') : collect();
    $variantRows = old('variants', $savedVariants->values()->map->attributesToArray()->all());
@endphp

@section('title', $product->exists ? __('admin.edit').' '.$product->localized('name') : __('admin.create').' '.__('admin.products'))

@section('content')
<form class="admin-form product-editor" method="POST" enctype="multipart/form-data" action="{{ $product->exists ? route('admin.products.update', $product) : route('admin.products.store') }}">
    @csrf
    <input type="hidden" name="country_price_form" value="1">
    @if($product->exists) @method('PUT') @endif

    <div class="editor-hero">
        <div>
            <span class="admin-kicker">{{ __('admin.product_management') }}</span>
            <h2>{{ $product->exists ? __('admin.edit_product') : __('admin.create_new_product') }}</h2>
            <p>{{ __('admin.product_form_help') }}</p>
        </div>
        <div class="editor-hero-actions">
            @if($product->exists)
                <a class="btn btn-secondary" href="{{ route('products.show', $product) }}" target="_blank" rel="noopener"><x-admin-icon name="eye" size="18"/> {{ __('admin.view_product') }}</a>
            @endif
            <button class="btn" type="submit"><x-admin-icon name="save" size="18"/> {{ __('admin.save') }}</button>
        </div>
    </div>

    <div class="editor-layout">
        <main class="editor-main">
            <section class="admin-card editor-card">
                <div class="card-title">
                    <span><x-admin-icon name="edit" size="18"/></span>
                    <div>
                        <h2>{{ __('admin.product_information') }}</h2>
                        <p>{{ __('admin.product_information_help') }}</p>
                    </div>
                </div>

                <div class="language-tabs-grid">
                    @foreach(['ar' => [__('admin.arabic_label'), __('admin.required')], 'en' => [__('admin.english_label'), __('admin.required')]] as $code => [$label, $hint])
                        <fieldset class="language-panel" dir="{{ $code === 'ar' ? 'rtl' : 'ltr' }}">
                            <legend><strong>{{ $label }}</strong><small>{{ $hint }}</small></legend>
                            <label>
                                <span>{{ __('admin.name') }} *</span>
                                <input name="name_{{ $code }}" value="{{ old('name_'.$code, $product->{'name_'.$code} ?: ($code === 'en' ? $product->name_fr : '')) }}" placeholder="{{ __('admin.name_placeholder') }}" required>
                                @error('name_'.$code)<small class="field-error">{{ $message }}</small>@enderror
                            </label>
                            <label>
                                <span>{{ __('admin.description') }}</span>
                                <textarea rows="6" name="description_{{ $code }}" placeholder="{{ __('admin.clear_description_placeholder') }}">{{ old('description_'.$code, $product->{'description_'.$code}) }}</textarea>
                                @error('description_'.$code)<small class="field-error">{{ $message }}</small>@enderror
                            </label>
                            <details class="seo-details">
                                <summary>{{ __('admin.seo_summary', ['lang' => strtoupper($code)]) }}</summary>
                                <label>
                                    <span>{{ __('admin.seo_title') }}</span>
                                    <input name="seo_title_{{ $code }}" value="{{ old('seo_title_'.$code, $product->{'seo_title_'.$code}) }}" placeholder="{{ __('admin.google_title_placeholder') }}">
                                    @error('seo_title_'.$code)<small class="field-error">{{ $message }}</small>@enderror
                                </label>
                                <label>
                                    <span>{{ __('admin.seo_description') }}</span>
                                    <textarea name="seo_description_{{ $code }}" placeholder="{{ __('admin.google_description_placeholder') }}">{{ old('seo_description_'.$code, $product->{'seo_description_'.$code}) }}</textarea>
                                    @error('seo_description_'.$code)<small class="field-error">{{ $message }}</small>@enderror
                                </label>
                            </details>
                        </fieldset>
                    @endforeach
                </div>
            </section>

            <section class="admin-card editor-card">
                <div class="card-title">
                    <span><x-admin-icon name="tag" size="18"/></span>
                    <div>
                        <h2>{{ __('admin.price_stock_category') }}</h2>
                        <p>{{ __('admin.price_stock_category_help') }}</p>
                    </div>
                </div>

                <div class="smart-form-grid">
                    <label>
                        <span>{{ __('admin.category') }} *</span>
                        <select name="category_id" required>
                            <option value="">{{ __('admin.choose_category') }}</option>
                            @foreach($categories as $category)
                                <option value="{{ $category->id }}" @selected(old('category_id', $product->category_id) == $category->id)>{{ $category->localized('name') }}</option>
                            @endforeach
                        </select>
                        @error('category_id')<small class="field-error">{{ $message }}</small>@enderror
                    </label>
                    <label>
                        <span>{{ __('admin.regular_price') }} <bdi>AED</bdi> *</span>
                        <input type="number" step=".01" min="0" name="price" value="{{ old('price', $product->price ?? 0) }}" required placeholder="Ex: 120">
                        @error('price')<small class="field-error">{{ $message }}</small>@enderror
                    </label>
                    <label>
                        <span>{{ __('admin.promo_price') }} <bdi>AED</bdi></span>
                        <input type="number" step=".01" min="0" name="promo_price" value="{{ old('promo_price', $product->promo_price) }}" placeholder="{{ __('admin.optional') }}">
                        <small>{{ __('admin.invalid_promo_ignored') }}</small>
                        @error('promo_price')<small class="field-error">{{ $message }}</small>@enderror
                    </label>
                    <label>
                        <span>{{ __('admin.base_stock') }}</span>
                        <input type="number" min="0" name="stock" value="{{ old('stock', $product->stock ?? 0) }}" placeholder="Ex: 50">
                        <small>{{ __('admin.variant_stock_hint') }}</small>
                        @error('stock')<small class="field-error">{{ $message }}</small>@enderror
                    </label>
                    <label>
                        <span>{{ __('admin.sku') }}</span>
                        <input name="sku" value="{{ old('sku', $product->sku) }}" placeholder="{{ __('admin.generated_automatically') }}">
                        @error('sku')<small class="field-error">{{ $message }}</small>@enderror
                    </label>
                    <label>
                        <span>{{ __('admin.slug_url') }}</span>
                        <input name="slug" value="{{ old('slug', $product->slug) }}" placeholder="{{ __('admin.generated_automatically') }}">
                        @error('slug')<small class="field-error">{{ $message }}</small>@enderror
                    </label>
                </div>
            </section>

            <section class="admin-card editor-card">
                <h2>{{ __('catalog-pricing.title') }}</h2>
                @include('admin.products.country-prices', ['owner' => $product, 'rowKey' => null, 'template' => false])
                @if($product->exists)
                    <div class="price-only-actions" data-price-only-actions hidden>
                        <button type="button" class="btn btn-secondary"
                            data-price-only-url="{{ route('admin.products.country-prices.update', $product) }}"
                            data-saved="{{ __('catalog-pricing.saved') }}"
                            data-unchanged="{{ __('catalog-pricing.unchanged') }}"
                            data-remove-hint="{{ __('catalog-pricing.remove_hint') }}"
                            data-failed="{{ __('catalog-pricing.failed') }}">
                            {{ __('catalog-pricing.save_only') }}
                        </button>
                        <small>{{ __('catalog-pricing.save_only_help') }}</small>
                        <p data-price-only-message role="status" aria-live="polite"></p>
                    </div>
                @endif
            </section>

            <div class="variant-section" data-variant-section>
                <section class="admin-card editor-card">
                    <div class="card-title with-action">
                        <span><x-admin-icon name="layers" size="18"/></span>
                        <div>
                            <h2>{{ __('admin.variant_groups') }}</h2>
                            <p>{{ __('admin.variant_groups_help') }}</p>
                        </div>
                        <button type="button" class="btn btn-secondary" data-add-variant-group><x-admin-icon name="plus" size="17"/> {{ __('admin.group') }}</button>
                    </div>

                    <div class="variant-groups modern-variant-groups" data-variant-groups>
                        @foreach($variantGroups as $groupIndex => $group)
                            <article class="variant-group-row option-card" data-group-index="{{ $groupIndex }}">
                                <div class="variant-row-head">
                                    <strong>{{ __('admin.option_group') }} {{ $loop->iteration }}</strong>
                                    <button type="button" aria-label="{{ __('admin.remove_group') }}" data-remove-variant-group>×</button>
                                </div>
                                <div class="smart-form-grid compact">
                                    <input type="hidden" data-group-field="key" name="variant_groups[{{ $groupIndex }}][key]" value="{{ $group['key'] ?? '' }}">
                                    <label dir="rtl"><span>{{ __('admin.name_ar') }} *</span><input data-group-field="name_ar" name="variant_groups[{{ $groupIndex }}][name_ar]" value="{{ $group['name_ar'] ?? '' }}" placeholder="الوزن" required></label>
                                    <label><span>{{ __('admin.name_en') }} *</span><input data-group-field="name_en" name="variant_groups[{{ $groupIndex }}][name_en]" value="{{ $group['name_en'] ?? $group['name_fr'] ?? '' }}" placeholder="Weight" required></label>
                                </div>
                                <div class="group-values modern-values" data-group-values>
                                    @foreach($group['values'] ?? [] as $valueIndex => $value)
                                        <div class="group-value-row" data-value-index="{{ $valueIndex }}">
                                            <input type="hidden" data-value-field="key" name="variant_groups[{{ $groupIndex }}][values][{{ $valueIndex }}][key]" value="{{ $value['key'] ?? '' }}">
                                            <input data-value-field="label_ar" name="variant_groups[{{ $groupIndex }}][values][{{ $valueIndex }}][label_ar]" value="{{ $value['label_ar'] ?? '' }}" placeholder="500 غ" dir="rtl" required>
                                            <input data-value-field="label_en" name="variant_groups[{{ $groupIndex }}][values][{{ $valueIndex }}][label_en]" value="{{ $value['label_en'] ?? $value['label_fr'] ?? '' }}" placeholder="500g" required>
                                            <button type="button" data-remove-group-value>×</button>
                                        </div>
                                    @endforeach
                                </div>
                                <button type="button" class="text-button" data-add-group-value>+ {{ __('admin.add_value') }}</button>
                            </article>
                        @endforeach
                    </div>
                </section>

                <section class="admin-card editor-card">
                    <div class="card-title with-action">
                        <span><x-admin-icon name="box" size="18"/></span>
                        <div>
                            <h2>{{ __('admin.variant_combinations') }}</h2>
                            <p>{{ __('admin.variant_combinations_help') }}</p>
                        </div>
                        <div class="variant-actions">
                            <button type="button" class="btn btn-secondary" data-generate-variants @if($savedVariants->isNotEmpty()) data-preserve-variants disabled @endif><x-admin-icon name="spark" size="17"/> {{ __('admin.generate') }}</button>
                            <button type="button" class="btn btn-secondary" data-add-variant><x-admin-icon name="plus" size="17"/> {{ __('admin.variant') }}</button>
                        </div>
                    </div>

                    @if($savedVariants->isNotEmpty())<p>{{ __('catalog-pricing.generate_guard') }}</p>@endif
                    <div class="modern-variants-list" data-variants>
                        @foreach($variantRows as $variantIndex => $variant)
                            <div class="variant-row variant-card" data-variant-index="{{ $variantIndex }}">
                                <input type="hidden" name="variants[{{ $variantIndex }}][id]" data-variant-id value="{{ $variant['id'] ?? '' }}">
                                <div class="variant-row-head">
                                    <strong>{{ __('admin.variant') }} {{ $loop->iteration }}</strong>
                                    <button type="button" aria-label="{{ __('admin.remove_variant') }}" data-remove-variant>×</button>
                                </div>
                                <div class="variant-option-fields" data-variant-option-fields>
                                    @foreach($variantGroups as $group)
                                        @php($groupKey = $group['key'] ?? '')
                                        @if($groupKey)
                                            <label>
                                                {{ $group['name_'.app()->getLocale()] ?? $group['name_en'] ?? $group['name_ar'] ?? $group['name_fr'] ?? $groupKey }}
                                                <select name="variants[{{ $variantIndex }}][option_values][{{ $groupKey }}]" data-group-key="{{ $groupKey }}" required>
                                                    <option value="">{{ __('admin.choose') }}</option>
                                                    @foreach($group['values'] ?? [] as $value)
                                                        <option value="{{ $value['key'] ?? '' }}" @selected(($variant['option_values'][$groupKey] ?? null) === ($value['key'] ?? null))>{{ $value['label_'.app()->getLocale()] ?? $value['label_en'] ?? $value['label_ar'] ?? $value['label_fr'] ?? $value['key'] ?? '' }}</option>
                                                    @endforeach
                                                </select>
                                            </label>
                                        @endif
                                    @endforeach
                                </div>
                                <div class="smart-form-grid compact">
                                    <label dir="rtl"><span>{{ __('admin.name_ar') }}</span><input data-variant-field="name_ar" name="variants[{{ $variantIndex }}][name_ar]" value="{{ $variant['name_ar'] ?? '' }}" placeholder="{{ __('admin.automatic_ar') }}"></label>
                                    <label><span>{{ __('admin.name_en') }}</span><input data-variant-field="name_en" name="variants[{{ $variantIndex }}][name_en]" value="{{ $variant['name_en'] ?? $variant['name_fr'] ?? '' }}" placeholder="{{ __('admin.auto') }}"></label>
                                    <label><span>{{ __('admin.sku') }}</span><input data-variant-field="sku" name="variants[{{ $variantIndex }}][sku]" value="{{ $variant['sku'] ?? '' }}" placeholder="{{ __('admin.auto') }}"></label>
                                    <label><span>{{ __('admin.price') }} <bdi>AED</bdi></span><input data-variant-field="price" type="number" step=".01" min="0" name="variants[{{ $variantIndex }}][price]" value="{{ $variant['price'] ?? '' }}" placeholder="{{ __('admin.regular_price') }}"></label>
                                    <label><span>{{ __('admin.promo') }} <bdi>AED</bdi></span><input type="number" step=".01" min="0" name="variants[{{ $variantIndex }}][promo_price]" value="{{ $variant['promo_price'] ?? '' }}" placeholder="{{ __('admin.optional') }}"></label>
                                    <label><span>{{ __('admin.stock') }}</span><input type="number" min="0" name="variants[{{ $variantIndex }}][stock]" value="{{ $variant['stock'] ?? 0 }}"></label>
                                    <label><span>{{ __('admin.image') }}</span><input type="file" name="variants[{{ $variantIndex }}][image]" accept="image/png,image/jpeg,image/webp">@if(! empty($variant['image']))<img class="form-preview" src="{{ asset('storage/'.$variant['image']) }}" alt="{{ $variant['name_'.app()->getLocale()] ?? $variant['name_en'] ?? $variant['name_ar'] ?? $variant['name_fr'] ?? '' }}">@endif</label>
                                    <label class="checkbox switch-line"><input type="checkbox" name="variants[{{ $variantIndex }}][is_active]" value="1" @checked($variant['is_active'] ?? true)> {{ __('admin.active') }}</label>
                                </div>
                                <details class="seo-details" @if($errors->has('variants.'.$variantIndex.'.country_prices*')) open @endif>
                                    <summary>{{ __('catalog-pricing.variant_title') }}</summary>
                                    @include('admin.products.country-prices', ['owner' => is_scalar($variant['id'] ?? null) ? $savedVariants->get($variant['id']) : null, 'rowKey' => $variantIndex, 'template' => false])
                                </details>
                            </div>
                        @endforeach
                    </div>
                </section>
            </div>
        </main>

        <aside class="editor-sidebar">
            <section class="admin-card publish-card">
                <h2><x-admin-icon name="power" size="19"/> {{ __('admin.publish') }}</h2>
                <label class="toggle-card"><input type="checkbox" name="is_active" value="1" @checked(old('is_active', $product->exists ? $product->is_active : true))><span><strong>{{ __('admin.product_active') }}</strong><small>{{ __('admin.visible_in_store') }}</small></span></label>
                <label class="toggle-card"><input type="checkbox" name="is_featured" value="1" @checked(old('is_featured', $product->is_featured))><span><strong>{{ __('admin.featured_product') }}</strong><small>{{ __('admin.featured_sections') }}</small></span></label>
                <label class="toggle-card"><input type="checkbox" name="has_variants" value="1" data-variant-toggle @checked(old('has_variants', $product->has_variants))><span><strong>{{ __('admin.with_variants') }}</strong><small>{{ __('admin.variant_examples_short') }}</small></span></label>
                <button class="btn btn-wide" type="submit"><x-admin-icon name="save" size="18"/> {{ __('admin.save') }}</button>
            </section>

            @if($marketAvailability)
                <section class="admin-card publish-card">
                    <h2>{{ __('admin.product_country_availability') }}</h2>
                    @foreach(array_keys(\App\Models\Product::MARKET_AVAILABILITY) as $code)
                        <label class="toggle-card">
                            <input type="hidden" name="country_availability[{{ $code }}]" value="0">
                            <input type="checkbox" name="country_availability[{{ $code }}]" value="1"
                                @checked(old('country_availability.'.$code, $product->isAvailableIn($code)))>
                            <span><strong>{{ __('admin.countries.'.$code) }}</strong><small>{{ __('admin.product_available_for_sale') }}</small></span>
                        </label>
                        @error('country_availability.'.$code)<small class="field-error">{{ $message }}</small>@enderror
                    @endforeach
                </section>
            @endif

            <section class="admin-card media-card">
                <h2><x-admin-icon name="image" size="19"/> {{ __('admin.product_images') }}</h2>
                <p>{{ __('admin.product_images_help') }}</p>
                @if($product->exists && $product->images->isNotEmpty())
                    <div class="existing-images modern-existing-images">
                        @foreach($product->images as $image)
                            <label>
                                <img src="{{ asset('storage/'.$image->path) }}" alt="{{ $product->localized('name') }}">
                                <span><input type="radio" name="primary_image_choice" value="existing:{{ $image->id }}" @checked($image->is_primary)> {{ __('admin.primary_image') }}</span>
                                <span><input type="checkbox" name="remove_images[]" value="{{ $image->id }}"> {{ __('admin.remove') }}</span>
                            </label>
                        @endforeach
                    </div>
                @endif
                <label class="upload-dropzone">
                    <span>{{ __('admin.choose_images') }}</span>
                    <small>{{ __('admin.images_upload_hint') }}</small>
                    <input type="file" name="images[]" accept="image/png,image/jpeg,image/webp" multiple data-product-images-input>
                </label>
                <small class="primary-image-help">{{ __('admin.primary_image_help') }}</small>
                @error('images')<small class="field-error">{{ $message }}</small>@enderror
                @error('images.*')<small class="field-error">{{ $message }}</small>@enderror
                @error('primary_image_choice')<small class="field-error">{{ $message }}</small>@enderror
            </section>
        </aside>
    </div>

    <template id="variant-group-template">
        <article class="variant-group-row option-card">
            <div class="variant-row-head"><strong>{{ __('admin.option_group') }}</strong><button type="button" data-remove-variant-group>×</button></div>
            <div class="smart-form-grid compact">
                <input type="hidden" data-group-field="key">
                <label dir="rtl"><span>{{ __('admin.name_ar') }} *</span><input data-group-field="name_ar" placeholder="النوع" required></label>
                <label><span>{{ __('admin.name_en') }} *</span><input data-group-field="name_en" placeholder="Type" required></label>
            </div>
            <div class="group-values modern-values" data-group-values></div>
            <button type="button" class="text-button" data-add-group-value>+ {{ __('admin.add_value') }}</button>
        </article>
    </template>

    <template id="group-value-template">
        <div class="group-value-row">
            <input type="hidden" data-value-field="key">
            <input data-value-field="label_ar" placeholder="{{ __('admin.standard_ar') }}" dir="rtl" required>
            <input data-value-field="label_en" placeholder="{{ __('admin.standard') }}" required>
            <button type="button" data-remove-group-value>×</button>
        </div>
    </template>

    <template id="variant-template">
        <div class="variant-row variant-card">
            <div class="variant-row-head"><strong>{{ __('admin.new_variant') }}</strong><button type="button" data-remove-variant>×</button></div>
            <div class="variant-option-fields" data-variant-option-fields></div>
            <div class="smart-form-grid compact">
                <label dir="rtl"><span>{{ __('admin.name_ar') }}</span><input data-variant-field="name_ar" data-name="name_ar" placeholder="{{ __('admin.automatic_ar') }}"></label>
                <label><span>{{ __('admin.name_en') }}</span><input data-variant-field="name_en" data-name="name_en" placeholder="{{ __('admin.auto') }}"></label>
                <label><span>{{ __('admin.sku') }}</span><input data-variant-field="sku" data-name="sku" placeholder="{{ __('admin.auto') }}"></label>
                <label><span>{{ __('admin.price') }} <bdi>AED</bdi></span><input data-variant-field="price" type="number" step=".01" min="0" data-name="price" placeholder="{{ __('admin.regular_price') }}"></label>
                <label><span>{{ __('admin.promo') }} <bdi>AED</bdi></span><input type="number" step=".01" min="0" data-name="promo_price" placeholder="{{ __('admin.optional') }}"></label>
                <label><span>{{ __('admin.stock') }}</span><input type="number" min="0" data-name="stock" value="0"></label>
                <label><span>{{ __('admin.image') }}</span><input type="file" accept="image/png,image/jpeg,image/webp" data-name="image"></label>
                <label class="checkbox switch-line"><input type="checkbox" value="1" data-name="is_active" checked> {{ __('admin.active') }}</label>
            </div>
            <details class="seo-details">
                <summary>{{ __('catalog-pricing.variant_title') }}</summary>
                @include('admin.products.country-prices', ['owner' => null, 'rowKey' => null, 'template' => true])
            </details>
        </div>
    </template>

    <div class="sticky-save editor-sticky-save">
        <span>{{ $product->exists ? __('admin.last_saved', ['date' => $product->updated_at?->format('d/m/Y H:i')]) : __('admin.new_product') }}</span>
        <button class="btn" type="submit"><x-admin-icon name="save" size="18"/> {{ __('admin.save') }}</button>
    </div>
    <input type="hidden" name="country_price_form_complete" value="1">
</form>
@endsection
