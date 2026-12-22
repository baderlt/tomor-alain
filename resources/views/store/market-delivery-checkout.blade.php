@php
    $draft = is_array($delivery ?? null) ? $delivery : [];
    $text = static fn (string $key) => is_scalar($draft[$key] ?? null) ? (string) $draft[$key] : '';
    $markets = $deliveryMarkets ?? [];
    $current = $marketCode ?? null;
    $prefixes = array_map(static fn (array $c) => $c['prefix'], $contactMarkets ?? $markets);
    $placeNames = __('store-delivery.cities');
    $countryNames = array_combine(array_keys($prefixes), array_map(static fn ($c) => __('admin.countries.'.$c), array_keys($prefixes)));
    $contact = isset($prefixes[$text('contact_country')]) ? $text('contact_country') : ($current ?? '');
    $quote = $marketCartQuote ?? [];
    $lines = collect($quote['items'] ?? []);
    $unit = $quote['currency'] ?? null;
    $ready = (bool) ($deliveryReviewed ?? false);
    $mapLink = $ready ? ($deliveryMapsUrl ?? null) : null;
    $confirmed = (bool) ($deliveryConfirmed ?? false);
    $range = $current && isset($markets[$current]) ? $markets[$current] : [];
    $blockMissingDelivery = ($marketOrderPreview ?? false) && ($quote['lines_available'] ?? false) && ! $lines->isEmpty() && ($quote['shipping']['fee'] ?? null) === null;
    $hadPin = $text('latitude') !== '' || $text('longitude') !== '';
@endphp
<!doctype html>
<html lang="{{ app()->getLocale() }}" dir="{{ app()->getLocale() === 'ar' ? 'rtl' : 'ltr' }}">
<head>
    <meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
    <meta name="robots" content="noindex,nofollow"><meta name="referrer" content="no-referrer">
    <title>{{ __('store-delivery.title') }}</title>
    @vite(['resources/css/storefront.css','resources/js/market-delivery.js'])
