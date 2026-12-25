@extends('layouts.store')

@push('head')
    @include('store.partials.transaction-page-styles')
@endpush

@section('body_class', 'checkout-page')

@section('content')
@php
    $deliveryCheckout = $deliveryCheckout ?? false;
    $hasDeliveryPin = $deliveryCheckout && filled($delivery['latitude']) && filled($delivery['longitude']);
    $deliveryAddress = $deliveryCheckout
        ? implode("\n", array_filter([$delivery['area'] ?? '', $delivery['address']], fn ($value) => filled($value)))
        : old('address');
    $manualAddressMode = $deliveryCheckout ? filled($delivery['address']) && !$hasDeliveryPin : old('city') && old('city') !== __('store.map_city');
    if ($deliveryCheckout) {
        $paymentMethods = $storefrontPaymentMethods->map(fn ($method) => (object) ['code' => $method['code']]);
        if (! $marketOrderPreview) {
            $paymentMethods = ($legacyDeliveryCod ?? false) ? collect([(object) ['code' => 'cod']]) : collect();
        }
        $selectedPaymentMethod = $paymentMethods->contains('code', $deliveryDraftPayment ?? null)
            ? $deliveryDraftPayment : $paymentMethods->first()?->code;
        $paymentAvailability = $paymentMethods->mapWithKeys(fn ($method) => [$method->code => ['available' => true, 'reason' => null]]);
    }
@endphp
@if($deliveryCheckout && (!$country || !$marketCartQuote['available']))
    @php($blockedTitle = ! $country ? 'store-cart-market.no_country' : ($items->contains('reason', 'price_unavailable') ? 'store-cart-market.unpriced' : 'store-cart-market.requires_review'))
    <header class="modern-page-header compact">
        <div class="container">
            <nav class="modern-breadcrumbs" aria-label="Breadcrumb"><a href="{{ \App\Support\MarketLinks::route('home') }}">{{ __('store.home') }}</a><span>/</span><a href="{{ \App\Support\MarketLinks::route('cart.index') }}">{{ __('store.cart') }}</a><span>/</span><span>{{ __('store.checkout') }}</span></nav>
            <h1>{{ __('store.checkout') }}</h1>
        </div>
    </header>
    <section class="cart-page-section" aria-labelledby="checkout-blocked-title">
        <div class="container">
            <div class="modern-empty-state" data-checkout-blocked>
                <span aria-hidden="true"><x-store-icon name="cart" size="34"/></span>
                <h2 id="checkout-blocked-title">{{ __($blockedTitle) }}</h2>
                <p>{{ __('store-cart-market.partial') }}</p>
                <a class="btn" href="{{ \App\Support\MarketLinks::route('cart.index') }}">{{ __('store-cart-market.back_to_cart') }}</a>
            </div>
        </div>
    </section>
