{{-- Only parsed by browsers with scripting disabled. QR/map controls are not prerequisites for delivery. --}}
<noscript>
    <style>[data-delivery-root] #checkout-order-form,[data-delivery-root] button[form="checkout-order-form"]{display:none!important}</style>
    <section class="checkout-form" aria-labelledby="manual-checkout-title">
        <h1 id="manual-checkout-title">{{ __('store.checkout') }}</h1>
        @if(!$deliveryConfirmed)
            <form method="POST" action="{{ \App\Support\MarketLinks::route('checkout.delivery.country') }}">
                @csrf @include('partials.market-cart-marker')
                <input type="hidden" name="country" value="{{ $marketCode }}">
                <p>{{ __('store-delivery.country') }}: <strong>{{ __('admin.countries.'.$marketCode) }}</strong></p>
                <button class="btn" type="submit">{{ __('store-delivery.apply') }}</button>
            </form>
        @else
            <form method="POST" action="{{ \App\Support\MarketLinks::route('checkout.delivery.review') }}" data-manual-delivery-review>
                @csrf @include('partials.market-cart-marker')
                <input type="hidden" name="delivery_country" value="{{ $marketCode }}">
                <div class="form-grid">
                    <label><span>{{ __('store-delivery.prefix') }}</span><select name="contact_country" required>
                    @foreach($contactMarkets as $code => $meta)<option value="{{ $code }}" @selected($code === $contact)>{{ __('admin.countries.'.$code) }} ({{ $meta['prefix'] }})</option>@endforeach
                    </select></label>
                    <label><span>{{ __('store.phone') }} *</span><input name="phone" type="tel" autocomplete="tel" dir="ltr" required maxlength="40" value="{{ $delivery['phone'] }}"></label>
                    @if($marketCode === 'AE')
                    <label><span>{{ __('store.emirate') }} *</span><select name="city" required autocomplete="address-level2">
                        <option value="" disabled @selected(!$delivery['city'])>{{ __('store.select_emirate') }}</option>
                        @foreach(__('store.emirates') as $value => $label)<option value="{{ $value }}" @selected($delivery['city'] === $value)>{{ $label }}</option>@endforeach
                    </select></label>
                    @else
                    <label><span>{{ __('store.city') }} *</span><input name="city" required maxlength="120" autocomplete="address-level2" value="{{ $delivery['city'] }}"></label>
                    @endif
                    <label><span>{{ __($marketCode === 'AE' ? 'store.address' : 'store.delivery_area') }} *</span><textarea name="address" autocomplete="street-address" maxlength="1000" required>{{ $deliveryAddress }}</textarea></label>
                    <label><span>{{ __('store.postal_code') }}</span><input name="postal_code" maxlength="32" autocomplete="postal-code" value="{{ $delivery['postal_code'] }}"></label>
                    <label class="full"><span>{{ __('store.note') }}</span><textarea name="note" maxlength="1500">{{ $delivery['note'] ?? '' }}</textarea></label>
                </div>
                @foreach(($deliveryErrors ?? []) as $messages)@foreach($messages as $error)<p role="alert">{{ $error }}</p>@endforeach @endforeach
                <button class="btn" type="submit">{{ __('store-delivery.review') }}</button>
            </form>
            @if($deliveryReviewed)
                <p role="status">{{ __('store-delivery.reviewed') }} <bdi>{{ $marketCartQuote['total'] }} {{ $marketCurrency }}</bdi></p>
                <p>{{ __('store-delivery.phone_review_title') }} <strong><bdi dir="ltr">{{ $delivery['phone'] }}</bdi></strong></p>
                @if($deliveryCanStageOrder ?? false)
                    @php($manualChoices = ($marketPaymentPreview ?? false) ? ($deliveryPaymentChoices ?? []) : ['cod' => ['key' => $deliveryStageKey, 'token' => $deliveryStageToken]])
                    @foreach($manualChoices as $method => $choice)
                        <form method="POST" action="{{ \App\Support\MarketLinks::route('checkout.market.order') }}">
                            @csrf @include('partials.market-cart-marker')
                            <input type="hidden" name="payment_method" value="{{ $method }}">
                            <input type="hidden" name="idempotency_key" value="{{ $choice['key'] }}">
                            <input type="hidden" name="order_review" value="{{ $choice['token'] }}">
                            <button class="btn" type="submit">{{ __('store.place_order') }}: {{ __('store.payment_methods.'.$method.'.name') }}</button>
                        </form>
                    @endforeach
                @elseif($deliveryCanTestCod ?? false)
                    <form method="POST" action="{{ \App\Support\MarketLinks::route('checkout.store') }}">
                        @csrf @include('partials.market-cart-marker') <input type="hidden" name="payment_method" value="cod">
                        <input type="hidden" name="idempotency_key" value="{{ $deliveryOrderKey }}">
                        @foreach(['phone','city','postal_code','note'] as $field)<input type="hidden" name="{{ $field }}" value="{{ $delivery[$field] ?? '' }}">@endforeach
                        <input type="hidden" name="address" value="{{ $deliveryOrderAddress ?? $delivery['address'] }}">
                        <button class="btn" type="submit">{{ __('store-delivery.test_cod') }}</button>
                    </form>
                @else <p>{{ __('store-delivery.review_only') }}</p> @endif
            @endif
        @endif
    </section>
</noscript>
