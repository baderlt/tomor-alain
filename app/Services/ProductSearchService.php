<?php

namespace App\Services;

use App\Models\Product;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;

class ProductSearchService
{
    public function storefrontQuery(array $filters = []): Builder
    {
        return $this->baseQuery($filters)
            ->active()
            ->forCards();
    }

    public function adminQuery(array $filters = []): Builder
    {
        return $this->baseQuery($filters)
            ->with(['category', 'primaryImage'])
            ->withCount('variants');
    }

    public function suggestionQuery(string $term): Builder
    {
        $term = trim(Str::squish($term));
        $like = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $term).'%';

        return Product::query()
            ->active()
            ->where(fn (Builder $query) => $query
                ->where('sku', 'like', $like)
                ->orWhere('name_ar', 'like', $like)
                ->orWhere('name_fr', 'like', $like)
                ->orWhere('name_en', 'like', $like))
            ->orderByRaw('CASE WHEN sku = ? THEN 0 WHEN sku LIKE ? THEN 1 ELSE 2 END', [$term, $term.'%'])
            ->forCards();
    }

    private function baseQuery(array $filters): Builder
    {
        return Product::query()
            ->when($this->filled($filters, 'q'), fn (Builder $query) => $this->applySearch($query, (string) $filters['q']))
            ->when($this->filled($filters, 'category'), function (Builder $query) use ($filters) {
                $category = $filters['category'];
                $query->whereHas('category', fn (Builder $categoryQuery) => $categoryQuery
                    ->where('slug', $category)
                    ->orWhereKey($category));
            })
            ->when($this->filled($filters, 'category_id'), fn (Builder $query) => $query->where('category_id', $filters['category_id']))
            ->when($this->filled($filters, 'status'), fn (Builder $query) => $query->where('is_active', $filters['status'] === 'active'))
            ->when($this->filled($filters, 'featured'), fn (Builder $query) => $query->where('is_featured', $filters['featured'] === 'featured'))
            ->when($this->filled($filters, 'stock_status'), fn (Builder $query) => $this->applyStockFilter($query, (string) $filters['stock_status']))
            ->when($this->filled($filters, 'price_min'), fn (Builder $query) => $query->where('price', '>=', (float) $filters['price_min']))
            ->when($this->filled($filters, 'price_max'), fn (Builder $query) => $query->where('price', '<=', (float) $filters['price_max']));
    }

    public function applySort(Builder $query, ?string $sort): Builder
    {
        return match ($sort) {
            'oldest' => $query->oldest(),
            'price_asc' => $query->orderBy('price')->orderByDesc('id'),
            'price_desc' => $query->orderByDesc('price')->orderByDesc('id'),
            'stock_asc' => $query->orderBy('stock')->orderByDesc('id'),
            'stock_desc' => $query->orderByDesc('stock')->orderByDesc('id'),
            'name_asc' => $query->orderBy('name_en')->orderByDesc('id'),
            'name_desc' => $query->orderByDesc('name_en')->orderByDesc('id'),
            default => $query->latest(),
        };
    }

    private function applySearch(Builder $query, string $term): Builder
    {
        $term = trim(Str::squish($term));
        if ($term === '') {
            return $query;
        }

        $like = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $term).'%';

        return $query->where(function (Builder $query) use ($like) {
            $query
                ->where('name_ar', 'like', $like)
                ->orWhere('name_fr', 'like', $like)
                ->orWhere('name_en', 'like', $like)
                ->orWhere('description_ar', 'like', $like)
                ->orWhere('description_fr', 'like', $like)
                ->orWhere('description_en', 'like', $like)
                ->orWhere('sku', 'like', $like)
                ->orWhereHas('category', function (Builder $categoryQuery) use ($like) {
                    $categoryQuery
                        ->where('name_ar', 'like', $like)
                        ->orWhere('name_fr', 'like', $like)
                        ->orWhere('name_en', 'like', $like)
                        ->orWhere('slug', 'like', $like);
                });
        });
    }

    private function applyStockFilter(Builder $query, string $status): Builder
    {
        return match ($status) {
            'in_stock' => $query->where(function (Builder $query) {
                $query->where(fn (Builder $base) => $base->where('has_variants', false)->where('stock', '>', 0))
                    ->orWhere(fn (Builder $variants) => $variants->where('has_variants', true)->whereHas('activeVariants', fn (Builder $variant) => $variant->where('stock', '>', 0)));
            }),
            'low_stock' => $query->where(function (Builder $query) {
                $query->where(fn (Builder $base) => $base->where('has_variants', false)->whereBetween('stock', [1, 5]))
                    ->orWhere(fn (Builder $variants) => $variants->where('has_variants', true)->whereHas('activeVariants', fn (Builder $variant) => $variant->whereBetween('stock', [1, 5])));
            }),
            'out_of_stock' => $query->where(function (Builder $query) {
                $query->where(fn (Builder $base) => $base->where('has_variants', false)->where('stock', '<=', 0))
                    ->orWhere(fn (Builder $variants) => $variants->where('has_variants', true)->whereDoesntHave('activeVariants', fn (Builder $variant) => $variant->where('stock', '>', 0)));
            }),
            default => $query,
        };
    }

    private function filled(array $filters, string $key): bool
    {
        return array_key_exists($key, $filters) && $filters[$key] !== null && $filters[$key] !== '';
    }
}
