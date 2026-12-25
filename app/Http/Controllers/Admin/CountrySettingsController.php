<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\CountrySettingsRequest;
use App\Models\Country;
use App\Models\NotificationChannel;
use App\Models\PaymentMethod;
use App\Models\Setting;
use App\Services\Notifications\MarketWhatsAppPayload;
use App\Services\Notifications\StagingTwilioTransport;
use App\Services\Payments\TabbyService;
use App\Services\Payments\TamaraService;
use App\Services\ShippingService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class CountrySettingsController extends Controller
{
    private const CREDENTIALS = ['test_api_key', 'test_webhook_secret', 'live_api_key', 'live_webhook_secret'];

    public function edit(string $code = Country::DEFAULT_CODE): View
    {
        $countries = Country::whereIn('code', array_keys(Country::PAYMENT_REGIONS))->get()->keyBy('code');
        $country = $countries->get($code);
        abort_unless($country, 404);

        $defaults = $country->code === Country::DEFAULT_CODE && $country->checkout_settings === null;
        $settings = $this->checkoutSettings($country);
        $savedCredentials = array_keys(array_filter($settings['credentials'] ?? [], 'filled'));
        unset($settings['credentials']);

        $legacyCurrency = $defaults ? Setting::currencyCode() : null;
        $useLegacyAmounts = $defaults && $legacyCurrency === $country->currency;
        $managedRecipient = StagingTwilioTransport::selected();
        $approvedRecipient = $managedRecipient ? StagingTwilioTransport::approvedRecipient($country->code, $settings) : null;

        return view('admin.settings.countries', [
            'countries' => $countries,
            'country' => $country,
            'settings' => $settings,
            'managedRecipient' => $managedRecipient,
            'approvedRecipient' => $approvedRecipient,
            'recipientRevision' => $managedRecipient ? $this->recipientRevision($country->code, $approvedRecipient) : null,
            'savedCredentials' => $savedCredentials,
            'defaults' => $defaults,
            'legacyCurrencyMismatch' => $defaults && ! $useLegacyAmounts ? $legacyCurrency : null,
            'fee' => $country->shippingInput($useLegacyAmounts ? (Setting::valueOf('shipping_fee') ?? '0') : $country->shipping_fee),
            'threshold' => $country->shippingInput($useLegacyAmounts ? Setting::valueOf('free_shipping_threshold') : $country->free_shipping_threshold),
            'cities' => $defaults ? app(ShippingService::class)->freeCities() : ($country->free_shipping_cities ?? []),
        ]);
    }

    public function update(CountrySettingsRequest $request, Country $country): RedirectResponse
    {
        $data = $request->validated();
        DB::transaction(function () use ($country, $request, $data) {
            $current = Country::whereKey($country->code)->lockForUpdate()->firstOrFail();
            $settings = $this->checkoutSettings($current);
            foreach (self::CREDENTIALS as $key) {
                if (filled($data['country_credentials'][$key] ?? null)) {
                    $settings['credentials'][$key] = trim($data['country_credentials'][$key]);
                }
            }
            foreach (['cod', 'myfatoorah', 'tabby', 'tamara'] as $provider) {
                $settings[$provider.'_enabled'] = $request->boolean($provider.'_enabled');
            }
            $settings['myfatoorah_environment'] = $data['myfatoorah_environment'] ?? $settings['myfatoorah_environment'] ?? 'test';
            if (StagingTwilioTransport::selected()) {
                $settings = $this->updateApprovedRecipient($current, $settings, $data);
            } else {
                $settings['twilio_to'] = $data['twilio_to'] ?? null;
            }
            $active = $request->boolean('is_active');
            if ($active) {
                $this->validateActivation($current, $settings);
            }

            $current->is_active = $active;
            $current->shipping_fee = $data['shipping_fee'] ?? null;
            $current->free_shipping_threshold = $data['free_shipping_threshold'] ?? null;
            $current->free_shipping_cities = collect(preg_split('/[\r\n,;،]+/u', $data['free_shipping_cities'] ?? ''))
                ->map(fn ($city) => trim($city))->filter(fn ($city) => $city !== '')->unique()->values()->all();
            $current->exchange_rate = $data['exchange_rate'] ?? null;
            $current->checkout_settings = $settings;
            $current->save();
        });

        return redirect()->route('admin.countries.edit', $country->code)->with('success', __('admin.saved'));
    }

    private function updateApprovedRecipient(Country $country, array $settings, array $data): array
    {
        $number = $data[StagingTwilioTransport::RECIPIENT_KEY] ?? null;
        $revision = $data['twilio_recipient_revision'] ?? null;
        $approved = StagingTwilioTransport::approvedRecipient($country->code, $settings);
        if ($number === null || $number === $approved || $revision === $this->recipientRevision($country->code, $number)) {
            return $settings;
        }

        if ($revision !== null && $revision !== $this->recipientRevision($country->code, $approved)) {
            throw ValidationException::withMessages([
                StagingTwilioTransport::RECIPIENT_KEY => __('market-notification-preview.recipient_changed_since_open'),
            ])->redirectTo(route('admin.countries.edit', $country->code));
        }
        if (! isset($data['twilio_recipient_consent'])) {
            throw ValidationException::withMessages([
                'twilio_recipient_consent' => __('market-notification-preview.recipient_consent_required'),
            ])->redirectTo(route('admin.countries.edit', $country->code));
        }

        $settings[StagingTwilioTransport::RECIPIENT_KEY] = $number;

        return $settings;
    }

    private function recipientRevision(string $code, ?string $recipient): string
    {
        return $recipient === null ? 'none' : MarketWhatsAppPayload::recipientFingerprint($code, $recipient);
    }

    private function checkoutSettings(Country $country): array
    {
        if ($country->checkout_settings !== null) {
            return $country->checkout_settings;
        }
        if ($country->code !== Country::DEFAULT_CODE) {
            return [];
        }

        // Read legacy settings only until the UAE configuration is saved separately.
        $methods = PaymentMethod::whereIn('code', ['cod', 'myfatoorah', 'tabby', 'tamara'])->get()->keyBy('code');
        $gateway = $methods->get('myfatoorah');
        $credentials = $gateway?->settings ?? [];
        $uae = ($credentials['region'] ?? null) === Country::PAYMENT_REGIONS[Country::DEFAULT_CODE];
        $channel = NotificationChannel::configuration(NotificationChannel::TWILIO_WHATSAPP);

        return [
            'twilio_to' => preg_replace('/^whatsapp:/', '', $channel?->settings['to'] ?? ''),
            'cod_enabled' => (bool) $methods->get('cod')?->is_active,
            'tabby_enabled' => (bool) $methods->get('tabby')?->is_active,
            'tamara_enabled' => (bool) $methods->get('tamara')?->is_active,
            'myfatoorah_enabled' => $uae && $gateway?->is_active,
            'myfatoorah_environment' => $uae && $gateway?->is_live ? 'live' : 'test',
            'credentials' => $uae ? Arr::only($credentials, self::CREDENTIALS) : [],
        ];
    }

    private function validateActivation(Country $country, array $settings): void
    {
        $errors = [];
        // A configured payment method is required, not a particular gateway.
        // BNPL is still UAE-only; each enabled provider must independently be valid.
        if (! $settings['cod_enabled'] && ! $settings['myfatoorah_enabled'] && ! $settings['tabby_enabled'] && ! $settings['tamara_enabled']) {
            $errors['cod_enabled'] = __('admin.payment_method_required');
        }
        if ($settings['myfatoorah_enabled']) {
            $environment = $settings['myfatoorah_environment'];
            $key = $environment.'_api_key';
            if (blank($settings['credentials'][$key] ?? null)) {
                $errors['country_credentials.'.$key] = __('admin.myfatoorah_api_key_required');
            }
            if ($environment === 'live' && blank($settings['credentials']['live_webhook_secret'] ?? null)) {
                $errors['country_credentials.live_webhook_secret'] = __('admin.myfatoorah_live_webhook_required');
            }
        }
        if ($country->code === Country::DEFAULT_CODE) {
            foreach (['tabby' => TabbyService::class, 'tamara' => TamaraService::class] as $provider => $service) {
                if ($settings[$provider.'_enabled'] && ! app($service)->availabilityFor($country->currency)['available']) {
                    $errors[$provider.'_enabled'] = __('admin.country_bnpl_unconfigured', ['provider' => ucfirst($provider)]);
                }
            }
        }
        if ($errors) {
            throw ValidationException::withMessages($errors)->redirectTo(route('admin.countries.edit', $country->code));
        }
    }
}
