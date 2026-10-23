<?php

namespace App\Http\Requests;

use App\Models\Order;
use App\Models\PaymentMethod;
use App\Models\Setting;
use App\Services\PaymentManager;
use App\Services\CartService;
use App\Services\Payments\MyFatoorahService;
use App\Services\Payments\PaymentMethodFee;
use App\Services\Payments\TabbyService;
use App\Services\Payments\TamaraService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class CheckoutRequest extends FormRequest
{
    protected function prepareForValidation(): void
    {
        $this->merge(collect(['customer_name', 'email', 'postal_code'])
            ->filter(fn (string $field) => is_string($this->input($field)))
            ->mapWithKeys(fn (string $field) => [$field => trim($this->input($field))])
            ->all());

        $phone = $this->input('phone');
        if (is_string($phone) && mb_strlen($phone) <= 40) {
            $phone = strtr($phone, array_combine(
                preg_split('//u', '٠١٢٣٤٥٦٧٨٩۰۱۲۳۴۵۶۷۸۹', -1, PREG_SPLIT_NO_EMPTY),
                str_split('01234567890123456789'),
            ));
            $phone = preg_replace('/[\s().-]+/u', '', $phone);
            if (is_string($phone) && preg_match('/^(?:\+971|00971|971|0)?(5[024568][0-9]{7})$/D', $phone, $matches)) {
                $this->merge(['phone' => '+971'.$matches[1]]);
            }
        }
    }

    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'idempotency_key' => ['required', 'uuid'],
            'phone' => ['required', 'string', 'max:40', 'regex:/^\+9715[024568][0-9]{7}$/D'],
            'customer_name' => ['nullable', 'string', 'max:190'],
            'email' => ['nullable', 'email', 'max:190'],
            'city' => ['required', 'string', 'max:120'],
            'address' => ['required', 'string', 'max:1000'],
            'postal_code' => ['nullable', 'string', 'max:32'],
            'note' => ['nullable', 'string', 'max:1500'],
            'payment_method' => [
                'required',
                Rule::in(PaymentManager::SUPPORTED_GATEWAYS),
                Rule::exists('payment_methods', 'code')->where(fn ($query) => $query->where('is_active', true)),
            ],
        ];
    }

    public function messages(): array
    {
        return ['phone.regex' => __('store.phone_invalid')];
    }

    public function after(): array
    {
        return [function (Validator $validator): void {
            $code = $this->input('payment_method');
            if (! in_array($code, ['myfatoorah', 'tabby', 'tamara'], true)
                || $validator->errors()->has('payment_method') || $validator->errors()->has('city')) {
                return;
            }

            $method = PaymentMethod::query()->where('code', $code)->first();
            $service = match ($code) {
                'myfatoorah' => app(MyFatoorahService::class),
                'tabby' => app(TabbyService::class),
                'tamara' => app(TamaraService::class),
            };
            $amount = null;
            $currency = Setting::currencyCode();
            if (in_array($code, ['tabby', 'tamara'], true)) {
                $existing = Order::query()->where('idempotency_key', $this->input('idempotency_key'))->first();
                if ($existing && $existing->payment_method !== $code) {
                    $validator->errors()->add('payment_method', __('store.payment_unavailable'));

                    return;
                }
                if ($existing) {
                    $amount = (float) $existing->total;
                    $currency = $existing->currency;
                } else {
                    $cart = app(CartService::class)->snapshot($this->input('city'));
                    $percentage = PaymentMethodFee::percentage($method);
                    $amount = $cart['subtotal'] + $cart['shipping']['fee'] + PaymentMethodFee::amount($cart['subtotal'], $percentage);
                }
            }
            $availability = $code === 'myfatoorah'
                ? $service->availabilityFor(Setting::currencyCode(), $method)
                : $service->availabilityFor($currency, $method, $amount);

            if (! $availability['available']) {
                $message = match (true) {
                    $code === 'myfatoorah' && $availability['reason'] === 'unsupported_currency'
                        => __('store.myfatoorah_currency_unavailable', ['currency' => $availability['currency']]),
                    in_array($code, ['tabby', 'tamara'], true) && $availability['reason'] === 'below_minimum'
                        => __('store.bnpl_minimum_validation', [
                            'amount' => number_format($availability['minimum_amount'], 2).' '.$availability['currency'],
                            'provider' => __('store.payment_methods.'.$code.'.name'),
                        ]),
                    default => __('store.payment_unavailable'),
                };
                $validator->errors()->add('payment_method', $message);
            }
            if ($code === 'tabby' && blank($this->input('email'))) {
                $validator->errors()->add('email', __('validation.required', ['attribute' => __('store.email')]));
            }
            if (in_array($code, ['tabby', 'tamara'], true)
                && (blank($this->input('customer_name'))
                    || preg_match('/^client_[0-9]{9}$/', (string) $this->input('customer_name')))) {
                $validator->errors()->add('customer_name', __('validation.required', ['attribute' => __('store.customer_name')]));
            }
            if ($code === 'tabby' && blank($this->input('postal_code'))) {
                $validator->errors()->add('postal_code', __('validation.required', ['attribute' => __('store.postal_code')]));
            }
        }];
    }
}
