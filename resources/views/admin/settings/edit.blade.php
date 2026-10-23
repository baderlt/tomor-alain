@extends('layouts.admin')
@section('title', __('admin.settings'))
@section('content')
<nav class="settings-section-nav" data-settings-nav aria-label="{{ __('admin.settings_navigation') }}">
    <div class="settings-section-nav-track">
        @foreach([
            'identity' => ['label' => __('admin.store_identity'), 'icon' => 'store'],
            'contact' => ['label' => __('admin.contact_social'), 'icon' => 'contact'],
            'shipping' => ['label' => __('admin.shipping_settings'), 'icon' => 'shipping'],
            'homepage' => ['label' => __('admin.homepage_sections'), 'icon' => 'home'],
            'seo' => ['label' => __('admin.default_seo'), 'icon' => 'search'],
            'payments' => ['label' => __('admin.payment_methods'), 'icon' => 'payment'],
            'mail' => ['label' => __('admin.mail_settings'), 'icon' => 'contact'],
            'notifications' => ['label' => __('admin.order_notifications'), 'icon' => 'notification'],
        ] as $sectionKey => $section)
            <a class="settings-section-nav-link @if($loop->first) is-active @endif" href="#settings-{{ $sectionKey }}" data-settings-nav-link>
                <span class="settings-section-nav-icon settings-section-nav-icon-{{ $section['icon'] }}" aria-hidden="true"></span>
                <span>{{ $section['label'] }}</span>
            </a>
        @endforeach
    </div>
</nav>

