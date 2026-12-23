<?php

namespace App\Services;

use App\Models\Product;
use App\Models\ProductVariant;
use App\Support\StorefrontCache;
use Brick\Math\BigDecimal;
use Illuminate\Validation\ValidationException;

final class CountryPriceEdits
{
    public static function rules(string $prefix): array
    {
        $rules = [$prefix => ['sometimes', 'array:QA,OM']];
        foreach (['QA' => 2, 'OM' => 3] as $code => $scale) {
            $key = $prefix.'.'.$code;
            $amount = ['bail', 'sometimes', 'nullable', 'numeric', 'regex:/^\d{1,10}(?:\.\d{1,'.$scale.'})?$/D'];
            $rules[$key] = ['sometimes', 'array:price,promo_price,clear'];
            $rules[$key.'.price'] = $amount;
            $rules[$key.'.promo_price'] = $amount;
            $rules[$key.'.clear'] = ['sometimes', 'boolean'];
        }

        return $rules;
    }

    /** Caller holds the product row lock; all changes belong to its transaction. */
    public function apply(Product|ProductVariant $owner, array $edits, string $prefix): void
    {
        foreach ($edits as $code => $edit) {
            $relation = $owner->countryPrices();
            if (($edit['clear'] ?? false) == true) {
                if ($relation->detach($code)) {
                    StorefrontCache::previewMarketChanged($code);
                }

                continue;
            }

            $price = $edit['price'] ?? null;
            $promo = $edit['promo_price'] ?? null;
            if ($price === null && $promo === null) {
                if (! array_key_exists('price', $edit) && array_key_exists('promo_price', $edit)) {
                    // An explicit promo-only clear must not write back an older regular price.
                    if ($relation->updateExistingPivot($code, ['promo_price' => null])) {
                        StorefrontCache::previewMarketChanged($code);
                    }
                }

                continue; // A blank pair or omitted fields do not delete a saved override.
            }

            $saved = $relation->newPivotQuery()->where('country_code', $code)->first(['price', 'promo_price']);
            $price ??= $saved?->price;
            if ($price === null) {
                throw ValidationException::withMessages([
                    $prefix.'.'.$code.'.price' => __('validation.required', ['attribute' => __('admin.price')]),
                ]);
            }
            if (! array_key_exists('promo_price', $edit)) {
                $promo = $saved?->promo_price;
            }
            if ($promo !== null && BigDecimal::of((string) $promo)->isGreaterThanOrEqualTo((string) $price)) {
                throw ValidationException::withMessages([$prefix.'.'.$code.'.promo_price' => __('admin.promo_price_less_than_price')]);
            }

            $amounts = ['price' => (string) $price, 'promo_price' => $promo === null ? null : (string) $promo];
            if ($saved) {
                $relation->updateExistingPivot($code, $amounts);
            } else {
                $relation->attach($code, $amounts);
            }
            StorefrontCache::previewMarketChanged($code);
        }
    }
}
