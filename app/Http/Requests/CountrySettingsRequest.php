<?php

namespace App\Http\Requests;

use App\Models\Country;
use App\Services\Notifications\MarketWhatsAppPayload;
use App\Services\Notifications\StagingTwilioTransport;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class CountrySettingsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->is_admin === true;
    }

    protected function getRedirectUrl(): string
    {
        return route('admin.countries.edit', $this->route('country')->code);
    }

    public function rules(): array
    {
        $country = $this->route('country');
        $default = $country->code === Country::DEFAULT_CODE;
        $required = $this->boolean('is_active') ? 'required' : 'nullable';
        $money = ['numeric', 'min:0', 'max:'.$country->maxShippingAmount(), 'decimal:0,'.$country->shippingScale()];
        $phone = $default ? '/^\+971[1-9]\d{7,8}$/D' : '/^'.preg_quote($country->phone_prefix, '/').'[1-9]\d{7}$/D';
        $managedRecipient = StagingTwilioTransport::selected();
        $approvedField = StagingTwilioTransport::RECIPIENT_KEY;

        return [
            'is_active' => ['required', 'boolean', Rule::when($default, 'accepted')],
            'shipping_fee' => [$required, ...$money],
            'free_shipping_threshold' => ['nullable', ...$money],
            'free_shipping_cities' => ['nullable', 'string', 'max:3000'],
            'exchange_rate' => [Rule::prohibitedIf($default), 'nullable', 'numeric', 'decimal:0,8', 'min:0.00000001', 'max:99999999.99999999'],
            'twilio_to' => $managedRecipient ? ['missing'] : [$required, 'string', 'regex:'.$phone],
            $approvedField => $managedRecipient
                ? ['bail', 'nullable', 'string', function (string $attribute, mixed $value, \Closure $fail) use ($country): void {
                    if (! MarketWhatsAppPayload::validRecipient($country->code, $value)) {
                        $fail(__('admin.country_phone_help', ['prefix' => $country->phone_prefix]));
                    }
                }]
                : ['missing'],
            'twilio_recipient_consent' => $managedRecipient
                ? ['sometimes', 'accepted']
                : ['missing'],
            'twilio_recipient_revision' => $managedRecipient
                ? ['sometimes', 'required', 'string', 'regex:/^(?:none|[a-f0-9]{64})$/D']
                : ['missing'],
            'cod_enabled' => ['required', 'boolean'],
            'myfatoorah_enabled' => ['required', 'boolean'],
            'myfatoorah_environment' => [Rule::requiredIf($this->boolean('myfatoorah_enabled')), 'nullable', Rule::in(['test', 'live'])],
            'tabby_enabled' => ['sometimes', 'boolean', Rule::prohibitedIf(! $default)],
            'tamara_enabled' => ['sometimes', 'boolean', Rule::prohibitedIf(! $default)],
            'country_credentials' => ['sometimes', 'array:test_api_key,live_api_key,test_webhook_secret,live_webhook_secret'],
            'country_credentials.*' => ['nullable', 'string', 'max:4096'],
        ];
    }

    public function attributes(): array
    {
        return [
            'shipping_fee' => __('admin.country_shipping_fee'),
            'free_shipping_threshold' => __('admin.country_free_shipping_threshold'),
            'free_shipping_cities' => __('admin.free_shipping_cities'),
            'exchange_rate' => __('admin.country_rate', ['currency' => $this->route('country')->currency]),
            'twilio_to' => __('admin.twilio_admin_whatsapp_to'),
        ];
    }

    public function messages(): array
    {
        return [
            'shipping_fee.decimal' => __('admin.country_decimal', ['digits' => $this->route('country')->shippingScale()]),
            'free_shipping_threshold.decimal' => __('admin.country_decimal', ['digits' => $this->route('country')->shippingScale()]),
            'exchange_rate.decimal' => __('admin.country_decimal', ['digits' => 8]),
            'twilio_to.regex' => __('admin.country_phone_help', ['prefix' => $this->route('country')->phone_prefix]),
            'twilio_to.missing' => __('market-notification-preview.approved_recipient_managed'),
            'twilio_recipient_consent.accepted' => __('market-notification-preview.recipient_consent_required'),
            'is_active.accepted' => __('admin.country_default_required'),
        ];
    }
}