<form class="admin-form" method="POST" enctype="multipart/form-data" action="{{ route('admin.settings.update') }}">
    @csrf
    @method('PUT')

    <section class="admin-card settings-anchor-section" id="settings-identity" data-settings-section>
        <h2>{{ __('admin.store_identity') }}</h2>
        <div class="form-grid">
            <label>{{ __('admin.store_name') }}<input name="store_name" value="{{ old('store_name', $settings['store_name'] ?? config('app.name')) }}" required></label>
            <label>{{ __('admin.currency') }}<input name="currency" value="{{ old('currency', $settings['currency'] ?? 'MAD') }}" maxlength="12" required></label>
            <label>{{ __('admin.currency_code') }}<input name="currency_code" value="{{ old('currency_code', $settings['currency_code'] ?? \App\Models\Setting::currencyCode()) }}" maxlength="3" pattern="[A-Za-z]{3}" autocapitalize="characters" required></label>
            <label>{{ __('admin.primary_color') }}<input type="color" name="primary_color" value="{{ old('primary_color', $settings['primary_color'] ?? '#d99a16') }}"></label>
            <label>{{ __('admin.secondary_color') }}<input type="color" name="secondary_color" value="{{ old('secondary_color', $settings['secondary_color'] ?? '#ffbf2f') }}"></label>
            <label>{{ __('admin.font') }}
                <select name="font_family">
                    <option @selected(($settings['font_family'] ?? 'Tajawal') === 'Tajawal')>Tajawal</option>
                    <option @selected(($settings['font_family'] ?? '') === 'Noto Sans Arabic')>Noto Sans Arabic</option>
                    <option @selected(($settings['font_family'] ?? '') === 'Inter')>Inter</option>
                </select>
            </label>
            <label>{{ __('admin.logo') }}<input type="file" name="logo" accept="image/*">@if(!empty($settings['logo']))<img class="form-preview" src="{{ asset('storage/'.$settings['logo']) }}" alt="">@endif</label>
            <label>{{ __('admin.favicon') }}<input type="file" name="favicon" accept=".ico,image/png,image/webp">@if(!empty($settings['favicon']))<img class="form-preview small" src="{{ asset('storage/'.$settings['favicon']) }}" alt="">@endif</label>
            <label class="full">{{ __('admin.footer_text') }}<textarea name="footer_text">{{ old('footer_text', $settings['footer_text'] ?? '') }}</textarea></label>
            @foreach(['ar' => 'AR', 'en' => 'EN', 'fr' => 'FR'] as $code => $language)
                <label class="full" dir="{{ $code === 'ar' ? 'rtl' : 'ltr' }}">{{ __('admin.announcement_text') }} ({{ $language }})
                    <input name="announcement_text_{{ $code }}" maxlength="190" value="{{ old('announcement_text_'.$code, $settings['announcement_text_'.$code] ?? __('store.delivery_message', [], $code)) }}">
                </label>
            @endforeach
        </div>
    </section>

    <section class="admin-card settings-anchor-section" id="settings-contact" data-settings-section>
        <h2>{{ __('admin.contact_social') }}</h2>
        <div class="form-grid">
            <label>{{ __('admin.phone') }}<input name="phone" value="{{ old('phone', $settings['phone'] ?? '') }}"></label>
            <label>WhatsApp<input name="whatsapp" value="{{ old('whatsapp', $settings['whatsapp'] ?? '') }}"></label>
            <label>{{ __('admin.email') }}<input type="email" name="email" value="{{ old('email', $settings['email'] ?? '') }}"></label>
            <label>{{ __('admin.address') }}<input name="address" value="{{ old('address', $settings['address'] ?? '') }}"></label>
            <label>URL Facebook<input type="url" name="facebook" value="{{ old('facebook', $settings['facebook'] ?? '') }}"></label>
            <label>URL Instagram<input type="url" name="instagram" value="{{ old('instagram', $settings['instagram'] ?? '') }}"></label>
            <label>URL TikTok<input type="url" name="tiktok" value="{{ old('tiktok', $settings['tiktok'] ?? '') }}"></label>
        </div>
    </section>

    <section class="admin-card settings-anchor-section" id="settings-shipping" data-settings-section>
        <h2>{{ __('admin.shipping_settings') }}</h2>
        <p>{{ __('admin.shipping_settings_help') }}</p>
        <div class="form-grid">
            <label>{{ __('admin.shipping_fee') }}
                <input type="number" step="0.01" min="0" name="shipping_fee" value="{{ old('shipping_fee', $settings['shipping_fee'] ?? 0) }}">
            </label>
            <label>{{ __('admin.free_shipping_threshold') }}
                <input type="number" step="0.01" min="0" name="free_shipping_threshold" value="{{ old('free_shipping_threshold', $settings['free_shipping_threshold'] ?? '') }}" placeholder="Exemple : 1000">
                <small>{{ __('admin.free_shipping_threshold_help') }}</small>
            </label>
            <label class="full">{{ __('admin.free_shipping_cities') }}
                <textarea rows="5" name="free_shipping_cities" placeholder="Casablanca&#10;Rabat&#10;Marrakech">{{ old('free_shipping_cities', $settings['free_shipping_cities'] ?? '') }}</textarea>
                <small>{{ __('admin.free_shipping_cities_help') }}</small>
            </label>
        </div>
    </section>

    <section class="admin-card settings-anchor-section" id="settings-homepage" data-settings-section>
        <h2>{{ __('admin.fallback_home_hero') }}</h2>
        <div class="lang-grid">
            @foreach(['ar' => __('admin.arabic_label'), 'en' => __('admin.english_label')] as $code => $label)
                <fieldset dir="{{ $code === 'ar' ? 'rtl' : 'ltr' }}">
                    <legend>{{ $label }}</legend>
                    <label>{{ __('admin.hero_title') }}<input name="hero_title_{{ $code }}" value="{{ old('hero_title_'.$code, $settings['hero_title_'.$code] ?? '') }}"></label>
                    <label>{{ __('admin.hero_subtitle') }}<textarea name="hero_subtitle_{{ $code }}">{{ old('hero_subtitle_'.$code, $settings['hero_subtitle_'.$code] ?? '') }}</textarea></label>
                </fieldset>
            @endforeach
        </div>

        <h3>{{ __('admin.homepage_sections') }}</h3>
        <div class="homepage-section-admin">
            @foreach($sections as $section)
                <div>
                    <label class="checkbox"><input type="checkbox" name="homepage_sections[]" value="{{ $section->key }}" @checked($section->is_active)> <strong>{{ $section->key }}</strong></label>
                    <div class="form-grid">
                        <label dir="rtl">AR<input name="section_titles[{{ $section->id }}][ar]" value="{{ $section->title_ar }}"></label>
                        <label>EN<input name="section_titles[{{ $section->id }}][en]" value="{{ $section->title_en }}"></label>
                    </div>
                </div>
            @endforeach
        </div>
    </section>

    <section class="admin-card settings-anchor-section" id="settings-seo" data-settings-section>
        <h2>{{ __('admin.default_seo') }}</h2>
        <div class="form-grid">
            <label>{{ __('admin.default_meta_title') }}<input name="default_meta_title" value="{{ old('default_meta_title', $settings['default_meta_title'] ?? '') }}"></label>
            <label class="full">{{ __('admin.default_meta_description') }}<textarea name="default_meta_description">{{ old('default_meta_description', $settings['default_meta_description'] ?? '') }}</textarea></label>
        </div>
    </section>

    <div class="sticky-save"><button class="btn">{{ __('admin.save') }}</button></div>
