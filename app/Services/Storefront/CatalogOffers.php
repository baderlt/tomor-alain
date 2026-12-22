<?php

namespace App\Services\Storefront;

use App\Models\Country;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Services\CountryPriceResolver;
use Brick\Math\BigDecimal;

final class CatalogOffers
{
    public function __construct(private readonly CountryPriceResolver $resolver) {}

    /** @param iterable<Product> $products @return array<int,array<string,mixed>> */
    public function forProducts(iterable $products, Country $country): array
    {
        // Iterate explicitly: collecting a LengthAwarePaginator otherwise serializes its metadata and models.
        $all = collect();
        foreach ($products as $product) {
            $all->put($product->getKey(), $product);
        }
        if ($all->isEmpty()) {
            return [];
        }
        $empty = ['available' => false, 'currency' => $country->currency, 'price' => null,
            'promo_price' => null, 'current_price' => null, 'in_stock' => false];
        $defaults = ['variant_id' => null, 'display_variant_id' => null, 'from' => false, 'variants' => []];
        if (! $country->is_active) {
            return array_fill_keys($all->keys()->all(), $empty + $defaults);
        }

        $variable = $all->filter(fn (Product $p) => $p->has_variants && $p->is_active);
        $variants = $variable->isEmpty() ? collect() : ProductVariant::query()
            ->whereIntegerInRaw('product_id', $variable->keys()->all())->where('is_active', true)
            ->orderBy('sort_order')->orderBy('id')
            ->get(['id', 'product_id', 'price', 'promo_price', 'stock']);
        $simple = $all->filter(fn (Product $p) => ! $p->has_variants && $p->is_active);
        $prices = $this->resolver->resolveMany($simple->values()->toBase()->concat($variants), $country);
        $byParent = $variants->groupBy('product_id');
        $result = [];
        foreach ($all as $id => $product) {
            if (! $product->is_active) {
                $result[$id] = $empty + $defaults;
            } elseif (! $product->has_variants) {
                $result[$id] = $this->scalar($prices['products'][$id], $product->stock) + $defaults;
            } else {
                $choices = [];
                foreach ($byParent->get($id, []) as $variant) {
                    $choices[$variant->id] = $this->scalar($prices['variants'][$variant->id], $variant->stock);
                }
                $priced = array_filter($choices, fn ($o) => $o['available']);
                $buyable = array_filter($priced, fn ($o) => $o['in_stock']);
                $pool = $buyable ?: $priced;
                $chosen = null;
                $different = false;
                foreach ($pool as $key => $offer) {
                    if ($chosen === null) {
                        $chosen = $key;
                    } else {
                        $order = BigDecimal::of($offer['current_price'])->compareTo($pool[$chosen]['current_price']);
                        $different = $different || $order !== 0;
                        if ($order < 0) {
                            $chosen = $key;
                        }
                    }
                }
                $result[$id] = ($chosen === null ? $empty : $pool[$chosen]) + [
                    'variant_id' => $buyable ? $chosen : null, 'display_variant_id' => $chosen, 'from' => $different, 'variants' => $choices,
                ];
            }
        }

        return $result;
    }

    private function scalar(array $p, int $stock): array
    {
        return ['available' => $p['available'], 'currency' => $p['currency'], 'price' => $p['price'],
            'promo_price' => $p['promo_price'], 'current_price' => $p['promo_price'] ?? $p['price'],
            'in_stock' => $p['available'] && $stock > 0];
    }
}