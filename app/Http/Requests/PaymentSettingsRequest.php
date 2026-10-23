<?php

namespace App\Http\Requests;

use App\Models\PaymentMethod;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class PaymentSettingsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->is_admin === true;
    }

    public function rules(): array
    {
        $rules = [
            'cod_enabled' => ['nullable', 'boolean'],
            'myfatoorah_enabled' => ['nullable', 'boolean'],
            'myfatoorah_environment' => ['required', Rule::in(['test', 'live'])],
            'myfatoorah_region' => ['required', Rule::in(['KWT', 'BHR', 'JOD', 'OMN', 'ARE', 'SAU', 'QAT', 'EGY'])],
            'myfatoorah_test_api_key' => ['nullable', 'string', 'max:4096'],
            'myfatoorah_live_api_key' => ['nullable', 'string', 'max:4096'],
            'myfatoorah_test_webhook_secret' => ['nullable', 'string', 'max:4096'],
            'myfatoorah_live_webhook_secret' => ['nullable', 'string', 'max:4096'],
            'tabby_enabled' => ['nullable', 'boolean'],
            'tabby_environment' => ['sometimes', Rule::in(['test', 'live'])],
            'tabby_merchant_code' => ['nullable', 'string', 'max:190'],
            'tabby_test_secret_key' => ['nullable', 'string', 'max:4096'],
            'tabby_live_secret_key' => ['nullable', 'string', 'max:4096'],
            'tabby_test_public_key' => ['nullable', 'string', 'max:4096'],
            'tabby_live_public_key' => ['nullable', 'string', 'max:4096'],
            'tabby_test_webhook_secret' => ['nullable', 'string', 'max:4096'],
            'tabby_live_webhook_secret' => ['nullable', 'string', 'max:4096'],
            'tabby_min_amount' => ['nullable', 'numeric', 'min:0'],
            'tabby_max_amount' => ['nullable', 'numeric', 'gt:tabby_min_amount'],
            'tabby_payment_fee_percentage' => ['nullable', 'numeric', 'min:0', 'max:100', 'decimal:0,2'],
            'tamara_enabled' => ['nullable', 'boolean'],
            'tamara_environment' => ['sometimes', Rule::in(['test', 'live'])],
            'tamara_test_api_token' => ['nullable', 'string', 'max:4096'],
            'tamara_live_api_token' => ['nullable', 'string', 'max:4096'],
            'tamara_test_notification_token' => ['nullable', 'string', 'max:4096'],
            'tamara_live_notification_token' => ['nullable', 'string', 'max:4096'],
            'tamara_min_amount' => ['nullable', 'numeric', 'min:0'],
            'tamara_max_amount' => ['nullable', 'numeric', 'gt:tamara_min_amount'],
            'tamara_payment_fee_percentage' => ['nullable', 'numeric', 'min:0', 'max:100', 'decimal:0,2'],
        ];

        foreach (['cod', 'myfatoorah', 'tabby', 'tamara'] as $provider) {
            $rules[$provider.'_show_on_home'] = ['nullable', 'boolean'];
            $rules[$provider.'_show_in_quick_product_popup'] = ['nullable', 'boolean'];
        }

        return $rules;
    }

    public function after(): array
    {
        return [function (Validator $validator): void {
            $codEnabled = $this->boolean('cod_enabled');
            $myFatoorahEnabled = $this->boolean('myfatoorah_enabled');

            if (! $codEnabled && ! $myFatoorahEnabled && ! $this->boolean('tabby_enabled') && ! $this->boolean('tamara_enabled')) {
                $validator->errors()->add('cod_enabled', __('admin.payment_method_required'));
            }

            if ($myFatoorahEnabled) {
                $method = PaymentMethod::query()->where('code', 'myfatoorah')->first();
                $saved = $method?->settings ?? [];
                $environment = $this->input('myfatoorah_environment');
                $apiKeyField = "myfatoorah_{$environment}_api_key";
                if (blank($this->input($apiKeyField)) && blank($saved["{$environment}_api_key"] ?? null)) {
                    $validator->errors()->add($apiKeyField, __('admin.myfatoorah_api_key_required'));
                }
                if ($environment === 'live') {
                    $webhookField = 'myfatoorah_live_webhook_secret';
                    if (blank($this->input($webhookField)) && blank($saved['live_webhook_secret'] ?? null)) {
                        $validator->errors()->add($webhookField, __('admin.myfatoorah_live_webhook_required'));
                    }
                }
            }
            foreach (['tabby' => ['secret_key', 'webhook_secret'], 'tamara' => ['api_token', 'notification_token']] as $provider => $secrets) {
                if (! $this->boolean($provider.'_enabled')) {
                    continue;
                }
                $saved = PaymentMethod::where('code', $provider)->first()?->settings ?? [];
                $environment = $this->input($provider.'_environment', 'test');
                foreach (['min_amount', 'max_amount'] as $bound) {
                    if (blank($this->input($provider.'_'.$bound)) && blank($saved[$bound] ?? null)) {
                        $validator->errors()->add($provider.'_'.$bound, __('validation.required', ['attribute' => $provider.' '.$bound]));
                    }
                }
                $minimum = filled($this->input($provider.'_min_amount'))
                    ? $this->input($provider.'_min_amount') : ($saved['min_amount'] ?? null);
                $maximum = filled($this->input($provider.'_max_amount'))
                    ? $this->input($provider.'_max_amount') : ($saved['max_amount'] ?? null);
                if (is_numeric($minimum) && is_numeric($maximum) && (float) $maximum <= (float) $minimum) {
                    $validator->errors()->add($provider.'_max_amount', __('validation.gt.numeric', ['attribute' => $provider.' max amount', 'value' => $provider.' min amount']));
                }
                if ($provider === 'tabby' && blank($this->input('tabby_merchant_code')) && blank($saved['merchant_code'] ?? null)) {
                    $validator->errors()->add('tabby_merchant_code', __('validation.required', ['attribute' => 'Tabby merchant code']));
                }
                foreach ($secrets as $secret) {
                    $field = "{$provider}_{$environment}_{$secret}";
                    if (blank($this->input($field)) && blank($saved["{$environment}_{$secret}"] ?? null)) {
                        $validator->errors()->add($field, __('validation.required', ['attribute' => $field]));
                    }
                }
                if ($provider === 'tabby') {
                    $key = $this->input("tabby_{$environment}_secret_key") ?: ($saved[$environment.'_secret_key'] ?? '');
                    if ($environment === 'live' && str_starts_with((string) $key, 'sk_test_')
                        || $environment === 'test' && str_starts_with((string) $key, 'sk_') && ! str_starts_with((string) $key, 'sk_test_')) {
                        $validator->errors()->add("tabby_{$environment}_secret_key", __('admin.tabby_key_environment_mismatch'));
                    }
                }
            }
        }];
    }
}