</form>

<form class="admin-form" method="POST" action="{{ route('admin.settings.payments') }}">
    @csrf
    @method('PUT')
    <section class="admin-card payment-settings-card settings-anchor-section" id="settings-payments" data-settings-section>
        <div class="payment-settings-heading">
            <div>
                <span class="payment-settings-kicker">{{ __('admin.checkout_configuration') }}</span>
                <h2>{{ __('admin.payment_methods') }}</h2>
                <p>{{ __('admin.payment_methods_help') }}</p>
            </div>
        </div>

        <div class="payment-method-panel payment-method-panel-compact">
            <div class="payment-method-title">
                <span class="payment-method-logo">COD</span>
                <div><strong>{{ __('store.payment_methods.cod.name') }}</strong><small>{{ __('store.payment_methods.cod.description') }}</small></div>
            </div>
            <label class="payment-toggle"><input type="checkbox" name="cod_enabled" value="1" @checked(old('cod_enabled', $paymentConfiguration['cod']['enabled']))><span></span>{{ __('admin.active') }}</label>
        </div>
        @include('admin.settings.partials.payment-visibility', ['provider' => 'cod', 'configuration' => $paymentConfiguration['cod']])

        <div class="payment-method-panel payment-method-panel-myfatoorah">
            <header class="payment-method-header">
                <div class="payment-method-title">
                    <span class="payment-method-logo payment-method-logo-mf">MF</span>
                    <div><strong>MyFatoorah</strong><small>{{ __('admin.myfatoorah_hosted_payment') }}</small></div>
                </div>
                <div class="payment-status-badges">
                    <span class="status {{ $paymentConfiguration['myfatoorah']['enabled'] ? 'status-active' : 'status-inactive' }}">{{ $paymentConfiguration['myfatoorah']['enabled'] ? __('admin.active') : __('admin.inactive') }}</span>
                    <span class="status status-{{ $paymentConfiguration['myfatoorah']['environment'] === 'live' ? 'failed' : 'pending' }}">{{ $paymentConfiguration['myfatoorah']['environment'] === 'live' ? __('admin.live_mode') : __('admin.test_mode') }}</span>
                </div>
            </header>

            @if($paymentConfiguration['myfatoorah']['enabled'] && !$paymentConfiguration['myfatoorah']['checkout_available'])
                <div class="payment-configuration-alert" role="alert">
                    <strong>{{ __('admin.myfatoorah_not_available') }}</strong>
                    @if($paymentConfiguration['myfatoorah']['availability_reason'] === 'unsupported_currency')
                        <p>{{ __('admin.myfatoorah_currency_warning', ['currency' => $paymentConfiguration['myfatoorah']['currency'], 'supported' => implode(', ', $paymentConfiguration['myfatoorah']['supported_currencies'])]) }}</p>
                    @else
                        <p>{{ __('admin.myfatoorah_credentials_warning') }}</p>
                    @endif
                </div>
            @elseif($paymentConfiguration['myfatoorah']['checkout_available'])
                <div class="payment-configuration-ready"><strong>{{ __('admin.myfatoorah_ready') }}</strong></div>
            @endif

            <div class="payment-configuration-grid">
                <section class="payment-configuration-section">
                    <h3>{{ __('admin.gateway_configuration') }}</h3>
                    <div class="payment-fields-grid">
                        <label class="payment-toggle-field"><span>{{ __('admin.enable_myfatoorah') }}</span><span class="payment-toggle"><input type="checkbox" name="myfatoorah_enabled" value="1" @checked(old('myfatoorah_enabled', $paymentConfiguration['myfatoorah']['enabled']))><span></span></span></label>
                        <label>{{ __('admin.environment') }}
                            <select name="myfatoorah_environment" required>
                                <option value="test" @selected(old('myfatoorah_environment', $paymentConfiguration['myfatoorah']['environment']) === 'test')>{{ __('admin.test_mode') }}</option>
                                <option value="live" @selected(old('myfatoorah_environment', $paymentConfiguration['myfatoorah']['environment']) === 'live')>{{ __('admin.live_mode') }}</option>
                            </select>
                        </label>
                        <label>{{ __('admin.myfatoorah_region') }}
                            <select name="myfatoorah_region" required>
                                @foreach(['KWT' => 'Kuwait', 'BHR' => 'Bahrain', 'JOD' => 'Jordan', 'OMN' => 'Oman', 'ARE' => 'United Arab Emirates', 'SAU' => 'Saudi Arabia', 'QAT' => 'Qatar', 'EGY' => 'Egypt'] as $code => $country)
                                    <option value="{{ $code }}" @selected(old('myfatoorah_region', $paymentConfiguration['myfatoorah']['region']) === $code)>{{ $country }}</option>
                                @endforeach
                            </select>
                        </label>
                    </div>
                </section>

                @foreach(['test' => 'test_mode', 'live' => 'live_mode'] as $environment => $environmentLabel)
                    <fieldset class="payment-credentials-card">
                        <legend>{{ __('admin.'.$environmentLabel) }}</legend>
                        @foreach(['api_key', 'webhook_secret'] as $credential)
                            @php($secret = $environment.'_'.$credential)
                            <label>{{ __('admin.myfatoorah_'.$secret) }}
                                @if($credential === 'webhook_secret')
                                    <small class="payment-credential-requirement">({{ $environment === 'test' ? __('admin.optional') : __('admin.required') }})</small>
                                @endif
                                <input type="password" name="myfatoorah_{{ $secret }}" value="" autocomplete="new-password" placeholder="{{ __('admin.leave_blank_to_keep') }}">
                                @if($paymentConfiguration['myfatoorah'][$secret.'_masked'])
                                    <small class="saved-credential"><span>✓</span> {{ __('admin.saved_secret') }}: <code>{{ $paymentConfiguration['myfatoorah'][$secret.'_masked'] }}</code></small>
                                @endif
                                @error('myfatoorah_'.$secret)<small class="field-error">{{ $message }}</small>@enderror
                            </label>
                        @endforeach
                        <small class="payment-environment-help">{{ __('admin.myfatoorah_'.$environment.'_verification_help') }}</small>
                    </fieldset>
                @endforeach
            </div>

            @include('admin.settings.partials.payment-visibility', ['provider' => 'myfatoorah', 'configuration' => $paymentConfiguration['myfatoorah']])
            <div class="payment-webhook-box">
                <strong>{{ __('admin.webhook_url') }}</strong>
                <code dir="ltr">{{ route('payments.myfatoorah.webhook') }}</code>
                <small>{{ __('admin.myfatoorah_webhook_help_short') }} {{ __('admin.myfatoorah_test_webhook_optional') }}</small>
            </div>
        </div>
        @foreach(['tabby' => ['secret_key', 'webhook_secret', 'public_key'], 'tamara' => ['api_token', 'notification_token']] as $provider => $credentials)
            @php($configuration = $paymentConfiguration[$provider])
            <div class="payment-method-panel payment-method-panel-myfatoorah">
                <header class="payment-method-header">
                    <div class="payment-method-title"><span class="payment-method-logo">{{ strtoupper(substr($provider, 0, 2)) }}</span><div><strong>{{ ucfirst($provider) }}</strong><small>{{ __('store.payment_methods.'.$provider.'.description') }}</small></div></div>
                    <div class="payment-status-badges"><span class="status {{ $configuration['enabled'] ? 'status-active' : 'status-inactive' }}">{{ $configuration['enabled'] ? __('admin.active') : __('admin.inactive') }}</span></div>
                </header>
                @if($configuration['enabled'] && !$configuration['checkout_available'])
                    <div class="payment-configuration-alert" role="alert">{{ __('store.payment_unavailable') }} — {{ $configuration['environment'] === 'live' ? __('admin.live_mode') : __('admin.test_mode') }} / AED</div>
                @endif
                <div class="payment-configuration-grid">
                    <section class="payment-configuration-section">
                        <div class="payment-fields-grid">
                            <label class="payment-toggle-field"><span>{{ ucfirst($provider) }}</span><span class="payment-toggle"><input type="checkbox" name="{{ $provider }}_enabled" value="1" @checked(old($provider.'_enabled', $configuration['enabled']))><span></span></span></label>
                            <label>{{ __('admin.environment') }}<select name="{{ $provider }}_environment"><option value="test" @selected(old($provider.'_environment', $configuration['environment']) === 'test')>{{ __('admin.test_mode') }}</option><option value="live" @selected(old($provider.'_environment', $configuration['environment']) === 'live')>{{ __('admin.live_mode') }}</option></select></label>
                            @if($provider === 'tabby')
                                <label>{{ __('admin.bnpl_merchant_code') }}<input name="tabby_merchant_code" value="{{ old('tabby_merchant_code', $configuration['merchant_code']) }}" autocomplete="off">@error('tabby_merchant_code')<small class="field-error">{{ $message }}</small>@enderror</label>
                            @endif
                            @foreach(['min_amount', 'max_amount'] as $bound)
                                <label>{{ __('admin.bnpl_'.$bound) }} (AED)<input type="number" min="0" step="0.01" name="{{ $provider }}_{{ $bound }}" value="{{ old($provider.'_'.$bound, $configuration[$bound]) }}">@error($provider.'_'.$bound)<small class="field-error">{{ $message }}</small>@enderror</label>
                            @endforeach
                            <label>{{ __('admin.bnpl_payment_fee_percentage', ['provider' => __('store.payment_methods.'.$provider.'.name')]) }}<input type="number" min="0" max="100" step="0.01" name="{{ $provider }}_payment_fee_percentage" value="{{ old($provider.'_payment_fee_percentage', $configuration['payment_fee_percentage']) }}">@error($provider.'_payment_fee_percentage')<small class="field-error">{{ $message }}</small>@enderror</label>
                            <small>{{ __('admin.bnpl_limits_help') }}</small>
                        </div>
                    </section>
                    @foreach(['test', 'live'] as $environment)
                        <fieldset class="payment-credentials-card"><legend>{{ $environment === 'test' ? __('admin.test_mode') : __('admin.live_mode') }}</legend>
                            @foreach($credentials as $key)
                                @php($field = $environment.'_'.$key)
                                <label>{{ __('admin.bnpl_'.$provider.'_'.$key) }}<input type="{{ $key === 'public_key' ? 'text' : 'password' }}" name="{{ $provider }}_{{ $field }}" value="" autocomplete="off" placeholder="{{ __('admin.leave_blank_to_keep') }}">
                                    @if($configuration[$field.'_masked'])<small class="saved-credential">{{ __('admin.saved_secret') }}: <code>{{ $configuration[$field.'_masked'] }}</code></small>@endif
                                    @error($provider.'_'.$field)<small class="field-error">{{ $message }}</small>@enderror
                                </label>
                            @endforeach
                        </fieldset>
                    @endforeach
                </div>
                @include('admin.settings.partials.payment-visibility', ['provider' => $provider, 'configuration' => $configuration])
                <div class="payment-webhook-box"><strong>{{ __('admin.webhook_url') }}</strong><code dir="ltr">{{ route('payments.bnpl.webhook', $provider) }}</code>
                    <small>{{ __('admin.bnpl_'.$provider.'_webhook_help') }}</small>
                </div>
            </div>
        @endforeach
        <div class="payment-settings-actions"><button class="btn">{{ __('admin.save_payment_settings') }}</button></div>
    </section>