</head>
<body class="storefront delivery-page">
<main class="delivery-wrap" data-delivery-root data-current="{{ $current }}" data-confirmed="{{ (int) $confirmed }}"
      data-ready="{{ (int) $ready }}" data-prior-city="{{ (int) !empty($quote['city']) }}" data-market-meta="{{ json_encode($markets, JSON_UNESCAPED_UNICODE) }}" data-map-meta="{{ json_encode($contactMarkets ?? $markets, JSON_UNESCAPED_UNICODE) }}" data-place-names="{{ json_encode($placeNames, JSON_UNESCAPED_UNICODE) }}" data-country-names="{{ json_encode($countryNames, JSON_UNESCAPED_UNICODE) }}">
    <a class="continue-link" href="{{ \App\Support\MarketLinks::route('cart.index') }}">{{ __('store.view_cart') }}</a>
    <header class="delivery-heading"><span class="section-kicker">{{ __('store-delivery.kicker') }}</span><h1>{{ __('store-delivery.title') }}</h1><p>{{ __('store-delivery.intro') }}</p></header>
    @if(!empty($marketCartNotice))<p class="market-cart-warning" role="status">{{ $marketCartNotice }}</p>@endif
    @if(isset($errors) && $errors->any())
    <div role="alert" tabindex="-1" class="market-cart-warning" id="delivery-errors"><ul>@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div>
    @endif
    <div class="delivery-columns"><div class="delivery-stack">
        <section class="delivery-box" aria-labelledby="delivery-country-label">
            <h2 id="delivery-country-label">{{ __('store-delivery.country') }}</h2>
            <form method="POST" action="{{ \App\Support\MarketLinks::route('checkout.delivery.country') }}" data-delivery-country-form>
                @csrf @include('partials.market-cart-marker')
                @foreach(['contact_country','phone','address','area','postal_code','city'] as $field)<input type="hidden" name="{{ $field }}" value="{{ $field === 'contact_country' ? $contact : $text($field) }}">@endforeach
                <label class="delivery-field"><span>{{ __('store-delivery.country') }}</span>
                <select name="country" required>
                    @if(!isset($markets[$current])) <option value="">{{ __('store-delivery.country_needed') }}</option> @endif
                    @foreach($markets as $code => $meta)<option value="{{ $code }}" @selected($code === $current)>{{ __('admin.countries.'.$code) }}</option>@endforeach
                </select></label>
                <p>{{ __('store-delivery.country_note') }}</p>
                <noscript><p>{{ __('store-delivery.noscript') }}</p></noscript>
                <div data-switch-box>
                    <label class="delivery-consent"><input type="checkbox" name="confirm_change" value="1"> <span>{{ __('store-delivery.country_check') }}</span></label>
                    <button type="button" data-switch-cancel hidden>{{ __('store-delivery.cancel') }}</button>
                </div>
                <button class="btn" type="submit">{{ __('store-delivery.apply') }}</button>
                @if($confirmed && $current)<small data-confirmed-note>{{ __('store-delivery.checked') }}: {{ __('admin.countries.'.$current) }}</small>@endif
                <span role="status" data-country-status></span>
            </form>
        </section>
        @if($current && isset($markets[$current]))
        <section class="delivery-box" aria-labelledby="delivery-fields-label"><h2 id="delivery-fields-label">{{ __('store-delivery.fields') }}</h2>
        <form method="POST" action="{{ \App\Support\MarketLinks::route('checkout.delivery.review') }}" data-delivery-review-form>
            @csrf @include('partials.market-cart-marker')
            <input type="hidden" name="delivery_country" value="{{ $current }}">
            <div class="delivery-field-grid">
                <label class="delivery-field"><span>{{ __('store-delivery.prefix') }}</span><select name="contact_country" required>
                    @foreach($prefixes as $code => $prefix)<option value="{{ $code }}" @selected($code === $contact)>{{ __('admin.countries.'.$code) }} ({{ $prefix }})</option>@endforeach
                </select></label>
                <label class="delivery-field"><span>{{ __('store.phone') }}</span><input type="tel" inputmode="tel" autocomplete="tel" dir="ltr" name="phone" maxlength="40" value="{{ $text('phone') }}" required></label>
                <small class="delivery-wide">{{ __('store-delivery.phone_hint') }} {{ __('store-delivery.keep_phone') }}</small>
                <div class="delivery-wide delivery-suggestion" data-country-suggestion hidden><span>{{ __('store-delivery.suggest') }}</span> <button type="button" data-accept-suggestion>{{ __('store-delivery.suggest_yes') }}</button><button type="button" data-dismiss-suggestion>{{ __('store-delivery.suggest_no') }}</button></div>
                <label class="delivery-field delivery-wide"><span>{{ __('store.city') }}</span><input type="text" name="city" list="delivery-city-list" maxlength="120" autocomplete="address-level2" value="{{ $text('city') }}" required></label>
                <datalist id="delivery-city-list">@foreach(($range['regions'] ?? []) as $region)<option value="{{ $region }}" label="{{ $placeNames[$region] ?? $region }}"></option>@endforeach</datalist>
                <small class="delivery-wide">{{ __('store-delivery.region_note') }}</small>
                <label class="delivery-field delivery-wide"><span>{{ __('store-delivery.area') }}</span><input type="text" name="area" value="{{ $text('area') }}" autocomplete="address-level3" maxlength="160"></label>
                <label class="delivery-field delivery-wide"><span>{{ __('store-delivery.street_house') }}</span><textarea autocomplete="street-address" name="address" rows="2" maxlength="1000" required>{{ $text('address') }}</textarea></label>
                <label class="delivery-field delivery-wide"><span>{{ __('store-delivery.postal_optional') }}</span><input type="text" autocomplete="postal-code" name="postal_code" maxlength="32" value="{{ $text('postal_code') }}"></label>
            </div>
            <details class="delivery-pin" data-pin-options @if($hadPin) open @endif><summary>{{ __('store-delivery.pin') }}</summary>
                <p>{{ __('store-delivery.map_note') }}</p>
                <div class="delivery-map-actions" data-map-tools hidden><button type="button" data-delivery-map-open>{{ __('store-delivery.map_open') }}</button><button type="button" data-delivery-gps>{{ __('store-delivery.gps') }}</button></div>
                <div data-delivery-map aria-label="{{ __('store-delivery.pin') }}" hidden></div>
                <div data-street-tools hidden><p id="street-map-notice">{{ __('store-delivery.tiles_notice') }}</p><button type="button" data-street-map aria-describedby="street-map-notice">{{ __('store-delivery.street') }}</button> <button type="button" data-private-map hidden>{{ __('store-delivery.private_map') }}</button></div>
                <small data-map-instructions hidden>{{ __('store-delivery.map_pick') }}</small>
                <p role="status" aria-live="polite" data-map-status></p>
                <div class="delivery-field-grid">
                    <label class="delivery-field"><span>{{ __('store-delivery.lat') }}</span><input type="text" name="latitude" dir="ltr" inputmode="decimal" maxlength="24" value="{{ $text('latitude') }}"></label>
                    <label class="delivery-field"><span>{{ __('store-delivery.lng') }}</span><input type="text" name="longitude" dir="ltr" inputmode="decimal" maxlength="24" value="{{ $text('longitude') }}"></label>
                </div>
                <small data-near-point>@if($text('suggested_city') && isset($countryNames[$text('suggested_country')])){{ __('store-delivery.near',['city'=>$placeNames[$text('suggested_city')] ?? $text('suggested_city'), 'country'=>$countryNames[$text('suggested_country')]]) }}@endif</small>
                <p class="market-cart-warning" data-point-warning hidden>{{ __('store-delivery.pin_warn') }}</p>
                <label class="delivery-consent"><input type="checkbox" name="location_confirmed" value="1" @checked($text('location_confirmed') === '1')> <span>{{ __('store-delivery.pin_check') }}</span></label>
                <button type="button" data-clear-pin hidden>{{ __('store-delivery.clear_pin') }}</button>
            </details>
            <p role="status" data-delivery-form-note>@unless($confirmed){{ __('store-delivery.choose_first') }}@endunless</p>
            @if($blockMissingDelivery)<p role="status" class="market-cart-warning">{{ __('store-order-preview.no_delivery_quote') }}</p>@endif
            <button class="btn" type="submit" @disabled(!$confirmed || $lines->isEmpty() || !($quote['lines_available'] ?? false) || $blockMissingDelivery)>{{ __('store-delivery.review') }}</button>
        </form></section>
        @endif
    </div>
    <aside class="delivery-box delivery-summary"><h2>{{ __('store-delivery.summary') }}</h2>
        @if($ready)<p role="status" class="delivery-reviewed" data-reviewed>{{ __('store-delivery.reviewed') }}</p>@endif
        @if($lines->isEmpty())<p>{{ __('store-delivery.cart_empty') }}</p>@else
        <ul class="delivery-lines">@foreach($lines as $line)<li>
            <span>{{ ($line['product'] ?? null)?->localized('name') ?: __('store-cart-market.missing_product',['id'=>$line['product_id'] ?? '–']) }}@if(!empty($line['variant'])) · {{ $line['variant']->localized('name') }}@endif <span>× {{ $line['quantity'] ?? '–' }}</span></span>
            <bdi>{{ ($line['total'] ?? null) === null || !$unit ? __('store-cart-market.unknown_total') : $line['total'].' '.$unit }}</bdi>
        </li>@endforeach</ul>
        @unless($quote['lines_available'] ?? false)<p class="market-cart-warning">{{ __('store-cart-market.partial') }}</p>@endunless
        @endif
        @if(($marketPaymentPreview ?? false) && $ready)
            {{-- Method cards below include the final fees and totals for each reviewed choice. --}}
        @elseif(($marketOrderPreview ?? false) && $ready && !empty($deliveryStageAmounts))
            @include('partials.market-order-amounts',['amounts'=>$deliveryStageAmounts])
        @else
            @include('partials.market-cart-totals',['quote'=>$quote])
        @endif
        @if($ready && $mapLink)
            <div data-external-map><a class="continue-link" href="{{ $mapLink }}" target="_blank" rel="noopener noreferrer nofollow" referrerpolicy="no-referrer">{{ __('store-delivery.external') }}</a><small>{{ __('store-delivery.privacy') }}</small></div>
        @endif
        @if(($marketPaymentPreview ?? false) && $ready)
            @include('partials.market-payment-choices')
        @elseif($marketOrderPreview ?? false)
            @if($ready && ($deliveryCanStageOrder ?? false) && !empty($deliveryStageKey) && !empty($deliveryStageToken))
            <section class="stage-order-confirm" data-stage-order-panel aria-labelledby="stage-order-title">
                <h3 id="stage-order-title">{{ __('store-order-preview.review_title') }}</h3>
                <p>{{ __('store-order-preview.destination') }}: <strong>{{ __('admin.countries.'.$current) }} · {{ $text('city') }}</strong></p>
                @if($text('area') !== '' || $text('address') !== '')<p>{{ trim($text('area').' '.$text('address')) }}</p>@endif
                <p class="market-cart-info" id="stage-order-warning">{{ __('store-order-preview.review_note') }}</p>
                <form method="POST" action="{{ \App\Support\MarketLinks::route('checkout.market.order') }}" data-staged-order data-busy-text="{{ __('store-order-preview.busy') }}">
                    @csrf @include('partials.market-cart-marker')
                    <input type="hidden" name="idempotency_key" value="{{ $deliveryStageKey }}">
                    <input type="hidden" name="order_review" value="{{ $deliveryStageToken }}">
                    <input type="hidden" name="payment_method" value="cod">
                    <button type="submit" class="btn" aria-describedby="stage-order-warning">{{ __('store-order-preview.record') }}</button>
                    <span role="status" aria-live="polite" data-stage-submit-status></span>
                </form>
            </section>
            @else
                <p class="market-cart-info">{{ __('store-order-preview.test_only') }}. {{ __('store-order-preview.review_again') }}</p>
            @endif
        @elseif($ready && ($deliveryCanTestCod ?? false) && $current === 'AE' && !empty($deliveryOrderKey))
            <form method="POST" action="{{ \App\Support\MarketLinks::route('checkout.store') }}" data-delivery-test-order>
                @csrf @include('partials.market-cart-marker')
                <input type="hidden" name="idempotency_key" value="{{ $deliveryOrderKey }}"><input type="hidden" name="payment_method" value="cod">
                @foreach(['phone','postal_code','city'] as $field)<input type="hidden" name="{{ $field }}" value="{{ $text($field) }}">@endforeach
                <input type="hidden" name="address" value="{{ $deliveryOrderAddress ?? $text('address') }}">
                <button class="btn" type="submit">{{ __('store-delivery.test_cod') }}</button>
            </form>
        @else<p class="market-cart-info">{{ __('store-delivery.review_only') }}</p>@endif
    </aside></div>
    <template data-delivery-messages data-gps-wait="{{ __('store-delivery.gps_wait') }}" data-gps-fail="{{ __('store-delivery.gps_fail') }}" data-gps-precision="{{ __('store-delivery.gps_precision') }}" data-map-failed="{{ __('store-delivery.map_failed') }}" data-pin-done="{{ __('store-delivery.pin_done') }}" data-near="{{ __('store-delivery.near', ['city'=>':city','country'=>':country']) }}" data-tiles-on="{{ __('store-delivery.tiles_on') }}" data-tiles-fail="{{ __('store-delivery.tiles_fail') }}" data-confirm="{{ __('store-delivery.confirm_edited') }}" data-changed="{{ __('store-delivery.changed_draft') }}" data-switch-first="{{ __('store-delivery.switch_first') }}"></template>
</main>
</body></html>
