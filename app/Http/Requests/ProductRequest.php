<?php

namespace App\Http\Requests;

use App\Models\Product;
use App\Models\ProductVariant;
use App\Rules\SafeSourceImage;
use App\Services\CountryPriceEdits;
use Brick\Math\BigDecimal;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class ProductRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->is_admin === true;
    }

    protected function prepareForValidation(): void
    {
        // Reject malformed/truncated editors before normalization can discard rows.
        if (! is_array($this->input('variants', [])) || ! is_array($this->input('variant_groups', []))) {
            return;
        }
        foreach ($this->input('variants', []) as $index => $row) {
            if (! is_int($index) || ! is_array($row)) {
                throw \Illuminate\Validation\ValidationException::withMessages(['variants' => __('validation.array', ['attribute' => 'variants'])]);
            }
        }
        $product = $this->route('product');
        $nameEn = trim((string) ($this->input('name_en') ?: $this->input('name_fr')));
        $nameAr = trim((string) $this->input('name_ar')) ?: $nameEn;
        $price = $this->input('price');
        $productSku = trim((string) $this->input('sku'));
        $slug = trim((string) $this->input('slug'));

        if ($slug === '') {
            $slug = $product?->slug ?: $this->uniqueProductSlug($nameEn);
        }

        if ($productSku === '') {
            $productSku = $product?->sku ?: $this->uniqueProductSku($nameEn);
        }

        [$groups, $groupKeyMap, $valueKeyMap] = $this->normalizeGroups(
            $this->input('variant_groups', [])
        );

        $variants = $this->normalizeVariants(
            $this->input('variants', []),
            $groups,
            $groupKeyMap,
            $valueKeyMap,
            $productSku,
            $nameEn,
            $nameAr,
            $price
        );

        $this->merge([
            'name_ar' => $nameAr,
            'name_en' => $nameEn,
            'name_fr' => $nameEn,
            'slug' => $slug,
            'description_fr' => $this->input('description_en', $this->input('description_fr')),
            'seo_title_fr' => $this->input('seo_title_en', $this->input('seo_title_fr')),
            'seo_description_fr' => $this->input('seo_description_en', $this->input('seo_description_fr')),
            'sku' => $productSku,
            'stock' => $this->filled('stock') ? $this->input('stock') : 0,
            'promo_price' => $this->countryPriceEditor() ? $this->input('promo_price') : $this->validPromoPrice($this->input('promo_price'), $price),
            'variant_groups' => $groups,
            'variants' => $variants,
        ]);
    }

    public function rules(): array
    {
        $id = $this->route('product')?->id;

        $amountFormat = $this->countryPriceEditor() ? ['regex:/^\d{1,10}(?:\.\d{1,2})?$/D'] : [];

        return [
            ...CountryPriceEdits::rules('country_prices'),
            ...CountryPriceEdits::rules('variants.*.country_prices'),
            'country_availability' => ['sometimes', 'array:'.implode(',', array_keys(Product::MARKET_AVAILABILITY))],
            'country_availability.*' => ['required', 'boolean'],
            'country_price_form' => ['sometimes', 'in:1'],
            'country_price_form_complete' => ['required_if:country_price_form,1', 'in:1'],
            'category_id' => ['required', 'exists:categories,id'],
            'name_ar' => ['required', 'string', 'max:190'], 'name_fr' => ['required', 'string', 'max:190'], 'name_en' => ['required', 'string', 'max:190'],
            'description_ar' => ['nullable', 'string'], 'description_fr' => ['nullable', 'string'], 'description_en' => ['nullable', 'string'],
            'slug' => ['nullable', 'alpha_dash', 'max:190', Rule::unique('products', 'slug')->ignore($id)],
            'sku' => ['required', 'string', 'max:100', Rule::unique('products', 'sku')->ignore($id)],
            'price' => ['required', 'numeric', 'min:0', ...$amountFormat], 'promo_price' => ['nullable', 'numeric', 'min:0', 'lt:price', ...$amountFormat], 'stock' => ['required', 'integer', 'min:0'],
            'has_variants' => ['nullable', 'boolean'], 'is_featured' => ['nullable', 'boolean'], 'is_active' => ['nullable', 'boolean'],
            'images' => ['nullable', 'array', 'max:10'], 'images.*' => ['image', 'mimes:jpg,jpeg,png,webp', 'max:51200', new SafeSourceImage],
            'remove_images' => ['nullable', 'array'], 'remove_images.*' => ['integer', 'exists:product_images,id'],
            'primary_image_choice' => ['nullable', 'string', 'regex:/^(existing:\d+|new:\d+)$/'],
            'seo_title_ar' => ['nullable', 'string', 'max:190'], 'seo_title_fr' => ['nullable', 'string', 'max:190'], 'seo_title_en' => ['nullable', 'string', 'max:190'],
            'seo_description_ar' => ['nullable', 'string', 'max:320'], 'seo_description_fr' => ['nullable', 'string', 'max:320'], 'seo_description_en' => ['nullable', 'string', 'max:320'],
            'variant_groups' => ['nullable', 'array', 'max:5'],
            'variant_groups.*.key' => ['required_with:variant_groups', 'alpha_dash', 'max:50'],
            'variant_groups.*.name_ar' => ['required_with:variant_groups', 'string', 'max:100'],
            'variant_groups.*.name_fr' => ['required_with:variant_groups', 'string', 'max:100'],
            'variant_groups.*.name_en' => ['required_with:variant_groups', 'string', 'max:100'],
            'variant_groups.*.values' => ['required_with:variant_groups', 'array', 'min:1', 'max:50'],
            'variant_groups.*.values.*.key' => ['required', 'alpha_dash', 'max:50'],
            'variant_groups.*.values.*.label_ar' => ['required', 'string', 'max:100'],
            'variant_groups.*.values.*.label_fr' => ['required', 'string', 'max:100'],
            'variant_groups.*.values.*.label_en' => ['required', 'string', 'max:100'],
            'variants' => ['nullable', 'array', 'max:50'],
            'variants.*.id' => ['bail', 'nullable', 'integer', 'distinct', Rule::prohibitedIf($id === null),
                Rule::exists('product_variants', 'id')->where('product_id', $id)],
            'variants.*.name_ar' => ['required_with:variants', 'string', 'max:190'], 'variants.*.name_fr' => ['required_with:variants', 'string', 'max:190'], 'variants.*.name_en' => ['required_with:variants', 'string', 'max:190'],
            'variants.*.sku' => ['required_with:variants', 'string', 'max:100', 'distinct'],
            'variants.*.price' => ['required_with:variants', 'numeric', 'min:0', ...$amountFormat],
            'variants.*.promo_price' => ['nullable', 'numeric', 'min:0', ...$amountFormat],
            'variants.*.stock' => ['required_with:variants', 'integer', 'min:0'],
            'variants.*.image' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:51200', new SafeSourceImage],
            'variants.*.is_active' => ['nullable', 'boolean'],
            'variants.*.option_values' => ['nullable', 'array'],
            'variants.*.option_values.*' => ['nullable', 'alpha_dash', 'max:50'],
        ];
    }

    public function after(): array
    {
        return [
            function (Validator $validator) {
                if ($validator->errors()->isNotEmpty()) {
                    return;
                }
                $groups = array_values($this->input('variant_groups', []));
                $groupKeys = [];
                $allowedValues = [];

                foreach ($groups as $groupIndex => $group) {
                    $key = $group['key'] ?? null;
                    if (! $key) {
                        continue;
                    }
                    if (in_array($key, $groupKeys, true)) {
                        $validator->errors()->add("variant_groups.{$groupIndex}.key", __('admin.option_group_key_unique'));
                    }
                    $groupKeys[] = $key;
                    $valueKeys = [];
                    foreach (array_values($group['values'] ?? []) as $valueIndex => $value) {
                        $valueKey = $value['key'] ?? null;
                        if ($valueKey && in_array($valueKey, $valueKeys, true)) {
                            $validator->errors()->add("variant_groups.{$groupIndex}.values.{$valueIndex}.key", __('admin.option_value_key_unique'));
                        }
                        if ($valueKey) {
                            $valueKeys[] = $valueKey;
                        }
                    }
                    $allowedValues[$key] = $valueKeys;
                }

                $combinations = [];
                foreach ($this->input('variants', []) as $variantIndex => $variant) {
                    $options = $variant['option_values'] ?? [];
                    $price = $variant['price'] ?? null;
                    $promoPrice = $variant['promo_price'] ?? null;
                    if ($promoPrice !== null && $promoPrice !== '' && $price !== null && BigDecimal::of((string) $promoPrice)->isGreaterThanOrEqualTo((string) $price)) {
                        $validator->errors()->add("variants.{$variantIndex}.promo_price", __('admin.promo_price_less_than_price'));
                    }
                    if ($groups !== []) {
                        foreach ($allowedValues as $groupKey => $values) {
                            if (! isset($options[$groupKey]) || ! in_array($options[$groupKey], $values, true)) {
                                $validator->errors()->add("variants.{$variantIndex}.option_values.{$groupKey}", __('admin.variant_option_value_invalid', ['group' => $groupKey]));
                            }
                        }
                        ksort($options);
                        $signature = json_encode($options);
                        if (in_array($signature, $combinations, true)) {
                            $validator->errors()->add("variants.{$variantIndex}.option_values", __('admin.variant_combination_unique'));
                        }
                        $combinations[] = $signature;
                    }
                }
            },
        ];
    }

    public function messages(): array
    {
        return [
            'country_price_form_complete.required_if' => __('admin.country_price_form_incomplete'),
            'promo_price.lt' => __('admin.promo_price_less_than_price'),
            'images.max' => __('admin.maximum_product_images'),
            'images.*.image' => __('admin.image_invalid'),
            'images.*.mimes' => __('admin.image_format'),
            'images.*.max' => __('admin.image_max_5mb'),
            'images.*.dimensions' => __('admin.image_dimensions'),
            'variants.*.image.image' => __('admin.image_invalid'),
            'variants.*.image.mimes' => __('admin.image_format'),
            'variants.*.image.max' => __('admin.image_max_5mb'),
            'variants.*.image.dimensions' => __('admin.image_dimensions'),
            'variants.*.sku.distinct' => __('admin.variant_sku_unique'),
        ];
    }

    private function normalizeGroups(array $submittedGroups): array
    {
        $groups = [];
        $groupKeyMap = [];
        $valueKeyMap = [];
        $usedGroupKeys = [];

        foreach (array_values($submittedGroups) as $groupIndex => $group) {
            if (! is_array($group)) {
                continue;
            }

            $nameEn = trim((string) (($group['name_en'] ?? '') ?: ($group['name_fr'] ?? '')));
            $nameAr = trim((string) ($group['name_ar'] ?? '')) ?: $nameEn;
            $oldGroupKey = trim((string) ($group['key'] ?? ''));
            $newGroupKey = $this->uniqueTechnicalKey(
                $oldGroupKey ?: $nameEn ?: $nameAr,
                'option-'.($groupIndex + 1),
                $usedGroupKeys
            );

            $values = [];
            $usedValueKeys = [];
            foreach (array_values($group['values'] ?? []) as $valueIndex => $value) {
                if (! is_array($value)) {
                    continue;
                }

                $labelEn = trim((string) (($value['label_en'] ?? '') ?: ($value['label_fr'] ?? '')));
                $labelAr = trim((string) ($value['label_ar'] ?? '')) ?: $labelEn;
                $oldValueKey = trim((string) ($value['key'] ?? ''));
                $newValueKey = $this->uniqueTechnicalKey(
                    $oldValueKey ?: $labelEn ?: $labelAr,
                    'value-'.($valueIndex + 1),
                    $usedValueKeys
                );

                $values[] = [
                    'key' => $newValueKey,
                    'label_ar' => $labelAr,
                    'label_fr' => $labelEn,
                    'label_en' => $labelEn,
                ];

                foreach (array_unique(array_filter([$oldValueKey, $newValueKey, $labelEn, $labelAr])) as $alias) {
                    $valueKeyMap[$newGroupKey][$alias] = $newValueKey;
                }
            }

            $groups[] = [
                'key' => $newGroupKey,
                'name_ar' => $nameAr,
                'name_fr' => $nameEn,
                'name_en' => $nameEn,
                'values' => $values,
            ];

            foreach (array_unique(array_filter([$oldGroupKey, $newGroupKey, $nameEn, $nameAr])) as $alias) {
                $groupKeyMap[$alias] = $newGroupKey;
            }
        }

        return [$groups, $groupKeyMap, $valueKeyMap];
    }

    private function normalizeVariants(
        array $submittedVariants,
        array $groups,
        array $groupKeyMap,
        array $valueKeyMap,
        string $productSku,
        string $productNameEn,
        string $productNameAr,
        mixed $productPrice
    ): array {
        $variants = [];
        $usedSkus = [];
        $variantPosition = 0;

        foreach ($submittedVariants as $submittedIndex => $variant) {
            if (! is_array($variant)) {
                continue;
            }

            $options = [];
            foreach (($variant['option_values'] ?? []) as $submittedGroupKey => $submittedValueKey) {
                $groupKey = $groupKeyMap[(string) $submittedGroupKey] ?? $this->technicalKey(
                    (string) $submittedGroupKey,
                    'option-'.($variantPosition + 1)
                );
                $valueKey = $valueKeyMap[$groupKey][(string) $submittedValueKey]
                    ?? $this->technicalKey((string) $submittedValueKey, 'value');
                $options[$groupKey] = $valueKey;
            }

            $labels = $this->variantLabels($groups, $options);
            $nameEn = trim((string) (($variant['name_en'] ?? '') ?: ($variant['name_fr'] ?? '')))
                ?: ($labels['en'] ?: $productNameEn);
            $nameAr = trim((string) ($variant['name_ar'] ?? ''))
                ?: ($labels['ar'] ?: $productNameAr ?: $nameEn);
            $variantPrice = ($variant['price'] ?? '') !== '' ? $variant['price'] : $productPrice;
            $variantId = $variant['id'] ?? null;
            $sku = trim((string) ($variant['sku'] ?? ''));

            if ($sku === '') {
                $sku = $this->uniqueVariantSku(
                    $productSku,
                    array_values($options),
                    $variantPosition,
                    filter_var($variantId, FILTER_VALIDATE_INT) !== false ? (int) $variantId : null,
                    $usedSkus
                );
            }
            $usedSkus[] = $sku;

            $variants[$submittedIndex] = [
                'id' => $variantId,
                'name_ar' => $nameAr,
                'name_fr' => $nameEn,
                'name_en' => $nameEn,
                'sku' => $sku,
                'price' => $variantPrice,
                'promo_price' => $this->countryPriceEditor() ? ($variant['promo_price'] ?? null) : $this->validPromoPrice(
                    $variant['promo_price'] ?? null,
                    $variantPrice
                ),
                ...(array_key_exists('country_prices', $variant) ? ['country_prices' => $variant['country_prices']] : []),
                'stock' => ($variant['stock'] ?? '') !== '' ? $variant['stock'] : 0,
                'image' => $variant['image'] ?? null,
                'is_active' => $variant['is_active'] ?? false,
                'option_values' => $options,
            ];
            $variantPosition++;
        }

        return $variants;
    }

    private function variantLabels(array $groups, array $options): array
    {
        $labels = ['ar' => [], 'fr' => [], 'en' => []];

        foreach ($groups as $group) {
            $selectedKey = $options[$group['key']] ?? null;
            $selected = collect($group['values'] ?? [])->firstWhere('key', $selectedKey);
            if (! $selected) {
                continue;
            }

            $labelEn = ($selected['label_en'] ?? null) ?: ($selected['label_fr'] ?? null) ?: $selectedKey;
            $labels['en'][] = $labelEn;
            $labels['fr'][] = $labelEn;
            $labels['ar'][] = ($selected['label_ar'] ?? null) ?: $labelEn;
        }

        return [
            'fr' => implode(' - ', $labels['fr']),
            'ar' => implode(' - ', $labels['ar']),
            'en' => implode(' - ', $labels['en']),
        ];
    }

    private function uniqueProductSku(string $name): string
    {
        $base = Str::upper($this->technicalKey($name, 'product'));
        $base = Str::limit("PRD-{$base}", 90, '');
        $candidate = $base;
        $suffix = 2;
        $productId = $this->route('product')?->id;

        while (Product::query()
            ->where('sku', $candidate)
            ->when($productId, fn ($query) => $query->whereKeyNot($productId))
            ->exists()) {
            $candidate = Str::limit($base, 94 - strlen((string) $suffix), '')."-{$suffix}";
            $suffix++;
        }

        return $candidate;
    }

    private function uniqueProductSlug(string $name): string
    {
        $base = Str::limit(Str::slug($name) ?: 'product', 190, '');
        $candidate = $base;
        $suffix = 2;

        while (Product::query()->where('slug', $candidate)->exists()) {
            $ending = '-'.$suffix;
            $candidate = Str::limit($base, 190 - strlen($ending), '').$ending;
            $suffix++;
        }

        return $candidate;
    }

    private function uniqueVariantSku(
        string $productSku,
        array $optionKeys,
        int $variantIndex,
        ?int $variantId,
        array $usedSkus
    ): string {
        $suffixPart = implode('-', array_filter($optionKeys))
            ?: 'VAR-'.($variantIndex + 1);
        $base = Str::upper($this->technicalKey("{$productSku}-{$suffixPart}", 'variant-'.($variantIndex + 1)));
        $base = Str::limit($base, 94, '');
        $candidate = $base;
        $suffix = 2;

        while (in_array($candidate, $usedSkus, true) || ProductVariant::query()
            ->where('sku', $candidate)
            ->when($variantId, fn ($query) => $query->whereKeyNot($variantId))
            ->exists()) {
            $candidate = Str::limit($base, 94 - strlen((string) $suffix), '')."-{$suffix}";
            $suffix++;
        }

        return $candidate;
    }

    private function uniqueTechnicalKey(string $value, string $fallback, array &$used): string
    {
        $base = $this->technicalKey($value, $fallback);
        $candidate = $base;
        $suffix = 2;

        while (in_array($candidate, $used, true)) {
            $candidate = Str::limit($base, 46 - strlen((string) $suffix), '')."-{$suffix}";
            $suffix++;
        }

        $used[] = $candidate;

        return $candidate;
    }

    private function technicalKey(string $value, string $fallback): string
    {
        $key = Str::slug($value);

        return Str::limit($key !== '' ? $key : $fallback, 50, '');
    }

    private function nullableText(mixed $value): ?string
    {
        $value = trim((string) $value);

        return $value === '' ? null : $value;
    }

    private function countryPriceEditor(): bool
    {
        return $this->has('country_price_form') || $this->has('country_prices')
            || collect($this->input('variants', []))->contains(fn ($row) => is_array($row) && array_key_exists('country_prices', $row));
    }

    private function validPromoPrice(mixed $promoPrice, mixed $regularPrice): mixed
    {
        if ($promoPrice === null || $promoPrice === '' || ! is_numeric($promoPrice)) {
            return null;
        }

        if (! is_numeric($regularPrice) || (float) $promoPrice <= 0 || (float) $promoPrice >= (float) $regularPrice) {
            return null;
        }

        return $promoPrice;
    }
}