@else
@php($selectedPaymentFee = $paymentFees[$selectedPaymentMethod] ?? 0)
<section class="section container checkout-layout"
    @if($deliveryCheckout)
    data-shipping-calculator data-delivery-root data-current="{{ $marketCode }}" data-quote-revision="{{ $marketCartRevision }}"
    data-current-total="{{ $marketCartQuote['total'] }}"
    data-subtotal="{{ $subtotal }}" data-shipping-fee="{{ $shipping['standard_fee'] }}"
    data-free-threshold="{{ $shipping['threshold'] }}" data-free-cities="{{ json_encode($shipping['city_names']) }}"
    data-currency="{{ $marketCurrency }}" data-free-label="{{ __('store.free_shipping') }}"
    data-message-city="{{ __('store.free_shipping_city') }}" data-message-threshold="{{ __('store.free_shipping_threshold_reached') }}"
    data-message-remaining="{{ __('store.free_shipping_remaining', ['amount' => ':amount']) }}"
    @elseif(!($marketCartPreview ?? false))
    data-shipping-calculator
    data-subtotal="{{ $subtotal }}"
    data-current-total="{{ number_format($subtotal + $shipping['fee'] + $selectedPaymentFee, 2, '.', '') }}"
    data-tabby-fee="{{ number_format($paymentFees['tabby'], 2, '.', '') }}"
    data-tamara-fee="{{ number_format($paymentFees['tamara'], 2, '.', '') }}"
    data-shipping-fee="{{ $shipping['reason'] === 'standard' ? $shipping['fee'] : ($storeSettings['shipping_fee'] ?? 0) }}"
    data-free-threshold="{{ $shipping['threshold'] }}"
    data-free-cities='@json($shipping['free_cities'])'
    data-currency="{{ $storeSettings['currency'] ?? 'MAD' }}"
    data-message-city="{{ __('store.free_shipping_city') }}"
    data-message-threshold="{{ __('store.free_shipping_threshold_reached') }}"
    data-message-remaining="{{ __('store.free_shipping_remaining', ['amount' => ':amount']) }}"
    data-free-label="{{ __('store.free_shipping') }}"
    @endif>
    @if($deliveryCheckout)
    @include('partials.market-manual-checkout')
    <form class="checkout-form" id="checkout-order-form" method="POST" action="{{ route('checkout.delivery.review') }}"
        data-delivery-review-form data-confirm-url="{{ route('checkout.delivery.country') }}"
        data-order-url="{{ route($marketOrderPreview ? 'checkout.market.order' : 'checkout.store') }}"
        data-checkout-url="{{ route('checkout.create') }}"
        data-refresh-url="{{ route('checkout.delivery.refresh') }}"
        @if($deliveryRefresh ?? false) data-delivery-refreshed @endif
        @if($hasDeliveryPin && request()->routeIs('checkout.delivery.country')) data-map-country-return @endif
        data-confirm-point="{{ __('store-delivery.confirm_point') }}" data-unavailable="{{ __('store.payment_unavailable') }}"
        data-review-retry="{{ __('store-delivery.review_retry') }}" data-draft-changed="{{ __('store-delivery.changed_draft') }}"
        data-total-updated="{{ __('store-delivery.total_updated', ['total' => ':total']) }}"
        data-cart-review="{{ __('store-cart-market.requires_review') }}"
        data-changed="{{ __('store-market.cart_changed') }}" data-confirmed="{{ (int) $deliveryConfirmed }}">
        @csrf @include('partials.market-cart-marker')
        <input type="hidden" name="delivery_country" value="{{ $marketCode }}">
        <input type="hidden" name="latitude" value="{{ $delivery['latitude'] }}"><input type="hidden" name="longitude" value="{{ $delivery['longitude'] }}">

        @if(filled($delivery['postal_code']))<input type="hidden" name="postal_code" value="{{ $delivery['postal_code'] }}">@endif
        <div class="checkout-payment-notice" role="alert" data-delivery-error hidden>
            <span data-delivery-error-text></span>
            <a href="{{ route('cart.index') }}" data-delivery-refresh hidden>{{ __('store-cart-market.back_to_cart') }}</a>
        </div>
    @else
    <form class="checkout-form" id="checkout-order-form" method="POST" action="{{ \App\Support\MarketLinks::route('checkout.store') }}" data-safe-submit>
        @csrf @include('partials.market-cart-marker')
        <input type="hidden" name="idempotency_key" value="{{ $idempotencyKey }}">
        <input type="hidden" name="customer_name" value="{{ filled(old('customer_name')) ? old('customer_name') : $checkoutCustomerName }}">
    @endif
        <span class="section-kicker">{{ __('store.secure_order') }}</span>
        <h1>{{ __('store.checkout') }}</h1>
        @if($deliveryCheckout && session('delivery_country_conflict'))
            <div class="checkout-payment-notice" role="alert" data-delivery-country-conflict>{{ __('store-market.cart_changed') }}</div>
        @endif
        @if($deliveryRefreshCountryChanged ?? false)
            <div class="checkout-payment-notice" role="status">{{ __('store-delivery.country_updated') }}</div>
        @elseif($deliveryRefresh ?? false)
            <div class="checkout-payment-notice" role="status">{{ __('store-delivery.updated_checkout') }}</div>
        @endif
        @if(!$deliveryCheckout && session('tabby_checkout_message'))
            <div class="checkout-payment-notice" role="alert">{{ session('tabby_checkout_message') }}</div>
        @endif
        <div class="form-grid">
            <div class="checkout-location-picker full" data-location-picker
                @if($deliveryCheckout)
                    data-map-config="{{ json_encode($country) }}" data-locality-url="{{ route('checkout.delivery.location', [], false) }}"
                    data-locality-loading="{{ __('store-delivery.locality_loading') }}" data-locality-missing="{{ __('store-delivery.locality_missing') }}"
                    data-locality-area="{{ __('store-delivery.locality_area') }}"
                    @if($hasDeliveryPin && request()->routeIs('checkout.delivery.country')) data-map-country-pin @endif
                @endif
                data-initial-mode="{{ $manualAddressMode ? 'manual' : 'map' }}" data-locating-text="{{ __('store.location_loading') }}" data-success-text="{{ __('store.location_selected') }}" data-error-text="{{ __('store.location_error') }}" data-select-text="{{ __('store.select_map_location') }}" data-address-prefix="{{ __('store.map_location') }}">
                <div class="checkout-location-heading"><strong>{{ __('store.delivery_location') }}</strong>@unless($deliveryCheckout)<small>{{ __('store.delivery_location_hint') }}</small>@endunless</div>
                <div class="checkout-map-panel" data-map-panel data-tiles-failure="{{ __('store-delivery.tiles_fail') }}" @if($manualAddressMode) hidden @endif>
                    @if($deliveryCheckout)
                        <dialog class="checkout-details-dialog delivery-country-dialog" data-map-country-dialog
                            aria-labelledby="delivery-country-dialog-title" aria-describedby="delivery-country-dialog-message"
                            data-message="{{ __('store-delivery.map_country_message', ['country' => ':country']) }}"
                            data-unavailable="{{ __('store-delivery.map_country_unavailable') }}"
                            data-countries="{{ json_encode(collect($deliveryMarkets)->map(fn ($market) => ['name' => __('admin.countries.'.$market['code']), 'bounds' => $market['bounds']])) }}">
                            <h2 id="delivery-country-dialog-title">{{ __('store-delivery.map_country_title') }}</h2>
                            <p id="delivery-country-dialog-message" data-map-country-message></p>
                            <div class="delivery-country-actions">
                                <button type="button" class="location-mode-button" data-map-country-cancel autofocus>{{ __('store-delivery.cancel') }}</button>
                                <button type="button" class="btn" data-map-country-apply>{{ __('store-delivery.map_country_apply') }}</button>
                            </div>
                        </dialog>
                        <script type="application/json" data-delivery-boundaries>{!! json_encode(\App\Services\Storefront\DeliveryDetails::boundaries(), JSON_HEX_TAG) !!}</script>
                        <button class="location-picker-button location-picker-primary" type="button" data-use-current-location><x-store-icon name="map-pin" size="19"/> {{ __('store.use_current_location') }}</button>
                    @endif
                    <div class="checkout-map-frame">
                        <div class="checkout-location-map" data-location-map-canvas aria-label="{{ __('store.delivery_location') }}"></div>
                        <div class="checkout-map-loading" data-map-loading role="status" hidden>{{ __('store.loading_map') }}</div>
                    </div>
                    <small class="map-selection-hint">{{ __('store.map_selection_hint') }}</small>
                    @unless($deliveryCheckout)
                    <button class="location-mode-button" type="button" data-map-streets data-privacy="{{ __('store-delivery.tiles_notice') }}">{{ __('store-delivery.street') }}</button>
                    <button class="location-mode-button" type="button" data-map-private hidden>{{ __('store-delivery.private_map') }}</button>
                    <button class="location-mode-button" type="button" data-map-resolve data-privacy="{{ __('store-delivery.geocode_notice') }}" hidden>{{ __('store-delivery.geocode_action') }}</button>
                    <button class="location-picker-button" type="button" data-use-current-location><x-store-icon name="map-pin" size="19"/> {{ __('store.use_current_location') }}</button>
                    @endunless
                    <p class="location-picker-status" data-location-status role="status"></p>
                    @unless($deliveryCheckout)
                    <a class="location-map-link" data-location-map target="_blank" rel="noopener" hidden>{{ __('store.open_location_map') }}</a>
                    @endunless
                    <button class="location-mode-button" type="button" data-use-manual-address>{{ __('store.or_manual_address') }}</button>
                </div>
            </div>
            <label>
                <span>{{ __('store.phone') }} *</span>
                <span class="checkout-phone-field" dir="ltr">
                    @if($deliveryCheckout)
                    <span class="checkout-phone-prefix market-prefix">
                        @foreach($contactMarkets as $code => $meta)
                            <span data-prefix="{{ $code }}" @if($contact !== $code) hidden @endif>@include('partials.market-flag', ['flag' => $code]) {{ $meta['prefix'] }}</span>
                        @endforeach
                        <select name="contact_country" aria-label="{{ __('store.phone_country') }}" dir="ltr" required>
                            @foreach($contactMarkets as $code => $meta)
                                <option value="{{ $code }}" @selected($contact === $code)>{{ ['AE'=>'🇦🇪','QA'=>'🇶🇦','OM'=>'🇴🇲'][$code] }} {{ $meta['prefix'] }}</option>
                            @endforeach
                        </select>
                    </span>
                    <input class="checkout-phone-input" name="phone" aria-label="{{ __('store.phone') }}" type="tel" value="{{ $delivery['phone'] }}" maxlength="40" inputmode="tel" autocomplete="tel-national" dir="ltr" data-uae-placeholder="{{ __('store.phone_placeholder') }}" required>
                    @else
                    <span class="checkout-phone-prefix" aria-label="{{ __('store.phone_country') }} +971">
                        <svg width="30" height="20" viewBox="0 0 30 20" aria-hidden="true" focusable="false"><path fill="#00843d" d="M0 0h30v7H0z"/><path fill="#fff" d="M0 7h30v6H0z"/><path fill="#000" d="M0 13h30v7H0z"/><path fill="#ef3340" d="M0 0h8v20H0z"/></svg>
                        <span aria-hidden="true">+971</span>
                    </span>
                    <input class="checkout-phone-input" name="phone" type="tel" value="{{ is_string(old('phone')) ? preg_replace('/^\+971/', '', old('phone')) : '' }}" inputmode="tel" autocomplete="tel-national" dir="ltr" placeholder="{{ __('store.phone_placeholder') }}" pattern="(?:\+971|00971|971|0)?5[024568][0-9]{7}" title="{{ __('store.phone_invalid') }}" @error('phone') aria-invalid="true" @enderror required>
                    @endif
                </span>
                @error('phone')<small class="field-error">{{ $message }}</small>@enderror
            </label>
            <div class="checkout-manual-fields full" data-manual-fields @if(!$manualAddressMode) hidden @endif>
                @if($deliveryCheckout && $marketCode !== 'AE')
                <label><span>{{ __('store.city') }} *</span><input name="city" list="delivery-cities" value="{{ $delivery['city'] }}" maxlength="120" required autocomplete="address-level2" data-manual-input data-shipping-city @disabled(!$manualAddressMode)>
                    <datalist id="delivery-cities">@foreach($country['regions'] as $city)<option value="{{ __('store-delivery.cities.'.$city) }}"></option>@endforeach</datalist>
                </label>
                @else
                <label><span>{{ __('store.emirate') }} *</span><select name="city" autocomplete="address-level2" required data-manual-input data-shipping-city @disabled(!$manualAddressMode)><option value="" disabled @selected(! old('city'))>{{ __('store.select_emirate') }}</option>@foreach(__('store.emirates') as $emirateValue => $emirateLabel)<option value="{{ $emirateValue }}" @selected(($deliveryCheckout ? $delivery['city'] : old('city')) === $emirateValue)>{{ $emirateLabel }}</option>@endforeach</select>@error('city')<small class="field-error">{{ $message }}</small>@enderror</label>
                @endif
                <label><span>{{ __($deliveryCheckout && $marketCode !== 'AE' ? 'store.delivery_area' : 'store.address') }} *</span><textarea name="address" autocomplete="street-address" maxlength="1000" placeholder="{{ __('store.manual_address_placeholder') }}" required data-manual-input data-delivery-address @disabled(!$manualAddressMode)>{{ $deliveryAddress }}</textarea>@error('address')<small class="field-error">{{ $message }}</small>@enderror</label>
                <button class="location-mode-button" type="button" data-use-map-location>{{ __('store.choose_on_map') }}</button>
            </div>
            <label class="full"><span>{{ __('store.note') }}</span><textarea name="note" placeholder="{{ __('store.note_placeholder') }}">{{ $deliveryCheckout ? ($delivery['note'] ?? '') : old('note') }}</textarea>@error('note')<small class="field-error">{{ $message }}</small>@enderror</label>
        </div>
        <h3>{{ __('store.payment_method') }}</h3>
        <div class="payment-methods-grid">
            @foreach($paymentMethods as $method)
                @php($availability = $paymentAvailability[$method->code] ?? ['available' => false, 'reason' => 'not_configured'])
                @php($belowMinimum = ($availability['reason'] ?? null) === 'below_minimum')
                <label class="payment-choice payment-choice-{{ $method->code }} @if($belowMinimum) payment-choice-minimum @elseif(!$availability['available']) payment-choice-disabled @endif"
                    @if(in_array($method->code, ['tabby', 'tamara'], true) && isset($availability['minimum_amount']))
                        data-bnpl-minimum="{{ number_format($availability['minimum_amount'], 2, '.', '') }}"
                        data-provider-name="{{ __('store.payment_methods.'.$method->code.'.name') }}"
                    @endif>
                    <input type="radio" name="payment_method" value="{{ $method->code }}" @checked($selectedPaymentMethod === $method->code) @disabled(!$availability['available'] && !$belowMinimum)>
                    <span class="payment-choice-copy">
                        <strong class="payment-choice-title">
                            @if($method->code === 'tabby')
                                <img class="payment-provider-logo" src="{{ asset('images/payments/tabby-wordmark.svg') }}" alt="" width="165" height="48">
                                <span>{{ __('store.tabby_pay_later') }}</span>
                            @elseif($method->code === 'tamara')
                                <img class="payment-provider-logo" src="{{ asset('images/payments/tamara-wordmark-'.(app()->getLocale() === 'ar' ? 'ar' : 'en').'.svg') }}" alt="" width="{{ app()->getLocale() === 'ar' ? 417 : 545 }}" height="{{ app()->getLocale() === 'ar' ? 123 : 107 }}">
                                <span>{{ __('store.payment_info.tamara.short') }}</span>
                            @else
                                <x-store-icon class="payment-choice-icon" :name="$method->code === 'cod' ? 'truck' : 'credit-card'" size="20" />
                                {{ __('store.payment_methods.'.$method->code.'.name') }}
                            @endif
                        </strong>
                        @if(in_array($method->code, ['tabby', 'tamara'], true) && isset($availability['minimum_amount']))
                            <small class="payment-minimum-caption" data-payment-minimum-caption @if(!$belowMinimum) hidden @endif>{{ __('store.bnpl_minimum_caption', ['amount' => number_format($availability['minimum_amount'], 2).' '.$availability['currency']]) }}</small>
                        @elseif($method->code === 'myfatoorah' && $availability['reason'] === 'unsupported_currency')
                            <small>{{ __('store.myfatoorah_currency_unavailable', ['currency' => $availability['currency']]) }}</small>
                        @elseif(!$availability['available'] && !$belowMinimum)
                            <small>{{ __('store.payment_unavailable') }}</small>
                        @endif
                        @if(in_array($method->code, ['tabby', 'tamara'], true) && $paymentFees[$method->code] > 0)
                            <small data-payment-fee-notice @if($selectedPaymentMethod !== $method->code) hidden @endif>{{ __('store.payment_fee_notice', ['provider' => __('store.payment_methods.'.$method->code.'.name'), 'percentage' => number_format($paymentFeePercentages[$method->code], 2), 'amount' => number_format($paymentFees[$method->code], 2).' '.($storeSettings['currency'] ?? 'MAD')]) }}</small>
                        @endif
                    </span>
                    @if(!$availability['available'] && !$belowMinimum)<em>{{ __('store.unavailable') }}</em>@endif
                </label>
                @if($method->code === 'tabby')
                    <section class="tabby-checkout-details" data-tabby-checkout-details @if($selectedPaymentMethod !== 'tabby') hidden @endif>
                        <h4>{{ __('store.tabby_checkout_heading') }}</h4>
                        <p>{{ __('store.tabby_checkout_intro') }}</p>
                        @if($tabbySnippet)
                            <div id="tabby-checkout-card" class="tabby-snippet tabby-checkout-snippet" data-tabby-snippet="card"
                                data-price="{{ number_format($subtotal + $shipping['fee'] + ($paymentFees['tabby'] ?? 0), 2, '.', '') }}"
                                data-currency="AED" data-lang="{{ app()->getLocale() === 'ar' ? 'ar' : 'en' }}"
                                data-public-key="{{ $tabbySnippet['public_key'] }}" data-merchant-code="{{ $tabbySnippet['merchant_code'] }}"
                                @if($selectedPaymentMethod !== 'tabby') hidden @endif></div>
                        @else
                            <p class="tabby-checkout-fallback">{{ __('store.tabby_checkout_fallback') }}</p>
                        @endif
                    </section>
                @endif
            @endforeach
        </div>
        @error('payment_method')<small class="field-error">{{ $message }}</small>@enderror
        @error('cart')<small class="field-error">{{ $message }}</small>@enderror
        @if($deliveryCheckout && !$selectedPaymentMethod)<small class="field-error">{{ __('store.payment_unavailable') }}</small>@endif
        @if($deliveryCheckout)
        <dialog class="checkout-phone-dialog" data-phone-review
            aria-labelledby="checkout-phone-review-title" aria-describedby="checkout-phone-review-hint">
            <div class="checkout-phone-review-heading">
                <h2 id="checkout-phone-review-title">{{ __('store-delivery.phone_review_title') }}</h2>
                <button class="checkout-phone-review-close" type="button" data-phone-review-close aria-label="{{ __('store.close') }}" autofocus>
                    <x-store-icon name="close" size="22"/>
                </button>
            </div>
            <p id="checkout-phone-review-hint">{{ __('store-delivery.phone_review_hint') }}</p>
            <div class="checkout-phone-review-field">
                <div>
                    <span class="checkout-phone-review-label">{{ __('store.phone') }}</span>
                    <bdi class="checkout-phone-review-number" dir="ltr" data-phone-review-number></bdi>
                </div>
                <button type="button" class="checkout-phone-review-edit" data-phone-review-edit>{{ __('store-delivery.phone_review_edit') }}</button>
            </div>
            <button type="button" class="btn checkout-phone-review-confirm" data-phone-review-confirm>{{ __('store.place_order') }}</button>
        </dialog>
        @endif
        @unless($deliveryCheckout)
        <div class="checkout-details-modal" data-bnpl-modal
            data-hint-tabby="{{ __('store.bnpl_details_hint_tabby') }}"
            data-hint-tamara="{{ __('store.bnpl_details_hint_tamara') }}"
            data-continue-tabby="{{ __('store.bnpl_continue_tabby') }}"
            data-continue-tamara="{{ __('store.bnpl_continue_tamara') }}"
            data-required-message="{{ __('store.bnpl_field_required') }}"
            data-invalid-name-message="{{ __('store.bnpl_invalid_name') }}"
            data-invalid-email-message="{{ __('store.bnpl_invalid_email') }}"
            data-invalid-postal-message="{{ __('store.bnpl_invalid_postal') }}"
            data-open-on-load="{{ in_array(old('payment_method'), ['tabby', 'tamara'], true) && ($errors->has('email') || $errors->has('postal_code') || $errors->has('customer_name')) ? '1' : '0' }}"
            hidden>
            <button class="checkout-details-overlay" type="button" data-bnpl-close aria-label="{{ __('store.close') }}"></button>
            <section class="checkout-details-dialog" role="dialog" aria-modal="true" aria-labelledby="checkout-details-title" aria-describedby="checkout-details-hint" tabindex="-1">
                <button class="checkout-details-close" type="button" data-bnpl-close aria-label="{{ __('store.close') }}"><x-store-icon name="close" size="21"/></button>
                <h2 id="checkout-details-title">{{ __('store.bnpl_details_title') }}</h2>
                <p id="checkout-details-hint" data-bnpl-hint></p>
                <div class="checkout-details-fields">
                    <label data-bnpl-name-field hidden><span>{{ __('store.customer_name') }} *</span>
                        <input data-bnpl-name-input value="{{ old('customer_name') }}" autocomplete="name" maxlength="190">
                        <small class="field-error" data-bnpl-error="name" @error('customer_name') data-server-error @enderror role="alert">@error('customer_name'){{ $message }}@enderror</small>
                    </label>
                    <label data-bnpl-email-field hidden><span>{{ __('store.email') }} *</span>
                        <input name="email" data-bnpl-email-input value="{{ old('email') }}" inputmode="email" autocomplete="email" autocapitalize="off" maxlength="190" disabled>
                        <small class="field-error" data-bnpl-error="email" @error('email') data-server-error @enderror role="alert">@error('email'){{ $message }}@enderror</small>
                    </label>
                    <label data-bnpl-postal-field hidden><span>{{ __('store.postal_code') }} *</span>
                        <input name="postal_code" data-bnpl-postal-input value="{{ old('postal_code') }}" autocomplete="postal-code" maxlength="32" disabled>
                        <small class="field-error" data-bnpl-error="postal" @error('postal_code') data-server-error @enderror role="alert">@error('postal_code'){{ $message }}@enderror</small>
                    </label>
                </div>
                <button class="btn checkout-details-continue" type="button" data-bnpl-continue data-loading-label="{{ __('store.processing_order') }}"></button>
            </section>
        </div>
        <div class="checkout-details-modal checkout-minimum-modal" data-bnpl-minimum-modal
            data-title-tabby="{{ __('store.bnpl_minimum_title', ['provider' => __('store.payment_methods.tabby.name')]) }}"
            data-title-tamara="{{ __('store.bnpl_minimum_title', ['provider' => __('store.payment_methods.tamara.name')]) }}"
            data-message-tabby="{{ __('store.bnpl_minimum_message', ['provider' => __('store.payment_methods.tabby.name')]) }}"
            data-message-tamara="{{ __('store.bnpl_minimum_message', ['provider' => __('store.payment_methods.tamara.name')]) }}"
            data-remaining-template="{{ __('store.bnpl_minimum_remaining', ['amount' => ':amount']) }}"
            hidden>
            <button class="checkout-details-overlay" type="button" data-bnpl-minimum-close aria-label="{{ __('store.close') }}"></button>
            <section class="checkout-details-dialog checkout-minimum-dialog" role="dialog" aria-modal="true" aria-labelledby="checkout-minimum-title" aria-describedby="checkout-minimum-message" tabindex="-1">
                <button class="checkout-details-close" type="button" data-bnpl-minimum-close aria-label="{{ __('store.close') }}"><x-store-icon name="close" size="21"/></button>
                <span class="checkout-minimum-symbol"><x-store-icon name="cart" size="27" /></span>
                <span class="checkout-minimum-kicker">{{ __('store.bnpl_minimum_kicker') }}</span>
                <h2 id="checkout-minimum-title" data-bnpl-minimum-title></h2>
                <p id="checkout-minimum-message" data-bnpl-minimum-message></p>
                <div class="checkout-minimum-amounts">
                    <div><small>{{ __('store.bnpl_current_total') }}</small><strong data-bnpl-current-total></strong></div>
                    <div><small>{{ __('store.bnpl_required_total') }}</small><strong data-bnpl-required-total></strong></div>
                </div>
                <p class="checkout-minimum-remaining" data-bnpl-remaining></p>
                <a class="btn checkout-minimum-shop" href="{{ \App\Support\MarketLinks::route('products.index') }}"><x-store-icon name="plus" size="19" />{{ __('store.bnpl_add_products') }}</a>
                <button class="checkout-minimum-back" type="button" data-bnpl-minimum-close>{{ __('store.bnpl_back_to_checkout') }}</button>
            </section>
        </div>
        <noscript><div class="checkout-details-noscript"><label>{{ __('store.customer_name') }}<input name="customer_name" value="{{ old('customer_name') }}"></label><label>{{ __('store.email') }}<input type="email" name="email" value="{{ old('email') }}"></label><label>{{ __('store.postal_code') }}<input name="postal_code" value="{{ old('postal_code') }}"></label></div></noscript>
        @endunless
    </form>
    <div class="checkout-sidebar">
        <aside class="order-box" @if($deliveryCheckout) data-delivery-summary @endif>
            <h2>{{ __('store.order_summary') }}</h2>
            @foreach($items as $item)
                @php($imagePath = $item['variant']?->image ?: $item['product']->primaryImage?->path)
                <div class="checkout-summary-item">
                    <span class="summary-item-image">
                        @if($imagePath)
                            <x-responsive-image :path="$imagePath" :alt="$item['product']->localized('name')" :width="58" :height="58" :widths="[160]" sizes="58px" data-product-image-fallback />
                        @else
                            <span>{{ mb_substr($item['product']->localized('name'), 0, 1) }}</span>
                        @endif
                    </span>
                    <span class="summary-item-copy">{{ $item['product']->localized('name') }} @if($item['variant']) — {{ $item['variant']->localized('name') }} @endif × {{ $item['quantity'] }}</span>
                    <strong>@if($marketCartPreview ?? false){{ $item['total'] }} {{ $marketCartQuote['currency'] }}@else{{ number_format($item['total'], 2) }} {{ $storeSettings['currency'] ?? 'MAD' }}@endif</strong>
                </div>
            @endforeach
            @if($deliveryCheckout)
                <div><span>{{ __('store.shipping') }}</span><strong data-shipping-amount>{{ $shipping['free'] ? __('store.free_shipping') : $shipping['fee'].' '.$marketCurrency }}</strong></div>
                <p class="checkout-shipping-message" data-shipping-message hidden></p>
                <div class="order-total"><span>{{ __('store.total') }}</span><strong data-checkout-total>{{ $marketCartQuote['total'] }} {{ $marketCurrency }}</strong></div>
            @elseif($marketCartPreview ?? false)
                @include('partials.market-cart-totals', ['quote' => $marketCartQuote])
            @else
            <div><span>{{ __('store.shipping') }}</span><strong data-shipping-amount>{{ $shipping['is_free'] ? __('store.free_shipping') : number_format($shipping['fee'], 2).' '.($storeSettings['currency'] ?? 'MAD') }}</strong></div>
            @foreach(['tabby', 'tamara'] as $provider)
                @if($paymentFees[$provider] > 0)<div data-payment-fee-row="{{ $provider }}" @if($selectedPaymentMethod !== $provider) hidden @endif><span>{{ __('store.payment_fee_label', ['provider' => __('store.payment_methods.'.$provider.'.name'), 'percentage' => number_format($paymentFeePercentages[$provider], 2)]) }}</span><strong>{{ number_format($paymentFees[$provider], 2) }} {{ $storeSettings['currency'] ?? 'MAD' }}</strong></div>@endif
            @endforeach
            <p class="checkout-shipping-message" data-shipping-message @if(!$shipping['is_free'] && $shipping['remaining'] <= 0) hidden @endif>
                @if($shipping['is_free']) {{ __('store.free_shipping_threshold_reached') }}
                @elseif($shipping['remaining'] > 0) {{ __('store.free_shipping_remaining', ['amount' => number_format($shipping['remaining'], 2).' '.($storeSettings['currency'] ?? 'MAD')]) }}
                @endif
            </p>
            <div class="order-total"><span>{{ __('store.total') }}</span><strong data-checkout-total>{{ number_format($subtotal + $shipping['fee'] + $selectedPaymentFee, 2) }} {{ $storeSettings['currency'] ?? 'MAD' }}</strong></div>
            @endif
            <p class="summary-security"><x-store-icon name="shield" size="17"/> {{ __('store.secure_order_text') }}</p>
        </aside>
        <div class="checkout-submit-bar">
            <span><small>{{ __('store.total') }}</small><strong data-checkout-total>@if($marketCartPreview ?? false)<bdi>{{ $marketCartQuote['total'] }} {{ $marketCartQuote['currency'] }}</bdi>@else{{ number_format($subtotal + $shipping['fee'] + $selectedPaymentFee, 2) }} {{ $storeSettings['currency'] ?? 'MAD' }}@endif</strong></span>
            <button class="btn" type="submit" form="checkout-order-form" @disabled($deliveryCheckout && !$selectedPaymentMethod) data-submit-label="{{ __('store.place_order') }}" data-loading-label="{{ __('store.processing_order') }}">{{ __('store.place_order') }} <x-store-icon name="arrow" size="18"/></button>
        </div>
    </div>
</section>
@endif
@endsection
