@extends('layouts.store')

@push('head')
    @include('store.partials.transaction-page-styles')
@endpush

@section('body_class', 'checkout-page')

@section('content')
@php($manualAddressMode = old('city') && old('city') !== __('store.map_city'))
@php($selectedPaymentFee = $paymentFees[$selectedPaymentMethod] ?? 0)
<section class="section container checkout-layout"
    @unless($marketCartPreview ?? false)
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
    @endunless>
    <form class="checkout-form" id="checkout-order-form" method="POST" action="{{ \App\Support\MarketLinks::route('checkout.store') }}" data-safe-submit>
        @csrf @include('partials.market-cart-marker')
        <input type="hidden" name="idempotency_key" value="{{ $idempotencyKey }}">
        <input type="hidden" name="customer_name" value="{{ filled(old('customer_name')) ? old('customer_name') : $checkoutCustomerName }}">
        <span class="section-kicker">{{ __('store.secure_order') }}</span>
        <h1>{{ __('store.checkout') }}</h1>
        @if(session('tabby_checkout_message'))
            <div class="checkout-payment-notice" role="alert">{{ session('tabby_checkout_message') }}</div>
        @endif
        <div class="form-grid">
            <div class="checkout-location-picker full" data-location-picker data-initial-mode="{{ $manualAddressMode ? 'manual' : 'map' }}" data-locating-text="{{ __('store.location_loading') }}" data-success-text="{{ __('store.location_selected') }}" data-error-text="{{ __('store.location_error') }}" data-select-text="{{ __('store.select_map_location') }}" data-address-prefix="{{ __('store.map_location') }}">
                <div class="checkout-location-heading"><strong>{{ __('store.delivery_location') }}</strong><small>{{ __('store.delivery_location_hint') }}</small></div>
                <div class="checkout-map-panel" data-map-panel @if($manualAddressMode) hidden @endif>
                    <div class="checkout-location-map" data-location-map-canvas aria-label="{{ __('store.delivery_location') }}"></div>
                    <small class="map-selection-hint">{{ __('store.map_selection_hint') }}</small>
                    <button class="location-picker-button" type="button" data-use-current-location><x-store-icon name="map-pin" size="19"/> {{ __('store.use_current_location') }}</button>
                    <p class="location-picker-status" data-location-status role="status"></p>
                    <a class="location-map-link" data-location-map target="_blank" rel="noopener" hidden>{{ __('store.open_location_map') }}</a>
                    <button class="location-mode-button" type="button" data-use-manual-address>{{ __('store.or_manual_address') }}</button>
                </div>
            </div>
            <label>
                <span>{{ __('store.phone') }} *</span>
                <span class="checkout-phone-field" dir="ltr">
                    <span class="checkout-phone-prefix" aria-label="{{ __('store.phone_country') }} +971">
                        <svg width="30" height="20" viewBox="0 0 30 20" aria-hidden="true" focusable="false"><path fill="#00843d" d="M0 0h30v7H0z"/><path fill="#fff" d="M0 7h30v6H0z"/><path fill="#000" d="M0 13h30v7H0z"/><path fill="#ef3340" d="M0 0h8v20H0z"/></svg>
                        <span aria-hidden="true">+971</span>
                    </span>
                    <input class="checkout-phone-input" name="phone" type="tel" value="{{ is_string(old('phone')) ? preg_replace('/^\+971/', '', old('phone')) : '' }}" inputmode="tel" autocomplete="tel-national" dir="ltr" placeholder="{{ __('store.phone_placeholder') }}" pattern="(?:\+971|00971|971|0)?5[024568][0-9]{7}" title="{{ __('store.phone_invalid') }}" @error('phone') aria-invalid="true" @enderror required>
                </span>
                @error('phone')<small class="field-error">{{ $message }}</small>@enderror
            </label>
            <div class="checkout-manual-fields full" data-manual-fields @if(!$manualAddressMode) hidden @endif>
                <label><span>{{ __('store.emirate') }} *</span><select name="city" autocomplete="address-level2" required data-manual-input data-shipping-city @disabled(!$manualAddressMode)><option value="" disabled @selected(! old('city'))>{{ __('store.select_emirate') }}</option>@foreach(__('store.emirates') as $emirateValue => $emirateLabel)<option value="{{ $emirateValue }}" @selected(old('city') === $emirateValue)>{{ $emirateLabel }}</option>@endforeach</select>@error('city')<small class="field-error">{{ $message }}</small>@enderror</label>
                <label><span>{{ __('store.address') }} *</span><textarea name="address" autocomplete="street-address" placeholder="{{ __('store.manual_address_placeholder') }}" required data-manual-input data-delivery-address @disabled(!$manualAddressMode)>{{ old('address') }}</textarea>@error('address')<small class="field-error">{{ $message }}</small>@enderror</label>
                <button class="location-mode-button" type="button" data-use-map-location>{{ __('store.choose_on_map') }}</button>
            </div>
            <label class="full"><span>{{ __('store.note') }}</span><textarea name="note" placeholder="{{ __('store.note_placeholder') }}">{{ old('note') }}</textarea>@error('note')<small class="field-error">{{ $message }}</small>@enderror</label>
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
    </form>
    <div class="checkout-sidebar">
        <aside class="order-box">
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
                    <strong>@if($marketCartPreview ?? false)<bdi>{{ $item['total'] }} {{ $marketCartQuote['currency'] }}</bdi>@else{{ number_format($item['total'], 2) }} {{ $storeSettings['currency'] ?? 'MAD' }}@endif</strong>
                </div>
            @endforeach
            @if($marketCartPreview ?? false)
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
            <button class="btn" type="submit" form="checkout-order-form" data-submit-label="{{ __('store.place_order') }}" data-loading-label="{{ __('store.processing_order') }}">{{ __('store.place_order') }} <x-store-icon name="arrow" size="18"/></button>
        </div>
    </div>
</section>
@endsection