</form>

<section class="admin-card payment-settings-card" aria-label="{{ __('admin.tabby_webhook_heading') }}">
    <h3>{{ __('admin.tabby_webhook_heading') }}</h3>
    <p><code dir="ltr">{{ \App\Services\Payments\TabbyWebhookRegistration::URL }}</code></p>
    @foreach(['test', 'live'] as $environment)
        @php($webhookStatus = $paymentConfiguration['tabby']['webhook_status'][$environment])
        <div class="payment-webhook-box">
            <strong>{{ $environment === 'test' ? __('admin.test_mode') : __('admin.live_mode') }}:
                {{ __('admin.tabby_webhook_'.$webhookStatus) }}</strong>
            <form method="POST" action="{{ route('admin.settings.tabby.webhook', $environment) }}">
                @csrf
                <button class="btn" type="submit">{{ __('admin.tabby_webhook_'.($webhookStatus === 'not_connected' ? 'connect' : 'reconnect'), ['environment' => $environment === 'test' ? __('admin.test_mode') : __('admin.live_mode')]) }}</button>
            </form>
            @error('tabby_webhook_'.$environment)<small class="field-error" role="alert">{{ $message }}</small>@enderror
        </div>
    @endforeach
</section>

<form class="admin-form" method="POST" action="{{ route('admin.settings.mail') }}">
    @csrf
    @method('PUT')
    <section class="admin-card payment-settings-card settings-anchor-section" id="settings-mail" data-settings-section>
        <div class="payment-settings-heading">
            <div>
                <span class="payment-settings-kicker">{{ __('admin.mail_settings') }}</span>
                <h2>{{ __('admin.smtp_title') }}</h2>
                <p>{{ __('admin.smtp_help') }}</p>
            </div>
            <div class="payment-status-badges">
                <span class="status {{ $mailConfiguration['enabled'] ? 'status-active' : 'status-inactive' }}">
                    {{ $mailConfiguration['enabled'] ? __('admin.active') : __('admin.inactive') }}
                </span>
                @if($mailConfiguration['configured'])
                    <span class="status status-active">{{ __('admin.configured') }}</span>
                @endif
            </div>
        </div>

        <div class="payment-method-panel payment-method-panel-myfatoorah">
            <div class="payment-configuration-grid">
                <section class="payment-configuration-section">
                    <h3>{{ __('admin.smtp_title') }}</h3>
                    <div class="payment-fields-grid">
                        <label class="payment-toggle-field">
                            <span>{{ __('admin.smtp_enabled') }}</span>
                            <span class="payment-toggle"><input type="checkbox" name="smtp_enabled" value="1" @checked(old('smtp_enabled', $mailConfiguration['enabled']))><span></span></span>
                        </label>
                        <label>{{ __('admin.smtp_host') }}
                            <input dir="ltr" name="smtp_host" value="{{ old('smtp_host', $mailConfiguration['host']) }}" placeholder="smtp.gmail.com" autocomplete="off">
                            @error('smtp_host')<small class="field-error">{{ $message }}</small>@enderror
                        </label>
                        <label>{{ __('admin.smtp_port') }}
                            <input dir="ltr" type="number" min="1" max="65535" name="smtp_port" value="{{ old('smtp_port', $mailConfiguration['port']) }}" placeholder="587">
                            @error('smtp_port')<small class="field-error">{{ $message }}</small>@enderror
                        </label>
                        <label>{{ __('admin.smtp_encryption') }}
                            <select name="smtp_encryption">
                                @foreach(['tls' => 'smtp_tls', 'ssl' => 'smtp_ssl', 'none' => 'smtp_none'] as $value => $label)
                                    <option value="{{ $value }}" @selected(old('smtp_encryption', $mailConfiguration['encryption']) === $value)>{{ __('admin.'.$label) }}</option>
                                @endforeach
                            </select>
                            @error('smtp_encryption')<small class="field-error">{{ $message }}</small>@enderror
                        </label>
                    </div>
                </section>

                <fieldset class="payment-credentials-card">
                    <legend>{{ __('admin.smtp_username') }}</legend>
                    <label>{{ __('admin.smtp_username') }}
                        <input dir="ltr" name="smtp_username" value="{{ old('smtp_username', $mailConfiguration['username']) }}" autocomplete="off">
                        @error('smtp_username')<small class="field-error">{{ $message }}</small>@enderror
                    </label>
                    <label>{{ __('admin.smtp_password') }}
                        <input type="password" dir="ltr" name="smtp_password" value="" autocomplete="new-password" placeholder="{{ __('admin.leave_blank_to_keep') }}">
                        @if($mailConfiguration['password_saved'])
                            <small class="saved-credential"><span>✓</span> {{ __('admin.saved_secret') }}</small>
                        @endif
                        @error('smtp_password')<small class="field-error">{{ $message }}</small>@enderror
                    </label>
                    <small class="payment-environment-help">{{ __('admin.smtp_gmail_help') }}</small>
                </fieldset>

                <fieldset class="payment-credentials-card">
                    <legend>{{ __('admin.from') }}</legend>
                    <label>{{ __('admin.smtp_from_address') }}
                        <input type="email" dir="ltr" name="smtp_from_address" value="{{ old('smtp_from_address', $mailConfiguration['from_address']) }}" autocomplete="email">
                        @error('smtp_from_address')<small class="field-error">{{ $message }}</small>@enderror
                    </label>
                    <label>{{ __('admin.smtp_from_name') }}
                        <input name="smtp_from_name" value="{{ old('smtp_from_name', $mailConfiguration['from_name']) }}">
                        @error('smtp_from_name')<small class="field-error">{{ $message }}</small>@enderror
                    </label>
                    <small class="payment-environment-help">{{ __('admin.smtp_fallback_help') }}</small>
                </fieldset>
            </div>
        </div>
        <div class="payment-settings-actions"><button class="btn">{{ __('admin.save_mail_settings') }}</button></div>
    </section>
