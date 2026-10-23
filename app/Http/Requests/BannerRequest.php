<?php

namespace App\Http\Requests;

use App\Rules\SafeSourceImage;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class BannerRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->is_admin === true;
    }

    public function rules(): array
    {
        $desktop = $this->route('banner') ? ['nullable'] : ['required'];

        return [
            'title_ar' => ['nullable', 'string', 'max:190'], 'title_fr' => ['nullable', 'string', 'max:190'], 'title_en' => ['nullable', 'string', 'max:190'],
            'subtitle_ar' => ['nullable', 'string', 'max:500'], 'subtitle_fr' => ['nullable', 'string', 'max:500'], 'subtitle_en' => ['nullable', 'string', 'max:500'],
            'button_text_ar' => ['nullable', 'string', 'max:80'], 'button_text_fr' => ['nullable', 'string', 'max:80'], 'button_text_en' => ['nullable', 'string', 'max:80'],
            'button_link' => ['nullable', 'string', 'max:500'],
            'desktop_image' => [...$desktop, 'image', 'mimes:jpg,jpeg,png,webp', 'max:51200', new SafeSourceImage],
            'mobile_image' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:51200', new SafeSourceImage],
            'position' => ['required', Rule::in(['home_hero', 'home_middle'])], 'sort_order' => ['nullable', 'integer', 'min:0'],
            'is_active' => ['nullable', 'boolean'], 'starts_at' => ['nullable', 'date'], 'ends_at' => ['nullable', 'date', 'after_or_equal:starts_at'],
        ];
    }

    public function messages(): array
    {
        return [
            'desktop_image.required' => __('admin.desktop_banner_required'),
            'desktop_image.image' => __('admin.image_invalid'),
            'desktop_image.mimes' => __('admin.image_format'),
            'desktop_image.max' => __('admin.image_max_5mb'),
            'desktop_image.dimensions' => __('admin.image_dimensions'),
            'mobile_image.image' => __('admin.image_invalid'),
            'mobile_image.mimes' => __('admin.image_format'),
            'mobile_image.max' => __('admin.image_max_5mb'),
            'mobile_image.dimensions' => __('admin.image_dimensions'),
            'ends_at.after_or_equal' => __('admin.banner_end_after_start'),
        ];
    }
}
