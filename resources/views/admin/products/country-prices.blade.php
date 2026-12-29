@php
    $saved = $owner?->relationLoaded('countryPrices') ? $owner->countryPrices->keyBy('code') : collect();
    $prefix = $rowKey === null ? '' : 'variants['.$rowKey.']';
    $dot = $rowKey === null ? 'country_prices.' : 'variants.'.$rowKey.'.country_prices.';
@endphp
<p class="country-price-help">{{ __('catalog-pricing.help') }}</p>
<div class="country-price-grid">
    @foreach(['QA' => ['QAR', 2], 'OM' => ['OMR', 3]] as $code => [$currency, $scale])
        @php
            $pivot = $saved->get($code)?->pivot;
            $clear = !$template && in_array(old($dot.$code.'.clear'), [true, 1, '1'], true);
            $step = $scale === 3 ? '0.001' : '0.01';
        @endphp
        <fieldset class="country-price-card" data-country-price>
            <legend>{{ __('admin.countries.'.$code) }} <bdi>{{ $currency }}</bdi></legend>
            @foreach(['price' => 'regular_price', 'promo_price' => 'promo_price'] as $field => $label)
                @php
                    $suffix = '[country_prices]['.$code.']['.$field.']';
                    $fieldPath = $dot.$code.'.'.$field;
                    $value = $pivot?->{$field};
                    if ($value !== null) {
                        [$whole, $fraction] = array_pad(explode('.', (string) $value, 2), 2, '');
                        $value = $whole.'.'.substr(str_pad($fraction, $scale, '0'), 0, $scale);
                    }
                    $persisted = $value ?? '';
                    $value = $template ? '' : old($fieldPath, $value);
                @endphp
                <label>
                    <span>{{ __('admin.'.$label) }} <bdi>({{ $currency }})</bdi></span>
                    <input type="number" dir="ltr" inputmode="decimal" min="0" step="{{ $step }}"
                        @if($template) data-variant-price-name="{{ $suffix }}"
                        @else name="{{ $rowKey === null ? 'country_prices['.$code.']['.$field.']' : $prefix.$suffix }}" @endif
                        data-country-amount="{{ $field }}" data-saved-price="{{ $persisted }}" value="{{ is_scalar($value) ? $value : '' }}"
                        placeholder="{{ $scale === 3 ? '0.000' : '0.00' }}"
                        @if(!$template && $errors->has($fieldPath)) aria-invalid="true" @endif>
                    @if(!$template) @error($fieldPath)<small class="field-error">{{ $message }}</small>@enderror @endif
                </label>
            @endforeach
            @php($suffix = '[country_prices]['.$code.'][clear]')
            <label class="country-price-clear">
                <input type="checkbox" value="1" data-clear-price @checked($clear)
                    @if($template) data-variant-price-name="{{ $suffix }}"
                    @else name="{{ $rowKey === null ? 'country_prices['.$code.'][clear]' : $prefix.$suffix }}" @endif>
                <span>{{ __('catalog-pricing.clear') }}</span>
            </label>
        </fieldset>
    @endforeach
</div>
