<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class SettingsRequest extends FormRequest
{
    protected function prepareForValidation(): void
    {
        if ($this->filled('currency_code')) {
            $this->merge(['currency_code' => strtoupper((string) $this->input('currency_code'))]);
        }
    }

    public function authorize(): bool
    {
        return $this->user()?->is_admin === true;
    }

    public function rules(): array
    {
        return [
            'store_name' => ['required', 'string', 'max:190'], 'currency' => ['required', 'string', 'max:12'],
            'currency_code' => ['required', 'string', 'size:3', 'regex:/^[A-Za-z]{3}$/'],
            'primary_color' => ['required', 'regex:/^#[0-9A-Fa-f]{6}$/'], 'secondary_color' => ['required', 'regex:/^#[0-9A-Fa-f]{6}$/'],
            'font_family' => ['required', 'string', 'max:100'], 'phone' => ['nullable', 'string', 'max:40'], 'whatsapp' => ['nullable', 'string', 'max:40'],
            'email' => ['nullable', 'email', 'max:190'], 'address' => ['nullable', 'string', 'max:500'], 'footer_text' => ['nullable', 'string', 'max:500'],
            'announcement_text_ar' => ['nullable', 'string', 'max:190'], 'announcement_text_en' => ['nullable', 'string', 'max:190'], 'announcement_text_fr' => ['nullable', 'string', 'max:190'],
            'facebook' => ['nullable', 'url', 'max:500'], 'instagram' => ['nullable', 'url', 'max:500'], 'tiktok' => ['nullable', 'url', 'max:500'],
            'default_meta_title' => ['nullable', 'string', 'max:190'], 'default_meta_description' => ['nullable', 'string', 'max:320'],
            'logo' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:4096'], 'favicon' => ['nullable', 'image', 'mimes:png,ico,webp', 'max:1024'],
            'hero_title_ar' => ['nullable', 'string', 'max:190'], 'hero_title_fr' => ['nullable', 'string', 'max:190'], 'hero_title_en' => ['nullable', 'string', 'max:190'],
            'hero_subtitle_ar' => ['nullable', 'string', 'max:500'], 'hero_subtitle_fr' => ['nullable', 'string', 'max:500'], 'hero_subtitle_en' => ['nullable', 'string', 'max:500'],
            'shipping_fee' => ['nullable', 'numeric', 'min:0', 'max:999999.99'],
            'free_shipping_threshold' => ['nullable', 'numeric', 'min:0', 'max:999999.99'],
            'free_shipping_cities' => ['nullable', 'string', 'max:3000'],
            'homepage_sections' => ['nullable', 'array'], 'homepage_sections.*' => ['string'],
            'section_titles' => ['nullable', 'array'],
            'section_titles.*.ar' => ['nullable', 'string', 'max:190'],
            'section_titles.*.fr' => ['nullable', 'string', 'max:190'],
            'section_titles.*.en' => ['nullable', 'string', 'max:190'],
        ];
    }
}
