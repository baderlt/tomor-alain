<?php

namespace App\Http\Requests;

use App\Rules\SafeSourceImage;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class CategoryRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->is_admin === true;
    }

    protected function prepareForValidation(): void
    {
        $nameEn = trim((string) ($this->input('name_en') ?: $this->input('name_fr')));

        $this->merge([
            'name_en' => $nameEn,
            'name_fr' => $nameEn,
            'description_fr' => $this->input('description_en', $this->input('description_fr')),
            'seo_title_fr' => $this->input('seo_title_en', $this->input('seo_title_fr')),
            'seo_description_fr' => $this->input('seo_description_en', $this->input('seo_description_fr')),
        ]);
    }

    public function rules(): array
    {
        $id = $this->route('category')?->id;

        return [
            'parent_id' => ['nullable', 'exists:categories,id', Rule::notIn([$id])],
            'name_ar' => ['required', 'string', 'max:190'], 'name_fr' => ['required', 'string', 'max:190'], 'name_en' => ['required', 'string', 'max:190'],
            'description_ar' => ['nullable', 'string'], 'description_fr' => ['nullable', 'string'], 'description_en' => ['nullable', 'string'],
            'slug' => ['nullable', 'alpha_dash', 'max:190', Rule::unique('categories', 'slug')->ignore($id)],
            'image' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:51200', new SafeSourceImage],
            'seo_title_ar' => ['nullable', 'string', 'max:190'], 'seo_title_fr' => ['nullable', 'string', 'max:190'], 'seo_title_en' => ['nullable', 'string', 'max:190'],
            'seo_description_ar' => ['nullable', 'string', 'max:320'], 'seo_description_fr' => ['nullable', 'string', 'max:320'], 'seo_description_en' => ['nullable', 'string', 'max:320'],
            'is_active' => ['nullable', 'boolean'], 'sort_order' => ['nullable', 'integer', 'min:0'],
        ];
    }
}
