<?php

namespace App\Http\Requests;

use App\Services\CountryPriceEdits;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class ProductCountryPricesRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->is_admin === true;
    }

    public function after(): array
    {
        return [function (Validator $validator) {
            foreach (array_diff(array_keys($this->all()), ['country_prices', 'variants', 'country_price_form', 'country_price_form_complete', '_method', '_token']) as $field) {
                $validator->errors()->add($field, __('validation.prohibited', ['attribute' => $field]));
            }
        }];
    }

    public function messages(): array
    {
        return ['country_price_form_complete.required_if' => __('admin.country_price_form_incomplete')];
    }

    public function rules(): array
    {
        return [
            'country_price_form' => ['sometimes', 'in:1'],
            'country_price_form_complete' => ['required_if:country_price_form,1', 'in:1'],
            ...CountryPriceEdits::rules('country_prices'),
            'variants' => ['sometimes', 'array', 'max:50'],
            'variants.*' => ['array:id,country_prices'],
            'variants.*.id' => ['required', 'integer', 'distinct', Rule::exists('product_variants', 'id')
                ->where('product_id', $this->route('product')->getKey())],
            ...CountryPriceEdits::rules('variants.*.country_prices'),
        ];
    }
}
