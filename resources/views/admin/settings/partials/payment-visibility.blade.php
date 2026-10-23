<div class="payment-storefront-visibility">
    <strong>{{ __('admin.storefront_visibility') }}</strong>
    <p>{{ __('admin.storefront_visibility_help') }}</p>
    @foreach(['show_on_home' => 'show_on_home', 'show_in_quick_product_popup' => 'show_in_quick_product_popup'] as $field => $label)
        <label class="checkbox"><input type="checkbox" name="{{ $provider }}_{{ $field }}" value="1" @checked(old('myfatoorah_region') !== null ? old($provider.'_'.$field, false) : $configuration[$field])> {{ __('admin.'.$label) }}</label>
    @endforeach
</div>