</form>

<form class="admin-form" method="POST" action="{{ route('admin.settings.notifications') }}">
    @csrf
    @method('PUT')
    <section class="admin-card payment-settings-card settings-anchor-section" id="settings-notifications" data-settings-section>
        <div class="payment-settings-heading">
            <div>
                <span class="payment-settings-kicker">{{ __('admin.order_notifications') }}</span>
                <h2>{{ __('admin.twilio_whatsapp_title') }}</h2>
                <p>{{ __('admin.twilio_whatsapp_help') }}</p>
            </div>
        </div>

        <div class="payment-method-panel payment-method-panel-myfatoorah">
            <header class="payment-method-header">
                <div class="payment-method-title">
                    <span class="payment-method-logo payment-method-logo-twilio" aria-hidden="true">Tw</span>
                    <div>
                        <strong>Twilio WhatsApp</strong>
                        <small>{{ __('admin.twilio_queued_help') }}</small>
                    </div>
                </div>
                <div class="payment-status-badges">
                    <span class="status {{ $notificationConfiguration['enabled'] ? 'status-active' : 'status-inactive' }}">
                        {{ $notificationConfiguration['enabled'] ? __('admin.active') : __('admin.inactive') }}
                    </span>
                    @if($notificationConfiguration['configured'])
                        <span class="status status-active">{{ __('admin.configured') }}</span>
                    @endif
                </div>
            </header>

            <div class="payment-configuration-grid">
                <section class="payment-configuration-section">
                    <h3>{{ __('admin.twilio_delivery_configuration') }}</h3>
                    <div class="payment-fields-grid">
                        <label class="payment-toggle-field">
                            <span>{{ __('admin.enable_twilio_whatsapp') }}</span>
                            <span class="payment-toggle"><input type="checkbox" name="twilio_whatsapp_enabled" value="1" @checked(old('twilio_whatsapp_enabled', $notificationConfiguration['enabled']))><span></span></span>
                        </label>
                        <label>{{ __('admin.twilio_whatsapp_from') }}
                            <input dir="ltr" name="twilio_whatsapp_from" value="{{ old('twilio_whatsapp_from', $notificationConfiguration['from']) }}" placeholder="+14155238886" autocomplete="off">
                            <small>{{ __('admin.twilio_from_help') }}</small>
                            @error('twilio_whatsapp_from')<small class="field-error">{{ $message }}</small>@enderror
                        </label>
                        <label>{{ __('admin.twilio_admin_whatsapp_to') }}
                            <input dir="ltr" name="twilio_admin_whatsapp_to" value="{{ old('twilio_admin_whatsapp_to', $notificationConfiguration['to']) }}" placeholder="+971501234567" autocomplete="off">
                            <small>{{ __('admin.twilio_to_help') }}</small>
                            @error('twilio_admin_whatsapp_to')<small class="field-error">{{ $message }}</small>@enderror
                        </label>
                    </div>
                </section>

                <fieldset class="payment-credentials-card">
                    <legend>{{ __('admin.twilio_credentials') }}</legend>
                    <label>{{ __('admin.twilio_account_sid') }}
                        <input type="password" dir="ltr" name="twilio_account_sid" value="" autocomplete="new-password" placeholder="{{ __('admin.leave_blank_to_keep') }}">
                        @if($notificationConfiguration['account_sid_masked'])
                            <small class="saved-credential"><span>✓</span> {{ __('admin.saved_secret') }}: <code>{{ $notificationConfiguration['account_sid_masked'] }}</code></small>
                        @endif
                        @error('twilio_account_sid')<small class="field-error">{{ $message }}</small>@enderror
                    </label>
                    <label>{{ __('admin.twilio_auth_token') }}
                        <input type="password" dir="ltr" name="twilio_auth_token" value="" autocomplete="new-password" placeholder="{{ __('admin.leave_blank_to_keep') }}">
                        @if($notificationConfiguration['auth_token_masked'])
                            <small class="saved-credential"><span>✓</span> {{ __('admin.saved_secret') }}: <code>{{ $notificationConfiguration['auth_token_masked'] }}</code></small>
                        @endif
                        @error('twilio_auth_token')<small class="field-error">{{ $message }}</small>@enderror
                    </label>
                </fieldset>

                <fieldset class="payment-credentials-card">
                    <legend>{{ __('admin.twilio_production_template') }}</legend>
                    <label>{{ __('admin.twilio_content_sid') }} <small class="payment-credential-requirement">({{ __('admin.optional') }})</small>
                        <input dir="ltr" name="twilio_content_sid" value="{{ old('twilio_content_sid', $notificationConfiguration['content_sid']) }}" placeholder="HXxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxx" autocomplete="off">
                        @error('twilio_content_sid')<small class="field-error">{{ $message }}</small>@enderror
                    </label>
                    <small class="payment-environment-help">{{ __('admin.twilio_content_sid_help') }}</small>
                    <code class="twilio-template-example" dir="ltr">{{ __('admin.twilio_template_example') }}</code>
                    <label>{{ __('admin.twilio_failed_content_sid') }} <small class="payment-credential-requirement">({{ __('admin.optional') }})</small>
                        <input dir="ltr" name="twilio_failed_content_sid" value="{{ old('twilio_failed_content_sid', $notificationConfiguration['failed_content_sid']) }}" placeholder="HXxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxx" autocomplete="off">
                        @error('twilio_failed_content_sid')<small class="field-error">{{ $message }}</small>@enderror
                    </label>
                    <small class="payment-environment-help">{{ __('admin.twilio_failed_content_sid_help') }}</small>
                    <code class="twilio-template-example" dir="rtl">{{ __('admin.twilio_failed_template_example') }}</code>
                </fieldset>
            </div>

            <div class="payment-webhook-box twilio-security-box">
                <strong>{{ __('admin.twilio_security_title') }}</strong>
                <small>{{ __('admin.twilio_security_help') }}</small>
            </div>
        </div>
        <div class="payment-settings-actions"><button class="btn">{{ __('admin.save_notification_settings') }}</button></div>
    </section>
</form>
@endsection
