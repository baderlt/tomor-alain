@if(($marketPreview ?? false) && request()->attributes->get('storefront_country_source') === 'url' && in_array(request()->attributes->get('storefront_country'), ['AE','QA','OM'], true))
    <input type="hidden" name="country" value="{{ request()->attributes->get('storefront_country') }}">
@endif
