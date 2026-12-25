@extends('layouts.admin')
@section('title', __('admin.country_settings'))
@section('content')
@php
    $uae = $country->code === \App\Models\Country::DEFAULT_CODE;
    $name = __('admin.countries.'.$country->code);
    $step = $country->currency === 'OMR' ? '0.001' : '0.01';
    $methods = $uae ? ['cod', 'myfatoorah', 'tabby', 'tamara'] : ['cod', 'myfatoorah'];
@endphp
<nav class="country-options" aria-label="{{ __('admin.country_settings') }}">
    @foreach(\App\Models\Country::PAYMENT_REGIONS as $code => $region)
        @php($option = $countries->get($code))
        <a href="{{ route('admin.countries.edit', $code) }}" @if($country->code === $code) aria-current="page" @endif>
            <span class="country-label"><strong>{{ __('admin.countries.'.$code) }}</strong>
                <bdi dir="ltr">{{ $option->currency }} · {{ $option->phone_prefix }}</bdi>
            </span>
            <span class="status {{ $option->is_active ? 'status-active' : 'status-inactive' }}">
                {{ $option->is_active ? __('admin.active') : __('admin.inactive') }}
            </span>
        </a>
    @endforeach
</nav>
<form class="admin-form country-editor" method="POST" action="{{ route('admin.countries.update', $country) }}">
    @csrf
    @method('PUT')
    <section class="admin-card">
        <header class="payment-method-header">
            <div>
                <span class="admin-kicker">{{ $country->currency }} · {{ \App\Models\Country::PAYMENT_REGIONS[$country->code] }}</span>
                <h2>{{ $name }}</h2>
            </div>
            @if($uae)
                <input type="hidden" name="is_active" value="1">
                <span class="status status-active">{{ __('admin.country_default') }}</span>
            @else
                <label class="payment-toggle">
                    <input type="hidden" name="is_active" value="0">
                    <input type="checkbox" name="is_active" value="1" @checked(old('is_active', $country->is_active))>
                    <span></span>{{ __('admin.country_enable') }}
                </label>
            @endif
        </header>
        @unless(config('app.multi_country'))<p class="country-note">{{ __('admin.country_offline') }}</p>@endunless
        @if($defaults)<p>{{ __('admin.country_legacy') }}</p>@endif
        @if($legacyCurrencyMismatch)<p class="country-note">{{ __('admin.country_legacy_currency', ['currency' => $legacyCurrencyMismatch]) }}</p>@endif
        @if(!$uae && !$managedRecipient)<p>{{ __('admin.country_activation_help') }}</p>@endif
        <div class="form-grid">
            <label>{{ __('admin.twilio_admin_whatsapp_to') }}
                @if($managedRecipient)
                    <input type="tel" dir="ltr" id="market-approved-recipient" name="twilio_approved_to" value="{{ $approvedRecipient }}" placeholder="{{ $country->phone_prefix }}" autocomplete="off" aria-describedby="market-recipient-scope market-recipient-format" @if($errors->has('twilio_approved_to')) aria-invalid="true" @endif>
                    <input type="hidden" name="twilio_recipient_revision" value="{{ $recipientRevision }}">
                    <small id="market-recipient-scope">{{ __('market-notification-preview.'.($approvedRecipient ? 'approved_recipient_managed' : 'approved_recipient_missing')) }}</small>
                    <small id="market-recipient-format">{{ __('admin.country_phone_help', ['prefix' => $country->phone_prefix]) }}</small>
                    @error('twilio_approved_to')<small class="field-error">{{ $message }}</small>@enderror
                    @if(array_key_exists('twilio_enabled', $settings) && $settings['twilio_enabled'] !== true)
                        <small class="field-error">{{ __('market-notification-preview.approved_recipient_paused') }}</small>
                    @endif
                @else
                    <input type="tel" dir="ltr" name="twilio_to" value="{{ $settings['twilio_to'] ?? '' }}" placeholder="{{ $country->phone_prefix }}" autocomplete="off" aria-describedby="market-recipient-format market-recipient-scope" @if($errors->has('twilio_to')) aria-invalid="true" @endif>
                    <small id="market-recipient-format">{{ __('admin.country_phone_help', ['prefix' => $country->phone_prefix]) }}</small>
                    <small id="market-recipient-scope">{{ __('market-notification-preview.recipient_help', ['country' => $name]) }}</small>
                @endif
                @error('twilio_to')<small class="field-error">{{ $message }}</small>@enderror
            </label>
            @unless($uae)
                <label>{{ __('admin.country_rate', ['currency' => $country->currency]) }}
                    <input type="number" name="exchange_rate" dir="ltr" step="0.00000001" min="0.00000001" max="99999999.99999999" value="{{ old('exchange_rate', $country->exchange_rate) }}">
                    <small>{{ __('admin.country_rate_help') }}</small>
                </label>
            @endunless
            @if($managedRecipient)
                <div class="full" id="market-recipient-consent">
                    <label class="checkbox">
                        <input type="checkbox" name="twilio_recipient_consent" value="1">
                        {{ __('market-notification-preview.recipient_consent') }}
                    </label>
                </div>
            @endif
        </div>
    </section>
    <section class="admin-card">
        <h2>{{ __('admin.shipping_settings') }}</h2>
        <div class="form-grid">
            @foreach(['shipping_fee' => $fee, 'free_shipping_threshold' => $threshold] as $field => $amount)
                <label>{{ __('admin.country_'.$field) }} ({{ $country->currency }})
                    <input type="number" name="{{ $field }}" dir="ltr" step="{{ $step }}" min="0" max="{{ $country->maxShippingAmount() }}" value="{{ old($field, $amount) }}">
                    @if($field === 'free_shipping_threshold')<small>{{ __('admin.free_shipping_threshold_help') }}</small>@endif
                </label>
            @endforeach
            <label class="full">{{ __('admin.free_shipping_cities') }}
                <textarea name="free_shipping_cities" rows="3" maxlength="3000">{{ old('free_shipping_cities', implode("\n", $cities)) }}</textarea>
                <small>{{ __('admin.country_cities_help') }}</small>
            </label>
        </div>
    </section>
    <section class="admin-card">
        <h2>{{ __('admin.payment_methods') }}</h2>
        <div class="country-methods">
            @foreach($methods as $method)
                @php($field = $method.'_enabled')
                <label class="payment-toggle-field">
                    <span>{{ $method === 'cod' ? __('store.payment_methods.cod.name') : ['myfatoorah' => 'MyFatoorah', 'tabby' => 'Tabby', 'tamara' => 'Tamara'][$method] }}</span>
                    <span class="payment-toggle">
                        <input type="hidden" name="{{ $field }}" value="0">
                        <input type="checkbox" name="{{ $field }}" value="1" @checked(old($field, $settings[$field] ?? false))>
                        <span></span>
                    </span>
                </label>
            @endforeach
        </div>
        <h3>MyFatoorah · {{ \App\Models\Country::PAYMENT_REGIONS[$country->code] }}</h3>
        <label>{{ __('admin.environment') }}
            <select name="myfatoorah_environment">
                @foreach(['test', 'live'] as $mode)
                    <option value="{{ $mode }}" @selected(old('myfatoorah_environment', $settings['myfatoorah_environment'] ?? 'test') === $mode)>{{ __('admin.'.$mode.'_mode') }}</option>
                @endforeach
            </select>
        </label>
        <div class="payment-configuration-grid">
            @foreach(['test', 'live'] as $mode)
                <fieldset class="payment-credentials-card">
                    <legend>{{ __('admin.'.$mode.'_mode') }}</legend>
                    @foreach(['api_key', 'webhook_secret'] as $credential)
                        @php($key = $mode.'_'.$credential)
                        <label>{{ __('admin.myfatoorah_'.$key) }}
                            <input type="password" name="country_credentials[{{ $key }}]" dir="ltr" autocomplete="new-password" maxlength="4096" placeholder="{{ __('admin.leave_blank_to_keep') }}">
                            @if(in_array($key, $savedCredentials, true))<small class="saved-credential">✓ {{ __('admin.saved_secret') }}</small>@endif
                            @error('country_credentials.'.$key)<small class="field-error">{{ $message }}</small>@enderror
                        </label>
                    @endforeach
                </fieldset>
            @endforeach
        </div>
    </section>
    <div class="sticky-save">
        <button type="submit" class="btn"><x-admin-icon name="save" size="17"/> {{ __('admin.country_save', ['country' => $name]) }}</button>
    </div>
</form>
@if($managedRecipient)
    <script>
        (() => {
            const recipient = document.getElementById('market-approved-recipient');
            const consent = document.getElementById('market-recipient-consent');
            const checkbox = consent.querySelector('input');
            const approved = recipient.defaultValue;
            let previous = approved;

            function updateConsent() {
                const number = recipient.value.trim();
                const changed = number !== '' && number !== approved;
                if (number !== previous) {
                    checkbox.checked = false;
                    previous = number;
                }
                consent.hidden = !changed;
                checkbox.disabled = !changed;
                checkbox.required = changed;
            }

            recipient.addEventListener('input', updateConsent);
            recipient.addEventListener('change', updateConsent);
            window.addEventListener('pageshow', updateConsent);
            updateConsent();
        })();
    </script>
@endif
@endsection
